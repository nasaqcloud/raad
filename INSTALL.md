# تثبيت رعد (Raad) وتحديثه وإزالته

[English below](#english)

## المتطلبات

| المكوّن | المدعوم |
|---|---|
| نظام التشغيل | AlmaLinux أو Rocky Linux أو CloudLinux، الإصدارات 8 و9 و10 |
| لوحة التحكم | cPanel/WHM الإصدار 118 أو أحدث |
| قاعدة البيانات | MariaDB أو MySQL كما يثبّتهما cPanel |
| الصلاحيات | root عبر SSH |

## التثبيت

```bash
curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash
```

المثبّت ينزّل الحزمة وبصمتها، ويرفض المتابعة إن لم تتطابق بصمة SHA-256. بعدها يظهر **Raad** في WHM ← Plugins.

أو من المصدر:

```bash
git clone https://github.com/nasaqcloud/raad.git
cd raad
bash install.sh
```

## ماذا يغيّر التثبيت؟

التثبيت **لا يغيّر طريقة خدمة المواقع**. هو يضيف فقط:

- إضافة WHM في `/usr/local/cpanel/whostmgr/docroot/cgi/raad`
- ملفات رعد في `/opt/raad`
- خدمة المراقبة `raad-monitor` (قراءة فقط)
- مهمتين في cron: توصيات الضبط كل ساعة (لا تُطبَّق تلقائيًا) وفحص أمان الملفات يوميًا

في آخر التثبيت يعرض رعد **الإعداد الأول لقاعدة البيانات** بأسبابه ويسألك. الرفض أو التثبيت بلا طرفية لا يغيّر شيئًا. للتطبيق بلا سؤال أضف `--db-setup`، وللتخطي `--no-db-setup`:

```bash
curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash -s -- --db-setup
```

ولاحقًا في أي وقت: `raad db setup` للعرض، و`raad db setup --yes` للتطبيق، و`raad db reset` للإزالة. لا يُعاد تشغيل قاعدة البيانات.

ثم يعرض **إضافات Apache وPHP الأساسية** الناقصة وسبب كل واحدة، ويسألك بالطريقة نفسها. `--ea-setup` يثبّتها بلا سؤال، و`--no-ea-setup` يتخطاها. ولاحقًا: `raad php essentials` للعرض، ومع `--yes` للتثبيت، ومع `--undo` لإزالة ما أضافه رعد وحده.

كل تغيير بعد ذلك (نمط Nginx، ضبط PHP، ضبط قاعدة البيانات، الحماية) يحدث فقط حين تضغط زره في الواجهة. كل تغيير يأخذ لقطة قبله ويمكن التراجع عنه من سجل التغييرات.

## الوضع الآمن على السيرفرات الجديدة

- **كشف التعارض:** إن وجد رعد Engintron أو Nginx الخاص بـ cPanel (ea-nginx) أو LiteSpeed Enterprise، يعطّل أنماط Nginx ويشرح السبب. أدوات PHP وقواعد البيانات والحماية تبقى متاحة.
- **الانتقال من Engintron أو ea-nginx:** `raad migrate` يعرض الخطة دون أي تغيير، و`raad migrate --yes` ينفّذها: نسخة احتياطية كاملة، ثم التبديل إلى رعد، ثم فحص كل الدومينات، وتراجع تلقائي إن فشل شيء. للعودة لاحقًا: `raad migrate --restore /opt/raad/backups/migrate-…`. الزر نفسه في WHM ← رعد ← الويب سيرفر.
- **سطر الأوامر:** `raad help` يعرض كل الأوامر (`status`، `purge`، `cache`، `migrate`، `db`، `php`، `wp`، `update`، `reinstall`، `uninstall`).
- **الأنماط التجريبية مخفية:** المدعوم رسميًا نمطان: «Nginx + Apache» و«Apache فقط». الأنماط الأربعة الأخرى مخفية ومرفوضة حتى تفعّل «إظهار الأنماط التجريبية» في صفحة الويب سيرفر.
- **PHP-FPM:** رعد لا يفعّل PHP-FPM لأي دومين من تلقاء نفسه، ولا يغيّر دومينًا عطّلته أنت.

## التحديث

من WHM ← رعد ← «البرامج والتحديثات»، أو `raad update` من SSH. يحفظ رعد نسخة من ملفاته أولًا، ويعيدها إن فشل التحديث. `raad update --rollback` يعود إلى النسخة السابقة، و`raad reinstall` يصلح ملفات رعد بلا مساس بإعداداتك. وأمر التثبيت نفسه يعمل أيضًا من أي إصدار. البيانات والإعدادات والسجلات تبقى كما هي. صفحة «الحالة» تخبرك حين يتوفر إصدار أحدث.

## الإزالة

```bash
bash /opt/raad/uninstall.sh --dry-run   # يعرض ما سيحدث فقط
bash /opt/raad/uninstall.sh             # يطلب التأكيد ثم يزيل
bash /opt/raad/uninstall.sh --purge     # + حذف ملفات الضبط التي كتبها رعد ومجلد /opt/raad
```

ترتيب الإزالة:

1. يعود Apache إلى المنفذين 80/443 ويتوقف Nginx، مع فحص كل الدومينات. **إن فشلت هذه الخطوة يتوقف كل شيء ولا يُحذف أي ملف.**
2. تُزال خدمات رعد ومحرك برق ومهام cron.
3. تُلغى الإضافة من WHM.
4. بدون `--purge` يُنقل `/opt/raad` إلى `/opt/raad.uninstalled-<وقت>` وتبقى ملفات الضبط (`zz-raad-*`) سارية. مع `--purge` تُحذف.

رعد لا يعيد تشغيل MySQL/MariaDB أثناء الإزالة. الإعداد الأصلي لقاعدة البيانات يسري عند إعادة تشغيلها التالية.

التغييرات داخل ملفات مشتركة (قواعد ModSecurity، disable_functions، pools PHP-FPM لكل دومين، wp-config.php) لا تُعكس تلقائيًا. استخدم «تراجع» من سجل التغييرات في رعد قبل الإزالة.

---

<a id="english"></a>

# Installing, updating and removing Raad

## Requirements

AlmaLinux, Rocky Linux or CloudLinux 8, 9 or 10 · cPanel/WHM 118+ · MariaDB or MySQL as installed by cPanel · root over SSH.

## Install

```bash
curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash
```

The installer downloads the package and its checksum and stops if the SHA-256 does not match. Raad then appears under WHM → Plugins.

Installing does **not** change how sites are served. It adds the WHM plugin, `/opt/raad`, the read-only `raad-monitor` service and two cron jobs (hourly tuning suggestions that are never auto-applied, and a daily file security scan). At the end, the installer shows a **first database setup** with its reasons and asks you. Answering no, or installing without a terminal, changes nothing. Add `--db-setup` to apply it without asking or `--no-db-setup` to skip it (`curl … | bash -s -- --db-setup`). Later: `raad db setup` shows it, `raad db setup --yes` applies it, `raad db reset` removes it. The database is never restarted. The installer then lists the missing **essential Apache modules and PHP extensions**, with a reason for each, and asks the same way (`--ea-setup` installs them without asking, `--no-ea-setup` skips; later: `raad php essentials`, with `--yes` to install or `--undo` to remove only what Raad added). Every other change happens only when you press its button, takes a snapshot first, and can be rolled back from the change log.

## Safe defaults on unknown servers

- If Engintron, cPanel's ea-nginx or LiteSpeed Enterprise is present, Nginx patterns are disabled with the reason shown. PHP, database and security tools stay available.
- Coming from Engintron or ea-nginx: `raad migrate` prints the plan and changes nothing; `raad migrate --yes` runs it (full backup, switch to Raad, check every domain, automatic rollback on failure). To go back later: `raad migrate --restore /opt/raad/backups/migrate-…`. The same button is in WHM → Raad → Web server.
- Command line: `raad help` lists every command (`status`, `purge`, `cache`, `migrate`, `db`, `php`, `wp`, `update`, `reinstall`, `uninstall`).
- Only "Nginx + Apache" and "Apache only" are supported. The four experimental patterns are hidden and refused until you turn on "Show experimental patterns".
- Raad never turns on PHP-FPM for a domain by itself.

## Update

Use WHM → Raad → Software and updates, or `raad update` over SSH. Raad saves a copy of its files first and restores it if the update fails. `raad update --rollback` returns to the previous version, and `raad reinstall` repairs Raad's files without touching your settings. Running the install command again also works from any version. Data, settings and logs are kept. The Status page tells you when a newer release exists.

## Uninstall

```bash
bash /opt/raad/uninstall.sh --dry-run   # show the plan only
bash /opt/raad/uninstall.sh             # ask, then remove
bash /opt/raad/uninstall.sh --purge     # also delete Raad's tuning files and /opt/raad
```

Apache goes back to ports 80/443 first, with every domain checked. If that step fails, nothing else is removed. Raad never restarts MySQL/MariaDB during removal. Changes inside shared files (ModSecurity rules, disable_functions, per-domain PHP-FPM pools, wp-config.php) are not reverted automatically; roll them back from Raad's change log before uninstalling.
