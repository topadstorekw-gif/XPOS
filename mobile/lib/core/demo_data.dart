/// Static figures for the layout preview only.
class DemoData {
  static const capital = 48250.500;
  static const profitToday = 312.750;
  static const profitMonth = 8940.250;
  static const expensesMonth = 2150.000;
  static const salesToday = 1875.500;
  static const invoicesToday = 23;

  static const alerts = <DemoAlert>[
    DemoAlert('low_stock', 'نواقص المخزون', '7 أصناف تحت الحد الأدنى', 7, 'inventory.view'),
    DemoAlert('supplier_due', 'فواتير موردين مستحقة', '3 فواتير خلال 3 أيام', 3, 'suppliers.view'),
    DemoAlert('transfers', 'نقل بانتظار الاستلام', '2 شحنة إلى فرعك', 2, 'transfers.view'),
    DemoAlert('app_orders', 'طلبات التطبيق', '4 طلبات محجوزة', 4, 'orders.manage'),
    DemoAlert('shifts', 'ورديات فيها فرق', '1 وردية بحاجة مراجعة', 1, 'cash.review'),
  ];
}

class DemoAlert {
  final String key;
  final String title;
  final String detail;
  final int count;
  final String permission;
  const DemoAlert(this.key, this.title, this.detail, this.count, this.permission);
}

String kwd(num v) => '${v.toStringAsFixed(3)} د.ك';
