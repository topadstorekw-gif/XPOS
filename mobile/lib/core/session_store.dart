import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'session.dart';
import 'dart:convert';

/// The session lives in the iOS Keychain / Android Keystore, never in plain files.
class SessionStore {
  static const _key = 'xpos.session';
  static const _storage = FlutterSecureStorage();

  static Future<Session?> load() async {
    // Web build only (store-page screenshots): ?session=<base64url JSON of POST /auth/login data>
    final q = kIsWeb ? Uri.base.queryParameters['session'] : null;
    if (q != null) {
      try {
        return Session.fromJson(
            jsonDecode(utf8.decode(base64Url.decode(base64Url.normalize(q)))) as Map<String, dynamic>);
      } catch (_) {}
    }
    try {
      final raw = await _storage.read(key: _key);
      return raw == null ? null : Session.fromJson(jsonDecode(raw) as Map<String, dynamic>);
    } catch (_) {
      return null;
    }
  }

  static Future<void> save(Session s) => _storage.write(key: _key, value: s.encode());

  static Future<void> clear() => _storage.delete(key: _key);
}
