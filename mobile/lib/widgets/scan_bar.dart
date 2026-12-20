import 'package:flutter/material.dart';

import '../core/theme.dart';
import '../screens/scanner_screen.dart';
import '../core/i18n.dart';

/// Search field + camera button (barcode / IMEI). Returns the scanned code to [onCode].
class ScanBar extends StatelessWidget {
  final String hint;
  final ScanMode mode;
  final void Function(String code)? onCode;

  const ScanBar({super.key, this.hint = 'ابحث عن منتج، باركود، IMEI، فاتورة…', this.mode = ScanMode.sale, this.onCode});

  @override
  Widget build(BuildContext context) => Row(children: [
        Expanded(
          child: TextField(
            textInputAction: TextInputAction.search,
            onSubmitted: onCode,
            decoration: InputDecoration(
              hintText: tr(hint),
              prefixIcon: const Icon(Icons.search),
              isDense: true,
            ),
          ),
        ),
        const SizedBox(width: 8),
        SizedBox(
          height: 48,
          width: 52,
          child: Material(
            color: XTheme.orange,
            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8), side: XTheme.side(XTheme.ink)),
            child: InkWell(
              borderRadius: BorderRadius.circular(8),
              onTap: () async {
                final code = await ScannerScreen.open(context, mode);
                if (code != null) onCode?.call(code);
              },
              child: const Icon(Icons.qr_code_scanner, color: XTheme.ink, size: 28),
            ),
          ),
        ),
      ]);
}
