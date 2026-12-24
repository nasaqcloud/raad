<?php

declare(strict_types=1);

namespace Raad\Services;

use Throwable;

/**
 * OpcacheProbe — قياس OPcache الحقيقي لكل إصدار PHP (إجراء صريح من المستخدم فقط).
 *
 * لماذا هذا الملف موجود أصلاً؟
 *   حالة OPcache تعيش داخل عمليات PHP-FPM نفسها: CLI لها OPcache منفصل، وصفحة حالة FPM
 *   (pm.status_path) لا تكشفها. الطريق الوحيد لرؤية hit rate/الذاكرة/إعادة التشغيل الحقيقية
 *   هو تنفيذ سكربت PHP صغير *عبر socket الـ pool* بـ FastCGI. بلا ذلك نحن نخمّن من الإعداد،
 *   وقاعدة هذا المشروع: نقيس قبل أن ننصح.
 *
 * ── الخطر، صراحةً ───────────────────────────────────────────────────────────
 * cPanel يكتب في كل ملف pool:  php_admin_value[doc_root] = "/home/<user>/public_html"
 * ومع ضبط doc_root يرفض PHP-FPM تشغيل أي سكربت خارجه (يبني المسار من doc_root + SCRIPT_NAME).
 * لذلك لا مفرّ: ملف الفحص يجب أن يوضع **داخل مجلد الموقع** — أي أنه قابل للوصول من الويب
 * للحظات. التخفيف:
 *   - اسم عشوائي لا يُخمَّن:  .raad-opcache-<32 hex>.php  (128 بت)
 *   - يُنشأ ويُحذف **بهوية مستخدم الـ pool** (runuser) لا بـ root: المجلد ملك المستخدم، فأي
 *     عملية لـ root فيه بالمسار (chown/chmod/unlink) قد تقع على ملف غير ملفنا. بهويته لا
 *     يتجاوز أثرها ما يملكه أصلًا. الملف 0600 من لحظة إنشائه.
 *   - يُحذف في finally خلال أجزاء من الثانية، وبعد أي خطأ أو مهلة أو استجابة معطوبة،
 *     والنتيجة تحمل probe_file_removed؛ إن بقي الملف نصرخ بذلك في النتيجة وفي notes
 *   - محتواه غرض واحد فقط: opcache_get_status(false) + مجموعة توجيهات + PHP_VERSION.
 *     لا يقرأ بيانات الطلب، لا superglobals، لا سرد ملفات، ولا include لأي شيء.
 *   - opcache_get_status(**false**) عمداً: true تعيد قائمة كل السكربتات المخزَّنة
 *     (قد تكون ضخمة وتكشف مسارات كل ملف على الموقع).
 * ومع كل ذلك: خلال تلك النافذة يستطيع من يخمّن الاسم (128 بت) أن يطلبه عبر الويب.
 * لا نخفي هذا — الواجهة تقوله للمستخدم قبل الضغط.
 *
 * ── لا يُستدعى تلقائياً أبداً ────────────────────────────────────────────────
 * PhpDiagnostics لا يستدعي هذا الصنف إطلاقاً: يقرأ الكاش المكتوب هنا فقط. القياس يحدث
 * حصراً من POST /api/php/opcache/measure ويُسجَّل في change_log.
 *
 * ── لكل إصدار، لا لكل دومين ─────────────────────────────────────────────────
 * OPcache قطعة ذاكرة مشتركة واحدة لكل master من php-fpm (أي لكل ea-phpNN)، فنفحص pool
 * واحداً ممثّلاً عن الإصدار — ونفضّل pool له عمليات حيّة حتى لا نولّد عملية في pool ondemand
 * نائم. النتيجة تقول أي دومين استُخدم.
 */
final class OpcacheProbe
{
    /** مهلة نداء FastCGI (ثوانٍ) */
    public const TIMEOUT = 2.0;
    /** سقف حجم الاستجابة (بايت) — opcache_get_status(false) لا يتجاوز بضعة كيلوبايت */
    public const MAX_RESPONSE = 65536;
    /** نمط اسم ملف الفحص — الاختبارات تتحقق منه */
    public const NAME_RE = '/^\.raad-opcache-[0-9a-f]{32}\.php$/';
    public const NAME_PREFIX = '.raad-opcache-';

    /** كاش «مقيس حديثاً» يُعدّ صالحاً للعرض (ثوانٍ) — أقدم منه يُعرض مع عمره */
    public const CACHE_MAX_AGE = 86400;

    /** نسبة الملفات المخزَّنة من max_accelerated_files التي تُعدّ «امتلأ» */
    public const FILES_FULL_PCT    = 90.0;
    /** نسبة الذاكرة المهدورة التي تُعدّ عالية */
    public const WASTED_HIGH_PCT   = 25.0;
    /** نسبة interned strings التي تُعدّ ممتلئة */
    public const INTERNED_FULL_PCT = 90.0;
    /** ذاكرة حرّة أقل من هذه النسبة = الذاكرة هي المُقيِّد */
    public const MEMORY_LOW_PCT    = 5.0;
    /** أعيد تشغيل الكاش خلال هذه الثواني → الأرقام باردة ولا تمثّل الوضع */
    public const RESTART_FRESH_S   = 300;

    // ── حدود «الكاش بارد»: الأرقام موجودة لكنها لا تعني شيئاً ────────────────
    /** مجموع hits+misses تحته نعتبر العملية لم تخدم طلباً حقيقياً بعد */
    public const COLD_MIN_REQUESTS = 50;
    /** عمر العملية (ثانية) تحته نعتبر الكاش لم يسخن بعد */
    public const COLD_FRESH_UPTIME_S = 60;

    /** التوجيهات التي ننقلها من opcache_get_configuration()['directives'] — لا أكثر */
    public const DIRECTIVES = [
        'opcache.enable', 'opcache.enable_cli', 'opcache.memory_consumption', 'opcache.max_accelerated_files',
        'opcache.interned_strings_buffer', 'opcache.validate_timestamps', 'opcache.revalidate_freq',
        'opcache.max_wasted_percentage', 'opcache.save_comments', 'opcache.file_cache',
        'opcache.jit', 'opcache.jit_buffer_size',
    ];

    private string $root;
    /** realpath للبادئة (الاختبارات) — المقارنة مع /home يجب أن تتم بعد حلّ الوصلات */
    private string $rootReal;
    private int $now;
    private float $timeout;
    /** @var callable|null callable(string $listen): string */
    private $fpmSocket;
    /** @var callable|null callable(string $user, string $script, string $path, string $stdin): int */
    private $asUser;
    /** اسم ملف الفحص ثابتاً — **للاختبارات فقط** (لاختبار رفض اسم موجود مسبقاً) */
    private ?string $fixedName;
    /** @var string[] */
    private array $notes = [];

    /**
     * @param array<string, mixed> $opts
     *   root        بادئة لكل المسارات المطلقة ('' في الإنتاج، شجرة fixture في الاختبارات)
     *   now         وقت ثابت (للاختبارات)
     *   timeout     مهلة نداء FastCGI
     *   fpm_socket  callable(string $listen): string — مسار الاتصال الفعلي (الاختبارات: socket وهمي)
     *   as_user     callable(user, script, path, stdin): int — بديل runuser (اختبارات فقط)
     *   probe_name  اسم ملف الفحص ثابتاً (اختبارات فقط)
     */
    public function __construct(array $opts = [])
    {
        $this->root      = rtrim((string) ($opts['root'] ?? ''), '/');
        $rr              = $this->root === '' ? '' : (string) (@realpath($this->root) ?: $this->root);
        $this->rootReal  = rtrim($rr, '/');
        $this->now       = (int) ($opts['now'] ?? time());
        $this->timeout   = max(0.2, (float) ($opts['timeout'] ?? self::TIMEOUT));
        $this->fpmSocket = isset($opts['fpm_socket']) && is_callable($opts['fpm_socket']) ? $opts['fpm_socket'] : null;
        $this->asUser    = isset($opts['as_user']) && is_callable($opts['as_user']) ? $opts['as_user'] : null;
        $n = isset($opts['probe_name']) ? (string) $opts['probe_name'] : '';
        $this->fixedName = preg_match(self::NAME_RE, $n) === 1 ? $n : null;
    }

    /** @return string[] */
    public function notes(): array
    {
        return $this->notes;
    }

    private function note(string $n): void
    {
        if (!in_array($n, $this->notes, true)) {
            $this->notes[] = $n;
        }
    }

    // ── اختيار الـ pool الممثّل للإصدار ───────────────────────────────────────

    /**
     * أفضل دومين لفحص إصدار: pool له socket، ويفضَّل ما له عمليات حيّة (لا نوقظ ondemand نائماً).
     * الترتيب: عمليات حيّة (تنازلياً) ثم اسم الدومين (ثبات النتيجة).
     *
     * @param array<string, mixed> $diag نتيجة PhpDiagnostics::get()
     * @return array<string, mixed>|null صف الدومين
     */
    public static function pickPool(array $diag, string $version): ?array
    {
        $cand = [];
        foreach (is_array($diag['domains'] ?? null) ? $diag['domains'] : [] as $d) {
            if (!is_array($d) || ($d['php_version'] ?? null) !== $version || !is_array($d['pool'] ?? null)) {
                continue;
            }
            if (!is_string($d['pool']['listen'] ?? null) || $d['pool']['listen'] === '') {
                continue;
            }
            $cand[] = $d;
        }
        if ($cand === []) {
            return null;
        }
        usort($cand, static fn (array $a, array $b): int =>
            [(int) ($b['live']['procs'] ?? 0), (string) $a['domain']] <=> [(int) ($a['live']['procs'] ?? 0), (string) $b['domain']]);
        return $cand[0];
    }

    /**
     * دومينات هذا الإصدار التي عُطِّل PHP-FPM لها (ملف .conf.save) — من صفوف التشخيص.
     *
     * @param array<string, mixed> $diag
     * @return array<int, string>
     */
    public static function savedPoolDomains(array $diag, string $version): array
    {
        $out = [];
        foreach (is_array($diag['domains'] ?? null) ? $diag['domains'] : [] as $d) {
            if (is_array($d) && ($d['fpm_disabled'] ?? false) === true && ($d['php_version'] ?? null) === $version) {
                $out[] = (string) ($d['domain'] ?? '');
            }
        }
        sort($out);
        return $out;
    }

    // ── تحصين مجلد الموقع (نفس شروط nginx_sync.php::safe_docroot) ────────────

    /**
     * مجلد يصلح لوضع ملف فحص فيه: مطلق، تحت /home، بلا .. أو . كمقطع، بلا محارف غريبة،
     * والمسار الحقيقي (realpath) لا يخرج من /home.
     *
     * @return array{0: ?string, 1: string} [المجلد المقبول أو null, سبب الرفض]
     */
    public function safeDocroot(?string $path): array
    {
        $raw = $path === null ? '' : trim($path);
        if ($raw === '') {
            return [null, Lang::t('لا مجلد مستندات للدومين')];
        }
        $clean = rtrim($raw, '/');
        // /home و/home2 و/home3... (cPanel يوزّع الحسابات على أكثر من قرص)
        if (!preg_match('#^/home[0-9]*/#', $clean)) {
            return [null, Lang::t('المجلد ليس تحت /home: {0}', $raw)];
        }
        if (!preg_match('#^/home[0-9]*/[A-Za-z0-9._ -]+(?:/[A-Za-z0-9._ -]+)*$#', $clean)) {
            return [null, Lang::t('المجلد فيه محارف غير مقبولة: {0}', $raw)];
        }
        foreach (explode('/', $clean) as $seg) {
            if ($seg === '.' || $seg === '..') {
                return [null, Lang::t('المجلد فيه مقطع . أو ..: {0}', $raw)];
            }
        }
        $abs  = $this->root . $clean;
        $real = @realpath($abs);
        if ($real === false || !@is_dir($real)) {
            return [null, Lang::t('المجلد غير موجود: {0}', $clean)];
        }
        // مع بادئة الاختبارات: الحد هو <root>/home/ — وفي الإنتاج (root = '') هو /home/
        $under = substr(rtrim($real, '/') . '/', strlen($this->rootReal));
        if (!str_starts_with(rtrim($real, '/') . '/', $this->rootReal . '/') || !preg_match('#^/home[0-9]*/#', $under)) {
            return [null, Lang::t('وصلة رمزية تخرج من /home: {0} ← {1}', $clean, substr($real, strlen($this->root)))];
        }
        return [$clean, ''];
    }

    // ── القياس ───────────────────────────────────────────────────────────────

    /**
     * يفحص إصداراً واحداً. لا يرمي أبداً — أي عطب → ok=false + error عربي.
     *
     * @param array<string, mixed> $diag نتيجة PhpDiagnostics::get()
     * @return array<string, mixed>
     */
    public function measure(array $diag, string $version): array
    {
        $out = self::emptyResult($version, $this->now);

        if (!preg_match('/^ea-php\d{2,3}$/', $version)) {
            $out['error'] = Lang::t('إصدار غير معروف: {0}', $version);
            return $out;
        }
        $row = self::pickPool($diag, $version);
        if ($row === null) {
            // فرق جوهري: «لا مجموعة إطلاقاً» مقابل «مجموعة مُعطَّلة عن قصد». الثانية
            // تعني أن كل ميزة ضبط لكل دومين معطّلة، والمستخدم يحتاج أن يعرف أين يُعيد
            // التفعيل — لا أن يقرأ نفياً صحيحاً حرفياً وعديم الفائدة.
            $saved = self::savedPoolDomains($diag, $version);
            $out['fpm_disabled'] = $saved !== [];
            $out['error'] = $saved !== []
                ? Lang::t(PhpDiagnostics::FPM_SAVED_MSG) . ' (' . implode(Lang::t('، '), array_slice($saved, 0, 3)) . ')'
                : Lang::t('لا يوجد أي pool من PHP-FPM لهذا الإصدار — لا شيء نفحصه');
            return $out;
        }
        $out['domain']  = (string) $row['domain'];
        $out['pool']    = (string) ($row['pool']['name'] ?? '');
        $out['procs']   = (int) ($row['live']['procs'] ?? 0);
        $out['spawned'] = $out['procs'] === 0;   // pool ondemand نائم: الفحص سيولّد عملية

        $conf = $this->poolRestrictions((string) ($row['pool']['conf'] ?? ''));
        foreach ($conf['notes'] as $n) {
            $this->note($n);
        }
        if ($conf['blocked'] !== null) {
            $out['error'] = $conf['blocked'];
            return $out;
        }

        // ملف الفحص يوضع في doc_root الخاص بالـ pool إن وُجد (FPM يبني المسار منه + SCRIPT_NAME)،
        // وإلا في مجلد مستندات الدومين.
        $wanted = $conf['doc_root'] ?? (is_string($row['docroot'] ?? null) ? $row['docroot'] : null);
        [$docroot, $why] = $this->safeDocroot($wanted);
        if ($docroot === null) {
            $out['error'] = Lang::t('مجلد غير صالح لوضع ملف الفحص — {0}', $why);
            return $out;
        }
        if ($conf['open_basedir'] !== null && !self::withinOpenBasedir($docroot, $conf['open_basedir'])) {
            $out['error'] = Lang::t('open_basedir في ملف الـ pool لا يسمح بـ {0} — لا يمكن الفحص', $docroot);
            return $out;
        }
        $out['docroot'] = $docroot;

        // الاسم أولاً: أي تصادم (مهما كان مستحيلاً بـ 128 بت) يُلغي الفحص — لا نكتب فوق ملف أحد
        $name  = $this->fixedName ?? (self::NAME_PREFIX . bin2hex(random_bytes(16)) . '.php');
        $abs   = $this->root . $docroot . '/' . $name;
        $nonce = bin2hex(random_bytes(8));
        $out['probe_name'] = $name;
        clearstatcache(true, $abs);
        if (@lstat($abs) !== false) {
            $out['error'] = Lang::t('ملف بنفس اسم الفحص موجود مسبقاً — أُلغي الفحص');
            return $out;
        }

        $listen = (string) ($row['pool']['listen'] ?? '');
        $sock   = $this->fpmSocket !== null ? (string) ($this->fpmSocket)($listen) : $this->root . $listen;
        clearstatcache(true, $sock);
        if (!@file_exists($sock) || @filetype($sock) !== 'socket') {
            $out['error'] = Lang::t('socket الـ pool غير موجود: {0}', $listen);
            return $out;
        }

        $user = $conf['user'] ?? (is_string($row['user'] ?? null) ? $row['user'] : null);
        if (!is_string($user) || !self::validSiteUser($user)) {
            // بلا هوية صاحب الموقع لا فحص: الرجوع إلى root هو الخطأ الذي نتجنبه
            $out['error'] = Lang::t('تعذّر تحديد مستخدم الموقع — لا يمكن الفحص');
            return $out;
        }
        if (!$this->writeProbe($abs, $nonce, $user, $out)) {
            return $out;
        }

        try {
            $res = FastCgiClient::request($sock, [
                'SCRIPT_FILENAME'   => $docroot . '/' . $name,
                'SCRIPT_NAME'       => '/' . $name,
                'DOCUMENT_ROOT'     => $docroot,
                'REQUEST_URI'       => '/' . $name,
                'REQUEST_METHOD'    => 'GET',
                'QUERY_STRING'      => '',
                'CONTENT_LENGTH'    => '0',
                'SERVER_PROTOCOL'   => 'HTTP/1.1',
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'SERVER_SOFTWARE'   => 'raad-opcache-probe',
                'REMOTE_ADDR'       => '127.0.0.1',
                'SERVER_NAME'       => (string) $row['domain'],
            ], $this->timeout, self::MAX_RESPONSE);
        } catch (Throwable $e) {
            $res = ['ok' => false, 'error' => Lang::t('استثناء: {0}', $e->getMessage()), 'body' => '', 'stderr' => ''];
        } finally {
            // الحذف الفوري — في كل المسارات: نجاح، خطأ، مهلة، استثناء
            $out['probe_file_removed'] = $this->removeProbe($abs, $user);
        }

        if (!$out['probe_file_removed']) {
            $this->note(Lang::t('⚠ تعذّر حذف ملف الفحص {0}/{1} — احذفه يدوياً فوراً', $docroot, $name));
            $out['error'] = Lang::t('⚠ بقي ملف الفحص على القرص: {0}/{1} — احذفه فوراً', $docroot, $name);
            return $out;
        }

        if (!$res['ok']) {
            $out['error'] = 'FastCGI: ' . (string) ($res['error'] ?? Lang::t('خطأ غير معروف'));
            if (($res['stderr'] ?? '') !== '') {
                $this->note(Lang::t('{0}: stderr من PHP-FPM أثناء الفحص — {1}', $version, self::clip((string) $res['stderr'])));
            }
            return $out;
        }

        $j = json_decode((string) $res['body'], true);
        if (!is_array($j) || ($j['raad'] ?? null) !== $nonce) {
            $out['error'] = Lang::t('استجابة غير متوقعة من PHP-FPM (ليست مخرجات ملف الفحص)');
            return $out;
        }

        $d = self::derive($j, $this->now);
        foreach ($d['notes'] as $n) {
            $this->note("{$version}: {$n}");
        }
        unset($d['notes']);
        $out = array_merge($out, $d);
        // المسار الرابع للبرود: الـ pool كان نائماً (procs = 0) فولّد الفحص نفسه عملية
        // جديدة. OPcache الخاص بها فارغ بحكم اللزوم، ومهما قالت الأرقام فهي عن عملية
        // خلقها الفحص لا عن الموقع تحت زيارات فعلية. «disabled» يبقى — فهو حقيقة عن
        // الإعداد لا عن الأرقام.
        if ($out['spawned'] === true
            && in_array($d['verdict'], ['restarts', 'interned_full', 'wasted_high', 'healthy'], true)) {
            $out['verdict'] = 'cold';
        }
        $out['ok']    = $d['verdict'] !== null;
        $out['error'] = $out['ok'] ? null : Lang::t('تعذّر تفسير مخرجات opcache_get_status');
        return $out;
    }

    /**
     * كتابة ملف الفحص بهوية صاحب الموقع: إنشاء حصري (noclobber = O_EXCL) بـ 0600 من البداية.
     * المالك صحيح من لحظة الإنشاء، فلا chown ولا chmod بعده.
     *
     * @param array<string, mixed> $out
     */
    private function writeProbe(string $abs, string $nonce, string $user, array &$out): bool
    {
        $code = $this->runAs($user, 'umask 077; set -C; cat > "$1"', $abs, self::probeSource($nonce));
        if ($code !== 0) {
            $out['error'] = Lang::t('تعذّر إنشاء ملف الفحص في مجلد الموقع (صلاحيات؟)');
            // كتابة ناقصة (حصة القرص ممتلئة) قد تترك ملفًا
            $out['probe_file_removed'] = $this->removeProbe($abs, $user);
            return false;
        }
        clearstatcache(true, $abs);
        $st = @lstat($abs);
        $out['probe_mode'] = $st === false ? null : ($st['mode'] & 0777);
        return true;
    }

    /** يحذف ملف الفحص بهوية صاحب الموقع. true = لم يبقَ شيء بهذا الاسم. */
    private function removeProbe(string $abs, string $user): bool
    {
        $this->runAs($user, 'rm -f -- "$1"', $abs, '');
        clearstatcache(true, $abs);
        return @lstat($abs) === false;
    }

    /** حساب موقع عادي — لا root ولا nobody ولا صيغة غير متوقعة */
    public static function validSiteUser(string $user): bool
    {
        return preg_match('/^[a-z0-9_][a-z0-9_.-]{0,31}$/iD', $user) === 1
            && !in_array(strtolower($user), ['root', 'nobody'], true);
    }

    /**
     * ينفّذ سكربت sh ثابتًا على مسار واحد ($1) بهوية المستخدم. رمز الخروج؛ غير الصفر = فشل.
     * السكربت نفسه يرفض العمل بـ uid 0، فلا طريق إلى الكتابة بـ root ولو تغيّر ما حوله.
     */
    private function runAs(string $user, string $script, string $path, string $stdin): int
    {
        if ($this->asUser !== null) {
            return (int) ($this->asUser)($user, $script, $path, $stdin);
        }
        $cmd = ['/bin/sh', '-c', '[ "$(id -u)" != 0 ] || exit 97; ' . $script, 'sh', $path];
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            $cmd = ['runuser', '-u', $user, '--', ...$cmd];
        }
        $p = @proc_open(['timeout', '10', ...$cmd], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, '/');
        if (!is_resource($p)) {
            return 127;
        }
        $n = $stdin === '' ? 0 : @fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $code = proc_close($p);
        return $n === strlen($stdin) ? $code : ($code ?: 1);
    }

    /**
     * مصدر سكربت الفحص. غرض واحد: يطبع JSON من opcache_get_status(false) ومجموعة توجيهات
     * وPHP_VERSION، ولا شيء غير ذلك — لا $_GET/$_POST/$_SERVER، لا قراءة ملفات، لا include.
     * الـ nonce يُعاد كما هو لنتأكد أن ما قرأناه مخرجات ملفنا لا صفحة أخرى.
     */
    public static function probeSource(string $nonce): string
    {
        $keys = var_export(self::DIRECTIVES, true);
        return <<<PHP
<?php
// ملف فحص مؤقت أنشأه رعد (Raad) ويحذفه خلال أجزاء من الثانية. إن وجدته باقياً فاحذفه.
\$s = function_exists('opcache_get_status') ? @opcache_get_status(false) : null;
\$c = function_exists('opcache_get_configuration') ? @opcache_get_configuration() : null;
\$dir = (is_array(\$c) && isset(\$c['directives']) && is_array(\$c['directives'])) ? \$c['directives'] : [];
\$out = [];
foreach ({$keys} as \$k) { if (array_key_exists(\$k, \$dir)) { \$out[\$k] = \$dir[\$k]; } }
header('Content-Type: application/json');
header('X-Robots-Tag: noindex, nofollow');
echo json_encode([
    'raad'        => '{$nonce}',
    'php_version' => PHP_VERSION,
    'status'      => is_array(\$s) ? \$s : false,
    'directives'  => \$out,
], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

PHP;
    }

    // ── قيود ملف الـ pool التي قد تمنع الفحص ─────────────────────────────────

    /**
     * يقرأ ملف الـ pool مباشرة (لا عبر POOL_KEYS) لأن ما يهمّنا هنا قيود لا يعرضها التشخيص:
     * doc_root وopen_basedir وsecurity.limit_extensions وdisable_functions.
     *
     * @return array{user: ?string, doc_root: ?string, open_basedir: ?string, blocked: ?string, notes: string[]}
     */
    public function poolRestrictions(string $confPath): array
    {
        $out = ['user' => null, 'doc_root' => null, 'open_basedir' => null, 'blocked' => null, 'notes' => []];
        if ($confPath === '' || !preg_match('~^/opt/cpanel/ea-php\d{2,3}/root/etc/php-fpm\.d/[^/]+\.conf$~', $confPath)) {
            $out['notes'][] = Lang::t('مسار ملف الـ pool غير متوقع — تُخطّى قراءة قيوده');
            return $out;
        }
        $abs = $this->root . $confPath;
        $raw = @is_file($abs) ? @file_get_contents($abs, false, null, 0, 262144) : false;
        if (!is_string($raw)) {
            $out['notes'][] = Lang::t('تعذّرت قراءة ملف الـ pool — تُخطّى قراءة قيوده');
            return $out;
        }
        $v = PhpDiagnostics::parsePoolConf($raw)['values'];

        $u = $v['user'] ?? null;
        $out['user'] = is_string($u) && $u !== '' ? $u : null;

        $dr = $v['php_admin_value[doc_root]'] ?? $v['php_value[doc_root]'] ?? null;
        $out['doc_root'] = is_string($dr) && $dr !== '' ? rtrim($dr, '/') : null;

        $ob = $v['php_admin_value[open_basedir]'] ?? $v['php_value[open_basedir]'] ?? null;
        $out['open_basedir'] = is_string($ob) && $ob !== '' ? $ob : null;

        // security.limit_extensions: قائمة الامتدادات التي يقبل FPM تنفيذها. الافتراضي يشمل .php
        $le = $v['security.limit_extensions'] ?? null;
        if (is_string($le)) {
            $exts = preg_split('/\s+/', trim($le)) ?: [];
            if ($le !== '' && !in_array('.php', $exts, true)) {
                $out['blocked'] = Lang::t('security.limit_extensions في ملف الـ pool لا يسمح بـ .php — لا يمكن الفحص');
                return $out;
            }
        }

        $df = $v['php_admin_value[disable_functions]'] ?? $v['php_value[disable_functions]'] ?? null;
        if (is_string($df)) {
            $fns = array_map('trim', explode(',', strtolower($df)));
            if (in_array('opcache_get_status', $fns, true)) {
                $out['blocked'] = Lang::t('disable_functions يعطّل opcache_get_status في هذا الـ pool — لا يمكن الفحص');
                return $out;
            }
        }
        return $out;
    }

    /** هل المجلد داخل أحد مسارات open_basedir؟ */
    public static function withinOpenBasedir(string $dir, string $openBasedir): bool
    {
        foreach (explode(PATH_SEPARATOR, $openBasedir) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $p = rtrim($p, '/');
            if ($p === '' || $dir === $p || str_starts_with($dir . '/', $p . '/')) {
                return true;
            }
        }
        return false;
    }

    // ── الاشتقاق والحكم ──────────────────────────────────────────────────────

    /**
     * يحوّل مخرجات opcache_get_status(false) إلى أرقام مفهومة + verdict.
     * كل مفتاح غائب → null (أمان مفاتيح غائبة كما في تشخيص MariaDB) وملاحظة، بلا استثناء.
     *
     * verdict بالترتيب (أول ما ينطبق):
     *   disabled      — OPcache غير مفعّل داخل عمليات FPM
     *   memory_full   — oom_restarts > 0 (أُعيد تشغيل الكاش لأن ذاكرته نفدت) أو الحرّ < 5%
     *   files_full    — cache_full، أو hash_restarts > 0، أو المخزَّن ≥ 90% من max_accelerated_files
     *   cold          — الأرقام لا تمثّل الموقع: عملية وُلِّدت للفحص (spawned)، أو لا ملف
     *                   مخزَّن إطلاقاً، أو hits+misses < 50، أو عمر العملية < 60 ثانية.
     *                   موضعه مقصود: memory_full و files_full قبله لأنهما مبنيان على
     *                   عدّادات تراكمية (oom_restarts، hash_restarts، cache_full) تُثبت
     *                   مشكلة وقعت فعلاً ولو كان الكاش الآن بارداً. وكل ما بعده مبنيّ
     *                   على أرقام لحظية، وحكمٌ منها على كاش فارغ كذبٌ مطمئن — وهو
     *                   بالضبط ما وُجد هذا المشروع ليمنعه. كان يعود «healthy».
     *   restarts      — أُعيد تشغيل الكاش خلال آخر 5 دقائق (الأرقام باردة ولا تمثّل الوضع)
     *   interned_full — interned strings ≥ 90% ممتلئ
     *   wasted_high   — المهدور ≥ 25%
     *   healthy       — غير ذلك
     *
     * @param array<string, mixed> $j
     * @return array<string, mixed> verdict = null حين تتعذّر القراءة أصلاً
     */
    public static function derive(array $j, ?int $now = null): array
    {
        $now   = $now ?? time();
        $notes = [];
        $st    = is_array($j['status'] ?? null) ? $j['status'] : null;
        $dirs  = is_array($j['directives'] ?? null) ? $j['directives'] : [];

        $out = [
            'php_version' => is_string($j['php_version'] ?? null) ? $j['php_version'] : null,
            'enabled'     => null,
            'full'        => null,
            'restart_pending' => null,
            'memory'      => ['used_mb' => null, 'free_mb' => null, 'wasted_mb' => null, 'total_mb' => null, 'wasted_pct' => null, 'free_pct' => null],
            'statistics'  => ['hits' => null, 'misses' => null, 'hit_rate_pct' => null, 'num_cached_scripts' => null,
                              'max_accelerated_files' => null, 'scripts_pct' => null, 'num_cached_keys' => null,
                              'max_cached_keys' => null, 'keys_pct' => null, 'oom_restarts' => null, 'hash_restarts' => null,
                              'manual_restarts' => null, 'start_time' => null, 'last_restart_time' => null,
                              'uptime_s' => null, 'since_restart_s' => null],
            'interned'    => ['buffer_bytes' => null, 'used_bytes' => null, 'free_bytes' => null, 'used_pct' => null, 'strings' => null],
            'jit'         => null,
            'directives'  => [],
            'verdict'     => null,
            'notes'       => [],
        ];

        foreach (self::DIRECTIVES as $k) {
            if (array_key_exists($k, $dirs)) {
                $v = $dirs[$k];
                $out['directives'][$k] = is_scalar($v) || $v === null ? $v : null;
            }
        }

        if ($st === null) {
            // opcache_get_status() ترجع false حين يكون OPcache معطّلاً في هذه العملية
            if (($j['status'] ?? null) === false) {
                $out['enabled'] = false;
                $out['verdict'] = 'disabled';
                $out['notes']   = [Lang::t('opcache_get_status() أعادت false — OPcache غير مفعّل داخل عمليات PHP-FPM')];
                return $out;
            }
            $out['notes'] = [Lang::t('مخرجات الفحص بلا مفتاح status صالح — لا أرقام')];
            return $out;
        }

        $num = static function (array $a, string $k) use (&$notes): ?float {
            if (!array_key_exists($k, $a) || !is_numeric($a[$k])) {
                $notes[] = Lang::t('مفتاح مفقود أو غير رقمي في مخرجات OPcache: {0}', $k);
                return null;
            }
            return (float) $a[$k];
        };
        $mb = static fn (?float $b): ?float => $b === null ? null : round($b / 1048576, 1);

        $out['enabled']         = array_key_exists('opcache_enabled', $st) ? (bool) $st['opcache_enabled'] : null;
        $out['full']            = array_key_exists('cache_full', $st) ? (bool) $st['cache_full'] : null;
        $out['restart_pending'] = array_key_exists('restart_pending', $st) ? (bool) $st['restart_pending'] : null;

        // ── الذاكرة ──
        $mem = is_array($st['memory_usage'] ?? null) ? $st['memory_usage'] : [];
        if ($mem === []) {
            $notes[] = Lang::t('لا memory_usage في مخرجات OPcache');
        }
        $used   = $mem === [] ? null : $num($mem, 'used_memory');
        $free   = $mem === [] ? null : $num($mem, 'free_memory');
        $wasted = $mem === [] ? null : $num($mem, 'wasted_memory');
        $total  = ($used !== null && $free !== null && $wasted !== null) ? $used + $free + $wasted : null;
        $out['memory'] = [
            'used_mb'    => $mb($used),
            'free_mb'    => $mb($free),
            'wasted_mb'  => $mb($wasted),
            'total_mb'   => $mb($total),
            'wasted_pct' => ($total !== null && $total > 0 && $wasted !== null) ? round($wasted / $total * 100, 1) : null,
            'free_pct'   => ($total !== null && $total > 0 && $free !== null) ? round($free / $total * 100, 1) : null,
        ];
        if ($used !== null && $used < 0) {
            // يحدث فعلاً حين يُضبط opcache.memory_consumption في php_admin_value لا في ini الإصدار:
            // التوجيه المُبلَّغ لا يطابق القطعة المحجوزة فعلاً
            $notes[] = Lang::t('OPcache أبلغ used_memory سالباً — على الأرجح opcache.memory_consumption مضبوط في php_admin_value للـ pool (وهو PHP_INI_SYSTEM) فالرقم المُبلَّغ لا يطابق الذاكرة المحجوزة');
        }

        // ── الإحصاءات ──
        $s = is_array($st['opcache_statistics'] ?? null) ? $st['opcache_statistics'] : [];
        if ($s === []) {
            $notes[] = Lang::t('لا opcache_statistics في مخرجات OPcache');
        }
        $hits   = $s === [] ? null : $num($s, 'hits');
        $miss   = $s === [] ? null : $num($s, 'misses');
        $cached = $s === [] ? null : $num($s, 'num_cached_scripts');
        $keys   = $s === [] ? null : $num($s, 'num_cached_keys');
        $maxKey = $s === [] ? null : $num($s, 'max_cached_keys');
        $start  = $s === [] ? null : $num($s, 'start_time');
        $last   = $s === [] ? null : $num($s, 'last_restart_time');

        // max_accelerated_files: من التوجيهات (PHP يرفع max_cached_keys إلى عدد أوّلي أكبر،
        // فالمقارنة الصادقة هي مع القيمة التي كتبها المستخدم في ini)
        $maxFiles = isset($out['directives']['opcache.max_accelerated_files']) && is_numeric($out['directives']['opcache.max_accelerated_files'])
            ? (float) $out['directives']['opcache.max_accelerated_files'] : null;

        $reqs = ($hits !== null && $miss !== null) ? $hits + $miss : null;
        $out['statistics'] = [
            'hits'                  => $hits === null ? null : (int) $hits,
            'misses'                => $miss === null ? null : (int) $miss,
            'hit_rate_pct'          => ($reqs !== null && $reqs > 0) ? round($hits / $reqs * 100, 2) : null,
            'num_cached_scripts'    => $cached === null ? null : (int) $cached,
            'max_accelerated_files' => $maxFiles === null ? null : (int) $maxFiles,
            'scripts_pct'           => ($cached !== null && $maxFiles !== null && $maxFiles > 0) ? round($cached / $maxFiles * 100, 1) : null,
            'num_cached_keys'       => $keys === null ? null : (int) $keys,
            'max_cached_keys'       => $maxKey === null ? null : (int) $maxKey,
            'keys_pct'              => ($keys !== null && $maxKey !== null && $maxKey > 0) ? round($keys / $maxKey * 100, 1) : null,
            'oom_restarts'          => $s === [] ? null : (int) (float) ($num($s, 'oom_restarts') ?? 0),
            'hash_restarts'         => $s === [] ? null : (int) (float) ($num($s, 'hash_restarts') ?? 0),
            'manual_restarts'       => $s === [] ? null : (int) (float) ($num($s, 'manual_restarts') ?? 0),
            'start_time'            => $start === null ? null : (int) $start,
            'last_restart_time'     => $last === null ? null : (int) $last,
            'uptime_s'              => ($start !== null && $start > 0) ? max(0, $now - (int) $start) : null,
            'since_restart_s'       => ($last !== null && $last > 0) ? max(0, $now - (int) $last) : null,
        ];

        // ── interned strings ──
        $i = is_array($st['interned_strings_usage'] ?? null) ? $st['interned_strings_usage'] : [];
        if ($i !== []) {
            $buf  = $num($i, 'buffer_size');
            $iu   = $num($i, 'used_memory');
            $ifr  = $num($i, 'free_memory');
            $out['interned'] = [
                'buffer_bytes' => $buf === null ? null : (int) $buf,
                'used_bytes'   => $iu === null ? null : (int) $iu,
                'free_bytes'   => $ifr === null ? null : (int) $ifr,
                'used_pct'     => ($buf !== null && $buf > 0 && $iu !== null) ? round($iu / $buf * 100, 1) : null,
                'strings'      => isset($i['number_of_strings']) && is_numeric($i['number_of_strings']) ? (int) $i['number_of_strings'] : null,
            ];
        }

        // ── JIT (غائب قبل 8.0 وحين jit_buffer_size = 0) ──
        $jit = is_array($st['jit'] ?? null) ? $st['jit'] : null;
        if ($jit !== null) {
            $jb = isset($jit['buffer_size']) && is_numeric($jit['buffer_size']) ? (float) $jit['buffer_size'] : null;
            $jf = isset($jit['buffer_free']) && is_numeric($jit['buffer_free']) ? (float) $jit['buffer_free'] : null;
            $out['jit'] = [
                'enabled'      => array_key_exists('enabled', $jit) ? (bool) $jit['enabled'] : null,
                'on'           => array_key_exists('on', $jit) ? (bool) $jit['on'] : null,
                'buffer_mb'    => $mb($jb),
                'free_mb'      => $mb($jf),
                'used_pct'     => ($jb !== null && $jb > 0 && $jf !== null) ? round(($jb - $jf) / $jb * 100, 1) : null,
                'kind'         => isset($jit['kind']) && is_scalar($jit['kind']) ? (string) $jit['kind'] : null,
                'opt_level'    => isset($jit['opt_level']) && is_numeric($jit['opt_level']) ? (int) $jit['opt_level'] : null,
            ];
        }

        $out['verdict'] = self::verdict($out, $now);
        $out['notes']   = array_values(array_unique($notes));
        return $out;
    }

    /**
     * @param array<string, mixed> $d نتيجة derive (قبل ضبط verdict)
     */
    private static function verdict(array $d, int $now): string
    {
        $s = $d['statistics'];
        $m = $d['memory'];

        if ($d['enabled'] === false) {
            return 'disabled';
        }
        if (($s['oom_restarts'] ?? 0) > 0 || ($m['free_pct'] !== null && $m['free_pct'] < self::MEMORY_LOW_PCT)) {
            return 'memory_full';
        }
        if ($d['full'] === true || ($s['hash_restarts'] ?? 0) > 0
            || ($s['scripts_pct'] !== null && $s['scripts_pct'] >= self::FILES_FULL_PCT)) {
            return 'files_full';
        }
        // كاش بارد: لا حكم على أرقام لحظية لا تعني شيئاً. بعد memory_full/files_full
        // (عدّادات تراكمية تُثبت مشكلة حقيقية) وقبل كل ما سواه.
        // المسار الرابع — العملية وُلِّدت للفحص — يُضاف في measure() حيث يُعرف spawned.
        if (self::isCold($s)) {
            return 'cold';
        }
        if ($s['since_restart_s'] !== null && $s['since_restart_s'] < self::RESTART_FRESH_S) {
            return 'restarts';
        }
        if ($d['interned']['used_pct'] !== null && $d['interned']['used_pct'] >= self::INTERNED_FULL_PCT) {
            return 'interned_full';
        }
        if ($m['wasted_pct'] !== null && $m['wasted_pct'] >= self::WASTED_HIGH_PCT) {
            return 'wasted_high';
        }
        return 'healthy';
    }

    /**
     * هل الأرقام باردة (لا تمثّل الوضع تحت زيارات فعلية)؟
     *
     * ثلاثة مسارات مستقلة، أيّها كفى:
     *   - num_cached_scripts = 0  → الكاش فارغ تماماً
     *   - hits + misses < 50      → العملية لم تخدم طلباً حقيقياً بعد
     *   - uptime_s < 60           → العملية وُلِدت قبل لحظات
     * مفتاح غائب (null) لا يُطلق البرود وحده — لا نخترع حكماً من غياب.
     *
     * @param array<string, mixed> $s statistics من derive()
     */
    public static function isCold(array $s): bool
    {
        $cached = $s['num_cached_scripts'] ?? null;
        if (is_int($cached) && $cached === 0) {
            return true;
        }
        $hits   = $s['hits'] ?? null;
        $misses = $s['misses'] ?? null;
        if (is_numeric($hits) && is_numeric($misses) && ($hits + $misses) < self::COLD_MIN_REQUESTS) {
            return true;
        }
        $up = $s['uptime_s'] ?? null;
        return is_numeric($up) && $up < self::COLD_FRESH_UPTIME_S;
    }

    // ── كاش النتيجة على القرص ────────────────────────────────────────────────

    /** اسم ملف الكاش لإصدار (الإصدار يُتحقَّق منه — لا يُبنى مسار من مدخل حر) */
    public static function cacheFile(string $dir, string $version): ?string
    {
        if (!preg_match('/^ea-php\d{2,3}$/', $version)) {
            return null;
        }
        return rtrim($dir, '/') . "/opcache_{$version}.json";
    }

    /**
     * يكتب نتيجة القياس بـ 0600 (اسم مؤقت ثم rename — لا قراءة نصف ملف).
     *
     * @param array<string, mixed> $result
     */
    public static function writeCache(string $dir, string $version, array $result): bool
    {
        $file = self::cacheFile($dir, $version);
        if ($file === null || !is_dir($dir) || !is_writable($dir)) {
            return false;
        }
        $json = json_encode(['at' => (int) ($result['measured_at'] ?? time()), 'data' => $result],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json)) {
            return false;
        }
        $tmp = rtrim($dir, '/') . '/.opcache.' . bin2hex(random_bytes(4));
        $old = umask(0077);
        $ok  = @file_put_contents($tmp, $json) !== false;
        umask($old);
        if (!$ok) {
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        @chmod($file, 0600);
        return true;
    }

    /**
     * يقرأ الكاش. لا يقيس شيئاً ولا يلمس أي socket — هذا ما يستدعيه PhpDiagnostics.
     *
     * @return array<string, mixed>|null
     */
    public static function readCache(string $dir, string $version, ?int $now = null): ?array
    {
        $file = self::cacheFile($dir, $version);
        if ($file === null || !@is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file, false, null, 0, 1048576);
        $j   = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($j) || !is_array($j['data'] ?? null) || !is_int($j['at'] ?? null)) {
            return null;
        }
        $age = max(0, ($now ?? time()) - $j['at']);
        return $j['data'] + ['age_s' => $age];
    }

    // ── مساعدات ──────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public static function emptyResult(string $version, int $now): array
    {
        return [
            'ok'                 => false,
            'version'            => $version,
            'measured_at'        => $now,
            'domain'             => null,
            'pool'               => null,
            'docroot'            => null,
            'procs'              => null,
            'spawned'            => false,
            'fpm_disabled'       => false,
            'probe_name'         => null,
            'probe_mode'         => null,
            'probe_file_removed' => true,   // لم يُنشأ شيء بعد
            'error'              => null,
        ];
    }

    private static function clip(string $s, int $max = 200): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? $s);
        return strlen($s) > $max ? substr($s, 0, $max) . '…' : $s;
    }
}
