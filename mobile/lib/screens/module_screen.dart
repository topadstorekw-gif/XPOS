import 'package:flutter/material.dart';

import '../core/modules.dart';
import '../core/session.dart';

/// Placeholder for a module page in the preview. Real pages call the same /api/v1 endpoints as the web app.
class ModuleScreen extends StatelessWidget {
  final AppModule module;
  final Session session;
  const ModuleScreen({super.key, required this.module, required this.session});

  static void open(BuildContext context, AppModule m, Session s) =>
      Navigator.of(context).push(MaterialPageRoute(builder: (_) => ModuleScreen(module: m, session: s)));

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(module.label)),
        body: Center(
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Icon(module.icon, size: 64, color: module.color),
            const SizedBox(height: 8),
            Text(module.label, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
            Text(session.allBranches ? 'كل الفروع' : (session.branchName ?? ''), style: const TextStyle(fontSize: 13)),
          ]),
        ),
      );
}
