import 'package:flutter/material.dart';

/// High-contrast, solid-border theme (Amazon-like). No heavy shadows, no faded colours.
class XTheme {
  static const ink = Color(0xFF0F1111);
  static const navy = Color(0xFF131921);
  static const navy2 = Color(0xFF232F3E);
  static const orange = Color(0xFFFF9900);
  static const border = Color(0xFF888C8C);
  static const strong = Color(0xFF0F1111);
  static const bg = Color(0xFFEAEDED);
  static const danger = Color(0xFFB12704);
  static const ok = Color(0xFF067D62);

  static BorderSide side([Color c = border, double w = 1.5]) => BorderSide(color: c, width: w);

  static ThemeData light() {
    final base = ThemeData(
      useMaterial3: true,
      colorScheme: ColorScheme.fromSeed(seedColor: orange, primary: navy2, secondary: orange),
      scaffoldBackgroundColor: bg,
      // null = the platform's system font (SF Arabic on iOS, Roboto/Noto Arabic on Android).
      fontFamily: null,
    );
    return base.copyWith(
      textTheme: base.textTheme.apply(bodyColor: ink, displayColor: ink),
      appBarTheme: const AppBarTheme(
        backgroundColor: navy,
        foregroundColor: Colors.white,
        elevation: 0,
        centerTitle: false,
      ),
      cardTheme: CardThemeData(
        elevation: 0,
        color: Colors.white,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8), side: side()),
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: Colors.white,
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(8), borderSide: side(strong)),
        enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(8), borderSide: side(strong)),
        focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(8), borderSide: side(orange, 2.5)),
        contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 12),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: const Color(0xFFFFD814),
          foregroundColor: ink,
          minimumSize: const Size(48, 48),
          textStyle: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8), side: side(const Color(0xFFC7A000))),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: ink,
          minimumSize: const Size(48, 48),
          side: side(strong),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
        ),
      ),
      navigationBarTheme: const NavigationBarThemeData(
        backgroundColor: Colors.white,
        indicatorColor: Color(0xFFFFE3B3),
        elevation: 0,
        labelTextStyle: WidgetStatePropertyAll(TextStyle(fontSize: 12, fontWeight: FontWeight.w700)),
      ),
      dividerTheme: const DividerThemeData(color: border, thickness: 1),
    );
  }
}
