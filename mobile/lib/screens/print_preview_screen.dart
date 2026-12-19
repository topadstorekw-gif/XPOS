import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:pdf/pdf.dart';
import 'package:printing/printing.dart';

import '../core/config.dart';
import '../core/theme.dart';

/// Invoice / report from the web pages (window.XposNative "print" message):
/// A4 or 80mm preview with zoom, then AirPrint or share as PDF.
/// The page HTML is the same document the web app prints; it is turned into a PDF on the device.
class PrintPreviewScreen extends StatelessWidget {
  final String html;
  final String title;
  final String format; // a4 | 80mm | 58mm

  const PrintPreviewScreen({super.key, required this.html, required this.title, this.format = 'a4'});

  static Future<void> open(BuildContext context, {required String html, String? title, String? format}) =>
      Navigator.of(context).push(MaterialPageRoute(
          builder: (_) => PrintPreviewScreen(html: html, title: title ?? 'طباعة', format: format ?? 'a4')));

  static const _mm = PdfPageFormat.mm;

  PdfPageFormat get pageFormat => switch (format) {
        '80mm' => const PdfPageFormat(80 * _mm, 297 * _mm, marginAll: 0),
        '58mm' => const PdfPageFormat(58 * _mm, 297 * _mm, marginAll: 0),
        _ => PdfPageFormat.a4
            .copyWith(marginTop: 12 * _mm, marginBottom: 12 * _mm, marginLeft: 12 * _mm, marginRight: 12 * _mm),
      };

  Future<Uint8List> _pdf(PdfPageFormat _) => Printing.convertHtml(html: html, baseUrl: serverUrl, format: pageFormat);

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(title)),
        body: PdfPreview(
          build: _pdf,
          initialPageFormat: pageFormat,
          canChangePageFormat: false,
          canChangeOrientation: false,
          canDebug: false,
          pdfFileName: '${title.replaceAll(RegExp(r'[^\w\u0600-\u06FF-]+'), '-')}.pdf',
          loadingWidget: const CircularProgressIndicator(color: XTheme.orange),
          onError: (context, e) => Padding(
            padding: const EdgeInsets.all(24),
            child: Text('تعذّر تجهيز الملف للطباعة\n$e', textAlign: TextAlign.center),
          ),
        ),
      );
}
