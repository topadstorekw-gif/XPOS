import 'package:flutter/material.dart';

import '../core/modules.dart';
import '../core/theme.dart';

/// Icon tile with a solid border and a coloured icon square.
class ModuleTile extends StatelessWidget {
  final AppModule module;
  final int? badge;
  final bool large;
  final VoidCallback? onTap;

  const ModuleTile({super.key, required this.module, this.badge, this.large = false, this.onTap});

  @override
  Widget build(BuildContext context) {
    final iconBox = large ? 56.0 : 46.0;
    return Material(
      color: Colors.white,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8), side: XTheme.side(XTheme.strong)),
      child: InkWell(
        borderRadius: BorderRadius.circular(8),
        onTap: onTap,
        child: Stack(children: [
          Padding(
            padding: const EdgeInsets.all(8),
            child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
              Container(
                width: iconBox,
                height: iconBox,
                decoration: BoxDecoration(
                  color: module.color,
                  borderRadius: BorderRadius.circular(8),
                  border: Border.all(color: XTheme.ink, width: 1.5),
                ),
                child: Icon(module.icon, color: Colors.white, size: iconBox * .55),
              ),
              const SizedBox(height: 8),
              Text(
                module.label,
                textAlign: TextAlign.center,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(fontWeight: FontWeight.w700, fontSize: large ? 15 : 13, height: 1.2),
              ),
            ]),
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

/// Responsive grid: 3 columns on phones, more on tablets.
class ModuleGrid extends StatelessWidget {
  final List<AppModule> items;
  final Map<String, int> badges;
  final bool large;
  final void Function(AppModule)? onOpen;
  final bool shrink;

  const ModuleGrid(
      {super.key, required this.items, this.badges = const {}, this.large = false, this.onOpen, this.shrink = true});

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, c) {
        final minTile = large ? 150.0 : 108.0;
        final cols = (c.maxWidth / minTile).floor().clamp(2, 8);
        return GridView.count(
          crossAxisCount: cols,
          shrinkWrap: shrink,
          physics: shrink ? const NeverScrollableScrollPhysics() : null,
          mainAxisSpacing: 10,
          crossAxisSpacing: 10,
          childAspectRatio: large ? 1.05 : .95,
          children: [
            for (final m in items)
              ModuleTile(module: m, badge: badges[m.id], large: large, onTap: () => onOpen?.call(m)),
          ],
        );
      });
}
