import 'package:flutter/material.dart';

import '../core/api.dart';
import '../core/theme.dart';
import '../core/i18n.dart';

/// Scanned IMEI → GET /warranty/{imei}: device, customer, warranty days left, returns.
class WarrantySheet extends StatelessWidget {
  final String imei;
  const WarrantySheet(this.imei, {super.key});

  static Future<void> show(BuildContext context, String imei) => showModalBottomSheet(
        context: context,
        isScrollControlled: true,
        backgroundColor: Colors.white,
        shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(14))),
        builder: (_) => WarrantySheet(imei),
      );

  static const _status = {
    'in_stock': 'متوفر بالمخزون',
    'reserved_transfer': 'محجوز للنقل',
    'reserved_app': 'محجوز لطلب تطبيق',
    'sold': 'مباع',
    'returned_inspect': 'مرتجع تحت الفحص',
    'defective': 'تالف',
    'lost': 'مفقود في الجرد',
    'returned_supplier': 'مرتجع للمورد',
    'reserved_repair': 'محجوز لتذكرة صيانة',
  };

  @override
  Widget build(BuildContext context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 20),
          child: FutureBuilder(
            future: Api.get('/warranty/${Uri.encodeComponent(imei)}'),
            builder: (context, snap) {
              if (snap.connectionState != ConnectionState.done) {
                return const SizedBox(height: 160, child: Center(child: CircularProgressIndicator()));
              }
              if (snap.hasError) {
                return SizedBox(
                  height: 160,
                  child: Center(
                    child: Text('$imei\n${snap.error}',
                        textAlign: TextAlign.center, style: const TextStyle(fontWeight: FontWeight.w700)),
                  ),
                );
              }
              final d = Map<String, dynamic>.from(snap.data as Map);
              final w = Map<String, dynamic>.from((d['warranty'] as Map?) ?? {});
              final active = w['active'] == true;
              final rows = <(String, String)>[
                ('IMEI', '${(d['imei'] as Map?)?['imei'] ?? imei}'),
                (tr('المنتج'), '${(d['product'] as Map?)?['name'] ?? '—'}'),
                (tr('الحالة'), tr(_status['${(d['imei'] as Map?)?['status']}'] ?? '—')),
                (tr('العميل'), '${(d['customer'] as Map?)?['name'] ?? '—'} ${(d['customer'] as Map?)?['phone'] ?? ''}'),
                (tr('تاريخ البيع'), '${d['sold_at'] ?? '—'}'.split('T').first),
                (tr('الكفالة حتى'), '${w['until'] ?? '—'}'),
              ];
              return Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: active ? const Color(0xFFF0FFF4) : const Color(0xFFFFF4F4),
                    border: Border.all(color: active ? XTheme.ok : XTheme.danger, width: 2),
                    borderRadius: BorderRadius.circular(8),
                  ),
                  child: Text(
                    w['has'] != true
                        ? tr('المنتج بدون كفالة')
                        : active
                            ? tr('الكفالة سارية · باقي {0} يوم', [w['days_left']])
                            : tr('الكفالة منتهية أو غير مفعّلة'),
                    textAlign: TextAlign.center,
                    style:
                        TextStyle(fontWeight: FontWeight.w900, fontSize: 17, color: active ? XTheme.ok : XTheme.danger),
                  ),
                ),
                const SizedBox(height: 12),
                for (final (k, v) in rows)
                  Container(
                    padding: const EdgeInsets.symmetric(vertical: 9),
                    decoration: const BoxDecoration(border: Border(bottom: BorderSide(color: Color(0xFFD5D9D9)))),
                    child: Row(children: [
                      SizedBox(width: 110, child: Text(k, style: const TextStyle(color: Color(0xFF565959)))),
                      Expanded(child: Text(v, style: const TextStyle(fontWeight: FontWeight.w700))),
                    ]),
                  ),
                if ((d['returns'] as List?)?.isNotEmpty ?? false) ...[
                  const SizedBox(height: 10),
                  Text(tr('مرتجعات سابقة: {0}', [(d['returns'] as List).length]),
                      style: const TextStyle(fontWeight: FontWeight.w800)),
                ],
              ]);
            },
          ),
        ),
      );
}
