import 'package:flutter/material.dart';

import '../core/modules.dart';
import '../core/theme.dart';
import '../widgets/module_tile.dart';
import '../widgets/scan_bar.dart';
import 'common.dart';

/// 5) Split Responsive: bottom bar on phones, side rail on tablets. Tabs depend on permissions.
class SplitLayout extends StatefulWidget {
  final LayoutCtx x;
  const SplitLayout(this.x, {super.key});
  @override
  State<SplitLayout> createState() => _SplitLayoutState();
}

class _SplitLayoutState extends State<SplitLayout> {
  int _index = 0;

  /// Home + up to 3 key modules this user has + "more".
  List<AppModule> _tabs() {
    const order = ['pos', 'reports', 'inventory', 'returns', 'sales', 'products', 'shifts'];
    final mine = widget.x.mods;
    final picks = [for (final id in order) ...mine.where((m) => m.id == id)].take(3).toList();
    return [const AppModule('home', 'الرئيسية', Icons.home_outlined, XTheme.navy2, ''), ...picks];
  }

  @override
  Widget build(BuildContext context) {
    final x = widget.x;
    final tabs = _tabs();
    final dests = [...tabs, const AppModule('more', 'المزيد', Icons.apps, XTheme.navy2, '')];
    final body = _index == 0 || _index == dests.length - 1
        ? ListView(padding: const EdgeInsets.all(12), children: [
            ScanBar(onCode: (_) {}),
            const SizedBox(height: 12),
            ModuleGrid(items: x.mods, badges: x.badges, onOpen: x.open),
          ])
        : _Section(module: dests[_index]);

    return LayoutBuilder(builder: (context, c) {
      final wide = c.maxWidth >= 700;
      return Scaffold(
        appBar: xAppBar(x),
        body: wide
            ? Row(children: [
                Container(
                  decoration: const BoxDecoration(
                    border: BorderDirectional(end: BorderSide(color: XTheme.ink, width: 1.5)),
                  ),
                  child: NavigationRail(
                    backgroundColor: Colors.white,
                    extended: c.maxWidth >= 1000,
                    selectedIndex: _index,
                    onDestinationSelected: (i) => setState(() => _index = i),
                    labelType: c.maxWidth >= 1000 ? NavigationRailLabelType.none : NavigationRailLabelType.all,
                    indicatorColor: const Color(0xFFFFE3B3),
                    destinations: [
                      for (final d in dests) NavigationRailDestination(icon: Icon(d.icon), label: Text(d.label)),
                    ],
                  ),
                ),
                Expanded(child: body),
              ])
            : body,
        bottomNavigationBar: wide
            ? null
            : DecoratedBox(
                decoration: const BoxDecoration(border: Border(top: BorderSide(color: XTheme.ink, width: 1.5))),
                child: NavigationBar(
                  selectedIndex: _index,
                  onDestinationSelected: (i) => setState(() => _index = i),
                  destinations: [
                    for (final d in dests) NavigationDestination(icon: Icon(d.icon), label: d.label),
                  ],
                ),
              ),
      );
    });
  }
}

class _Section extends StatelessWidget {
  final AppModule module;
  const _Section({required this.module});
  @override
  Widget build(BuildContext context) => Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Icon(module.icon, size: 64, color: module.color),
          const SizedBox(height: 8),
          Text(module.label, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
        ]),
      );
}
