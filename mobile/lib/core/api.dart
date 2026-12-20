import 'dart:convert';

import 'package:http/http.dart' as http;

import 'config.dart';
import 'license.dart';
import 'i18n.dart';

class ApiException implements Exception {
  final int status;
  final String code;
  final String message;
  ApiException(this.status, this.code, this.message);
  @override
  String toString() => message;
}

/// Thin client for /api/v1. Every 423 LICENSE_LOCKED switches the app to the lock screen;
/// a 401 calls [onUnauthorized] (back to login). Nothing local is deleted on a lock.
class Api {
  static String? token;
  static void Function()? onUnauthorized;

  static Map<String, String> _headers() => {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'X-App-Version': '1.0.0',
        'Accept-Language': I18n.lang,
        if (token != null) 'Authorization': 'Bearer $token',
      };

  static Future<dynamic> get(String path) => _send(() => http.get(Uri.parse('$apiUrl$path'), headers: _headers()));

  static Future<dynamic> post(String path, Object body) =>
      _send(() => http.post(Uri.parse('$apiUrl$path'), headers: _headers(), body: jsonEncode(body)));

  /// GET /license/status: true when the system may run.
  static Future<bool> checkLicense() async {
    try {
      await get('/license/status');
      license.unlock();
      return true;
    } on ApiException catch (e) {
      return e.status != 423;
    }
  }

  static Future<dynamic> _send(Future<http.Response> Function() call) async {
    final http.Response r;
    try {
      r = await call().timeout(const Duration(seconds: 25));
    } catch (_) {
      throw ApiException(0, 'network', tr('تعذر الاتصال بالخادم. تأكد من الإنترنت'));
    }
    dynamic body;
    try {
      body = r.body.isEmpty ? <String, dynamic>{} : jsonDecode(r.body);
    } catch (_) {
      body = <String, dynamic>{};
    }
    final m = body is Map ? body : const {};
    if (r.statusCode == 423) {
      license.lock(m['reason'] as String?);
    } else if (r.statusCode == 401 && token != null) {
      onUnauthorized?.call();
    }
    if (r.statusCode >= 400) {
      throw ApiException(r.statusCode, '${m['error_code'] ?? ''}', _message(r.statusCode, m));
    }
    return m['data'];
  }

  static String _message(int status, Map m) {
    final text = m['message'];
    if (text is String && text.isNotEmpty) return text;
    return switch (status) {
      401 => tr('انتهت الجلسة، سجّل الدخول من جديد'),
      403 => tr('ليس لديك صلاحية لهذه العملية'),
      409 => tr('تعارض: البيانات تغيّرت أو العملية تمت مسبقاً'),
      423 => tr('النظام متوقف: الترخيص غير فعّال'),
      429 => tr('طلبات كثيرة، حاول بعد دقيقة'),
      _ => tr('حدث خطأ ({0})', [status]),
    };
  }
}
