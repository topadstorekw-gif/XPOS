import 'package:flutter/material.dart';

import '../core/i18n.dart';
import '../core/theme.dart';
import '../screens/scanner_screen.dart';

/// Search field + camera button (barcode / IMEI) on the green frame. Gives the code to [onCode].
class ScanBar extends StatelessWidget {
  final String hint;
  final ScanMode mode;
  final void Function(String code)? onCode;

  const ScanBar({super.key, this.hint = 'ابحث عن منتج، باركود، IMEI، فاتورة…', this.mode = ScanMode.sale, this.onCode});

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    OutlineInputBorder edge(Color c, double w) =>
        OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: BorderSide(color: c, width: w));
    return Row(children: [
      Expanded(
        child: TextField(
          textInputAction: TextInputAction.search,
          onSubmitted: onCode,
          cursorColor: XColors.orange,
          style: const TextStyle(color: Colors.white, fontSize: 16),
          decoration: InputDecoration(
            hintText: tr(hint),
            hintStyle: TextStyle(color: x.chromeText2, fontSize: 15),
            fillColor: x.chrome2,
            prefixIcon: Icon(Icons.search_rounded, color: x.chromeText2),
            enabledBorder: edge(x.chromeLine, 1.5),
            focusedBorder: edge(XColors.orange, 2),
          ),
        ),
      ),
      const SizedBox(width: 8),
      IconButton(
        tooltip: tr('مسح باركود / IMEI'),
        onPressed: () async {
          final code = await ScannerScreen.open(context, mode);
          if (code != null) onCode?.call(code);
        },
        icon: const Icon(Icons.qr_code_scanner_rounded, size: 26),
        style: IconButton.styleFrom(
          backgroundColor: XColors.orange,
          foregroundColor: XColors.onOrange,
          fixedSize: const Size(52, 52),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
        ),
      ),
    ]);
  }
}
