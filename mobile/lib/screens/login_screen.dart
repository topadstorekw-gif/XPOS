import 'package:flutter/material.dart';

import '../core/api.dart';
import '../core/config.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../core/i18n.dart';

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
  Widget build(BuildContext context) => Scaffold(
        backgroundColor: Colors.white,
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(20),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 420),
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  Align(
                    alignment: AlignmentDirectional.centerEnd,
                    child: TextButton.icon(
                      onPressed: () => I18n.set(I18n.isEn ? 'ar' : 'en'),
                      icon: const Icon(Icons.translate, size: 18),
                      label: Text(I18n.isEn ? 'العربية' : 'English'),
                    ),
                  ),
                  Center(
                    child: Container(
                      width: 72,
                      height: 72,
                      decoration: BoxDecoration(
                        color: XTheme.orange,
                        borderRadius: BorderRadius.circular(14),
                        border: Border.all(color: XTheme.ink, width: 2),
                      ),
                      alignment: Alignment.center,
                      child: const Text('X',
                          style: TextStyle(fontSize: 40, fontWeight: FontWeight.w900, color: XTheme.ink)),
                    ),
                  ),
                  const SizedBox(height: 12),
                  Text(tr('تسجيل الدخول'),
                      textAlign: TextAlign.center, style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
                  Text(Uri.parse(serverUrl).host,
                      textAlign: TextAlign.center, style: const TextStyle(color: Color(0xFF565959))),
                  const SizedBox(height: 24),
                  if (_error != null)
                    Container(
                      margin: const EdgeInsets.only(bottom: 12),
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: const Color(0xFFFFF4F4),
                        border: Border.all(color: XTheme.danger, width: 1.5),
                        borderRadius: BorderRadius.circular(8),
                      ),
                      child: Text(_error!, style: const TextStyle(color: XTheme.danger, fontWeight: FontWeight.w700)),
                    ),
                  Text(tr('اسم المستخدم أو البريد أو الجوال'), style: const TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 6),
                  TextField(
                    controller: _user,
                    autocorrect: false,
                    textInputAction: TextInputAction.next,
                    textDirection: TextDirection.ltr,
                  ),
                  const SizedBox(height: 14),
                  Text(tr('كلمة المرور'), style: const TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 6),
                  TextField(
                    controller: _pass,
                    obscureText: _hide,
                    textDirection: TextDirection.ltr,
                    onSubmitted: (_) => _submit(),
                    decoration: InputDecoration(
                      suffixIcon: IconButton(
                        icon: Icon(_hide ? Icons.visibility : Icons.visibility_off),
                        onPressed: () => setState(() => _hide = !_hide),
                      ),
                    ),
                  ),
                  const SizedBox(height: 20),
                  FilledButton(
                    onPressed: _busy ? null : _submit,
                    child: _busy
                        ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 3))
                        : Text(tr('دخول')),
                  ),
                ]),
              ),
            ),
          ),
        ),
      );
}
