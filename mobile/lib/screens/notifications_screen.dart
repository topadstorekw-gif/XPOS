import 'package:flutter/material.dart';

import '../core/api.dart';
import '../widgets/alert_row.dart';
import '../widgets/bar_button.dart';
import '../core/i18n.dart';

/// Full alert feed (GET /notifications). Tapping a row opens its page.
class NotificationsScreen extends StatefulWidget {
  final void Function(Map<String, dynamic> item) onOpen;
  const NotificationsScreen({super.key, required this.onOpen});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  late Future<dynamic> _feed = Api.get('/notifications');

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: XBar(title: tr('التنبيهات')),
        body: RefreshIndicator(
          onRefresh: () async {
            setState(() => _feed = Api.get('/notifications'));
            await _feed;
          },
          child: FutureBuilder(
            future: _feed,
            builder: (context, snap) {
              if (snap.connectionState != ConnectionState.done) return const Center(child: CircularProgressIndicator());
              if (snap.hasError) {
                return ListView(children: [Padding(padding: const EdgeInsets.all(24), child: Text('${snap.error}'))]);
              }
              final items = ((snap.data as Map?)?['items'] as List? ?? [])
                  .map((e) => Map<String, dynamic>.from(e as Map))
                  .toList();
              if (items.isEmpty) {
                return ListView(children: [
                  Padding(
                    padding: const EdgeInsets.all(32),
                    child: Text(tr('لا توجد تنبيهات'),
                        textAlign: TextAlign.center, style: const TextStyle(fontWeight: FontWeight.w600)),
                  ),
                ]);
              }
              return ListView(
                padding: const EdgeInsets.all(14),
                children: [
                  Center(
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 760),
                      child: AlertCard(items: items, onOpen: widget.onOpen),
                    ),
                  ),
                ],
              );
            },
          ),
        ),
      );
}
