import 'package:flutter/material.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../core/imei.dart';
import '../core/theme.dart';
import '../core/i18n.dart';

/// What the scan is for. IMEI modes accept only a valid 15-digit IMEI.
enum ScanMode {
  sale('بيع سريع: امسح الباركود أو IMEI', false),
  imeiReserve('حجز IMEI', true),
  newProduct('منتج جديد: امسح الباركود', false),
  purchase('فاتورة شراء: امسح الباركود / IMEI', false),
  transfer('نقل: امسح IMEI', true),
  returnItem('مرتجع: امسح IMEI أو رقم الفاتورة', false),
  warranty('فحص الكفالة: امسح IMEI', true);

  final String title;
  final bool imeiOnly;
  const ScanMode(this.title, this.imeiOnly);
}

class ScannerScreen extends StatefulWidget {
  final ScanMode mode;
  const ScannerScreen({super.key, required this.mode});

  static Future<String?> open(BuildContext context, ScanMode mode) =>
      Navigator.of(context).push<String>(MaterialPageRoute(builder: (_) => ScannerScreen(mode: mode)));

  @override
  State<ScannerScreen> createState() => _ScannerScreenState();
}

class _ScannerScreenState extends State<ScannerScreen> {
  final _controller = MobileScannerController(detectionSpeed: DetectionSpeed.noDuplicates);
  final _manual = TextEditingController();
  String? _error;
  bool _done = false;

  void _accept(String raw) {
    final code = raw.trim();
    if (_done || code.isEmpty) return;
    if (widget.mode.imeiOnly && !isValidImei(code)) {
      setState(() => _error = tr('رقم IMEI غير صحيح: {0}', [code]));
      return;
    }
    _done = true;
    Navigator.of(context).pop(code);
  }

  @override
  void dispose() {
    _controller.dispose();
    _manual.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        backgroundColor: Colors.black,
        appBar: AppBar(
          title: Text(tr(widget.mode.title), style: const TextStyle(fontSize: 16)),
          actions: [
            IconButton(icon: const Icon(Icons.flash_on), onPressed: _controller.toggleTorch, tooltip: tr('الفلاش')),
            IconButton(icon: const Icon(Icons.cameraswitch), onPressed: _controller.switchCamera, tooltip: tr('الكاميرا')),
          ],
        ),
        body: Column(children: [
          Expanded(
            child: Stack(alignment: Alignment.center, children: [
              MobileScanner(
                controller: _controller,
                onDetect: (capture) {
                  for (final b in capture.barcodes) {
                    final v = b.rawValue;
                    if (v != null) return _accept(v);
                  }
                },
              ),
              Container(
                width: 280,
                height: 170,
                decoration: BoxDecoration(
                  border: Border.all(color: XTheme.orange, width: 3),
                  borderRadius: BorderRadius.circular(10),
                ),
              ),
            ]),
          ),
          Container(
            color: Colors.white,
            padding: const EdgeInsets.all(12),
            child: SafeArea(
              top: false,
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: Text(_error!, style: const TextStyle(color: XTheme.danger, fontWeight: FontWeight.w700)),
                  ),
                Row(children: [
                  Expanded(
                    child: TextField(
                      controller: _manual,
                      keyboardType: widget.mode.imeiOnly ? TextInputType.number : TextInputType.text,
                      decoration: InputDecoration(hintText: tr('أو اكتب الرقم يدوياً'), isDense: true),
                      onSubmitted: _accept,
                    ),
                  ),
                  const SizedBox(width: 8),
                  FilledButton(onPressed: () => _accept(_manual.text), child: Text(tr('تأكيد'))),
                ]),
              ]),
            ),
          ),
        ]),
      );
}
