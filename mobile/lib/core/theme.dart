import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// The colours of the web app (frontend/src/styles/theme.css), light and dark. Read them with `context.x`.
class XColors extends ThemeExtension<XColors> {
  final Color bg, surface, surface2, surface3, text, text2, border, inputBorder;

  /// deep-green frame: bars, home, login band
  final Color chrome, chrome2, chromeLine, chromeText2, chromeBar;

  /// selected item
  final Color brand, onBrand;
  final Color success, successBg, warning, warningBg, danger, dangerBg, dangerSolid;

  const XColors({
    required this.bg,
    required this.surface,
    required this.surface2,
    required this.surface3,
    required this.text,
    required this.text2,
    required this.border,
    required this.inputBorder,
    required this.chrome,
    required this.chrome2,
    required this.chromeLine,
    required this.chromeText2,
    required this.chromeBar,
    required this.brand,
    required this.onBrand,
    required this.success,
    required this.successBg,
    required this.warning,
    required this.warningBg,
    required this.danger,
    required this.dangerBg,
    required this.dangerSolid,
  });

  /// orange = the main action of a screen, the same by day and by night
  static const orange = Color(0xFFFF8A24);
  static const onOrange = Color(0xFF2A1200);
  static const mint = Color(0xFFA4DCCA);

  static const light = XColors(
    bg: Color(0xFFEEF3F0),
    surface: Color(0xFFFFFFFF),
    surface2: Color(0xFFF4F8F6),
    surface3: Color(0xFFE3EBE7),
    text: Color(0xFF0C1F1B),
    text2: Color(0xFF4B5F59),
    border: Color(0xFFD3DDD8),
    inputBorder: Color(0xFF84968F),
    chrome: Color(0xFF0B3F37),
    chrome2: Color(0xFF0F4F45),
    chromeLine: Color(0xFF1A6A5D),
    chromeText2: Color(0xFFCFEAE1),
    chromeBar: Color(0xFF2F8B78),
    brand: Color(0xFF0B3F37),
    onBrand: Color(0xFFFFFFFF),
    success: Color(0xFF076B50),
    successBg: Color(0xFFDCF3EA),
    warning: Color(0xFF8F4200),
    warningBg: Color(0xFFFFEED9),
    danger: Color(0xFFB3261E),
    dangerBg: Color(0xFFFDE7E4),
    dangerSolid: Color(0xFFB3261E),
  );

  static const dark = XColors(
    bg: Color(0xFF0A1412),
    surface: Color(0xFF12201C),
    surface2: Color(0xFF182923),
    surface3: Color(0xFF22372F),
    text: Color(0xFFE9F2EE),
    text2: Color(0xFFA9BEB6),
    border: Color(0xFF29403A),
    inputBorder: Color(0xFF587268),
    chrome: Color(0xFF0A2F29),
    chrome2: Color(0xFF0F3F37),
    chromeLine: Color(0xFF1D594E),
    chromeText2: Color(0xFFB9DBD0),
    chromeBar: Color(0xFF2B7D6C),
    brand: Color(0xFFA4DCCA),
    onBrand: Color(0xFF06241E),
    success: Color(0xFF7FDCBD),
    successBg: Color(0xFF10362B),
    warning: Color(0xFFFFC186),
    warningBg: Color(0xFF38240F),
    danger: Color(0xFFFFAAA2),
    dangerBg: Color(0xFF401A17),
    dangerSolid: Color(0xFFC2362C),
  );

  @override
  XColors copyWith() => this;

  @override
  XColors lerp(ThemeExtension<XColors>? other, double t) => t < .5 || other is! XColors ? this : other;
}

extension XContext on BuildContext {
  XColors get x => Theme.of(this).extension<XColors>()!;
  bool get isDark => Theme.of(this).brightness == Brightness.dark;
}

/// Light / dark / like the phone. Saved on the device and handed to the web pages (?theme=).
class ThemeChoice {
  static const _key = 'xpos.theme';
  static const _storage = FlutterSecureStorage();
  static const names = {'auto': ThemeMode.system, 'light': ThemeMode.light, 'dark': ThemeMode.dark};

  static final ValueNotifier<String> current = ValueNotifier('auto');
  static ThemeMode get mode => names[current.value]!;

  static Future<void> load() async {
    // Web build (store screenshots): ?theme=dark
    final q = kIsWeb ? Uri.base.queryParameters['theme'] : null;
    if (names.containsKey(q)) {
      current.value = q!;
      return;
    }
    try {
      final saved = await _storage.read(key: _key);
      if (names.containsKey(saved)) current.value = saved!;
    } catch (_) {}
  }

  static Future<void> set(String name) async {
    if (!names.containsKey(name) || name == current.value) return;
    current.value = name;
    try {
      await _storage.write(key: _key, value: name);
    } catch (_) {}
  }
}

class XTheme {
  static const fontText = 'XPOS Text';
  static const _fallback = ['XPOS Text Arabic'];

  /// Titles and big numbers.
  static TextStyle display(double size, {Color? color, FontWeight weight = FontWeight.w700, double height = 1.35}) =>
      TextStyle(
          fontFamily: 'XPOS Display',
          fontFamilyFallback: const ['XPOS Display Arabic', ..._fallback],
          fontSize: size,
          fontWeight: weight,
          height: height,
          color: color);

  static ThemeData light() => _build(XColors.light, Brightness.light);
  static ThemeData dark() => _build(XColors.dark, Brightness.dark);

  static ThemeData _build(XColors x, Brightness brightness) {
    OutlineInputBorder field(Color c, double w) =>
        OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: BorderSide(color: c, width: w));
    final base = ThemeData(
      useMaterial3: true,
      brightness: brightness,
      colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xFF0B3F37), brightness: brightness).copyWith(
        primary: x.brand,
        onPrimary: x.onBrand,
        secondary: XColors.orange,
        onSecondary: XColors.onOrange,
        surface: x.surface,
        onSurface: x.text,
        error: x.danger,
      ),
      scaffoldBackgroundColor: x.bg,
      fontFamily: fontText,
      fontFamilyFallback: _fallback,
      extensions: [x],
    );
    final shape = RoundedRectangleBorder(borderRadius: BorderRadius.circular(12));
    const label = TextStyle(
        fontFamily: fontText, fontFamilyFallback: _fallback, fontWeight: FontWeight.w700, fontSize: 16, height: 1.3);
    return base.copyWith(
      textTheme: base.textTheme.apply(bodyColor: x.text, displayColor: x.text),
      appBarTheme: AppBarTheme(
        backgroundColor: x.chrome,
        foregroundColor: Colors.white,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        scrolledUnderElevation: 0,
        toolbarHeight: 62,
        centerTitle: false,
        titleTextStyle: display(18, color: Colors.white),
        systemOverlayStyle: SystemUiOverlayStyle.light, // white clock and battery over the green
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: x.surface,
        hintStyle: TextStyle(color: x.text2, fontWeight: FontWeight.w400),
        border: field(x.inputBorder, 1.5),
        enabledBorder: field(x.inputBorder, 1.5),
        focusedBorder: field(XColors.orange, 2.5),
        contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: XColors.orange,
          foregroundColor: XColors.onOrange,
          disabledBackgroundColor: x.surface3,
          disabledForegroundColor: x.text2,
          minimumSize: const Size(48, 50),
          textStyle: label,
          shape: shape,
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: x.text,
          backgroundColor: x.surface,
          minimumSize: const Size(48, 50),
          textStyle: label.copyWith(fontWeight: FontWeight.w600),
          side: BorderSide(color: x.border, width: 1.5),
          shape: shape,
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
            foregroundColor: x.success, textStyle: label.copyWith(fontSize: 14, fontWeight: FontWeight.w600)),
      ),
      progressIndicatorTheme: const ProgressIndicatorThemeData(color: XColors.orange),
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: x.surface,
        surfaceTintColor: Colors.transparent,
        shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(22))),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: x.surface,
        surfaceTintColor: Colors.transparent,
        titleTextStyle: display(19, color: x.text),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      ),
      snackBarTheme: SnackBarThemeData(
        backgroundColor: x.brand,
        contentTextStyle: label.copyWith(color: x.onBrand, fontSize: 14, fontWeight: FontWeight.w600),
      ),
      dividerTheme: DividerThemeData(color: x.border, thickness: 1.5, space: 1.5),
    );
  }
}
