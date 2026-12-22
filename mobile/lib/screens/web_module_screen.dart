import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:webview_flutter/webview_flutter.dart';

import '../core/config.dart';
import '../core/modules.dart';
import '../core/session.dart';
import '../core/theme.dart';
import 'scanner_screen.dart';
import '../core/i18n.dart';
import '../widgets/bar_button.dart';

/// A module page of the system (same pages, data and permissions as the web app),
/// opened with the app's session. The camera button types the scanned code into the page.
class WebModuleScreen extends StatefulWidget {
  final AppModule module;
  final Session session;
  final String? path; // overrides module.route (e.g. a notification link)
  final String? typeCode; // scanned on the home screen: typed into the page once it is ready
  final VoidCallback onSessionEnded;

  const WebModuleScreen(
      {super.key, required this.module, required this.session, required this.onSessionEnded, this.path, this.typeCode});

  static Future<void> open(BuildContext context, AppModule m, Session s, VoidCallback onSessionEnded,
          {String? path, String? typeCode}) =>
      Navigator.of(context).push(MaterialPageRoute(
          builder: (_) =>
              WebModuleScreen(module: m, session: s, path: path, typeCode: typeCode, onSessionEnded: onSessionEnded)));

  @override
  State<WebModuleScreen> createState() => _WebModuleScreenState();
}

class _WebModuleScreenState extends State<WebModuleScreen> {
  late final WebViewController _web;
  bool _booted = false;
  bool _typed = false;
  bool _shown = false; // the web view is covered until the real page is drawn (no flash of the boot JSON / web header)
  int _progress = 0;
  final _host = Uri.parse(serverUrl).host;

  // The app has its own bar: hide the page header inside the app. The scan button lives in that bar
  // (nothing floats over the page), and the page learns it can ask for a PDF share sheet.
  static const _css = '''
    (function(){ window.XposApp={share:true};
      document.documentElement.classList.remove('has-fab');
      if(document.getElementById('xpos-app-css')) return;
      var s=document.createElement('style'); s.id='xpos-app-css';
      s.textContent='.appbar{display:none!important}';
      document.head.appendChild(s); })();''';

  @override
  void initState() {
    super.initState();
    final target = widget.path ?? widget.module.route ?? '/apps';
    // a new URL each time, so the WebView never serves an old copy of the web app after a system update
    // lang= and theme= : the page opens in the app's language and look
    final fresh =
        '$target${target.contains('?') ? '&' : '?'}app=${DateTime.now().millisecondsSinceEpoch}&lang=${I18n.lang}&theme=${ThemeChoice.current.value}';
    _web = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      // window.XposNative.postMessage(JSON) from the web app: printing (WKWebView has no window.print)
      ..addJavaScriptChannel('XposNative', onMessageReceived: (m) => _onNative(m.message))
      ..setNavigationDelegate(NavigationDelegate(
        onProgress: (p) => mounted ? setState(() => _progress = p) : null,
        onNavigationRequest: (req) {
          final uri = Uri.tryParse(req.url);
          if (uri == null ||
              uri.host == _host ||
              uri.scheme == 'about' ||
              uri.scheme == 'blob' ||
              uri.scheme == 'data') {
            return NavigationDecision.navigate;
          }
          launchUrl(uri, mode: LaunchMode.externalApplication); // WhatsApp, phone, maps…
          return NavigationDecision.prevent;
        },
        onPageFinished: (url) async {
          if (!_booted) {
            // First page is a tiny API answer on the same site: put the session where the web app reads it, then go.
            _booted = true;
            final session = jsonEncode(widget.session.encode());
            await _web.runJavaScript(
                "localStorage.setItem('xpos.session', $session); location.replace(${jsonEncode(fresh)});");
            return;
          }
          await _web.runJavaScript(_css);
          if (!_shown && mounted) setState(() => _shown = true);
          _watch(url);
          final code = widget.typeCode;
          if (code != null && !_typed) {
            _typed = true;
            await Future.delayed(const Duration(milliseconds: 900)); // let the page draw its fields
            await _type(code);
          }
        },
        onUrlChange: (change) => _watch(change.url),
      ))
      ..loadRequest(Uri.parse('$apiUrl/license/status'));
    // never leave the cover up if the page cannot load (offline, server error)
    Future.delayed(const Duration(seconds: 10), () {
      if (mounted && !_shown) setState(() => _shown = true);
    });
  }

  /// Behind the page while it loads or bounces: the colour of the current look.
  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _web.setBackgroundColor(context.x.bg);
  }

  static const _print = MethodChannel('xpos/print');

  /// window.XposNative.postMessage(JSON) from the web app. "print": the iOS print sheet
  /// (page preview, AirPrint, Share → PDF / WhatsApp) for invoices A4 / 80mm and reports.
  /// "share": the document as a PDF file (A4 / 80mm) in the share sheet (Save to Files, WhatsApp…).
  Future<void> _onNative(String message) async {
    Map<String, dynamic> m;
    try {
      m = jsonDecode(message) as Map<String, dynamic>;
    } catch (_) {
      return;
    }
    final type = m['type'];
    // the look or the language was changed on a page (Settings): the app follows
    if (type == 'theme') return ThemeChoice.set('${m['value']}');
    if (type == 'lang') return I18n.set('${m['value']}');
    if ((type != 'print' && type != 'share') || m['html'] is! String) return;
    try {
      await _print.invokeMethod(type == 'share' ? 'sharePdf' : 'printHtml', {
        'html': m['html'],
        'title': m['title'] ?? widget.module.label,
        'format': m['format'] ?? 'a4',
        'baseUrl': '$serverUrl/',
      });
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(type == 'share' ? tr('تعذّر تجهيز ملف PDF: {0}', [e]) : tr('تعذّرت الطباعة: {0}', [e]))));
    }
  }

  /// The page sent the user to login (session ended) or back to the launcher (no permission).
  void _watch(String? url) {
    if (!_booted || url == null || !mounted) return;
    final path = Uri.tryParse(url)?.path ?? '';
    if (path == '/login') {
      Navigator.of(context).pop();
      widget.onSessionEnded();
    } else if (path == '/apps') {
      Navigator.of(context).pop();
    }
  }

  Future<void> _scan() async {
    final code = await ScannerScreen.open(context, ScanMode.sale);
    if (code != null) await _type(code);
  }

  Future<void> _type(String code) async {
    // Type into the focused field, else the first search field of the page, and press Enter.
    final result = await _web.runJavaScriptReturningResult('''
      (function(c){
        var el=document.activeElement;
        var ok=function(e){return e&&e.tagName==='INPUT'&&!e.disabled&&e.offsetParent!==null&&['text','search','tel','number',''].indexOf(e.type)>=0;};
        if(!ok(el)){ el=Array.prototype.find.call(document.querySelectorAll('input'), ok); }
        if(!el) return 'none';
        el.focus();
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(el,c);
        el.dispatchEvent(new Event('input',{bubbles:true}));
        ['keydown','keypress','keyup'].forEach(function(t){el.dispatchEvent(new KeyboardEvent(t,{key:'Enter',code:'Enter',keyCode:13,which:13,bubbles:true}));});
        return 'ok';
      })(${jsonEncode(code)})''');
    if (mounted && '$result'.contains('none')) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(tr('لا يوجد حقل لكتابة الرمز: {0}', [code]))));
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: XBar(
          title: tr(widget.module.label),
          actions: [
            BarButton(tooltip: tr('مسح باركود / IMEI'), icon: Icons.qr_code_scanner_rounded, onPressed: _scan),
            BarButton(tooltip: tr('تحديث'), icon: Icons.refresh_rounded, onPressed: () => _web.reload()),
          ],
          bottom: _progress < 100
              ? PreferredSize(
                  preferredSize: const Size.fromHeight(3),
                  child: LinearProgressIndicator(
                      value: _progress / 100, minHeight: 3, color: XColors.orange, backgroundColor: context.x.chromeLine),
                )
              : null,
        ),
        body: SafeArea(
          top: false,
          child: Stack(children: [
            Positioned.fill(child: WebViewWidget(controller: _web)),
            if (!_shown)
              Positioned.fill(
                child: ColoredBox(color: context.x.bg, child: const Center(child: CircularProgressIndicator())),
              ),
          ]),
        ),
      );
}
