# XPOS Mobile (Flutter)

تطبيق واحد للمدير والكاشير، والواجهة تتبع الصلاحيات القادمة من `/auth/login`.

- **أصلية في Flutter:** الدخول، الرئيسية (`GET /home`)، التنبيهات، ماسح الباركود وIMEI، استعلام الضمان، شاشة قفل الترخيص (423).
- **باقي الأقسام:** صفحات الويب نفسها داخل WebView بجلسة التطبيق (`lib/screens/web_module_screen.dart`)، فتتحدث مع الموقع بدون نسخة جديدة من التطبيق.
- **الربط مع الويب:** `window.XposNative.postMessage(JSON)` بالأنواع `print` و`share` و`theme` و`lang`.

| الملف | المحتوى |
|---|---|
| `lib/core/theme.dart` | ألوان النهاري والليلي (`context.x`) واختيار الوضع |
| `lib/core/modules.dart` | الأقسام والمجموعات والصلاحيات والروابط |
| `lib/core/i18n.dart` | النصوص الإنجليزية (`tr('النص')`) |
| `assets/icons` | مولّدة من `node scripts/app-icons.cjs`، لا تُعدّل يدوياً |

```bash
flutter pub get
flutter analyze && flutter test
flutter build web --release --no-web-resources-cdn --dart-define=XPOS_URL=http://127.0.0.1:8000   # معاينة بالمتصفح
```

في نسخة الويب: `?session=<base64url لرد الدخول>&lang=ar|en&theme=light|dark`.

بناء الـ IPA عبر GitHub Actions وبطلب صريح فقط: انظر القسم 6 في [HANDOFF.md](../HANDOFF.md).
