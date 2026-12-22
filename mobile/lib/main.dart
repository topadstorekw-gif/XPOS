import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'core/api.dart';
import 'core/media_cache.dart';
import 'core/session.dart';
import 'core/session_store.dart';
import 'core/theme.dart';
import 'screens/home_screen.dart';
import 'screens/lock_screen.dart';
import 'screens/login_screen.dart';
import 'widgets/logo.dart';
import 'core/i18n.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const XposApp());
}

class XposApp extends StatefulWidget {
  /// Tests start directly with a session (no keychain, no network).
  final Session? initialSession;
  final bool skipStartup;
  final Map<String, dynamic>? initialHome;
  const XposApp({super.key, this.initialSession, this.initialHome, this.skipStartup = false});

  @override
  State<XposApp> createState() => _XposAppState();
}

class _XposAppState extends State<XposApp> with WidgetsBindingObserver {
  final _nav = GlobalKey<NavigatorState>();
  Session? _session;
  bool _ready = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    Api.onUnauthorized = _sessionEnded;
    if (widget.skipStartup) {
      _session = widget.initialSession;
      Api.token = _session?.token;
      _ready = true;
    } else {
      _start();
    }
  }

  /// License first (423 = lock screen), then the saved session refreshed from GET /auth/me.
  Future<void> _start() async {
    await Future.wait([I18n.load(), ThemeChoice.load()]);
    await Api.checkLicense();
    await MediaCache.sync(force: true); // a new release or new home images: drop the old cached ones first
    var s = await SessionStore.load();
    if (s != null) {
      Api.token = s.token;
      try {
        s = s.refreshed(Map<String, dynamic>.from(await Api.get('/auth/me') as Map));
        await SessionStore.save(s);
      } on ApiException catch (e) {
        if (e.status == 401) s = null; // token revoked or expired; offline / locked keeps the saved session
      }
    }
    if (mounted) {
      setState(() {
        _session = s;
        Api.token = s?.token;
        _ready = true;
      });
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  /// Back from the background: pick up a release / new home images published meanwhile.
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && !widget.skipStartup) MediaCache.sync();
  }

  Future<void> _login(Session s) async {
    await SessionStore.save(s);
    Api.token = s.token;
    setState(() => _session = s);
  }

  Future<void> _logout() async {
    try {
      await Api.post('/auth/logout', {});
    } catch (_) {}
    _sessionEnded();
  }

  void _sessionEnded() {
    SessionStore.clear();
    Api.token = null;
    _nav.currentState?.popUntil((r) => r.isFirst);
    if (mounted) setState(() => _session = null);
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
      listenable: Listenable.merge([I18n.current, ThemeChoice.current]),
      builder: (context, _) => MaterialApp(
        navigatorKey: _nav,
        title: 'XPOS',
        debugShowCheckedModeBanner: false,
        theme: XTheme.light(),
        darkTheme: XTheme.dark(),
        themeMode: ThemeChoice.mode,
        locale: I18n.locale,
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        builder: (context, child) => Directionality(
          textDirection: I18n.direction,
          // large phone text is followed up to a size every screen still fits
          child: MediaQuery.withClampedTextScaling(
            maxScaleFactor: 1.3,
            child: LicenseGate(onRecheck: () async => Api.checkLicense(), child: child!),
          ),
        ),
        home: !_ready
            ? const _Splash()
            : _session == null
                ? LoginScreen(onLogin: _login)
                : HomeScreen(
                    key: ValueKey(_session!.token),
                    session: _session!,
                    initialHome: widget.initialHome,
                    onLogout: _logout,
                    onSessionEnded: _sessionEnded),
      ));
}

/// Same green as the iOS launch screen, until the saved session is read.
class _Splash extends StatelessWidget {
  const _Splash();
  @override
  Widget build(BuildContext context) => const Scaffold(
        backgroundColor: Color(0xFF0B3F37),
        body: Center(
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            XLogo(size: 56),
            SizedBox(height: 28),
            SizedBox(width: 26, height: 26, child: CircularProgressIndicator(strokeWidth: 3)),
          ]),
        ),
      );
}
