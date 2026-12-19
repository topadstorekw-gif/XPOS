import 'dart:convert';

import 'package:http/http.dart' as http;

import 'license.dart';

class ApiException implements Exception {
  final int status;
  final String code;
  final String message;
  ApiException(this.status, this.code, this.message);
  @override
  String toString() => message;
}

/// Thin client for /api/v1. Every 423 LICENSE_LOCKED flips the app into the lock screen.
class Api {
  final String baseUrl;
  String? token;
  Api(this.baseUrl, {this.token});

  Map<String, String> _headers({String? idempotencyKey}) => {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
        if (idempotencyKey != null) 'Idempotency-Key': idempotencyKey,
      };

  Future<dynamic> get(String path) async => _handle(await http.get(Uri.parse('$baseUrl$path'), headers: _headers()));

  /// Sales, purchases, transfers, returns… send an Idempotency-Key so a retry never doubles them.
  Future<dynamic> post(String path, Object body, {String? idempotencyKey}) async => _handle(await http
      .post(Uri.parse('$baseUrl$path'), headers: _headers(idempotencyKey: idempotencyKey), body: jsonEncode(body)));

  Future<bool> checkLicense() async {
    try {
      await get('/license/status');
      license.unlock();
      return true;
    } on ApiException catch (e) {
      return e.status != 423;
    }
  }

  dynamic _handle(http.Response r) {
    final body = r.body.isEmpty ? <String, dynamic>{} : jsonDecode(r.body);
    if (r.statusCode == 423 && body is Map && body['error_code'] == 'LICENSE_LOCKED') {
      license.lock(body['reason'] as String?);
    }
    if (r.statusCode >= 400) {
      final m = body is Map ? body : const {};
      throw ApiException(r.statusCode, '${m['error_code'] ?? ''}', '${m['message'] ?? 'خطأ'}');
    }
    return body is Map ? body['data'] : body;
  }
}
