# دليل النشر (Deployment)

هذا الملف موجّه للشخص اللي رح يجهّز السيرفر وينشر هالمشروع (Backend فقط — الـ API). المشروع مربوط بـ GitHub Actions (`.github/workflows/ci-cd.yml`) بحيث كل push على branch `main`:

1. يشغّل الاختبارات (`php artisan test`) وفحص التنسيق (`vendor/bin/pint --test`).
2. لو نجحوا، يتصل بالسيرفر عبر SSH وينفّذ خطوات النشر تلقائياً.

## 1. متطلبات السيرفر

- Ubuntu 22.04+ (أو أي توزيعة Linux مشابهة)
- PHP 8.3+ مع الإضافات: `mbstring, pdo_mysql, gd, zip, bcmath, curl, fileinfo` (لاحظ: 8.3 مطلوب فعلياً بسبب `ronasit/laravel-clerk`، مش 8.2)
- Composer
- MySQL 8+ (أو أي قاعدة بيانات متوافقة)
- Nginx
- Supervisor (لتشغيل queue worker باستمرار)
- Git

> ملاحظة: هذا backend API فقط (بدون Blade views حقيقية)، فما في داعي لـ Node/npm build بالسيرفر.

## 2. الإعداد الأولي (مرة وحدة، يدوي)

```bash
# استنساخ المشروع
cd /var/www
git clone https://github.com/abd68777-prog/DUR-Backend.git dur-backend
cd dur-backend

# البيئة
cp .env.example .env
nano .env   # عبّي القيم الحقيقية (راجع القسم 3 تحت)

composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force

# صلاحيات
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan l5-swagger:generate
```

## 3. قيم `.env` اللي لازم تتعبّى بالإنتاج

| المتغيّر | القيمة |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` **(مهم جداً — أمان)** |
| `APP_URL` | دومين الـ API الحقيقي (https) |
| `DB_*` | بيانات قاعدة بيانات الإنتاج (مش root، يوزر بصلاحيات محدودة) |
| `LOG_LEVEL` | `error` |
| `CLERK_SECRET_KEY` | مفتاح `sk_live_...` (مش test) من لوحة Clerk |
| `CLERK_ALLOWED_ISSUER` | من لوحة Clerk |
| `CLERK_ALLOWED_ORIGINS` | دومين الفرونت-إند الحقيقي |
| `CORS_ALLOWED_ORIGINS` | نفس دومين الفرونت-إند (لازم يطابق `CLERK_ALLOWED_ORIGINS`) |
| `CLOUDINARY_URL` | من لوحة Cloudinary |
| `SENTRY_LARAVEL_DSN` | من sentry.io (القسم 9). فاضي = مطفي |
| `SENTRY_TRACES_SAMPLE_RATE` | `0.25` |
| `TELEGRAM_BOT_TOKEN` / `TELEGRAM_CHAT_ID` | تنبيهات الأخطاء (القسم 10). فاضي = مطفي |

`clerk.pem` (ملف JWT public key) لازم يترفع يدوياً لمجلد المشروع بالسيرفر — مش موجود بالـ git (متجاهل عن قصد لأنه حساس).

### قبول توكنات من Clerk instance تاني (مؤقت)

أثناء الانتقال لـ Production instance، الفرونت بيشتغل من مكانين بنفس الوقت: الجهاز المحلي لسه على مفاتيح التطوير، والموقع المنشور صار يبعت توكنات الإنتاج. الباك إند بيقبل الاتنين لما تتعبّى هالمتغيّرات:

| المتغيّر | القيمة |
|---|---|
| `CLERK_DEV_ISSUER` | الـ Issuer تبع instance التطوير |
| `CLERK_DEV_SIGNER_KEY` | محتوى الـ PEM **نصّاً** (مش مسار ملف) من Clerk dashboard → API keys → JWKS Public Key |
| `CLERK_DEV_WEBHOOK_SECRET` | اختياري — بس إذا webhook التطوير كمان موجّه لنفس الـ endpoint |

> ⚠️ **قبل ما تضيفهم، بدّل الأساسي للإنتاج.** `clerk.pem` و`CLERK_ALLOWED_ISSUER` لازم يصيروا تبع **الإنتاج**، ومفاتيح التطوير تنتقل للمتغيّرات فوق. لو انضافوا بدون هالتبديل بيصير العكس: التطوير بيشتغل والإنتاج بيفشل.

> ⚠️ `CLERK_ALLOWED_ORIGINS` لازم تحتوي دومينات **المصدرين** (`http://localhost:3000` ودومين الموقع)، لأن الـ `azp` بينتفحص لكل توكن مهما كان مصدره.

**للإلغاء لما يخلص الاختبار:** احذف التلاتة من `.env` وشغّل `php artisan config:cache`. الـ guard بيرجع لمصدر واحد لحاله — ولا تعديل كود ولا نشر.

### الأحداث المطلوب تفعيلها بلوحة Clerk

بلوحة Clerk → **Configure → Webhooks** → الـ endpoint لازم يشير لـ `https://<api-domain>/api/webhooks/clerk`، ولازم تكون **الأحداث التلاتة** مفعّلة:

| الحدث | ليش ضروري |
|---|---|
| `user.created` | بينشئ المستخدم بالـ DB عند التسجيل |
| `user.updated` | بيزامن الاسم/الإيميل — بدونه `user:set-role` بالإيميل الجديد ما بيلاقي المستخدم |
| `user.deleted` | **بيحذف الصف من الـ DB.** بدونه بيضل صف يتيم، ولما ينعمل حساب جديد بنفس الإيميل بيصير تضارب `users_email_unique` |

لتنظيف صفوف يتيمة من قبل ما ينضاف `user.deleted` (بينحذف كل من ما إله حساب بـ Clerk — تأكد من القائمة أول):

```bash
php artisan tinker --execute="App\Models\User::where('email','LIKE','%@example.com')->get(['id','email','clerk_id'])"
```

## 4. Nginx (مثال)

```nginx
server {
    listen 80;
    server_name api.yourdomain.com;
    root /var/www/dur-backend/public;

    index index.php;

    # رفع فيديو الـ hero عبر PUT /api/settings ممكن يوصل 50MB.
    # الافتراضي 1MB وبيرجّع 413 قبل ما يوصل الطلب لـ Laravel أصلاً.
    client_max_body_size 64M;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

أضف SSL عبر `certbot --nginx` بعد ما الدومين يشاور عالسيرفر.

### حدود الرفع بـ PHP

`client_max_body_size` لحاله ما بيكفي - PHP إله حدوده الخاصة. بملف
`/etc/php/8.3/fpm/php.ini`:

```ini
upload_max_filesize = 64M
post_max_size = 64M
```

بعدها `systemctl restart php8.3-fpm`. بدون هالتعديل رفع فيديو الـ hero
بيفشل بصمت (الطلب بيوصل بحقول فاضية، وLaravel بيرجّع خطأ validation مضلّل
بيقول إنه الملف ناقص).

## 5. Queue Worker (Supervisor)

```ini
; /etc/supervisor/conf.d/dur-backend-worker.conf
[program:dur-backend-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/dur-backend/artisan queue:work --sleep=3 --tries=3
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/dur-backend/storage/logs/worker.log
```

```bash
supervisorctl reread
supervisorctl update
supervisorctl start dur-backend-worker:*
```

## 6. ربط الـ CI/CD (GitHub Actions)

### مستخدم SSH مخصّص للنشر

```bash
adduser deployer
usermod -aG www-data deployer
# اعطي deployer صلاحية كتابة على /var/www/dur-backend
```

### مفتاح SSH

على جهازك (مش السيرفر):
```bash
ssh-keygen -t ed25519 -C "github-actions-deploy" -f dur_deploy_key
```

- انسخ محتوى `dur_deploy_key.pub` لملف `~/.ssh/authorized_keys` تبع اليوزر `deployer` بالسيرفر.
- خد محتوى `dur_deploy_key` (المفتاح الخاص) — رح تحطه بـ GitHub Secrets.

### GitHub Secrets المطلوبة

بمستودع GitHub: **Settings → Secrets and variables → Actions → New repository secret**

| الاسم | القيمة |
|---|---|
| `SSH_HOST` | IP أو دومين السيرفر |
| `SSH_USERNAME` | `deployer` |
| `SSH_PRIVATE_KEY` | محتوى المفتاح الخاص (`dur_deploy_key`) كامل |
| `SSH_PORT` | `22` (أو المنفذ المخصّص، اختياري) |
| `DEPLOY_PATH` | `/var/www/dur-backend` |

بعد إضافة هالأسرار، أي `git push` على `main` رح يشغّل الاختبارات تلقائياً، ولو نجحوا رح يعمل SSH للسيرفر وينفّذ:

```bash
git fetch origin main
rm -f .git/index.lock .git/index
git reset --hard origin/main
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan l5-swagger:generate
php artisan queue:restart
```

> ⚠️ **مهم**: `git reset --hard` بيمسح أي تعديل يدوي غير محفوظ (uncommitted) عالسيرفر بدون تحذير. مجلد المشروع بالسيرفر لازم يضل مطابق تماماً للريبو دايماً — أي تعديل مطلوب (حتى لو مستعجل) لازم يصير عبر commit وpush، مش تعديل مباشر بالملفات عالسيرفر.
>
> `rm -f .git/index` قبل الـ reset: كنا صادفين خطأ `error: Entry 'bootstrap/app.php' not uptodate. Cannot merge.` رغم إن الصلاحيات والملكية كانوا سليمين — سببه git index تالف/عالق (stale) عالسيرفر. حذف ملف الـ index وخلي `reset --hard` يعيد بناءه من الصفر بيصلّح هالحالة نهائياً، وهو إجراء آمن (ما بيلمس تاريخ commits ولا محتوى الملفات).

## 7. التراجع عند وجود مشكلة (Rollback)

```bash
ssh deployer@server
cd /var/www/dur-backend
git log --oneline -5      # حدد الكوميت السليم
git checkout <commit-hash>
composer install --no-dev --optimize-autoloader
php artisan migrate --force   # فقط لو في migration لازم ترجع، وبحذر
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan l5-swagger:generate
php artisan queue:restart
```
## 8. تشخيص الأعطال (`clerk:doctor`)

أي طلب على endpoint محمي (متل `GET /api/user`) بيرجع **500** بدل 401 معناها في إعداد ناقص عالسيرفر، مش مشكلة بالكود. شغّل:

```bash
cd /var/www/dur-backend
php artisan clerk:doctor --log
```

بيفحص ويطبع `[ OK ]` / `[WARN]` / `[FAIL]` لكل واحد من هدول — **بدون ما يطبع ولا قيمة سرية**:

| الفحص | ليش بيوقع الطلب على 500 |
|---|---|
| `CLERK_ALLOWED_ISSUER` / `CLERK_SECRET_KEY` | فاضيين ⇒ `ClerkGuard` بيرمي `EmptyConfigException` قبل ما يوصل للـ controller |
| وجود ملف `clerk.pem` | الملف متجاهل بالـ git عن قصد فما بينرفع مع الـ deploy. إذا ناقص ⇒ استثناء عند قراءة المفتاح |
| تحميل مفتاح التوقيع | ملف موجود بس تالف/صيغته غلط |
| تطابق `CLERK_ALLOWED_ORIGINS` مع `CORS_ALLOWED_ORIGINS` | **أكتر خطأ متكرر.** دومين موجود بالـ CORS بس ناقص بـ Clerk ⇒ المتصفح بيسمح بالطلب، وClerk بيرفض التوكن ⇒ كل طلب مصادَق من هالدومين بيفشل. لازم القائمتين يحتووا نفس الدومينات |
| `APP_LOCALE` | لو مش `en` وما في `lang/{locale}` ⇒ رسائل الأخطاء بترجع كمفاتيح خام متل `validation.boolean` |
| مصدر توكن تاني | بيطبع `[WARN]` لما `CLERK_DEV_ISSUER` مضبوط، ويتأكد إنه مفتاحه بينحمّل. الـ warn مقصود حتى ما ينتسى مفعّل بعد الإطلاق |
| أعمدة `role` / `clerk_id` / `password` nullable | migration ناقص ⇒ خطأ SQL عند إنشاء المستخدم |

نفس الفحص بينطبع تلقائياً بآخر كل عملية نشر تحت مجموعة **"Clerk diagnostics"** بسجل GitHub Actions، وما بيوقف النشر أبداً.

بعد أي تعديل على `.env` لازم:

```bash
php artisan config:cache
```

## 9. مراقبة الأخطاء (Sentry)

1. على sentry.io اعمل مشروع نوعه **Laravel** وخد الـ DSN.
2. حطه بـ `.env` على السيرفر:
   ```bash
   SENTRY_LARAVEL_DSN=https://...
   SENTRY_TRACES_SAMPLE_RATE=0.25
   ```
3. طبّق الإعدادات وجرّب:
   ```bash
   SENTRY_RELEASE=$(git rev-parse HEAD) php artisan config:cache
   php artisan queue:restart
   php artisan sentry:test
   ```

| بيوصل لـ Sentry | ما بيوصل |
|---|---|
| أي خطأ 500 | 401 / 403 / 404 / 422 |
| فشل رفع أو حذف على Cloudinary | سقوط MySQL (خطأ 2002) - التنبيه من `/api/v1/health`، والتفاصيل بـ `laravel.log` |
| `ClerkOriginRejected`: دومين ناقص بـ `CLERK_ALLOWED_ORIGINS` (مرة بالساعة لكل دومين) | محتوى الطلبات، وقيم الـ SQL، وباراميترات الدوال |
| `ClerkWebhookRejected`: سرّ الـ webhook غلط (مرة بالساعة) | |

## 10. تنبيهات الأخطاء على تلغرام

نفس الأخطاء يلي بتوصل لـ Sentry بتنبعت كمان على تلغرام. حط بـ `.env` على السيرفر:

```bash
TELEGRAM_BOT_TOKEN=123456:ABC...
TELEGRAM_CHAT_ID=-100...
```

بعدها:

```bash
SENTRY_RELEASE=$(git rev-parse HEAD) php artisan config:cache
php artisan queue:restart
php artisan telegram:test
```

- نفس الخطأ بينبعت مرة كل 10 دقايق، والكل سوا 10 رسائل بالدقيقة كحد أقصى.
- سقوط MySQL ما بينبعت من هون، لأن الداشبورد بينبّه عليه.
- إذا التنبيه نفسه فشل، السبب بينكتب بـ `laravel.log`: `Telegram alert not sent`.
