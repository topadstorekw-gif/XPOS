import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/api.dart';
import '../core/config.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/i18n.dart';
import '../widgets/logo.dart';
import '../widgets/segments.dart';

/// Username (or email / phone) + password → POST /auth/login.
class LoginScreen extends StatefulWidget {
  final void Function(Session) onLogin;
  const LoginScreen({super.key, required this.onLogin});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _user = TextEditingController();
  final _pass = TextEditingController();
  bool _busy = false;
  bool _hide = true;
  String? _error;

  Future<void> _submit() async {
    if (_user.text.trim().isEmpty || _pass.text.isEmpty) {
      setState(() => _error = tr('أدخل اسم المستخدم وكلمة المرور'));
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final data = await Api.post('/auth/login', {
        'username': _user.text.trim(),
        'password': _pass.text,
        'app': 'manager',
        'device_name': 'XPOS iOS',
      });
      widget.onLogin(Session.fromJson(Map<String, dynamic>.from(data as Map)));
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  void dispose() {
    _user.dispose();
    _pass.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    const label = TextStyle(fontWeight: FontWeight.w600);
    return Scaffold(
      body: Stack(children: [
        // green band behind the top of the receipt
        Positioned(
            top: 0, left: 0, right: 0, height: 230 + MediaQuery.paddingOf(context).top, child: ColoredBox(color: x.chrome)),
        AnnotatedRegion(
          value: SystemUiOverlayStyle.light,
          child: SafeArea(
            child: SizedBox.expand(
              child: SingleChildScrollView(
                padding: const EdgeInsets.symmetric(horizontal: 16),
                child: ConstrainedBox(
                  constraints: const BoxConstraints(minWidth: double.infinity),
                  child: Align(
                    alignment: Alignment.topCenter,
                    heightFactor: 1,
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 440),
                      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                        const Padding(
                          padding: EdgeInsets.fromLTRB(0, 22, 0, 22),
                          child: Row(children: [
                            Flexible(child: FittedBox(child: XLogo(size: 42))),
                            SizedBox(width: 16),
                            Spacer(),
                            SizedBox(width: 168, child: LangSegments()),
                          ]),
                        ),
                        ClipPath(
                          clipper: const ReceiptEdge(),
                          child: Container(
                            color: x.surface,
                            padding: const EdgeInsets.fromLTRB(20, 24, 20, 34),
                            child: AutofillGroup(
                              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                                Text(tr('تسجيل الدخول'), style: XTheme.display(26, color: x.text)),
                                Text(Uri.parse(serverUrl).host, style: TextStyle(color: x.text2)),
                                const SizedBox(height: 18),
                                if (_error != null)
                                  Container(
                                    margin: const EdgeInsets.only(bottom: 14),
                                    padding: const EdgeInsets.all(12),
                                    decoration:
                                        BoxDecoration(color: x.dangerBg, borderRadius: BorderRadius.circular(12)),
                                    child: Text(_error!, style: TextStyle(color: x.danger, fontWeight: FontWeight.w600)),
                                  ),
                                Text(tr('اسم المستخدم أو البريد أو الجوال'), style: label),
                                const SizedBox(height: 6),
                                TextField(
                                  controller: _user,
                                  autocorrect: false,
                                  autofillHints: const [AutofillHints.username],
                                  textInputAction: TextInputAction.next,
                                  textDirection: TextDirection.ltr,
                                ),
                                const SizedBox(height: 14),
                                Text(tr('كلمة المرور'), style: label),
                                const SizedBox(height: 6),
                                TextField(
                                  controller: _pass,
                                  obscureText: _hide,
                                  autofillHints: const [AutofillHints.password],
                                  textDirection: TextDirection.ltr,
                                  onSubmitted: (_) => _submit(),
                                  decoration: InputDecoration(
                                    suffixIcon: IconButton(
                                      tooltip: tr(_hide ? 'إظهار كلمة المرور' : 'إخفاء كلمة المرور'),
                                      icon: Icon(_hide ? Icons.visibility_outlined : Icons.visibility_off_outlined,
                                          color: x.text2),
                                      onPressed: () => setState(() => _hide = !_hide),
                                    ),
                                  ),
                                ),
                                const SizedBox(height: 20),
                                FilledButton(
                                  onPressed: _busy ? null : _submit,
                                  child: _busy
                                      ? const SizedBox(
                                          width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 3))
                                      : Text(tr('دخول')),
                                ),
                              ]),
                            ),
                          ),
                        ),
                        const SizedBox(height: 28),
                        const ThemeSegments(),
                        const SizedBox(height: 20),
                      ]),
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ]),
    );
  }
}

/// Rounded top, torn bottom: the paper of a receipt.
class ReceiptEdge extends CustomClipper<Path> {
  const ReceiptEdge();
  static const _tooth = 14.0, _depth = 9.0;

  @override
  Path getClip(Size size) {
    const r = Radius.circular(20);
    final n = (size.width / _tooth).round().clamp(1, 400), w = size.width / n;
    final path = Path()
      ..moveTo(0, r.y)
      ..arcToPoint(Offset(r.x, 0), radius: r)
      ..lineTo(size.width - r.x, 0)
      ..arcToPoint(Offset(size.width, r.y), radius: r)
      ..lineTo(size.width, size.height);
    for (var i = n; i > 0; i--) {
      path
        ..lineTo((i - .5) * w, size.height - _depth)
        ..lineTo((i - 1) * w, size.height);
    }
    return path..close();
  }

  @override
  bool shouldReclip(ReceiptEdge oldClipper) => false;
}
