import 'package:flutter/material.dart';

import '../core/i18n.dart';
import '../core/theme.dart';

/// One choice out of a few, side by side.
class Segments extends StatelessWidget {
  final Map<String, (IconData?, String)> items;
  final String value;
  final ValueChanged<String> onChanged;
  const Segments({super.key, required this.items, required this.value, required this.onChanged});

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    return Container(
      padding: const EdgeInsets.all(3),
      decoration: BoxDecoration(color: x.surface3, borderRadius: BorderRadius.circular(13)),
      child: Row(children: [
        for (final MapEntry(:key, value: (icon, label)) in items.entries)
          Expanded(
            child: Semantics(
              selected: key == value,
              button: true,
              child: Material(
                color: key == value ? x.brand : Colors.transparent,
                borderRadius: BorderRadius.circular(10),
                child: InkWell(
                  borderRadius: BorderRadius.circular(10),
                  onTap: () => onChanged(key),
                  child: Container(
                    constraints: const BoxConstraints(minHeight: 42),
                    padding: const EdgeInsets.symmetric(horizontal: 6),
                    alignment: Alignment.center,
                    child: Row(mainAxisSize: MainAxisSize.min, children: [
                      if (icon != null) ...[
                        Icon(icon, size: 17, color: key == value ? x.onBrand : x.text),
                        const SizedBox(width: 6),
                      ],
                      Flexible(
                        child: Text(label,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                                fontSize: 14, fontWeight: FontWeight.w600, color: key == value ? x.onBrand : x.text)),
                      ),
                    ]),
                  ),
                ),
              ),
            ),
          ),
      ]),
    );
  }
}

class ThemeSegments extends StatelessWidget {
  const ThemeSegments({super.key});
  @override
  Widget build(BuildContext context) => ValueListenableBuilder(
        valueListenable: ThemeChoice.current,
        builder: (_, value, __) => Segments(value: value, onChanged: ThemeChoice.set, items: {
          'auto': (Icons.contrast_rounded, tr('تلقائي')),
          'light': (Icons.light_mode_outlined, tr('نهاري')),
          'dark': (Icons.dark_mode_outlined, tr('ليلي')),
        }),
      );
}

class LangSegments extends StatelessWidget {
  const LangSegments({super.key});
  @override
  Widget build(BuildContext context) =>
      Segments(value: I18n.lang, onChanged: I18n.set, items: const {'ar': (null, 'العربية'), 'en': (null, 'English')});
}
