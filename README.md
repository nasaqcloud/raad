# ⚡ رعد · Raad

> أداة مجانية ومفتوحة المصدر لتسريع سيرفرات cPanel/WHM، من **[نسق Nasaq](https://nasaqcloud.com)**
> A free, open-source speed and health toolkit for cPanel/WHM servers, by **[Nasaq](https://nasaqcloud.com)**

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

[العربية](#العربية) · [English](#english)

```bash
curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash
```

---

<a id="العربية"></a>

## ما هو رعد؟

رعد إضافة WHM تضع Nginx أمام Apache تلقائيًا، وتفحص قاعدة البيانات وPHP والقرص والبريد والأمان، ثم تعرض كل تحسين بقيمته الآن وبعده وتنفّذه بزر واحد يمكن التراجع عنه. الواجهة بالعربية والإنجليزية.

صفحة المنتج: <https://nasaqcloud.com/raad/>

### المزايا

- **Nginx أمام Apache تلقائيًا:** إعداد لكل دومين وشهادة SSL، والدومينات الجديدة تعمل فورًا عبر Hooks في cPanel. Apache يبقى خلفه فتعمل ملفات `.htaccess`.
- **«حسّن كل شيء» بضغطة:** فحص للقراءة فقط يمر على النواة والقرص وقاعدة البيانات والويب سيرفر والكاش والتحصين وSSL. لكل تحسين القيمة الحالية والمقترحة والسبب والخطر وطريقة التراجع. ما يحتاج قرارك (مثل إعادة تشغيل MariaDB) يُعرض ولا يُنفَّذ.
- **فحص قاعدة البيانات بدل MySQLTuner:** درجة صحة من 100 (أداء، أمان، متانة)، 26 قاعدة مبنية على أرقام مقيسة، وإصلاح بضغطة: OPTIMIZE، تحويل MyISAM إلى InnoDB بعد نسخة احتياطية، حذف المستخدمين المجهولين.
- **الإعداد الأول لقاعدة البيانات:** قيم محسوبة من حجم بياناتك والذاكرة المتبقية، تُعرض بأسبابها وتُطبَّق بموافقتك بلا إعادة تشغيل (`raad db setup`). لا يُمَس إعداد ضبطته بنفسك.
- **متابعة تلقائية لقاعدة البيانات:** فحص يومي ينبّهك حين تتكرر المشكلة، أو يطبّق الآمن وحده إن اخترت ذلك، ويتراجع إن ساءت الأرقام (`raad db watch`).
- **تقرير ووردبريس وقواعد المواقع:** ما الذي يبطئ كل موقع، وكم استعلامًا يحتاج كل طلب، مع تنظيف اختياري بضغطة وطريق للتراجع (`raad db wp`، `raad db sample`).
- **إضافات Apache وPHP الأساسية:** لا تعرف ما المهم في EasyApache؟ يعرض رعد الناقص وسبب كل إضافة، ويثبّته بضغطة دون حذف شيء (`raad php essentials`).
- **كاش لكل دومين:** مدة من 5 ثوانٍ إلى 24 ساعة أو «بلا كاش»، ومسح دومين أو رابط واحد (`raad purge`).
- **إضافة ووردبريس «Raad Cache Helper»:** تمسح صفحة المقال أو المنتج من كاش Nginx عند النشر والتعديل وتغيّر المخزون. بلا شبكة ولا مفاتيح، ولا تمسح إلا دومينات صاحب الموقع.
- **الانتقال من Engintron أو ea-nginx:** `raad migrate` يعرض الخطة، و`raad migrate --yes` ينفّذها مع نسخة احتياطية كاملة وفحص كل الدومينات وتراجع تلقائي عند الفشل.
- **تبويب الصيانة:** انتهاء شهادات SSL وAutoSSL بضغطة، تحليل سجلات الوصول (IPs، 404/5xx، البوتات، تخمين wp-login)، طابور Exim، تنظيف قرص آمن، ضبط sysctl مع تراجع، ومحرر قواعد Nginx يمر عبر `nginx -t` قبل الحفظ.
- **PHP:** تشخيص لكل دومين مع OPcache وslowlog وبروفايلات ضبط. رعد لا يفعّل PHP-FPM لأي دومين من تلقاء نفسه.
- **الحماية والمراقبة:** ModSecurity، Fail2ban بفلاتر ووردبريس، حماية من البوتات وزواحف الذكاء الاصطناعي، ومراقبة حية مع تنبيهات بالبريد أو Telegram.
- **تراجع آمن:** لقطة قبل كل تعديل، وزر «تراجع» في سجل التغييرات لملفات الإعداد. يختبر الإعداد قبل تطبيقه، ويخبرك بما لا يعيده.
- **سطر أوامر:** `raad help` يعرض `status` و`doctor` و`purge` و`cache` و`migrate` و`db` و`php` و`wp` و`update` و`reinstall` و`uninstall`.

### المتطلبات

| المكوّن | المدعوم |
|---|---|
| نظام التشغيل | AlmaLinux أو Rocky Linux أو CloudLinux، الإصدارات 8 و9 و10 |
| لوحة التحكم | cPanel/WHM الإصدار 118 أو أحدث |
| قاعدة البيانات | MariaDB أو MySQL كما يثبّتهما cPanel |
| الصلاحيات | root عبر SSH |

### التثبيت

```bash
curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash
```

المثبّت ينزّل الحزمة وبصمتها ويتوقف إن لم تتطابق بصمة SHA-256. بعدها افتح **WHM ← Plugins ← Raad**.

تفضّل قراءة السكربت قبل تشغيله؟

```bash
curl -sSLO https://nasaqcloud.com/downloads/raad/raad.sh
less raad.sh
bash raad.sh
```

أو من المصدر:

```bash
git clone https://github.com/nasaqcloud/raad.git
cd raad
bash install.sh
```

**التثبيت لا يغيّر طريقة خدمة المواقع.** كل تغيير يحدث فقط حين تضغط زره في الواجهة.

التحديث: من صفحة «البرامج والتحديثات»، أو `raad update`، أو أمر التثبيت نفسه. يحفظ رعد نسخة من ملفاته قبل التحديث من الصفحة أو بـ `raad update`، و`raad update --rollback` يعود إليها. الإزالة:

```bash
raad uninstall --dry-run   # اعرض الخطة فقط
raad uninstall             # يعيد Apache إلى 80/443 أولًا ثم يزيل رعد
```

التفاصيل (الوضع الآمن، `--purge`، ما لا يُعكس تلقائيًا) في [INSTALL.md](INSTALL.md).

### أنماط الويب سيرفر

المدعوم رسميًا نمطان: **Nginx + Apache** و**Apache فقط**. توجد أنماط تجريبية مخفية ومرفوضة افتراضيًا، ولا تظهر إلا إن فعّلت «إظهار الأنماط التجريبية».

إن وجد رعد Engintron أو ea-nginx أو LiteSpeed Enterprise، يعطّل أنماط Nginx ويشرح السبب، وتبقى بقية الأدوات متاحة.

### البنية

```
raad/
├── whm-plugin/          إضافة WHM ونقطة الدخول
├── dashboard/
│   ├── backend/         PHP REST API
│   └── frontend/        Vanilla JS + Chart.js (عربي/إنجليزي)
├── engine/              Python: توصيات الضبط والتنبيهات
├── modules/             Bash: الويب سيرفر، PHP، الكاش، قواعد البيانات، الصيانة، الانتقال، الحماية
├── bin/raad             أمر سطر الأوامر
├── wordpress/           إضافة Raad Cache Helper
├── templates/           قوالب nginx/apache/php
├── lang/                الترجمة الإنجليزية
└── tests/               الفحوص الآلية
```

### الأمان

- كل أمر Bash من الواجهة يمر عبر قائمة بيضاء صارمة و`escapeshellarg()`.
- الدخول بجلسة WHM، أو Bearer Token يُقارن بـ `hash_equals()`.
- لقطة قبل كل تعديل وتراجع تلقائي عند الفشل.
- للإبلاغ عن ثغرة: [SECURITY.md](SECURITY.md).

### الاختبارات

```bash
LC_ALL=C.UTF-8 bash tests/test_modules.sh   # أكثر من 2,100 فحص: bash/php/js/python، shellcheck، المولّدات، الانتقال، الإزالة
python3 tools/i18n.py check                 # كل نص في الواجهة مترجم
bash tests/webserver/run.sh                 # اختبارات Nginx حقيقية في Docker (محليًا)
```

الفحوص تعمل تلقائيًا على كل Pull Request عبر GitHub Actions.

### المساهمة

نرحّب بالبلاغات وطلبات الدمج. افتح Issue قبل أي تغيير كبير، وشغّل `tests/test_modules.sh` قبل إرسال PR.

### الترخيص

MIT · © 2026 [نسق Nasaq](https://nasaqcloud.com). انظر [LICENSE](LICENSE). سجل الإصدارات: [CHANGELOG.md](CHANGELOG.md).

---

<a id="english"></a>

## What is Raad?

Raad is a WHM plugin that puts Nginx in front of Apache automatically, checks your database, PHP, disk, mail and security, then shows every improvement with its before and after value and applies it with one button you can undo. The dashboard is in Arabic and English.

Product page: <https://nasaqcloud.com/raad/>

### Features

- **Nginx in front of Apache, automatically:** config for every domain and SSL certificate, and new domains are served right away through cPanel hooks. Apache stays behind it, so `.htaccess` keeps working.
- **Optimize everything in one click:** a read-only scan of the kernel, disk, database, web server, cache, hardening and SSL. Each item shows the current and proposed value, the reason, the risk and how to undo it. Anything that needs your call (such as a MariaDB restart) is shown, never run for you.
- **Database audit that replaces MySQLTuner:** a health score out of 100 (performance, security, resilience), 26 rules based on measured numbers, and one-click fixes: OPTIMIZE, MyISAM to InnoDB after a backup, removing anonymous users.
- **First database setup:** values worked out from your data size and the memory left, shown with their reasons and applied without a restart once you agree (`raad db setup`). Settings you chose yourself are not touched.
- **Automatic database follow-up:** a daily check that alerts you when a problem repeats. If you choose, it applies safe changes on its own and undoes them if the numbers get worse (`raad db watch`).
- **WordPress and site database report:** what slows each site down and how many queries each request needs, with optional one-click cleanup that you can undo (`raad db wp`, `raad db sample`).
- **Essential Apache and PHP extensions:** not sure what matters in EasyApache? Raad shows what is missing and why, and installs it in one click without removing anything (`raad php essentials`).
- **Per-domain cache:** 5 seconds to 24 hours, or no cache, and purge a whole domain or one URL (`raad purge`).
- **"Raad Cache Helper" WordPress plugin:** purges a post or product page from the Nginx cache on publish, edit and stock change. No network calls and no keys, and it only purges the site owner's own domains.
- **Migrate from Engintron or ea-nginx:** `raad migrate` prints the plan, `raad migrate --yes` runs it with a full backup, a check of every domain and automatic rollback on failure.
- **Maintenance tab:** SSL expiry and one-click AutoSSL, access-log analysis (IPs, 404/5xx, bots, wp-login guessing), the Exim queue, safe disk cleanup, sysctl tuning with undo, and a Nginx rules editor that runs `nginx -t` before saving.
- **PHP:** per-domain diagnostics with OPcache and slowlog, and tuning profiles. Raad never turns on PHP-FPM for a domain by itself.
- **Security and monitoring:** ModSecurity, Fail2ban with WordPress filters, bad-bot and AI-crawler protection, and live monitoring with email or Telegram alerts.
- **Safe undo:** a snapshot before every change, and an Undo button in the change log for configuration files. It tests the configuration before applying it and tells you what it does not revert.
- **Command line:** `raad help` lists `status`, `doctor`, `purge`, `cache`, `migrate`, `db`, `php`, `wp`, `update`, `reinstall` and `uninstall`.

### Requirements

| Component | Supported |
|---|---|
| Operating system | AlmaLinux, Rocky Linux or CloudLinux 8, 9 or 10 |
| Control panel | cPanel/WHM 118 or newer |
| Database | MariaDB or MySQL as installed by cPanel |
| Access | root over SSH |

### Install

```bash
curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash
```

The installer downloads the package and its checksum, and stops if the SHA-256 does not match. Then open **WHM → Plugins → Raad**.

Prefer to read the script first?

```bash
curl -sSLO https://nasaqcloud.com/downloads/raad/raad.sh
less raad.sh
bash raad.sh
```

Or from source:

```bash
git clone https://github.com/nasaqcloud/raad.git
cd raad
bash install.sh
```

**Installing does not change how your sites are served.** Every change happens only when you press its button.

Update from the Software and updates page, with `raad update`, or by running the install command again. Raad saves a copy of its files before an update from the page or with `raad update`, and `raad update --rollback` returns to it. Uninstall:

```bash
raad uninstall --dry-run   # show the plan only
raad uninstall             # moves Apache back to 80/443 first, then removes Raad
```

Details (safe defaults, `--purge`, what is not reverted automatically) are in [INSTALL.md](INSTALL.md#english).

### Web server patterns

Two patterns are supported: **Nginx + Apache** and **Apache only**. Experimental patterns are hidden and refused by default until you turn on "Show experimental patterns".

If Raad finds Engintron, ea-nginx or LiteSpeed Enterprise, it disables its Nginx patterns and explains why. Every other tool stays available.

### Layout

```
raad/
├── whm-plugin/          WHM plugin and entry point
├── dashboard/
│   ├── backend/         PHP REST API
│   └── frontend/        Vanilla JS + Chart.js (Arabic/English)
├── engine/              Python: tuning suggestions and alerts
├── modules/             Bash: web server, PHP, cache, database, maintenance, migration, security
├── bin/raad             command-line tool
├── wordpress/           Raad Cache Helper plugin
├── templates/           nginx/apache/php templates
├── lang/                English translation
└── tests/               automated checks
```

### Security

- Every shell command from the dashboard goes through a strict allowlist and `escapeshellarg()`.
- Access is by WHM session, or a Bearer token compared with `hash_equals()`.
- A snapshot before every change, and automatic rollback on failure.
- To report a vulnerability: [SECURITY.md](SECURITY.md).

### Tests

```bash
LC_ALL=C.UTF-8 bash tests/test_modules.sh   # 2,100+ checks: bash/php/js/python, shellcheck, generators, migration, uninstall
python3 tools/i18n.py check                 # every UI string is translated
bash tests/webserver/run.sh                 # real Nginx tests in Docker (local)
```

The checks run on every pull request through GitHub Actions.

### Contributing

Issues and pull requests are welcome. Please open an issue before a large change, and run `tests/test_modules.sh` before sending a PR.

### License

MIT · © 2026 [Nasaq](https://nasaqcloud.com). See [LICENSE](LICENSE). Release notes: [CHANGELOG.md](CHANGELOG.md).
