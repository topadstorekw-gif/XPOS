import 'api.dart';

/// Company currency (GET /setup/status), the same amounts as the web app: 1,234.500 KWD.
class Money {
  static String currency = 'KWD';
  static int decimals = 3;
  static bool _loaded = false;

  static Future<void> load() async {
    if (_loaded) return;
    try {
      final d = Map<String, dynamic>.from(await Api.get('/setup/status') as Map);
      final code = '${(d['defaults'] as Map?)?['currency'] ?? currency}';
      for (final c in (d['currencies'] as List? ?? const [])) {
        if (c is Map && c['code'] == code) decimals = (c['decimals'] as num).toInt();
      }
      currency = code;
      _loaded = true;
    } catch (_) {} // offline: keep the default, try again next time
  }

  static String amount(num n) {
    final parts = n.abs().toStringAsFixed(decimals).split('.');
    final whole = parts.first.replaceAllMapped(RegExp(r'(\d)(?=(\d{3})+$)'), (m) => '${m[1]},');
    return '${n < 0 ? '-' : ''}$whole${parts.length > 1 ? '.${parts[1]}' : ''}';
  }

  /// Isolated (LRI … PDI), so the number never reorders inside Arabic text.
  static String format(num n) => '\u2066${amount(n)} $currency\u2069';
}
