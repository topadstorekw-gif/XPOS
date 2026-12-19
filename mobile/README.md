# XPOS Mobile (Flutter) — معاينة الواجهات

تطبيق واحد للمدير والكاشير. الواجهة تتغير حسب الصلاحيات القادمة من `/auth/login`. القفل يعمل عند 423 `LICENSE_LOCKED`، ولا يحذف أي بيانات.

```bash
flutter pub get
flutter test
flutter run                      # أندرويد أو آيفون
flutter run -d chrome --web-browser-flag=--disable-web-security
```

## المعاينة على الويب

استخدم الرابط: `?layout=1..6&role=manager|cashier&lock=1&clean=1`

| # | الشكل | الملف |
|---|---|---|
| 1 | Odoo-Amazon Grid | `lib/layouts/l1_grid.dart` |
| 2 | Scanner-First POS | `lib/layouts/l2_scanner_pos.dart` |
| 3 | Manager KPIs + RBAC | `lib/layouts/l3_kpis.dart` |
| 4 | Tile Cards + Quick Add | `lib/layouts/l4_tiles_quick.dart` |
| 5 | Split Responsive | `lib/layouts/l5_split.dart` |
| 6 | Alerts & Operations | `lib/layouts/l6_alerts.dart` |

- الكاميرا تعمل عبر `mobile_scanner` من `lib/screens/scanner_screen.dart`.
- مسح IMEI يتحقق من صحة الرقم: 15 رقماً مع خانة التحقق (Luhn).
- لتشغيل الكاميرا على الأجهزة، أضف `NSCameraUsageDescription` في iOS وصلاحية `CAMERA` في Android قبل البناء النهائي.
