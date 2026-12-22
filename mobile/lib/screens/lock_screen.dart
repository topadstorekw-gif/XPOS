import 'package:flutter/material.dart';

import '../core/license.dart';
import '../core/theme.dart';
import '../core/i18n.dart';

/// Shown on top of everything while the license is locked (HTTP 423).
/// Operations stop; data on the server and on the device stays untouched.
class LicenseGate extends StatelessWidget {
  final Widget child;
  final Future<void> Function()? onRecheck;
  const LicenseGate({super.key, required this.child, this.onRecheck});

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: license,
        builder: (context, _) => Stack(children: [
          AbsorbPointer(absorbing: license.locked, child: child),
          if (license.locked) Positioned.fill(child: _LockScreen(reason: license.reason, onRecheck: onRecheck)),
        ]),
      );
}

class _LockScreen extends StatelessWidget {
  final String? reason;
  final Future<void> Function()? onRecheck;
  const _LockScreen({this.reason, this.onRecheck});

  static const _reasons = {
    'license_suspended': 'الترخيص موقوف من الإدارة',
    'license_expired': 'انتهت صلاحية الترخيص',
    'invalid_domain': 'الترخيص غير صالح لهذا النظام',
  };

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    return Material(
      color: x.chrome,
      child: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(20),
            child: Container(
              padding: const EdgeInsets.all(22),
              constraints: const BoxConstraints(maxWidth: 440),
              decoration: BoxDecoration(color: x.surface, borderRadius: BorderRadius.circular(20)),
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                Container(
                  width: 76,
                  height: 76,
                  decoration: BoxDecoration(color: x.dangerBg, borderRadius: BorderRadius.circular(24)),
                  child: Icon(Icons.lock_outline_rounded, size: 40, color: x.danger),
                ),
                const SizedBox(height: 14),
                Text(tr('النظام متوقف مؤقتاً'), style: XTheme.display(21, color: x.text)),
                const SizedBox(height: 4),
                Text(tr(_reasons[reason] ?? 'الترخيص غير فعّال'),
                    textAlign: TextAlign.center, style: TextStyle(fontWeight: FontWeight.w600, color: x.danger)),
                const SizedBox(height: 16),
                Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(color: x.successBg, borderRadius: BorderRadius.circular(14)),
                  child: Row(children: [
                    Icon(Icons.verified_outlined, color: x.success),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(tr('بياناتك محفوظة بالكامل ولم يُحذف شيء. تواصل مع مزود النظام لإعادة التفعيل.'),
                          style: TextStyle(fontSize: 14, color: x.success)),
                    ),
                  ]),
                ),
                const SizedBox(height: 16),
                SizedBox(
                  width: double.infinity,
                  child: FilledButton.icon(
                    onPressed: onRecheck,
                    icon: const Icon(Icons.refresh_rounded),
                    label: Text(tr('إعادة فحص الترخيص')),
                  ),
                ),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}
