import 'package:flutter/material.dart';

import '../core/modules.dart';
import '../core/theme.dart';
import '../core/i18n.dart';

/// Icon tile with a solid border and a coloured icon square.
class ModuleTile extends StatelessWidget {
  final AppModule module;
  final int? badge;
  final bool large;
  final VoidCallback? onTap;

  const ModuleTile({super.key, required this.module, this.badge, this.large = false, this.onTap});

  @override
  Widget build(BuildContext context) {
    final iconBox = large ? 64.0 : 54.0;
    return Material(
      color: Colors.white,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8), side: XTheme.side(XTheme.strong, 2)),
      child: InkWell(
        borderRadius: BorderRadius.circular(8),
        onTap: onTap,
        child: Stack(children: [
          // Icon + name centred both ways; long names take 2 lines without growing the tile.
          Positioned.fill(
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 10),
              child: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                crossAxisAlignment: CrossAxisAlignment.center,
                children: [
                  Container(
                    width: iconBox,
                    height: iconBox,
                    decoration: BoxDecoration(
                      color: module.color,
                      borderRadius: BorderRadius.circular(10),
                      border: Border.all(color: XTheme.ink, width: 2),
                    ),
                    child: Icon(module.icon, color: Colors.white, size: iconBox * .58),
                  ),
                  SizedBox(height: large ? 12 : 10),
                  Text(
                    tr(module.label),
                    textAlign: TextAlign.center,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontWeight: FontWeight.w800, fontSize: large ? 16 : 14, height: 1.25),
                  ),
                ],
              ),
            ),
          ),
          if (badge != null && badge! > 0) PositionedDirectional(top: 6, start: 6, child: CountBadge(badge!)),
        ]),
      ),
    );
  }
}

class CountBadge extends StatelessWidget {
  final int count;
  const CountBadge(this.count, {super.key});
  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
        decoration: BoxDecoration(
          color: XTheme.danger,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: Colors.white, width: 1.5),
        ),
        child: Text('$count', style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w800)),
      );
}

/// Column count that fits [width] and leaves the fewest empty slots in the last row
/// (ties go to more columns). Same rule as the web launcher (balancedGrid.ts).
int balancedColumns(double width, int count, double minTile, double maxTile, double gap) {
  if (count <= 0 || width <= 0) return 1;
  final maxCols = ((width + gap) / (minTile + gap)).floor().clamp(1, count);
  final minCols = ((width + gap) / (maxTile + gap)).ceil().clamp(1, maxCols);
  var best = maxCols;
  var bestEmpty = 1 << 30;
  for (var c = maxCols; c >= minCols; c--) {
    final rem = count % c;
    final empty = rem == 0 ? 0 : c - rem;
    if (empty < bestEmpty) {
      best = c;
      bestEmpty = empty;
    }
  }
  return best;
}

/// Balanced grid: equal-height tiles, columns picked for the visible module count,
/// and a short last row is centred instead of leaving a hole on one side.
class ModuleGrid extends StatelessWidget {
  final List<AppModule> items;
  final Map<String, int> badges;
  final bool large;
  final void Function(AppModule)? onOpen;

  const ModuleGrid({super.key, required this.items, this.badges = const {}, this.large = false, this.onOpen});

  static const gap = 10.0;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
        builder: (context, c) {
          final cols = balancedColumns(c.maxWidth, items.length, large ? 150 : 104, large ? 220 : 168, gap);
          final w = (c.maxWidth - gap * (cols - 1)) / cols;
          final h = large ? 150.0 : 128.0;
          return Wrap(
            alignment: WrapAlignment.center,
            spacing: gap,
            runSpacing: gap,
            children: [
              for (final m in items)
                SizedBox(
                  width: w,
                  height: h,
                  child: ModuleTile(module: m, badge: badges[m.id], large: large, onTap: () => onOpen?.call(m)),
                ),
            ],
          );
        },
      );
}
