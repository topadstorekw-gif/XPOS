import 'package:flutter/material.dart';

import '../core/demo_data.dart';
import '../core/theme.dart';

const _alertStyle = <String, (IconData, Color)>{
  'low_stock': (Icons.inventory_outlined, Color(0xFFB12704)),
  'supplier_due': (Icons.event_busy_outlined, Color(0xFF8C4B00)),
  'transfers': (Icons.local_shipping_outlined, Color(0xFF5A3E9B)),
  'app_orders': (Icons.shopping_bag_outlined, Color(0xFF7B3F00)),
  'shifts': (Icons.lock_clock, Color(0xFF0F6E6E)),
};

/// Alerts feed rows (GET /notifications). Each row opens its module.
class AlertRow extends StatelessWidget {
  final DemoAlert alert;
  final VoidCallback? onTap;
  const AlertRow(this.alert, {super.key, this.onTap});

  @override
  Widget build(BuildContext context) {
    final (icon, color) = _alertStyle[alert.key] ?? (Icons.notifications_none, XTheme.ink);
    return Material(
      color: Colors.white,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8), side: XTheme.side(XTheme.ink)),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(8),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
          child: Row(children: [
            Container(
              width: 40,
              height: 40,
              decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(8)),
              child: Icon(icon, color: Colors.white),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(alert.title, style: const TextStyle(fontWeight: FontWeight.w800)),
                Text(alert.detail, style: const TextStyle(fontSize: 12, color: Color(0xFF565959))),
              ]),
            ),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
              decoration: BoxDecoration(
                color: color,
                borderRadius: BorderRadius.circular(20),
              ),
              child: Text('${alert.count}', style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800)),
            ),
            const Icon(Icons.chevron_left),
          ]),
        ),
      ),
    );
  }
}
