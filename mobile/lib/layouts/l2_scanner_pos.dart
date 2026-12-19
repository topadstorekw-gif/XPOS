import 'package:flutter/material.dart';

import '../core/demo_data.dart';
import '../core/theme.dart';
import '../screens/scanner_screen.dart';
import 'common.dart';

/// 2) Scanner-First POS: camera + quick sale on the main screen, modules at the bottom.
class ScannerPosLayout extends StatelessWidget {
  final LayoutCtx x;
  const ScannerPosLayout(this.x, {super.key});

  static const _cart = [
    ('iPhone 16 Pro 256GB', 'IMEI 356938035643809', 1, 389.000),
    ('شاحن USB-C 20W', 'باركود 6941812765432', 2, 6.500),
    ('كفر شفاف', 'باركود 6971408152837', 1, 2.750),
  ];

  @override
  Widget build(BuildContext context) {
    final total = _cart.fold<double>(0, (s, l) => s + l.$3 * l.$4);
    final bottom = x.mods.where((m) => m.id != 'pos').toList();
    return Scaffold(
      appBar: xAppBar(x, title: 'نقطة البيع'),
      body: Column(children: [
        // Camera pane: tap opens the live scanner (barcode = quick add, IMEI = reserve the device).
        GestureDetector(
          onTap: () => x.scan(ScanMode.sale),
          child: Container(
            height: 170,
            margin: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              color: const Color(0xFF1B1F24),
              borderRadius: BorderRadius.circular(10),
              border: Border.all(color: XTheme.ink, width: 2),
            ),
            child: Stack(alignment: Alignment.center, children: [
              Container(
                width: 230,
                height: 110,
                decoration: BoxDecoration(
                  border: Border.all(color: XTheme.orange, width: 3),
                  borderRadius: BorderRadius.circular(8),
                ),
              ),
              Container(height: 2, width: 210, color: const Color(0xFFFF3B30)),
              const PositionedDirectional(
                bottom: 10,
                child: Text('وجّه الكاميرا للباركود أو IMEI',
                    style: TextStyle(color: Colors.white, fontWeight: FontWeight.w700)),
              ),
              PositionedDirectional(
                top: 8,
                end: 8,
                child: _chip(Icons.phone_iphone, 'حجز IMEI', () => x.scan(ScanMode.imeiReserve)),
              ),
            ]),
          ),
        ),
        Expanded(
          child: ListView.separated(
            padding: const EdgeInsets.symmetric(horizontal: 12),
            itemCount: _cart.length,
            separatorBuilder: (_, __) => const SizedBox(height: 8),
            itemBuilder: (_, i) {
              final l = _cart[i];
              return Container(
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: Colors.white,
                  borderRadius: BorderRadius.circular(8),
                  border: Border.all(color: XTheme.ink, width: 1.5),
                ),
                child: Row(children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(l.$1, style: const TextStyle(fontWeight: FontWeight.w800)),
                      Text(l.$2, style: const TextStyle(fontSize: 12, color: Color(0xFF565959))),
                    ]),
                  ),
                  Text('× ${l.$3}', style: const TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(width: 12),
                  Text(kwd(l.$3 * l.$4), style: const TextStyle(fontWeight: FontWeight.w800)),
                ]),
              );
            },
          ),
        ),
        Container(
          padding: const EdgeInsets.all(12),
          decoration: const BoxDecoration(
            color: Colors.white,
            border: Border(top: BorderSide(color: XTheme.ink, width: 1.5)),
          ),
          child: Row(children: [
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
                const Text('الإجمالي', style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700)),
                Text(kwd(total), style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w900)),
              ]),
            ),
            OutlinedButton(onPressed: () {}, child: const Text('تعليق')),
            const SizedBox(width: 8),
            FilledButton.icon(onPressed: () {}, icon: const Icon(Icons.payments), label: const Text('دفع')),
          ]),
        ),
        // Module icons at the bottom (only what this user may open).
        Container(
          height: 78,
          color: XTheme.navy,
          child: ListView(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 8),
            children: [
              for (final m in bottom)
                InkWell(
                  onTap: () => x.open(m),
                  child: SizedBox(
                    width: 74,
                    child: Column(children: [
                      Container(
                        width: 36,
                        height: 36,
                        decoration: BoxDecoration(
                          color: m.color,
                          borderRadius: BorderRadius.circular(8),
                          border: Border.all(color: Colors.white, width: 1.5),
                        ),
                        child: Icon(m.icon, color: Colors.white, size: 20),
                      ),
                      const SizedBox(height: 4),
                      Text(m.label,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w600)),
                    ]),
                  ),
                ),
            ],
          ),
        ),
      ]),
    );
  }

  Widget _chip(IconData i, String t, VoidCallback onTap) => Material(
        color: XTheme.orange,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20), side: XTheme.side(XTheme.ink)),
        child: InkWell(
          onTap: onTap,
          borderRadius: BorderRadius.circular(20),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              Icon(i, size: 16),
              const SizedBox(width: 4),
              Text(t, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 12)),
            ]),
          ),
        ),
      );
}
