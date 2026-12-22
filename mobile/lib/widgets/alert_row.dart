import 'package:flutter/material.dart';

import '../core/modules.dart';
import '../core/theme.dart';
import 'module_tile.dart';

/// One thing that needs attention: a row of GET /home `attention` (has an icon) or of GET /notifications (has a type).
class AlertRow extends StatelessWidget {
  final Map<String, dynamic> item;
  final VoidCallback? onTap;
  const AlertRow(this.item, {super.key, this.onTap});

  String get _icon {
    final icon = item['icon'];
    if (icon is String && modules.any((m) => m.icon == icon)) return icon;
    final id = alertModule['${item['type']}'];
    return id == null ? 'bell' : moduleById(id).icon;
  }

  @override
  Widget build(BuildContext context) {
    final x = context.x;
    final body = '${item['body'] ?? ''}';
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
        child: Row(children: [
          ModuleIcon(_icon, size: 46),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('${item['title'] ?? ''}',
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                      fontWeight: FontWeight.w700,
                      fontSize: 15,
                      height: 1.35,
                      color: item['severity'] == 'danger' ? x.danger : x.text)),
              if (body.isNotEmpty)
                Text(body,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontSize: 13, height: 1.4, color: x.text2)),
            ]),
          ),
          const SizedBox(width: 8),
          Icon(Icons.arrow_forward_ios_rounded, size: 15, color: x.text2),
        ]),
      ),
    );
  }
}

/// Alert rows in one card, a line between them.
class AlertCard extends StatelessWidget {
  final List<Map<String, dynamic>> items;
  final void Function(Map<String, dynamic>) onOpen;
  final Widget? header;
  final Widget? footer;
  const AlertCard({super.key, required this.items, required this.onOpen, this.header, this.footer});

  @override
  Widget build(BuildContext context) => Material(
        color: context.x.surface,
        clipBehavior: Clip.antiAlias,
        shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(20), side: BorderSide(color: context.x.border, width: 1.5)),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          if (header != null) header!,
          for (final (i, a) in items.indexed) ...[
            if (i > 0) const Divider(indent: 14, endIndent: 14),
            AlertRow(a, onTap: () => onOpen(a)),
          ],
          if (footer != null) footer!,
        ]),
      );
}
