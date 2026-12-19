import 'package:flutter/material.dart';

import '../core/theme.dart';
import '../widgets/module_tile.dart';
import '../widgets/section_title.dart';
import 'common.dart';

/// 4) Tile Cards + Quick Add: big quick buttons on top, large tiles below.
class TilesQuickLayout extends StatelessWidget {
  final LayoutCtx x;
  const TilesQuickLayout(this.x, {super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: xAppBar(x),
        body: ListView(padding: const EdgeInsets.all(12), children: [
          RoleStrip(x.session),
          const SectionTitle('إضافة سريعة'),
          LayoutBuilder(builder: (_, c) {
            final cols = c.maxWidth > 700 ? 4 : 2;
            final w = (c.maxWidth - (cols - 1) * 10) / cols;
            return Wrap(spacing: 10, runSpacing: 10, children: [
              for (final a in x.actions)
                SizedBox(
                  width: w,
                  height: 64,
                  child: Material(
                    color: const Color(0xFFFFD814),
                    shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(8), side: XTheme.side(XTheme.ink, 2)),
                    child: InkWell(
                      borderRadius: BorderRadius.circular(8),
                      onTap: () => x.runAction(a),
                      child: Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 10),
                        child: Row(children: [
                          Icon(a.icon, size: 28),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(a.label,
                                maxLines: 2, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
                          ),
                        ]),
                      ),
                    ),
                  ),
                ),
            ]);
          }),
          const SectionTitle('الأقسام'),
          ModuleGrid(items: x.mods, badges: x.badges, large: true, onOpen: x.open),
        ]),
      );
}
