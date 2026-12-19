# XPOS License Server (خاص — لا يُسلَّم للعميل)

خادم التحقق المركزي من التراخيص. شوف [docs/LICENSING.md](../docs/LICENSING.md).

```bash
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan license:keygen                 # مرة واحدة فقط، واحتفظ بنسخة احتياطية من المفتاح الخاص
php artisan admin:create admin@company.com
php artisan test
```
