import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'session.dart';
import 'dart:convert';

/// The session lives in the iOS Keychain / Android Keystore, never in plain files.
class SessionStore {
  static const _key = 'xpos.session';
  static const _storage = FlutterSecureStorage();

  static Future<Session?> load() async {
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
