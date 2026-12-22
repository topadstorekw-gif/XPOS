import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// App language: Arabic (default, RTL) or English (LTR) — same choice as the web app.
/// Texts are keyed by their Arabic wording: tr('حفظ') → "Save" in English; a missing entry
/// shows the Arabic text. The choice is saved on the device, sent to the API as
/// Accept-Language and given to the web pages opened in the app (?lang=).
class I18n {
  static const _key = 'xpos.lang';
  static const _storage = FlutterSecureStorage();

  /// Rebuilds the app (MaterialApp listens) when the language changes.
  static final ValueNotifier<String> current = ValueNotifier('ar');

  static String get lang => current.value;
  static bool get isEn => current.value == 'en';
  static TextDirection get direction => isEn ? TextDirection.ltr : TextDirection.rtl;
  static Locale get locale => Locale(current.value);

  static Future<void> load() async {
    // Web build (store screenshots): ?lang=en
    final q = kIsWeb ? Uri.base.queryParameters['lang'] : null;
    if (q == 'en' || q == 'ar') {
      current.value = q!;
      return;
    }
    try {
      final saved = await _storage.read(key: _key);
      if (saved == 'en' || saved == 'ar') current.value = saved!;
    } catch (_) {}
  }

  static Future<void> set(String lang) async {
    if (lang != 'en' && lang != 'ar') return;
    current.value = lang;
    try {
      await _storage.write(key: _key, value: lang);
    } catch (_) {}
  }
}

/// Translate an Arabic UI text; {0}, {1}… are filled from [args].
String tr(String ar, [List<Object?> args = const []]) {
  var s = I18n.isEn ? (enTexts[ar] ?? ar) : ar;
  for (var i = 0; i < args.length; i++) {
    s = s.replaceAll('{$i}', '${args[i] ?? ''}');
  }
  return s;
}

/// English texts of the native screens (the web pages have their own catalogue).
const enTexts = <String, String>{
  // api
  'تعذر الاتصال بالخادم. تأكد من الإنترنت': 'Cannot reach the server. Check the internet',
  'انتهت الجلسة، سجّل الدخول من جديد': 'Your session has ended, sign in again',
  'ليس لديك صلاحية لهذه العملية': 'You do not have permission for this operation',
  'تعارض: البيانات تغيّرت أو العملية تمت مسبقاً': 'Conflict: the data changed or the operation was already done',
  'النظام متوقف: الترخيص غير فعّال': 'The system is stopped: the license is not active',
  'طلبات كثيرة، حاول بعد دقيقة': 'Too many requests, try again in a minute',
  'حدث خطأ ({0})': 'An error occurred ({0})',
  // modules
  'نقطة البيع': 'Point of sale',
  'المبيعات': 'Sales',
  'المنتجات': 'Products',
  'قسم المستعمل': 'Used devices',
  'الجرد': 'Stocktake',
  'مفقود في الجرد': 'Lost in stocktake',
  'قسم الصيانة': 'Repairs',
  'قطع الغيار': 'Spare parts',
  'العملاء': 'Customers',
  'الموردين': 'Suppliers',
  'المشتريات': 'Purchases',
  'الفروع': 'Branches',
  'المستخدمون والصلاحيات': 'Users and permissions',
  'التقارير المالية': 'Financial reports',
  'المرتجعات والكفالة': 'Returns and warranty',
  'استعلام الضمان': 'Warranty lookup',
  'الورديات والصندوق': 'Shifts and cash drawer',
  'طلبات التطبيق': 'App orders',
  'التنبيهات': 'Notifications',
  'سجل الرقابة': 'Audit log',
  'الإعدادات': 'Settings',
  'التراخيص': 'Licenses',
  // lock screen
  'الترخيص موقوف من الإدارة': 'The license was suspended by the administration',
  'انتهت صلاحية الترخيص': 'The license has expired',
  'الترخيص غير صالح لهذا النظام': 'The license is not valid for this system',
  'النظام متوقف مؤقتاً': 'The system is temporarily stopped',
  'الترخيص غير فعّال': 'The license is not active',
  'بياناتك محفوظة بالكامل ولم يُحذف شيء. تواصل مع مزود النظام لإعادة التفعيل.':
      'Your data is fully kept and nothing was deleted. Contact the system provider to reactivate.',
  'إعادة فحص الترخيص': 'Re-check the license',
  // groups and quick bar
  'البيع': 'Sale',
  'المخزون': 'Inventory',
  'العملاء والموردين': 'Customers & suppliers',
  'الإدارة': 'Management',
  'الرئيسية': 'Home',
  'بيع': 'Sell',
  'المزيد': 'More',
  // home: today
  'مبيعات اليوم، {0}': 'Sales today, {0}',
  'مرحباً، {0}': 'Hello, {0}',
  'أعلى من أمس بـ {0}': '{0} above yesterday',
  'أقل من أمس بـ {0}': '{0} below yesterday',
  'مثل أمس في نفس الوقت': 'Same as yesterday at this time',
  '{0} فاتورة': '{0} invoices',
  'بعد مرتجعات {0}': 'After returns of {0}',
  'المبيعات بالساعة': 'Sales by hour',
  'المتوقع حسب أمس': 'Expected, based on yesterday',
  'ابدأ البيع': 'Start selling',
  'الوردية مفتوحة': 'Shift open',
  'افتح الوردية': 'Open shift',
  'عرض {0} تنبيهات أخرى': 'Show {0} more alerts',
  'ص': 'am',
  'م': 'pm',
  'الاثنين': 'Monday',
  'الثلاثاء': 'Tuesday',
  'الأربعاء': 'Wednesday',
  'الخميس': 'Thursday',
  'الجمعة': 'Friday',
  'السبت': 'Saturday',
  'الأحد': 'Sunday',
  'يناير': 'January',
  'فبراير': 'February',
  'مارس': 'March',
  'أبريل': 'April',
  'مايو': 'May',
  'يونيو': 'June',
  'يوليو': 'July',
  'أغسطس': 'August',
  'سبتمبر': 'September',
  'أكتوبر': 'October',
  'نوفمبر': 'November',
  'ديسمبر': 'December',
  // account
  'المظهر': 'Appearance',
  'تلقائي': 'Auto',
  'نهاري': 'Light',
  'ليلي': 'Dark',
  'إظهار كلمة المرور': 'Show password',
  'إخفاء كلمة المرور': 'Hide password',
  // home
  'تسجيل الخروج': 'Sign out',
  'تأكيد الخروج من هذا الجهاز؟': 'Sign out of this device?',
  'إلغاء': 'Cancel',
  'خروج': 'Sign out',
  'كل الفروع': 'All branches',
  'يحتاج انتباهك': 'Needs your attention',
  'لا توجد تنبيهات': 'No alerts',
  'لا توجد أقسام متاحة لصلاحياتك. تواصل مع مدير النظام.':
      'No sections are available for your permissions. Contact the system manager.',
  'English': 'English',
  'العربية': 'العربية',
  'اللغة': 'Language',
  // warranty sheet
  'متوفر بالمخزون': 'In stock',
  'محجوز للنقل': 'Reserved for transfer',
  'محجوز لطلب تطبيق': 'Reserved for an app order',
  'محجوز لتذكرة صيانة': 'Reserved for a repair ticket',
  'مباع': 'Sold',
  'مرتجع تحت الفحص': 'Return under inspection',
  'تالف': 'Damaged',
  'مرتجع للمورد': 'Returned to supplier',
  'المنتج': 'Product',
  'الحالة': 'Status',
  'العميل': 'Customer',
  'تاريخ البيع': 'Sale date',
  'الكفالة حتى': 'Warranty until',
  'المنتج بدون كفالة': 'The product has no warranty',
  'الكفالة سارية · باقي {0} يوم': 'Warranty valid · {0} days left',
  'الكفالة منتهية أو غير مفعّلة': 'Warranty expired or not active',
  'مرتجعات سابقة: {0}': 'Previous returns: {0}',
  // scanner
  'بيع سريع: امسح الباركود أو IMEI': 'Quick sale: scan the barcode or IMEI',
  'حجز IMEI': 'Reserve IMEI',
  'منتج جديد: امسح الباركود': 'New product: scan the barcode',
  'فاتورة شراء: امسح الباركود / IMEI': 'Purchase invoice: scan the barcode / IMEI',
  'نقل: امسح IMEI': 'Transfer: scan the IMEI',
  'مرتجع: امسح IMEI أو رقم الفاتورة': 'Return: scan the IMEI or invoice number',
  'فحص الكفالة: امسح IMEI': 'Warranty check: scan the IMEI',
  'رقم IMEI غير صحيح: {0}': 'Invalid IMEI number: {0}',
  'الفلاش': 'Flash',
  'الكاميرا': 'Camera',
  'أو اكتب الرقم يدوياً': 'Or type the number',
  'تأكيد': 'Confirm',
  // login
  'أدخل اسم المستخدم وكلمة المرور': 'Enter the username and password',
  'تسجيل الدخول': 'Sign in',
  'اسم المستخدم أو البريد أو الجوال': 'Username, email or mobile',
  'كلمة المرور': 'Password',
  'دخول': 'Sign in',
  // web pages in the app
  'تعذّر تجهيز ملف PDF: {0}': 'Could not prepare the PDF: {0}',
  'تعذّرت الطباعة: {0}': 'Printing failed: {0}',
  'لا يوجد حقل لكتابة الرمز: {0}': 'No field to type the code: {0}',
  'مسح باركود / IMEI': 'Scan barcode / IMEI',
  'تحديث': 'Refresh',
  'ابحث عن منتج، باركود، IMEI، فاتورة…': 'Search a product, barcode, IMEI, invoice…',
};
