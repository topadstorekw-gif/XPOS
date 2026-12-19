import 'package:flutter/material.dart';

import '../core/api.dart';
import '../core/imei.dart';
import '../core/modules.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../widgets/alert_row.dart';
import '../widgets/module_tile.dart';
import '../widgets/scan_bar.dart';
import '../widgets/section_title.dart';
import 'notifications_screen.dart';
import 'warranty_sheet.dart';
import 'web_module_screen.dart';

/// Home (layout 6 — Alerts & Operations): search / scanner, live alerts, then the module grid of this user.
class HomeScreen extends StatefulWidget {
  final Session session;
  final VoidCallback onLogout;
  final VoidCallback onSessionEnded;
  const HomeScreen({super.key, required this.session, required this.onLogout, required this.onSessionEnded});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  Map<String, dynamic>? _feed;
  String? _error;

  Session get s => widget.session;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final d = await Api.get('/notifications');
      if (mounted) {
        setState(() {
          _feed = Map<String, dynamic>.from(d as Map);
          _error = null;
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    }
  }

  List<Map<String, dynamic>> get _items =>
      ((_feed?['items'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();

  Map<String, int> get _badges {
    final counts = Map<String, dynamic>.from((_feed?['counts'] as Map?) ?? {});
    final b = <String, int>{};
    counts.forEach((type, n) {
      final id = alertModule[type];
      if (id != null && (n as num) > 0) b[id] = (b[id] ?? 0) + n.toInt();
    });
    final total = (_feed?['total'] as num?)?.toInt() ?? 0;
    if (total > 0) b['notifications'] = total;
    return b;
  }

  Future<void> _open(AppModule m, {String? path, String? typeCode}) async {
    if (m.route == null) {
      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => NotificationsScreen(onOpen: _openAlert)));
    } else {
      await WebModuleScreen.open(context, m, s, widget.onSessionEnded, path: path, typeCode: typeCode);
    }
    _load();
  }

  void _openAlert(Map<String, dynamic> item) {
    final link = '${item['link'] ?? ''}';
    final id = alertModule['${item['type']}'];
    final m = id != null && s.can(moduleById(id).permission) ? moduleById(id) : null;
    if (m != null) _open(m, path: link.startsWith('/') ? link : null);
  }

  /// Scanned / typed code: IMEI → warranty card; anything else → POS (adds the item) or products.
  void _onCode(String raw) {
    final code = raw.trim();
    if (code.isEmpty) return;
    if (isValidImei(code) && s.can('returns.view')) {
      WarrantySheet.show(context, code);
    } else if (s.can('sales.create')) {
      _open(moduleById('pos'), typeCode: code);
    } else if (s.can('products.view')) {
      _open(moduleById('products'), typeCode: code);
    }
  }

  Future<void> _confirmLogout() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('تسجيل الخروج'),
        content: const Text('تأكيد الخروج من هذا الجهاز؟'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('إلغاء')),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('خروج')),
        ],
      ),
    );
    if (ok == true) widget.onLogout();
  }

  @override
  Widget build(BuildContext context) {
    final items = _items;
    final mods = modulesFor(s);
    final badges = _badges;
    final total = badges['notifications'] ?? 0;
    return Scaffold(
      appBar: AppBar(
        titleSpacing: 12,
        title: Row(children: [
          const Text('XPOS', style: TextStyle(fontWeight: FontWeight.w900, color: XTheme.orange, fontSize: 22)),
          const SizedBox(width: 10),
          Flexible(
            child: Text(s.allBranches ? 'كل الفروع' : (s.branchName ?? ''),
                overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w700)),
          ),
        ]),
        actions: [
          IconButton(
            tooltip: 'التنبيهات',
            onPressed: () => _open(moduleById('notifications')),
            icon: Badge(
              isLabelVisible: total > 0,
              backgroundColor: XTheme.danger,
              label: Text('$total', style: const TextStyle(fontWeight: FontWeight.w800)),
              child: const Icon(Icons.notifications_none, size: 28),
            ),
          ),
          PopupMenuButton<String>(
            tooltip: s.userName,
            icon: CircleAvatar(
              radius: 16,
              backgroundColor: XTheme.orange,
              child: Text(s.userName.isEmpty ? '؟' : s.userName.characters.first,
                  style: const TextStyle(color: XTheme.ink, fontWeight: FontWeight.w900)),
            ),
            onSelected: (v) => v == 'logout' ? _confirmLogout() : null,
            itemBuilder: (_) => [
              PopupMenuItem(enabled: false, child: Text('${s.userName} · ${s.roleName}')),
              const PopupMenuItem(value: 'logout', child: Text('تسجيل الخروج')),
            ],
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(padding: const EdgeInsets.all(12), children: [
          ScanBar(onCode: _onCode),
          SectionTitle(
            'يحتاج انتباهك${items.isEmpty ? '' : ' (${(_feed?['total'] as num?)?.toInt() ?? items.length})'}',
            trailing: items.length > 3
                ? TextButton(onPressed: () => _open(moduleById('notifications')), child: const Text('عرض الكل'))
                : null,
          ),
          if (_error != null)
            Text(_error!, style: const TextStyle(color: XTheme.danger, fontWeight: FontWeight.w700))
          else if (_feed == null)
            const Padding(padding: EdgeInsets.all(12), child: Center(child: CircularProgressIndicator()))
          else if (items.isEmpty)
            const Text('لا توجد تنبيهات', style: TextStyle(fontWeight: FontWeight.w700))
          else
            for (final a in items.take(3))
              Padding(padding: const EdgeInsets.only(bottom: 8), child: AlertRow(a, onTap: () => _openAlert(a))),
          const SectionTitle('التطبيقات'),
          if (mods.isEmpty)
            const Text('لا توجد أقسام متاحة لصلاحياتك. تواصل مع مدير النظام.')
          else
            ModuleGrid(items: mods, badges: badges, onOpen: _open),
        ]),
      ),
    );
  }
}
