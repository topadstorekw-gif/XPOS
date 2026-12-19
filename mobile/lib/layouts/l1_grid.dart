import 'package:flutter/material.dart';

import '../core/theme.dart';
import '../widgets/module_tile.dart';
import '../widgets/scan_bar.dart';
import 'common.dart';

/// 1) Odoo-Amazon Grid: search + scanner on top, high-contrast icon grid.
class GridLayout extends StatelessWidget {
  final LayoutCtx x;
  const GridLayout(this.x, {super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: xAppBar(x),
        body: Column(children: [
          Container(
            color: XTheme.navy2,
            padding: const EdgeInsets.fromLTRB(12, 8, 12, 12),
            child: ScanBar(onCode: (_) {}),
          ),
          Expanded(
            child: ListView(padding: const EdgeInsets.all(12), children: [
              ModuleGrid(items: x.mods, badges: x.badges, onOpen: x.open),
            ]),
          ),
        ]),
      );
}
