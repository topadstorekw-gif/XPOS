import 'package:flutter/material.dart';

import '../core/theme.dart';

const _alertStyle = <String, (IconData, Color)>{
  'low_stock': (Icons.inventory_outlined, Color(0xFFB12704)),
  'supplier_due': (Icons.event_busy_outlined, Color(0xFF8C4B00)),
  'transfers': (Icons.local_shipping_outlined, Color(0xFF5A3E9B)),
  'app_orders': (Icons.shopping_bag_outlined, Color(0xFF7B3F00)),
  'shifts': (Icons.lock_clock, Color(0xFF0F6E6E)),
};

/// One row of GET /notifications (title, body, severity, link).
class AlertRow extends StatelessWidget {
  final Map<String, dynamic> item;
  final VoidCallback? onTap;
  const AlertRow(this.item, {super.key, this.onTap});

  @override
  Widget build(BuildContext context) {
    final (icon, color) = _alertStyle[item['type']] ?? (Icons.notifications_none, XTheme.ink);
    final danger = item['severity'] == 'danger';
    return Material(
      color: Colors.white,
      shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(8),
          side: XTheme.side(danger ? XTheme.danger : XTheme.ink, danger ? 2 : 1.5)),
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
                Text('${item['title'] ?? ''}',
                    maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800)),
                Text('${item['body'] ?? ''}',
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontSize: 12, color: Color(0xFF565959))),
              ]),
            ),
            const Icon(Icons.chevron_left),
          ]),
        ),
      ),
    );
  }
}
