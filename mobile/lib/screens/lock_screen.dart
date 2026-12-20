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
  Widget build(BuildContext context) => Material(
        color: XTheme.navy.withValues(alpha: .96),
        child: SafeArea(
          child: Center(
            child: Container(
              margin: const EdgeInsets.all(20),
              padding: const EdgeInsets.all(20),
              constraints: const BoxConstraints(maxWidth: 420),
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(10),
                border: Border.all(color: XTheme.danger, width: 3),
              ),
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                const Icon(Icons.lock, size: 56, color: XTheme.danger),
                const SizedBox(height: 10),
                Text(tr('النظام متوقف مؤقتاً'), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900)),
                const SizedBox(height: 6),
                Text(tr(_reasons[reason] ?? 'الترخيص غير فعّال'), style: const TextStyle(fontWeight: FontWeight.w700)),
                const SizedBox(height: 12),
                Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: const Color(0xFFF0FFF4),
                    border: Border.all(color: XTheme.ok, width: 1.5),
                    borderRadius: BorderRadius.circular(8),
                  ),
                  child: Row(children: [
                    const Icon(Icons.verified, color: XTheme.ok),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(tr('بياناتك محفوظة بالكامل ولم يُحذف شيء. تواصل مع مزود النظام لإعادة التفعيل.'),
                          style: const TextStyle(fontSize: 13)),
                    ),
                  ]),
                ),
                const SizedBox(height: 14),
                SizedBox(
                  width: double.infinity,
                  child: FilledButton.icon(
                    onPressed: onRecheck,
                    icon: const Icon(Icons.refresh),
                    label: Text(tr('إعادة فحص الترخيص')),
                  ),
                ),
              ]),
            ),
          ),
        ),
      );
}
