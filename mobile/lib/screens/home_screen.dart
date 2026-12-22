import 'package:flutter/material.dart';

import '../core/api.dart';
import '../core/i18n.dart';
import '../core/imei.dart';
import '../core/modules.dart';
import '../core/money.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../widgets/alert_row.dart';
import '../widgets/bar_button.dart';
import '../widgets/logo.dart';
import '../widgets/module_tile.dart';
import '../widgets/scan_bar.dart';
import '../widgets/segments.dart';
import '../widgets/today.dart';
import 'notifications_screen.dart';
import 'warranty_sheet.dart';
import 'web_module_screen.dart';

const _days = ['الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت', 'الأحد'];
const _months = [
  'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', //
  'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'
];

/// Home, same as the web home: scan, today's sales, what needs attention, then the modules of this user by group.
class HomeScreen extends StatefulWidget {
  final Session session;
  final VoidCallback onLogout;
  final VoidCallback onSessionEnded;

  /// Tests: data instead of the network.
  final Map<String, dynamic>? initialHome;
  const HomeScreen(
      {super.key, required this.session, required this.onLogout, required this.onSessionEnded, this.initialHome});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> with WidgetsBindingObserver {
  final _apps = GlobalKey();
  late Map<String, dynamic>? _home = widget.initialHome; // GET /home; null on a server older than the app
  Map<String, dynamic>? _feed; // GET /notifications: badges and the bell
  String? _error;

  Session get s => widget.session;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    I18n.current.addListener(_load); // the server words the alerts in the app's language
    if (widget.initialHome == null) _load();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    I18n.current.removeListener(_load);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _load();
  }

  Future<void> _load() async {
    if (widget.initialHome != null) return;
    String? error;
    Map<String, dynamic>? home, feed;
    await Future.wait([
      Money.load(),
      Api.get('/home').then((d) => home = Map<String, dynamic>.from(d as Map)).catchError((Object e) {
        if (e is ApiException && e.status != 404) error = e.message;
        return <String, dynamic>{};
      }),
      Api.get('/notifications').then((d) => feed = Map<String, dynamic>.from(d as Map)).catchError((Object e) {
        if (e is ApiException) error ??= e.message;
        return <String, dynamic>{};
      }),
    ]);
    if (!mounted) return;
    setState(() {
      _home = home ?? _home;
      _feed = feed ?? _feed;
      _error = error;
    });
  }

  static List<Map<String, dynamic>> _list(Object? v) =>
      [for (final e in (v is List ? v : const [])) Map<String, dynamic>.from(e as Map)];

  Map<String, dynamic>? get _today => _home?['today'] is Map ? Map<String, dynamic>.from(_home!['today'] as Map) : null;

  List<Map<String, dynamic>> get _attention => _list(_home != null ? _home!['attention'] : _feed?['items']);

  Map<String, int> get _badges {
    final b = <String, int>{};
    ((_feed?['counts'] as Map?) ?? {}).forEach((type, n) {
      final id = alertModule[type];
      if (id != null && n is num && n > 0) b[id] = (b[id] ?? 0) + n.toInt();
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
    final byType = alertModule['${item['type']}'];
    final m =
        moduleForLink(link, s) ?? (byType != null && s.can(moduleById(byType).permission) ? moduleById(byType) : null);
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
      builder: (context) => AlertDialog(
        title: Text(tr('تسجيل الخروج')),
        content: Text(tr('تأكيد الخروج من هذا الجهاز؟')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: Text(tr('إلغاء'))),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: Text(tr('خروج'))),
        ],
      ),
    );
    if (ok == true) widget.onLogout();
  }

  void _account() => showModalBottomSheet<void>(
        context: context,
        isScrollControlled: true,
        constraints: const BoxConstraints(maxWidth: 520),
        builder: (sheet) => ValueListenableBuilder(
          valueListenable: I18n.current,
          builder: (sheet, _, __) => SafeArea(
            child: SingleChildScrollView(
              padding: const EdgeInsets.fromLTRB(20, 20, 20, 16),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
                Text(s.userName, style: XTheme.display(20, color: sheet.x.text)),
                Text(
                    [s.roleName, s.allBranches ? tr('كل الفروع') : s.branchName ?? '']
                        .where((e) => e.isNotEmpty)
                        .join(' · '),
                    style: TextStyle(color: sheet.x.text2)),
                const SizedBox(height: 18),
                Text(tr('المظهر'), style: const TextStyle(fontWeight: FontWeight.w600)),
                const SizedBox(height: 6),
                const ThemeSegments(),
                const SizedBox(height: 14),
                Text(tr('اللغة'), style: const TextStyle(fontWeight: FontWeight.w600)),
                const SizedBox(height: 6),
                const LangSegments(),
                const SizedBox(height: 18),
                OutlinedButton.icon(
                  onPressed: () {
                    Navigator.pop(sheet);
                    _confirmLogout();
                  },
                  icon: const Icon(Icons.logout_rounded, size: 20),
                  label: Text(tr('تسجيل الخروج')),
                ),
              ]),
            ),
          ),
        ),
      );

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    final mods = modulesFor(s);
    final badges = _badges;
    final wide = MediaQuery.sizeOf(context).width >= 900;
    return Scaffold(
      appBar: AppBar(
        titleSpacing: 16,
        title: const XLogo(),
        actions: [
          BarButton(
            icon: Icons.notifications_none_rounded,
            tooltip: tr('التنبيهات'),
            badge: badges['notifications'] ?? 0,
            onPressed: () => _open(moduleById('notifications')),
          ),
          Semantics(
            button: true,
            label: s.userName,
            excludeSemantics: true,
            child: InkResponse(
              onTap: _account,
              radius: 28,
              child: Container(
                width: 44,
                height: 44,
                margin: const EdgeInsetsDirectional.only(start: 6, end: 16),
                alignment: Alignment.center,
                decoration: const BoxDecoration(color: XColors.mint, shape: BoxShape.circle),
                child: Text(s.userName.isEmpty ? '؟' : s.userName.characters.first,
                    style: XTheme.display(17, color: const Color(0xFF06241E), height: 1.2)),
              ),
            ),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        color: XColors.orange,
        backgroundColor: x.surface,
        child: SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(parent: ClampingScrollPhysics()),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            _hero(context, wide),
            SafeArea(
              top: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 16, 16, 6),
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  if (_error != null)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 14),
                      child: Text(_error!, style: TextStyle(color: x.danger, fontWeight: FontWeight.w600)),
                    ),
                  if (!wide && _attention.isNotEmpty)
                    Padding(padding: const EdgeInsets.only(bottom: 14), child: _attentionCard(context)),
                  if (mods.where((m) => m.route != null).isEmpty)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 14),
                      child: Text(tr('لا توجد أقسام متاحة لصلاحياتك. تواصل مع مدير النظام.')),
                    ),
                  ModuleGroups(key: _apps, items: mods, badges: badges, onOpen: _open),
                ]),
              ),
            ),
          ]),
        ),
      ),
      extendBody: true,
      bottomNavigationBar:
          wide ? null : MediaQuery.withClampedTextScaling(maxScaleFactor: 1.1, child: Builder(builder: _bottomBar)),
    );
  }

  Widget _hero(BuildContext context, bool wide) {
    final x = context.x;
    final today = _today;
    final date = DateTime.tryParse('${_home?['date']}') ?? DateTime.now();
    final day = '${tr(_days[date.weekday - 1])} ${date.day} ${tr(_months[date.month - 1])}';
    final shift = _home?['shift'];
    final branch = s.allBranches ? tr('كل الفروع') : s.branchName ?? '';
    final soft = TextStyle(fontSize: 15, fontWeight: FontWeight.w600, color: x.chromeText2);

    final say = Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (today != null) ...[
        Text(
            [
              tr('مبيعات اليوم، {0}', [day]),
              branch
            ].where((e) => e.isNotEmpty).join(' · '),
            style: soft),
        TodayFigures(today),
      ] else ...[
        Text([day, branch].where((e) => e.isNotEmpty).join(' · '), style: soft),
        const SizedBox(height: 6),
        Text(tr('مرحباً، {0}', [s.userName]), style: XTheme.display(27, color: Colors.white, height: 1.5)),
      ],
      const SizedBox(height: 16),
      ConstrainedBox(
        constraints:
            BoxConstraints(maxWidth: today == null ? 460 : double.infinity), // alone on a tablet: not a full-width bar
        child: Row(children: [
          if (s.can('sales.create'))
            Expanded(
              child: FilledButton.icon(
                onPressed: () => _open(moduleById('pos')),
                icon: const Icon(Icons.qr_code_scanner_rounded, size: 21),
                label: Text(tr('ابدأ البيع')),
              ),
            ),
          if (s.can('sales.create') && shift is Map) const SizedBox(width: 10),
          if (shift is Map)
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () => _open(moduleById('shifts')),
                style: OutlinedButton.styleFrom(
                  backgroundColor: x.chrome2,
                  foregroundColor: Colors.white,
                  side: BorderSide(color: x.chromeLine, width: 1.5),
                  padding: const EdgeInsets.symmetric(horizontal: 8),
                ),
                icon: const Icon(Icons.schedule_rounded, size: 20),
                label: Text(tr(shift['open'] == true ? 'الوردية مفتوحة' : 'افتح الوردية'),
                    overflow: TextOverflow.ellipsis),
              ),
            ),
        ]),
      ),
    ]);

    return ColoredBox(
      color: x.chrome,
      child: SafeArea(
        top: false,
        bottom: false,
        child: Padding(
          padding: EdgeInsets.fromLTRB(16, 4, 16, today == null || wide ? 20 : 12),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 620), child: ScanBar(onCode: _onCode)),
            ),
            const SizedBox(height: 14),
            if (wide)
              Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Expanded(flex: 4, child: say),
                if (today != null) ...[
                  const SizedBox(width: 28),
                  Expanded(flex: 4, child: HourBars(today, height: 200)),
                ],
                if (_attention.isNotEmpty) ...[
                  const SizedBox(width: 28),
                  Expanded(flex: 3, child: _attentionCard(context)),
                ],
              ])
            else ...[
              say,
              if (today != null) ...[const SizedBox(height: 18), HourBars(today)],
            ],
          ]),
        ),
      ),
    );
  }

  Widget _attentionCard(BuildContext context) {
    final rows = _attention;
    return AlertCard(
      items: rows.take(3).toList(),
      onOpen: _openAlert,
      header: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
        child: Text(tr('يحتاج انتباهك'), style: XTheme.display(17, color: context.x.text)),
      ),
      footer: rows.length > 3
          ? Padding(
              padding: const EdgeInsets.fromLTRB(8, 0, 8, 6),
              child: TextButton(
                  onPressed: () => _open(moduleById('notifications')),
                  child: Text(tr('عرض {0} تنبيهات أخرى', [rows.length - 3]))),
            )
          : const SizedBox(height: 4),
    );
  }

  /// Quick bar: products, sell, sales and all modules, by permission.
  Widget _bottomBar(BuildContext context) {
    final x = context.x;
    const raise = 16.0; // the sell button stands out of the bar; the page shows beside it (extendBody)
    Widget item(IconData icon, String label, VoidCallback onTap, {bool on = false}) => Expanded(
          child: InkResponse(
            onTap: onTap,
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              const SizedBox(height: raise + 9),
              Icon(icon, size: 25, color: on ? x.brand : x.text2),
              const SizedBox(height: 2),
              Text(tr(label),
                  maxLines: 1,
                  style:
                      TextStyle(fontSize: 12, fontWeight: FontWeight.w600, height: 1.3, color: on ? x.brand : x.text2)),
            ]),
          ),
        );
    return Stack(children: [
      Positioned.fill(
        top: raise,
        child: DecoratedBox(
          decoration: BoxDecoration(color: x.surface, border: Border(top: BorderSide(color: x.border, width: 1.5))),
        ),
      ),
      SafeArea(
        top: false,
        child: SizedBox(
          height: raise + 62,
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            item(Icons.home_outlined, 'الرئيسية', _load, on: true),
            if (s.can('products.view'))
              item(Icons.inventory_2_outlined, 'المنتجات', () => _open(moduleById('products'))),
            if (s.can('sales.create'))
              Expanded(
                child: InkResponse(
                  onTap: () => _open(moduleById('pos')),
                  child: Column(mainAxisSize: MainAxisSize.min, children: [
                    Container(
                      width: 56,
                      height: 56,
                      decoration: BoxDecoration(
                        color: XColors.orange,
                        borderRadius: BorderRadius.circular(19),
                        border: Border.all(color: x.surface, width: 4),
                      ),
                      child: const Icon(Icons.qr_code_scanner_rounded, color: XColors.onOrange, size: 26),
                    ),
                    Text(tr('بيع'),
                        style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: x.text, height: 1.3)),
                  ]),
                ),
              ),
            if (s.can('sales.view')) item(Icons.receipt_long_outlined, 'المبيعات', () => _open(moduleById('sales'))),
            item(Icons.grid_view_rounded, 'المزيد', () {
              final c = _apps.currentContext;
              if (c != null) {
                Scrollable.ensureVisible(c, duration: const Duration(milliseconds: 260), curve: Curves.easeOut);
              }
            }),
          ]),
        ),
      ),
    ]);
  }
}
