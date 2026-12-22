import 'package:flutter/material.dart';

import '../core/theme.dart';
import 'module_tile.dart';

/// Square button on the green bar (back, bell, scan…).
class BarButton extends StatelessWidget {
  final IconData icon;
  final String tooltip;
  final VoidCallback? onPressed;
  final int badge;
  const BarButton({super.key, required this.icon, required this.tooltip, this.onPressed, this.badge = 0});

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(horizontal: 4),
        child: Stack(clipBehavior: Clip.none, alignment: Alignment.center, children: [
          IconButton(
            tooltip: tooltip,
            onPressed: onPressed,
            icon: Icon(icon, size: 23),
            style: IconButton.styleFrom(
              foregroundColor: Colors.white,
              backgroundColor: context.x.chrome2,
              fixedSize: const Size(44, 44),
              minimumSize: const Size(44, 44),
              padding: EdgeInsets.zero,
              tapTargetSize: MaterialTapTargetSize.shrinkWrap,
              side: BorderSide(color: context.x.chromeLine, width: 1.5),
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(13)),
            ),
          ),
          if (badge > 0) PositionedDirectional(top: -7, end: -7, child: IgnorePointer(child: CountBadge(badge))),
        ]),
      );
}

/// Bar of an inner screen: back button, title, actions.
class XBar extends StatelessWidget implements PreferredSizeWidget {
  final String title;
  final List<Widget> actions;
  final PreferredSizeWidget? bottom;
  const XBar({super.key, required this.title, this.actions = const [], this.bottom});

  @override
  Size get preferredSize => Size.fromHeight(62 + (bottom?.preferredSize.height ?? 0));

  @override
  Widget build(BuildContext context) => AppBar(
        automaticallyImplyLeading: false,
        titleSpacing: 12,
        title: Row(children: [
          BarButton(
            icon: Icons.arrow_back_ios_new_rounded, // mirrored by itself in Arabic
            tooltip: MaterialLocalizations.of(context).backButtonTooltip,
            onPressed: () => Navigator.of(context).maybePop(),
          ),
          const SizedBox(width: 8),
          Expanded(child: Text(title, overflow: TextOverflow.ellipsis)),
        ]),
        actions: [...actions, const SizedBox(width: 12)],
        bottom: bottom,
      );
}
