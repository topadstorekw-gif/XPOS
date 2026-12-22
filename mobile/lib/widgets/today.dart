import 'package:flutter/material.dart';

import '../core/i18n.dart';
import '../core/money.dart';
import '../core/theme.dart';

double _n(Object? v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;
List<Map<String, dynamic>> _rows(Object? v) =>
    [for (final e in (v is List ? v : const [])) Map<String, dynamic>.from(e as Map)];

/// Colours of the payment split on the green frame (same as the web home).
const _methodColor = {
  'cash': Color(0xFF5FB39D),
  'knet': Color(0xFFD3EFE6),
  'transfer': Color(0xFF8FB4FF),
  'wamd': XColors.orange,
  'link': Color(0xFFFFD9AE),
};

/// Today's sales: the big number, against yesterday at the same time, and how it was paid.
class TodayFigures extends StatelessWidget {
  final Map<String, dynamic> today;
  const TodayFigures(this.today, {super.key});

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    final sales = _n(today['net_sales']);
    final diff = sales - _n(today['yesterday_same_time']);
    final returns = _n(today['returns']);
    final methods = _rows(today['methods']).where((m) => _n(m['total']) > 0).toList();
    final soft = TextStyle(fontSize: 15, fontWeight: FontWeight.w500, color: x.chromeText2);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      FittedBox(
        fit: BoxFit.scaleDown,
        alignment: AlignmentDirectional.centerStart,
        child: Row(
          textDirection: TextDirection.ltr,
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.baseline,
          textBaseline: TextBaseline.alphabetic,
          children: [
            Text(Money.amount(sales),
                textDirection: TextDirection.ltr,
                style: XTheme.display(52, color: Colors.white, height: 1.2).copyWith(letterSpacing: -1.4)),
            const SizedBox(width: 8),
            Text(Money.currency, style: TextStyle(fontSize: 17, fontWeight: FontWeight.w600, color: x.chromeText2)),
          ],
        ),
      ),
      Text.rich(
        TextSpan(children: [
          if (diff.abs() >= .0005)
            WidgetSpan(
              alignment: PlaceholderAlignment.middle,
              child: Padding(
                padding: const EdgeInsetsDirectional.only(end: 4),
                child: Icon(diff > 0 ? Icons.arrow_upward_rounded : Icons.arrow_downward_rounded,
                    size: 19, color: const Color(0xFFFFB670)),
              ),
            ),
          TextSpan(
            text: [
              diff.abs() < .0005
                  ? tr('مثل أمس في نفس الوقت')
                  : diff > 0
                      ? tr('أعلى من أمس بـ {0}', [Money.format(diff)])
                      : tr('أقل من أمس بـ {0}', [Money.format(-diff)]),
              tr('{0} فاتورة', [today['invoices']]),
              if (returns > 0) tr('بعد مرتجعات {0}', [Money.format(returns)]),
            ].join(' · '),
          ),
        ]),
        style: soft,
      ),
      if (methods.isNotEmpty) ...[
        const SizedBox(height: 16),
        ClipRRect(
          borderRadius: BorderRadius.circular(6),
          child: SizedBox(
            height: 12,
            child: Row(children: [
              for (final (i, m) in methods.indexed) ...[
                if (i > 0) const SizedBox(width: 3),
                Expanded(
                  flex: (_n(m['total']) * 1000 / methods.fold(0.0, (s, e) => s + _n(e['total']))).ceil().clamp(12, 1000),
                  child: ColoredBox(color: _methodColor[m['method']] ?? x.chromeBar, child: const SizedBox.expand()),
                ),
              ],
            ]),
          ),
        ),
        const SizedBox(height: 10),
        LayoutBuilder(
          builder: (_, c) => Wrap(spacing: 20, runSpacing: 4, children: [
            for (final m in methods)
              SizedBox(
                width: c.maxWidth < 330 ? c.maxWidth : (c.maxWidth - 20) / 2,
                child: Row(children: [
                  Container(
                    width: 10,
                    height: 10,
                    decoration: BoxDecoration(
                        color: _methodColor[m['method']] ?? x.chromeBar, borderRadius: BorderRadius.circular(3)),
                  ),
                  const SizedBox(width: 7),
                  Expanded(
                      child: Text('${m['label']}',
                          overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 14, color: x.chromeText2))),
                  Text(Money.amount(_n(m['total'])),
                      textDirection: TextDirection.ltr,
                      style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: Colors.white)),
                ]),
              ),
          ]),
        ),
      ],
    ]);
  }
}

/// Sales by hour: solid = today, dashed = yesterday's level for the hours still to come.
class HourBars extends StatelessWidget {
  final Map<String, dynamic> today;
  final double height;
  const HourBars(this.today, {super.key, this.height = 118});

  static String label(int h) => '${h % 12 == 0 ? 12 : h % 12} ${tr(h < 12 ? 'ص' : 'م')}';

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    final hours = _rows(today['hours']);
    final now = _n(today['hour']).toInt();
    double value(Map<String, dynamic> h) => _n(h['hour']) > now ? _n(h['yesterday']) : _n(h['today']);
    final max = hours.fold(1.0, (m, h) => value(h) > m ? value(h) : m);
    final soft = TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: x.chromeText2);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Row(children: [
        Expanded(child: Text(tr('المبيعات بالساعة'), maxLines: 1, overflow: TextOverflow.ellipsis, style: soft)),
        const SizedBox(width: 10),
        SizedBox(width: 18, height: 12, child: CustomPaint(painter: _Dashed(const Color(0xFF4B9484), all: true))),
        const SizedBox(width: 7),
        Flexible(
          flex: 2,
          child: Text(tr('المتوقع حسب أمس'),
              maxLines: 1, overflow: TextOverflow.ellipsis, style: soft.copyWith(fontWeight: FontWeight.w500)),
        ),
      ]),
      const SizedBox(height: 8),
      SizedBox(
        height: height,
        child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
          for (final (i, h) in hours.indexed)
            Expanded(
              child: Semantics(
                label: '${label(_n(h['hour']).toInt())} · ${Money.format(value(h))}',
                child: Column(mainAxisAlignment: MainAxisAlignment.end, children: [
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 2),
                    child: SizedBox(
                      width: double.infinity,
                      height: ((height - 22) * value(h) / max).clamp(3.0, height - 22),
                      child: _bar(x, _n(h['hour']).toInt() - now, value(h) > 0),
                    ),
                  ),
                  const SizedBox(height: 5),
                  SizedBox(
                    height: 17,
                    child: i.isEven
                        ? OverflowBox(
                            maxWidth: 60,
                            child: Text(label(_n(h['hour']).toInt()),
                                textAlign: TextAlign.center,
                                style: soft.copyWith(
                                    fontSize: 11,
                                    color: _n(h['hour']).toInt() == now ? const Color(0xFFFFB670) : null)),
                          )
                        : null,
                  ),
                ]),
              ),
            ),
        ]),
      ),
    ]);
  }

  Widget _bar(XColors x, int fromNow, bool any) {
    if (!any) return DecoratedBox(decoration: BoxDecoration(color: x.chromeLine, borderRadius: BorderRadius.circular(3)));
    if (fromNow > 0) return CustomPaint(painter: _Dashed(const Color(0xFF3A7D6F)));
    return DecoratedBox(
      decoration: BoxDecoration(
          color: fromNow == 0 ? XColors.orange : x.chromeBar,
          borderRadius: const BorderRadius.vertical(top: Radius.circular(7))),
    );
  }
}

class _Dashed extends CustomPainter {
  final Color color;
  final bool all; // the bottom side too
  const _Dashed(this.color, {this.all = false});

  @override
  void paint(Canvas canvas, Size size) {
    final r = Radius.circular(all ? 3 : 7);
    final w = size.width - 1, h = size.height;
    final path = Path()
      ..moveTo(1, h)
      ..lineTo(1, r.y + 1)
      ..arcToPoint(Offset(r.x + 1, 1), radius: r)
      ..lineTo(w - r.x, 1)
      ..arcToPoint(Offset(w, r.y + 1), radius: r)
      ..lineTo(w, h);
    if (all) path.lineTo(1, h);
    final paint = Paint()
      ..color = color
      ..style = PaintingStyle.stroke
      ..strokeWidth = 2;
    for (final m in path.computeMetrics()) {
      for (var d = 0.0; d < m.length; d += 8) {
        canvas.drawPath(m.extractPath(d, d + 5), paint);
      }
    }
  }

  @override
  bool shouldRepaint(_Dashed old) => old.color != color || old.all != all;
}
