import 'package:flutter/foundation.dart';
import 'package:flutter/painting.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:webview_flutter/webview_flutter.dart';

import 'api.dart';

/// Home images and the web screens follow the server: GET /media/home gives `media_version`
/// (changes with every release or "تحديث صور الواجهة") and `build`. When either changes, the old
/// images are evicted from Flutter's image cache and the WebView cache is cleared, so nothing
/// from the previous version stays on screen.
class MediaCache {
  static const _key = 'xpos.media';
  static const _storage = FlutterSecureStorage();

  /// Current media version (null until the first answer).
  static String? version;
  static DateTime? _last;

  /// [force] skips the 2-minute throttle (app start). Returns true if old caches were dropped.
  static Future<bool> sync({bool force = false}) async {
    if (!force && _last != null && DateTime.now().difference(_last!) < const Duration(minutes: 2)) return false;
    _last = DateTime.now();
    try {
      final d = Map<String, dynamic>.from(await Api.get('/media/home') as Map);
      version = d['media_version']?.toString();
      final now = '${d['build']}|${d['media_version']}';
      String? before;
      try {
        before = await _storage.read(key: _key);
      } catch (_) {}
      if (before == now) return false;
      await evict(webView: before != null);
      try {
        await _storage.write(key: _key, value: now);
      } catch (_) {}
      return before != null;
    } catch (_) {
      return false; // offline / locked: keep what is shown
    }
  }

  /// Drops every decoded image (shown or cached) and, on a device, the WebView's HTTP cache.
  static Future<void> evict({bool webView = true}) async {
    final cache = PaintingBinding.instance.imageCache;
    cache.clear();
    cache.clearLiveImages();
    if (webView && !kIsWeb) {
      try {
        await WebViewController().clearCache();
      } catch (_) {}
    }
  }

  /// A home image URL bound to the current media version: a new version = a new URL, never the old picture.
  static String url(String u) => version == null ? u : '$u${u.contains('?') ? '&' : '?'}v=$version';
}
