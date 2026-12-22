import 'package:flutter/material.dart';

import '../core/i18n.dart';
import '../core/modules.dart';
import '../core/theme.dart';

/// The drawn picture of a module (assets/icons). The management family has a lighter plate for dark pages.
class ModuleIcon extends StatelessWidget {
  final String icon;
  final double size;
  const ModuleIcon(this.icon, {super.key, this.size = 46});

  static const _admin = {'reports', 'users', 'audit', 'settings', 'license', 'bell'};

  @override
  Widget build(BuildContext context) => Image.asset(
      'assets/icons/$icon${context.isDark && _admin.contains(icon) ? '-dark' : ''}.png',
      width: size,
      height: size,
      excludeFromSemantics: true);
}

/// Picture + name (two lines at most).
class ModuleTile extends StatelessWidget {
  final AppModule module;
  final int? badge;
  final double iconSize;
  final VoidCallback? onTap;

  const ModuleTile({super.key, required this.module, this.badge, this.iconSize = 62, this.onTap});

  @override
  Widget build(BuildContext context) => Material(
        color: Colors.transparent,
        child: InkWell(
          borderRadius: BorderRadius.circular(16),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 2, vertical: 5),
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              Stack(clipBehavior: Clip.none, children: [
                ModuleIcon(module.icon, size: iconSize),
                if (badge != null && badge! > 0) PositionedDirectional(top: -5, end: -7, child: CountBadge(badge!)),
              ]),
              const SizedBox(height: 7),
              Text(
                tr(module.label),
                textAlign: TextAlign.center,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13, height: 1.3),
              ),
            ]),
          ),
        ),
      );
}

class CountBadge extends StatelessWidget {
  final int count;
  const CountBadge(this.count, {super.key});
  @override
  Widget build(BuildContext context) => Container(
        constraints: const BoxConstraints(minWidth: 21),
        padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 2),
        alignment: Alignment.center,
        decoration: BoxDecoration(color: XColors.orange, borderRadius: BorderRadius.circular(20)),
        child: Text(count > 99 ? '99+' : '$count',
            style: const TextStyle(color: XColors.onOrange, fontSize: 12, fontWeight: FontWeight.w700, height: 1.35)),
      );
}

/// The modules of this user, one card per group: 4 in a row on phones; two cards beside each other on tablets.
class ModuleGroups extends StatelessWidget {
  final List<AppModule> items;
  final Map<String, int> badges;
  final void Function(AppModule)? onOpen;

  const ModuleGroups({super.key, required this.items, this.badges = const {}, this.onOpen});

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, c) {
        final wide = c.maxWidth >= 720;
        final w = wide ? (c.maxWidth - 14) / 2 : c.maxWidth;
        final groups = [
          for (final g in ModuleGroup.values)
            if (items.any((m) => m.group == g)) _group(context, g, w - 19)
        ];
        if (!wide) {
          return Column(children: [
            for (final g in groups) Padding(padding: const EdgeInsets.only(bottom: 14), child: g),
          ]);
        }
        return Column(children: [
          for (var i = 0; i < groups.length; i += 2)
            Padding(
              padding: const EdgeInsets.only(bottom: 14),
              child: IntrinsicHeight(
                child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  Expanded(child: groups[i]),
                  const SizedBox(width: 14),
                  Expanded(child: i + 1 < groups.length ? groups[i + 1] : const SizedBox()),
                ]),
              ),
            ),
        ]);
      });

  Widget _group(BuildContext context, ModuleGroup g, double inner) {
    final tile = (inner / 4).clamp(0.0, 116.0);
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(8, 12, 8, 10),
      decoration: BoxDecoration(
        color: context.x.surface,
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: context.x.border, width: 1.5),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(10, 0, 10, 8),
          child: Text(tr(g.label), style: XTheme.display(17, color: context.x.text)),
        ),
        Wrap(runSpacing: 8, children: [
          for (final m in items.where((m) => m.group == g))
            SizedBox(
              width: tile,
              child: ModuleTile(
                  module: m,
                  badge: badges[m.id],
                  iconSize: (tile * .72).clamp(50.0, 68.0),
                  onTap: () => onOpen?.call(m)),
            ),
        ]),
      ]),
    );
  }
}
