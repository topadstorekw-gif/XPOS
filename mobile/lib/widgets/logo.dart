import 'package:flutter/material.dart';

import '../core/theme.dart';

/// XPOS mark (an X on a torn receipt) and the name, on the green frame.
class XLogo extends StatelessWidget {
  final double size;
  const XLogo({super.key, this.size = 34});

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: Directionality.of(context),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          Image.asset('assets/icons/mark.png', width: size, height: size),
          SizedBox(width: size * .28),
          Text('XPOS', style: XTheme.display(size * .66, color: Colors.white)),
        ]),
      );
}
