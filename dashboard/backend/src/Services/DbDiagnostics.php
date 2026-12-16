<?php

declare(strict_types=1);

namespace Raad\Services;

use PDO;
use Throwable;

/**
 * DbDiagnostics — «تشخيص قواعد البيانات»: ما الذي يستهلكه MariaDB/MySQL فعلاً؟ (قراءة فقط)
 *
 * لا يضبط شيئاً بحسب حجم الذاكرة (هذا ما كان يفعله tune_mysql.sh وكان يضر): يقيس أولاً
 * — نسبة إصابة الـ buffer pool، وكم منه مستخدم فعلاً، وكم من key_buffer مهدور، وذروة
 * الاتصالات مقابل الحد، ونصيب الجداول المؤقتة من القرص — ثم يترك القواعد تحكم بالأرقام.
 *
 * الاتصال كما يسمح cPanel بلا تخزين كلمة سر:
 *   1) PDO عبر socket مع /root/.my.cnf (إن كان مقروءاً)   2) mysqli بنفس الطريقة
 *   3) mysql --defaults-file=/root/.my.cnf -N -B -e (escapeshellarg)   4) mysql -N -B -e
 * الطريقة المستعملة تُسجَّل في server.connection.method. كل الاستعلامات SHOW/SELECT فقط.
 *
 * كل المسارات تمرّ عبر بادئة root قابلة للحقن (الاختبارات تستخدم شجرة fixture)، ومنفّذ
 * الاستعلام نفسه قابل للحقن (sql). أي فشل → null + ملاحظة عربية في notes، بلا استثناءات.
 * النتيجة الكاملة تُخزَّن 30 ثانية في <installDir>/data/db_diag.json (0600).
 */
final class DbDiagnostics
{
    public const CACHE_TTL = 30;

    /** فوق هذا العدد من الجداول تُتخطّى استعلامات information_schema لكل جدول (بطيئة جداً) */
    public const TABLE_GUARD = 5000;
    /** أكبر الجداول المعروضة */
    public const TOP_TABLES = 15;
    /** أثقل خيارات autoload المعروضة لكل موقع */
    public const AUTOLOAD_TOP = 10;
    /** أقصى عدد جداول options تُفحص (كل واحد استعلامان) */
    public const WP_MAX_SITES = 40;
    /** جدول options بعدد صفوف أكبر من هذا = غير معقول (ليس options ووردبريس) → يُتخطّى */
    public const WP_MAX_ROWS = 500000;
    /** أقصى ذيل يُقرأ من سجل الاستعلامات البطيئة (بايت) */
    public const SLOWLOG_MAX_BYTES = 4194304;
    /** أقصى عدد مدخلات تُحلَّل من سجل البطء */
    public const SLOWLOG_MAX_ENTRIES = 20000;
    /** أنماط الاستعلامات المعروضة */
    public const SLOWLOG_TOP = 10;
    /** الفحص الشامل: أقصى عدد جداول في كل قائمة (MyISAM، المجزّأة، بلا مفتاح، AUTO_INCREMENT) */
    public const AUDIT_LIST = 30;
    /** التجزئة: أدنى مساحة فارغة داخل الجدول (بايت) ونسبتها من حجمه */
    public const FRAG_MIN_BYTES = 10485760;   // 10 MB
    public const FRAG_MIN_PCT   = 10.0;
    /** AUTO_INCREMENT: لا يُعرض عمود استهلك أقل من هذه النسبة */
    public const AUTOINC_LIST_PCT = 50.0;
    /** سجل الأخطاء: أقصى ذيل يُقرأ (بايت)، ونافذة «حديث» بالأيام، وعدد الأسطر المعروضة */
    public const ERRLOG_MAX_BYTES = 262144;
    public const ERRLOG_DAYS      = 7;
    public const ERRLOG_SHOW      = 15;
    /** حسابات نظام مقفلة بلا كلمة سر عمداً — ليست ثغرة */
    public const LOCKED_SYSTEM_USERS = ['mariadb.sys', 'mysql.sys', 'mysql.session', 'mysql.infoschema', 'mysql.pluginschema'];
    /** المضيفون المحليون لحساب root */
    public const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];
    /** إضافات المصادقة التي تعني «كلمة سر» (unix_socket/gssapi/ed25519 الفارغة ليست كذلك أو لها منطق آخر) */
    public const PASSWORD_PLUGINS = ['', 'mysql_native_password', 'caching_sha2_password', 'sha256_password', 'mysql_old_password'];

    /** ذاكرة محجوزة لنظام التشغيل في ميزانية الذاكرة (MB) */
    public const OS_RESERVE_MB = 256;
    /** متوسط عملية PHP-FPM حين لا توجد عمليات حية لقياسها (MB) */
    public const FALLBACK_AVG_MB = 64;
    /** عمر أقصى لكاش «تشخيص PHP» يُقبل لاشتقاق ميزانية PHP منه (ث) */
    public const PHP_CACHE_MAX_AGE = 600;

    /** المخططات التي لا تُحسب ضمن بيانات العملاء */
    public const SYSTEM_SCHEMAS = ['information_schema', 'performance_schema', 'mysql', 'sys'];

    /** قيم autoload المعتبرة «نعم» (ووردبريس 6.6 أضاف on/auto-on/auto) */
    public const AUTOLOAD_YES = ['yes', 'on', 'auto-on', 'auto'];

    /** المتغيّرات المعروضة في جدول الإعدادات (بالترتيب) */
    public const WATCHED = [
        'innodb_buffer_pool_size', 'key_buffer_size', 'max_connections', 'thread_cache_size',
        'tmp_table_size', 'max_heap_table_size', 'table_open_cache', 'table_definition_cache',
        'query_cache_type', 'query_cache_size', 'slow_query_log', 'long_query_time', 'slow_query_log_file',
        'innodb_log_file_size', 'innodb_log_buffer_size', 'innodb_flush_log_at_trx_commit',
        'innodb_io_capacity', 'innodb_flush_method', 'join_buffer_size', 'sort_buffer_size',
        'read_buffer_size', 'read_rnd_buffer_size', 'thread_stack', 'open_files_limit',
        'performance_schema', 'aria_pagecache_buffer_size',
    ];

    /** المتغيّرات التي تدخل في تقدير ذاكرة الاتصال الواحد */
    public const PER_CONN_VARS = ['sort_buffer_size', 'read_buffer_size', 'read_rnd_buffer_size', 'join_buffer_size', 'thread_stack'];

    /** المتغيّرات التي تدخل في الذاكرة العامة (تُحجز مرة واحدة) */
    public const GLOBAL_VARS = ['innodb_buffer_pool_size', 'key_buffer_size', 'query_cache_size', 'innodb_log_buffer_size', 'aria_pagecache_buffer_size'];

    /** افتراضيات cPanel/التوزيعة لملفات الإعداد */
    private const MY_CNF = '/etc/my.cnf';
    private const MY_CNF_D = '/etc/my.cnf.d';
    public const RAAD_CNF = '/etc/my.cnf.d/zz-raad-mysql.cnf';

    /** الأقسام التي تسري على الخادم */
    private const SERVER_SECTIONS = ['mysqld', 'server', 'mariadb', 'mysqld_safe', 'galera'];

    private string $root;
    private int $now;
    private ?string $cacheFile;
    private int $tableGuard;
    private int $slowlogMaxBytes;
    private ?string $phpCacheFile;
    private ?string $mysqlBin;
    private string $defaultsFile;

    /** @var callable|null fn(string $sql): ?array<int, array<int, ?string>> */
    private $sql;
    /** @var callable|null fn(string $service): bool */
    private $serviceActive;

    /** @var string[] */
    private array $notes = [];
    private int $queries = 0;
    private int $queryMs = 0;
    private int $bytesRead = 0;
    private float $started = 0.0;

    /** @var array<string, mixed>|null */
    private ?array $conn = null;
    private ?PDO $pdo = null;
    /** @var object|null */
    private $mysqli = null;

    /**
     * @param array<string, mixed> $opts
     *   root             بادئة كل المسارات المطلقة ('' في الإنتاج)
     *   now              وقت ثابت (للاختبارات)
     *   cache_file       مسار كاش الـ 30 ثانية (null = بلا كاش)
     *   sql              callable(string): ?array — منفّذ استعلام مَحقون (الاختبارات)
     *   service_active   callable(string): bool — هل الخدمة تعمل (الاختبارات)
     *   table_guard      حدّ عدد الجداول قبل تخطّي استعلامات كل جدول
     *   slowlog_max_bytes
     *   php_cache_file   كاش «تشخيص PHP» لاشتقاق ميزانية PHP (null = المسار الافتراضي)
     *   mysql_bin        مسار عميل mysql (الافتراضي: بحث في المسارات المعتادة)
     *   defaults_file    الافتراضي /root/.my.cnf
     */
    public function __construct(array $opts = [])
    {
        $this->root            = rtrim((string) ($opts['root'] ?? ''), '/');
        $this->now             = (int) ($opts['now'] ?? time());
        $this->cacheFile       = isset($opts['cache_file']) ? (string) $opts['cache_file'] : null;
        $this->tableGuard      = max(1, (int) ($opts['table_guard'] ?? self::TABLE_GUARD));
        $this->slowlogMaxBytes = max(4096, (int) ($opts['slowlog_max_bytes'] ?? self::SLOWLOG_MAX_BYTES));
        $this->sql             = isset($opts['sql']) && is_callable($opts['sql']) ? $opts['sql'] : null;
        $this->serviceActive   = isset($opts['service_active']) && is_callable($opts['service_active']) ? $opts['service_active'] : null;
        $this->phpCacheFile    = array_key_exists('php_cache_file', $opts)
            ? ($opts['php_cache_file'] === null ? null : (string) $opts['php_cache_file'])
            : null;
        $this->mysqlBin        = isset($opts['mysql_bin']) ? (string) $opts['mysql_bin'] : null;
        $this->defaultsFile    = (string) ($opts['defaults_file'] ?? '/root/.my.cnf');
    }


    // ── الكاش ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function get(bool $refresh = false): array
    {
        if (!$refresh && $this->cacheFile !== null && is_file($this->cacheFile)) {
            $raw    = @file_get_contents($this->cacheFile);
            $cached = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($cached) && is_int($cached['at'] ?? null) && is_array($cached['data'] ?? null)
                && time() - $cached['at'] >= 0 && time() - $cached['at'] < self::CACHE_TTL) {
                return $cached['data'] + ['cached' => true, 'cache_age_s' => time() - $cached['at']];
            }
        }
        $data = $this->collect();
        $this->writeCache($data);
        return $data + ['cached' => false, 'cache_age_s' => 0];
    }

    public function invalidateCache(): void
    {
        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    /** @param array<string, mixed> $data */
    private function writeCache(array $data): void
    {
        if ($this->cacheFile === null) {
            return;
        }
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $json = json_encode(['at' => time(), 'data' => $data],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json)) {
            return;
        }
        $tmp = $dir . '/.db_diag.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $this->cacheFile)) {
                @unlink($tmp);
            }
        }
    }

    // ── الجمع ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function collect(): array
    {
        $this->started   = microtime(true);
        $this->notes     = [];
        $this->queries   = 0;
        $this->queryMs   = 0;
        $this->bytesRead = 0;

        $files     = $this->parseConfigFiles();
        $variables = [];
        $status    = [];

        $ver = $this->scalar('SELECT VERSION()');
        if ($ver === null) {
            $this->note(Lang::t('تعذّر الاتصال بـ MariaDB/MySQL — لا أرقام حيّة (الإعدادات من الملفات فقط)'));
        } else {
            $variables = $this->pairs('SHOW GLOBAL VARIABLES') ?? [];
            $status    = $this->pairs('SHOW GLOBAL STATUS') ?? [];
            if ($variables === []) {
                $this->note(Lang::t('تعذّرت قراءة SHOW GLOBAL VARIABLES'));
            }
            if ($status === []) {
                $this->note(Lang::t('تعذّرت قراءة SHOW GLOBAL STATUS'));
            }
        }

        $server   = $this->serverInfo($ver, $variables, $status);
        $settings = $this->settings($variables, $files['keys']);
        $health   = $this->health($variables, $status);
        $storage  = $this->storage($ver !== null);
        $wp       = $this->wordpress($ver !== null, $storage);
        $slowlog  = $this->slowlog($variables, $status);
        $budget   = $this->budget($variables);
        $audit    = $this->audit($ver !== null, $variables, $storage);

        $result = [
            'generated_at' => date('c', $this->now),
            'duration_ms'  => 0,
            'server'       => $server,
            'settings'     => $settings,
            'config_files' => $files['files'],
            'health'       => $health,
            'storage'      => $storage,
            'wordpress'    => $wp,
            'slowlog'      => $slowlog,
            'budget'       => $budget,
            'audit'        => $audit,
            'recommendations' => [],
            'score'        => null,
            'notes'        => [],
            'stats'        => ['queries' => 0, 'query_ms' => 0, 'bytes_read' => 0, 'table_guard' => $this->tableGuard],
        ];
        $result['recommendations'] = DbRecommendations::evaluate($result, $this->notes);
        $result['score']           = DbAudit::score($result['recommendations'], $ver !== null);
        $result['notes']           = array_values(array_unique($this->notes));
        $result['stats']['queries']    = $this->queries;
        $result['stats']['query_ms']   = $this->queryMs;
        $result['stats']['bytes_read'] = $this->bytesRead;
        $result['duration_ms']         = (int) round((microtime(true) - $this->started) * 1000);
        return $result;
    }

    private function note(string $n): void
    {
        $this->notes[] = $n;
    }

    private function p(string $abs): string
    {
        return $this->root . $abs;
    }

    // ── تنفيذ الاستعلامات ───────────────────────────────────────────────────

    /**
     * صفوف الاستعلام، أو null عند الفشل. القراءة فقط — أي استعلام لا يبدأ بـ SELECT/SHOW يُرفض.
     *
     * @return array<int, array<int, ?string>>|null
     */
    public function query(string $sql): ?array
    {
        if (!preg_match('/^\s*(SELECT|SHOW)\s/i', $sql)) {
            $this->note(Lang::t('استعلام غير مسموح (قراءة فقط): {0}', self::clip($sql)));
            return null;
        }
        $t0 = microtime(true);
        $this->queries++;
        try {
            $rows = $this->sql !== null ? ($this->sql)($sql) : $this->runQuery($sql);
        } catch (Throwable $e) {
            $this->note(Lang::t('فشل استعلام: {0}', self::clip($e->getMessage())));
            $rows = null;
        }
        $this->queryMs += (int) round((microtime(true) - $t0) * 1000);
        return is_array($rows) ? $rows : null;
    }

    /**
     * معلومات الاتصال: method (pdo|mysqli|cli|null) وcredentials وsocket وerror.
     * يستخدمها فحص الأمان ليقول **لماذا** تعذّر تحديد الإضافات المفعَّلة، بدل «غير معروف».
     *
     * @return array<string, mixed>
     */
    public function connectionInfo(): array
    {
        $method = $this->connectionMethod();
        return ['method' => $method] + (is_array($this->conn) ? $this->conn : []);
    }

    /** أول عمود من أول صف */
    private function scalar(string $sql): ?string
    {
        $rows = $this->query($sql);
        if (!is_array($rows) || $rows === []) {
            return null;
        }
        $first = reset($rows);
        if (!is_array($first) || $first === []) {
            return null;
        }
        $v = reset($first);
        return $v === null ? null : (string) $v;
    }

    /**
     * صفوف من عمودين → خريطة (SHOW … VARIABLES/STATUS) بمفاتيح صغيرة.
     *
     * @return array<string, string>|null
     */
    private function pairs(string $sql): ?array
    {
        $rows = $this->query($sql);
        if (!is_array($rows)) {
            return null;
        }
        $out = [];
        foreach ($rows as $r) {
            if (is_array($r) && count($r) >= 2 && $r[0] !== null) {
                $out[strtolower((string) $r[0])] = (string) ($r[1] ?? '');
            }
        }
        return $out;
    }

    // ── الاتصال الحقيقي (الإنتاج) ───────────────────────────────────────────

    /** @return array<int, array<int, ?string>>|null */
    private function runQuery(string $sql): ?array
    {
        $method = $this->connectionMethod();
        if ($method === null) {
            return null;
        }
        if ($method === 'pdo' && $this->pdo !== null) {
            $st = $this->pdo->query($sql);
            return $st === false ? null : $st->fetchAll(PDO::FETCH_NUM);
        }
        if ($method === 'mysqli' && $this->mysqli !== null) {
            $res = @$this->mysqli->query($sql);
            if ($res === false || $res === true) {
                return null;
            }
            $out = [];
            while (($r = $res->fetch_row()) !== null && $r !== false) {
                $out[] = $r;
            }
            return $out;
        }
        return $this->cliQuery($sql);
    }

    /**
     * الطريقة المستعملة: pdo | mysqli | cli — تُحدَّد مرة واحدة.
     */
    private function connectionMethod(): ?string
    {
        if ($this->conn !== null) {
            return $this->conn['method'];
        }
        $this->conn = ['method' => null, 'credentials' => null, 'socket' => null, 'error' => null];
        $creds = $this->readMyCnfCredentials();
        $socket = $this->detectSocket();
        $this->conn['socket'] = $socket;
        $this->conn['credentials'] = $creds === null ? null : ($creds['source'] ?? null);

        if ($creds !== null && class_exists(PDO::class) && in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $dsn = 'mysql:' . ($socket !== null ? 'unix_socket=' . $socket : 'host=127.0.0.1') . ';charset=utf8mb4';
            try {
                $this->pdo = new PDO($dsn, $creds['user'], $creds['pass'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
                    PDO::ATTR_TIMEOUT => 5,
                ]);
                return $this->conn['method'] = 'pdo';
            } catch (Throwable $e) {
                $this->conn['error'] = self::clip($e->getMessage());
            }
        }
        if ($creds !== null && class_exists('mysqli')) {
            try {
                $m = @new \mysqli($socket !== null ? 'localhost' : '127.0.0.1', $creds['user'], $creds['pass'], '', 0, $socket ?? '');
                if ($m->connect_errno === 0) {
                    $this->mysqli = $m;
                    return $this->conn['method'] = 'mysqli';
                }
                $this->conn['error'] = self::clip((string) $m->connect_error);
            } catch (Throwable $e) {
                $this->conn['error'] = self::clip($e->getMessage());
            }
        }
        if ($this->mysqlClient() !== null) {
            return $this->conn['method'] = 'cli';
        }
        $this->conn['error'] ??= Lang::t('لا عميل mysql ولا امتداد PDO/mysqli');
        return null;
    }

    /** مسار عميل mysql القابل للتنفيذ */
    private function mysqlClient(): ?string
    {
        if ($this->mysqlBin !== null) {
            return is_executable($this->mysqlBin) ? $this->mysqlBin : null;
        }
        foreach (['/usr/bin/mysql', '/usr/local/bin/mysql', '/usr/bin/mariadb'] as $c) {
            if (is_executable($c)) {
                return $this->mysqlBin = $c;
            }
        }
        return null;
    }

    /** @return array<int, array<int, ?string>>|null */
    private function cliQuery(string $sql): ?array
    {
        $bin = $this->mysqlClient();
        if ($bin === null) {
            return null;
        }
        $cmd = escapeshellcmd($bin);
        $df  = $this->p($this->defaultsFile);
        if (is_readable($df)) {
            $cmd .= ' --defaults-file=' . escapeshellarg($df);
        }
        $sock = $this->detectSocket();
        if ($sock !== null) {
            $cmd .= ' --socket=' . escapeshellarg($sock);
        }
        $cmd .= ' --batch --skip-column-names --raw -e ' . escapeshellarg($sql) . ' 2>/dev/null';
        $out  = [];
        $code = -1;
        @exec($cmd, $out, $code);
        if ($code !== 0) {
            return null;
        }
        $rows = [];
        foreach ($out as $line) {
            $this->bytesRead += strlen($line) + 1;
            $rows[] = array_map(
                static fn (string $c): ?string => $c === 'NULL' ? null : $c,
                explode("\t", $line)
            );
        }
        return $rows;
    }

    /** اعتماديات /root/.my.cnf بلا تخزينها في أي مكان */
    private function readMyCnfCredentials(): ?array
    {
        $f = $this->p($this->defaultsFile);
        if (!is_file($f) || !is_readable($f)) {
            return null;
        }
        $raw = @file_get_contents($f, false, null, 0, 65536);
        if (!is_string($raw)) {
            return null;
        }
        $this->bytesRead += strlen($raw);
        $sec  = '';
        $user = null;
        $pass = null;
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if ($line[0] === '[') {
                $sec = strtolower(trim($line, "[] \t"));
                continue;
            }
            if (!in_array($sec, ['client', 'mysql', 'mysqldump', 'mariadb-client'], true)) {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
            $k = strtolower(trim($k));
            $v = trim(trim($v), "\"'");
            if ($k === 'user') {
                $user = $v;
            } elseif ($k === 'password' || $k === 'pass') {
                $pass = $v;
            }
        }
        return $user === null ? null : ['user' => $user, 'pass' => (string) $pass, 'source' => $this->defaultsFile];
    }

    private function detectSocket(): ?string
    {
        foreach (['/var/lib/mysql/mysql.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $s) {
            if (@file_exists($this->p($s))) {
                return $this->p($s);
            }
        }
        return null;
    }

    // ── معلومات الخادم ──────────────────────────────────────────────────────

    /**
     * @param array<string, string> $vars
     * @param array<string, string> $status
     * @return array<string, mixed>
     */
    private function serverInfo(?string $version, array $vars, array $status): array
    {
        $fork  = null;
        $major = null;
        $minor = null;
        if ($version !== null) {
            $fork = stripos($version, 'mariadb') !== false || stripos($vars['version_comment'] ?? '', 'mariadb') !== false
                ? 'mariadb' : 'mysql';
            if (preg_match('/^(\d+)\.(\d+)/', $version, $m)) {
                $major = (int) $m[1];
                $minor = (int) $m[2];
            }
        }
        $uptime = isset($status['uptime']) ? (int) $status['uptime'] : null;
        $service = $this->detectService();
        return [
            'running'        => $version !== null,
            'version'        => $version,
            'fork'           => $fork,
            'fork_label'     => $fork === 'mariadb' ? 'MariaDB' : ($fork === 'mysql' ? 'MySQL' : null),
            'version_major'  => $major,
            'version_minor'  => $minor,
            'uptime_s'       => $uptime,
            'uptime_hours'   => $uptime !== null ? round($uptime / 3600, 2) : null,
            'datadir'        => $vars['datadir'] ?? null,
            'service'        => $service,
            'connection'     => [
                'method'      => $this->conn['method'] ?? ($this->sql !== null ? 'injected' : null),
                'credentials' => $this->conn['credentials'] ?? null,
                'socket'      => $this->conn['socket'] ?? null,
                'error'       => $this->conn['error'] ?? null,
            ],
        ];
    }

    /** اسم خدمة systemd: mariadb | mysqld | mysql */
    private function detectService(): ?string
    {
        foreach (['mariadb', 'mysqld', 'mysql'] as $svc) {
            if ($this->serviceActive !== null) {
                if (($this->serviceActive)($svc)) {
                    return $svc;
                }
                continue;
            }
            foreach (['/usr/lib/systemd/system', '/etc/systemd/system', '/lib/systemd/system'] as $d) {
                if (@file_exists($this->p("{$d}/{$svc}.service"))) {
                    return $svc;
                }
            }
        }
        return null;
    }

    // ── ملفات الإعداد: من ضبط كل مفتاح ─────────────────────────────────────

    /**
     * يقرأ /etc/my.cnf ثم !include/!includedir بالترتيب، ويسجّل آخر ملف ضبط كل مفتاح.
     *
     * @return array{files: array<int, array<string, mixed>>, keys: array<string, array{value: string, file: string}>}
     */
    public function parseConfigFiles(): array
    {
        $files = [];
        $keys  = [];
        $seen  = [];
        $stack = [self::MY_CNF];
        while ($stack !== []) {
            $rel = array_shift($stack);
            $abs = $this->p($rel);
            $real = @realpath($abs);
            if ($real !== false && isset($seen[$real])) {
                continue;   // دورة include
            }
            if ($real !== false) {
                $seen[$real] = true;
            }
            if (!@is_file($abs) || !@is_readable($abs)) {
                continue;
            }
            $raw = @file_get_contents($abs, false, null, 0, 1048576);
            if (!is_string($raw)) {
                continue;
            }
            $this->bytesRead += strlen($raw);
            $parsed   = self::parseCnf($raw);
            $files[]  = ['path' => $rel, 'keys' => count($parsed['keys']), 'is_raad' => $rel === self::RAAD_CNF];
            foreach ($parsed['keys'] as $k => $v) {
                $keys[$k] = ['value' => $v, 'file' => $rel];
            }
            // الملفات المُضمَّنة تُقرأ بعد الملف الحالي وقبل بقية الطابور (ترتيب mysqld)
            $inject = [];
            foreach ($parsed['includes'] as $inc) {
                if ($inc['dir']) {
                    $dir  = $this->p($inc['path']);
                    $ents = @is_dir($dir) ? @scandir($dir) : false;
                    if ($ents === false) {
                        continue;
                    }
                    sort($ents, SORT_STRING);
                    foreach ($ents as $e) {
                        if (str_ends_with($e, '.cnf')) {
                            $inject[] = rtrim($inc['path'], '/') . '/' . $e;
                        }
                    }
                } else {
                    $inject[] = $inc['path'];
                }
            }
            array_splice($stack, 0, 0, $inject);
        }
        return ['files' => $files, 'keys' => $keys];
    }

    /**
     * تحليل ملف my.cnf: مفاتيح أقسام الخادم فقط + أسطر !include/!includedir.
     *
     * @return array{keys: array<string, string>, includes: array<int, array{path: string, dir: bool}>}
     */
    public static function parseCnf(string $raw): array
    {
        $keys     = [];
        $includes = [];
        $sec      = '';
        foreach (explode("\n", str_replace("\r\n", "\n", $raw)) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if ($line[0] === '!') {
                if (preg_match('/^!includedir\s+(\S+)/', $line, $m)) {
                    $includes[] = ['path' => rtrim($m[1], '/'), 'dir' => true];
                } elseif (preg_match('/^!include\s+(\S+)/', $line, $m)) {
                    $includes[] = ['path' => $m[1], 'dir' => false];
                }
                continue;
            }
            if ($line[0] === '[') {
                $sec = strtolower(trim(explode(']', $line, 2)[0], "[ \t"));
                continue;
            }
            if (!in_array($sec, self::SERVER_SECTIONS, true)) {
                continue;
            }
            // سطر تعليق لاحق بعد # أو ; (mysqld يقبله)
            $line = preg_replace('/\s+[#;].*$/', '', $line) ?? $line;
            [$k, $v] = array_pad(explode('=', $line, 2), 2, null);
            $k = strtolower(str_replace('-', '_', trim((string) $k)));
            if ($k === '' || !preg_match('/^[a-z0-9_]+$/', $k)) {
                continue;
            }
            $keys[$k] = $v === null ? '1' : trim(trim($v), "\"'");
        }
        return ['keys' => $keys, 'includes' => $includes];
    }

    /**
     * جدول الإعدادات: القيمة الحيّة، مصدرها، وهل تختلف عن الملفات (إعادة تشغيل معلّقة).
     *
     * @param array<string, string> $vars
     * @param array<string, array{value: string, file: string}> $fileKeys
     * @return array<string, array<string, mixed>>
     */
    private function settings(array $vars, array $fileKeys): array
    {
        $out = [];
        foreach (self::WATCHED as $name) {
            $live  = $vars[$name] ?? null;
            $entry = $fileKeys[$name] ?? null;
            $fileValue = $entry['value'] ?? null;
            $source = 'default';
            if ($entry !== null) {
                $source = $entry['file'] === self::RAAD_CNF ? 'raad' : 'file';
            }
            $liveBytes = $live !== null ? self::parseBytes($live) : null;
            $fileBytes = $fileValue !== null ? self::parseBytes($fileValue) : null;
            $pending = false;
            if ($fileValue !== null && $live !== null) {
                $pending = ($liveBytes !== null && $fileBytes !== null)
                    ? $liveBytes !== $fileBytes
                    : self::normalize($live) !== self::normalize($fileValue);
            }
            $out[$name] = [
                'value'      => $live,
                'bytes'      => $liveBytes,
                'source'     => $source,
                'file'       => $entry['file'] ?? null,
                'file_value' => $fileValue,
                'pending'    => $pending,
            ];
        }
        return $out;
    }

    private static function normalize(string $v): string
    {
        $v = strtolower(trim($v));
        return match ($v) { 'on', 'true' => '1', 'off', 'false' => '0', default => $v };
    }

    /**
     * «128M» / «1G» / «1048576» → بايت. أي شيء آخر (بما فيه السالب والعشري) → null.
     */
    public static function parseBytes(?string $v): ?int
    {
        if ($v === null) {
            return null;
        }
        $v = trim($v);
        if (!preg_match('/^(\d+)\s*([kmgt])?b?$/i', $v, $m)) {
            return null;
        }
        $n = (int) $m[1];
        return match (strtolower($m[2] ?? '')) {
            'k'     => $n * 1024,
            'm'     => $n * 1048576,
            'g'     => $n * 1073741824,
            't'     => $n * 1099511627776,
            default => $n,
        };
    }

    /** بايت → «128 MB» / «1.3 GB» */
    public static function humanBytes(?int $b): ?string
    {
        if ($b === null) {
            return null;
        }
        if ($b >= 1073741824) {
            return rtrim(rtrim(number_format($b / 1073741824, 2, '.', ''), '0'), '.') . ' GB';
        }
        if ($b >= 1048576) {
            return rtrim(rtrim(number_format($b / 1048576, 1, '.', ''), '0'), '.') . ' MB';
        }
        if ($b >= 1024) {
            return rtrim(rtrim(number_format($b / 1024, 1, '.', ''), '0'), '.') . ' KB';
        }
        return $b . ' B';
    }

    // ── الصحة المشتقة ───────────────────────────────────────────────────────

    /**
     * @param array<string, string> $v
     * @param array<string, string> $s
     * @return array<string, mixed>
     */
    private function health(array $v, array $s): array
    {
        $num = static fn (array $a, string $k): ?float => isset($a[$k]) && is_numeric($a[$k]) ? (float) $a[$k] : null;
        $int = static fn (array $a, string $k): ?int => isset($a[$k]) && is_numeric($a[$k]) ? (int) $a[$k] : null;

        $uptime = $int($s, 'uptime');

        // ── InnoDB buffer pool ──
        $req   = $num($s, 'innodb_buffer_pool_read_requests');
        $reads = $num($s, 'innodb_buffer_pool_reads');
        $hit   = ($req !== null && $reads !== null && $req > 0) ? (1 - $reads / $req) * 100 : null;
        $pTot  = $int($s, 'innodb_buffer_pool_pages_total');
        $pData = $int($s, 'innodb_buffer_pool_pages_data');
        $pFree = $int($s, 'innodb_buffer_pool_pages_free');
        $poolSize = self::parseBytes($v['innodb_buffer_pool_size'] ?? null);
        $pageSize = self::parseBytes($v['innodb_page_size'] ?? null) ?? 16384;
        $usedPct  = ($pTot !== null && $pTot > 0 && $pData !== null) ? $pData / $pTot * 100 : null;
        $bufferPool = [
            'size_bytes'    => $poolSize,
            'size_h'        => self::humanBytes($poolSize),
            'read_requests' => $req !== null ? (int) $req : null,
            'disk_reads'    => $reads !== null ? (int) $reads : null,
            'hit_rate'      => $hit !== null ? round($hit, 5) : null,
            'pages_total'   => $pTot,
            'pages_data'    => $pData,
            'pages_free'    => $pFree,
            'page_size'     => $pageSize,
            'used_bytes'    => $pData !== null ? $pData * $pageSize : null,
            'used_pct'      => $usedPct !== null ? round($usedPct, 1) : null,
            'full'          => $usedPct !== null ? $usedPct >= 95.0 : null,
            'reads_per_hour' => ($reads !== null && $uptime !== null && $uptime > 0) ? round($reads / ($uptime / 3600), 2) : null,
        ];

        // ── key buffer (MyISAM) ──
        $kSize   = self::parseBytes($v['key_buffer_size'] ?? null);
        $kBlock  = self::parseBytes($v['key_cache_block_size'] ?? null) ?? 1024;
        $kUsed   = $int($s, 'key_blocks_used');
        $kUnused = $int($s, 'key_blocks_unused');
        $kReq    = $int($s, 'key_read_requests');
        $kReads  = $int($s, 'key_reads');
        $kBlocks = ($kUsed !== null && $kUnused !== null) ? $kUsed + $kUnused : null;
        $keyBuffer = [
            'size_bytes'    => $kSize,
            'size_h'        => self::humanBytes($kSize),
            'block_size'    => $kBlock,
            'blocks_used'   => $kUsed,
            'blocks_unused' => $kUnused,
            'blocks_total'  => $kBlocks,
            'used_bytes'    => $kUsed !== null ? $kUsed * $kBlock : null,
            'used_pct'      => ($kBlocks !== null && $kBlocks > 0 && $kUsed !== null) ? round($kUsed / $kBlocks * 100, 4) : null,
            'read_requests' => $kReq,
            'disk_reads'    => $kReads,
            'requests_per_hour' => ($kReq !== null && $uptime !== null && $uptime > 0) ? round($kReq / ($uptime / 3600), 3) : null,
        ];

        // ── الاتصالات + ذاكرة الاتصال الواحد ──
        $maxConn = $int($v, 'max_connections');
        $peak    = $int($s, 'max_used_connections');
        $conns   = $int($s, 'connections');
        $aborted = $int($s, 'aborted_connects');
        $perConn = 0;
        $perConnParts = [];
        foreach (self::PER_CONN_VARS as $pv) {
            $b = self::parseBytes($v[$pv] ?? null);
            $perConnParts[$pv] = $b;
            $perConn += (int) $b;
        }
        $connections = [
            'max_connections'  => $maxConn,
            'peak_used'        => $peak,
            'peak_pct'         => ($maxConn !== null && $maxConn > 0 && $peak !== null) ? round($peak / $maxConn * 100, 1) : null,
            'threads_connected' => $int($s, 'threads_connected'),
            'total'            => $conns,
            'aborted'          => $aborted,
            'aborted_pct'      => ($conns !== null && $conns > 0 && $aborted !== null) ? round($aborted / $conns * 100, 3) : null,
            'per_conn_bytes'   => $perConn,
            'per_conn_mb'      => round($perConn / 1048576, 2),
            'per_conn_parts'   => $perConnParts,
            'worst_case_mb'    => $maxConn !== null ? round($maxConn * $perConn / 1048576, 1) : null,
            'peak_case_mb'     => $peak !== null ? round($peak * $perConn / 1048576, 1) : null,
        ];

        // ── الجداول المؤقتة ──
        $tmp     = $int($s, 'created_tmp_tables');
        $tmpDisk = $int($s, 'created_tmp_disk_tables');
        $tempTables = [
            'created'      => $tmp,
            'on_disk'      => $tmpDisk,
            'disk_pct'     => ($tmp !== null && $tmp > 0 && $tmpDisk !== null) ? round($tmpDisk / $tmp * 100, 1) : null,
            'tmp_table_size'      => self::parseBytes($v['tmp_table_size'] ?? null),
            'max_heap_table_size' => self::parseBytes($v['max_heap_table_size'] ?? null),
        ];

        // ── كاش الجداول ──
        $opened = $int($s, 'opened_tables');
        $misses = $int($s, 'table_open_cache_misses');
        $hits   = $int($s, 'table_open_cache_hits');
        $tableCache = [
            'table_open_cache' => $int($v, 'table_open_cache'),
            'table_definition_cache' => $int($v, 'table_definition_cache'),
            'open_files_limit' => $int($v, 'open_files_limit'),
            'opened_tables'    => $opened,
            'misses'           => $misses,
            'hits'             => $hits,
            'miss_pct'         => ($misses !== null && $hits !== null && $misses + $hits > 0)
                ? round($misses / ($misses + $hits) * 100, 3) : null,
            'misses_per_hour'  => ($misses !== null && $uptime !== null && $uptime > 0) ? round($misses / ($uptime / 3600), 1) : null,
        ];

        // ── المعدّلات (متوسطات منذ الإقلاع) ──
        $questions = $int($s, 'questions');
        $slow      = $int($s, 'slow_queries');
        $writes = 0;
        foreach (['com_insert', 'com_update', 'com_delete', 'com_replace'] as $c) {
            $writes += (int) ($int($s, $c) ?? 0);
        }
        $rates = [
            'uptime_s'          => $uptime,
            'uptime_hours'      => $uptime !== null ? round($uptime / 3600, 2) : null,
            'uptime_days'       => $uptime !== null ? round($uptime / 86400, 2) : null,
            'questions'         => $questions,
            'queries_per_s'     => ($questions !== null && $uptime !== null && $uptime > 0) ? round($questions / $uptime, 2) : null,
            'connections_per_s' => ($conns !== null && $uptime !== null && $uptime > 0) ? round($conns / $uptime, 2) : null,
            'writes'            => $writes,
            'writes_per_s'      => ($uptime !== null && $uptime > 0) ? round($writes / $uptime, 2) : null,
            'slow_queries'      => $slow,
            'log_written_bytes' => $int($s, 'innodb_os_log_written'),
            'log_written_per_hour' => ($int($s, 'innodb_os_log_written') !== null && $uptime !== null && $uptime > 0)
                ? (int) round(((int) $int($s, 'innodb_os_log_written')) / ($uptime / 3600)) : null,
            'note'              => Lang::t('كل المعدّلات متوسطات منذ إقلاع الخادم، لا قياس للحظة الحالية'),
        ];

        // ── الخيوط (thread cache) ──
        $tCreated = $int($s, 'threads_created');
        $threads = [
            'created'           => $tCreated,
            'cached'            => $int($s, 'threads_cached'),
            'running'           => $int($s, 'threads_running'),
            'connections'       => $conns,
            'thread_cache_size' => $int($v, 'thread_cache_size'),
            'cache_hit_pct'     => ($tCreated !== null && $conns !== null && $conns > 0)
                ? round(max(0.0, 100 - $tCreated / $conns * 100), 2) : null,
        ];

        // ── الربط والفرز والأقفال ──
        $perHour = static fn (?int $n): ?float => ($n !== null && $uptime !== null && $uptime > 0) ? round($n / ($uptime / 3600), 2) : null;
        $fullJoin = $int($s, 'select_full_join');
        $merge    = $int($s, 'sort_merge_passes');
        $sorts    = (int) ($int($s, 'sort_scan') ?? 0) + (int) ($int($s, 'sort_range') ?? 0);
        $lWait    = $int($s, 'table_locks_waited');
        $lImm     = $int($s, 'table_locks_immediate');
        $queries = [
            'select_full_join'       => $fullJoin,
            'full_join_per_hour'     => $perHour($fullJoin),
            'select_range_check'     => $int($s, 'select_range_check'),
            'sort_merge_passes'      => $merge,
            'sorts'                  => $sorts,
            'sort_merge_pct'         => ($merge !== null && $sorts > 0) ? round($merge / $sorts * 100, 2) : null,
            'sort_buffer_size_h'     => self::humanBytes(self::parseBytes($v['sort_buffer_size'] ?? null)),
            'table_locks_waited'     => $lWait,
            'table_locks_immediate'  => $lImm,
            'table_locks_waited_pct' => ($lWait !== null && $lImm !== null && $lWait + $lImm > 0)
                ? round($lWait / ($lWait + $lImm) * 100, 3) : null,
        ];

        // ── متغيّرات المتانة (null = غير معروف) ──
        $bool = static fn (?string $x): ?bool => $x === null ? null : self::normalize($x) === '1';
        $serverVars = [
            'log_bin'                    => $bool($v['log_bin'] ?? null),
            'expire_logs_days'           => isset($v['expire_logs_days']) && is_numeric($v['expire_logs_days']) ? (float) $v['expire_logs_days'] : null,
            'binlog_expire_logs_seconds' => $int($v, 'binlog_expire_logs_seconds'),
            'innodb_file_per_table'      => $bool($v['innodb_file_per_table'] ?? null),
            'performance_schema'         => $bool($v['performance_schema'] ?? null),
        ];

        return [
            'buffer_pool' => $bufferPool,
            'key_buffer'  => $keyBuffer,
            'connections' => $connections,
            'temp_tables' => $tempTables,
            'table_cache' => $tableCache,
            'rates'       => $rates,
            'threads'     => $threads,
            'queries'     => $queries,
            'server_vars' => $serverVars,
        ];
    }

    // ── التخزين ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function storage(bool $online): array
    {
        $empty = ['table_count' => null, 'skipped' => false, 'engines' => [], 'top_tables' => [], 'databases' => []];
        if (!$online) {
            return $empty;
        }
        $not = self::notInSchemas();
        $cnt = $this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA NOT IN ({$not})");
        $count = is_numeric($cnt) ? (int) $cnt : null;
        $empty['table_count'] = $count;
        if ($count === null) {
            $this->note(Lang::t('تعذّر عدّ الجداول من information_schema'));
            return $empty;
        }
        if ($count > $this->tableGuard) {
            $empty['skipped'] = true;
            $this->note(Lang::t('عدد الجداول {0} أكبر من الحدّ {1} — تُخطّى استعلامات الحجم لكل جدول (بطيئة جداً)', $count, $this->tableGuard));
            return $empty;
        }

        $engines = [];
        foreach ($this->query(
            "SELECT ENGINE, COUNT(*), SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA NOT IN ({$not}) AND ENGINE IS NOT NULL GROUP BY ENGINE"
        ) ?? [] as $r) {
            $bytes = (int) ($r[2] ?? 0);
            $engines[] = ['engine' => (string) ($r[0] ?? ''), 'tables' => (int) ($r[1] ?? 0),
                          'bytes' => $bytes, 'mb' => round($bytes / 1048576, 1)];
        }
        usort($engines, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        $top = [];
        $n   = self::TOP_TABLES;
        foreach ($this->query(
            "SELECT TABLE_SCHEMA, TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH AS SZ"
            . " FROM information_schema.TABLES WHERE TABLE_SCHEMA NOT IN ({$not}) AND ENGINE IS NOT NULL"
            . " ORDER BY SZ DESC LIMIT {$n}"
        ) ?? [] as $r) {
            $bytes = (int) ($r[4] ?? 0);
            $top[] = ['database' => (string) ($r[0] ?? ''), 'table' => (string) ($r[1] ?? ''),
                      'engine' => (string) ($r[2] ?? ''), 'rows' => (int) ($r[3] ?? 0),
                      'bytes' => $bytes, 'mb' => round($bytes / 1048576, 1)];
        }

        $dbs = [];
        foreach ($this->query(
            "SELECT TABLE_SCHEMA, COUNT(*), SUM(DATA_LENGTH + INDEX_LENGTH) AS SZ FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA NOT IN ({$not}) GROUP BY TABLE_SCHEMA ORDER BY SZ DESC"
        ) ?? [] as $r) {
            $bytes = (int) ($r[2] ?? 0);
            $dbs[] = ['database' => (string) ($r[0] ?? ''), 'tables' => (int) ($r[1] ?? 0),
                      'bytes' => $bytes, 'mb' => round($bytes / 1048576, 1)];
        }

        $totalBytes = array_sum(array_column($engines, 'bytes'));
        return ['table_count' => $count, 'skipped' => false, 'engines' => $engines,
                'top_tables' => $top, 'databases' => $dbs,
                'total_bytes' => $totalBytes, 'total_mb' => round($totalBytes / 1048576, 1)];
    }

    private static function notInSchemas(): string
    {
        return "'" . implode("','", self::SYSTEM_SCHEMAS) . "'";
    }

    /** اسم مخطط/جدول آمن للاستعمال داخل backticks (حروف MySQL المسموحة فقط) */
    public static function safeIdent(string $s): ?string
    {
        return preg_match('/^[A-Za-z0-9_$\x{0080}-\x{FFFF}]{1,64}$/u', $s) === 1 ? $s : null;
    }

    // ── الفحص الشامل (بديل MySQLTuner): الحسابات، الجداول، سجل الأخطاء ──────

    /**
     * @param array<string, string> $v
     * @param array<string, mixed> $storage
     * @return array<string, mixed>
     */
    private function audit(bool $online, array $v, array $storage): array
    {
        $out = [
            'users'      => ['available' => false],
            'test_db'    => null,
            'myisam'     => ['count' => 0, 'tables' => []],
            'fragmented' => [],
            'no_pk'      => ['tables' => [], 'truncated' => false],
            'autoinc'    => [],
            'error_log'  => $this->errorLog($v),
            'tables_skipped' => false,
        ];
        if (!$online) {
            return $out;
        }
        $out['users'] = $this->auditUsers(strtolower((string) ($v['hostname'] ?? '')));
        $test = $this->scalar("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'test'");
        if (is_numeric($test)) {
            $tables = (int) $test > 0 ? $this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'test'") : '0';
            $out['test_db'] = ['exists' => (int) $test > 0, 'tables' => is_numeric($tables) ? (int) $tables : 0];
        }
        if (($storage['skipped'] ?? false) === true || $storage['table_count'] === null) {
            $out['tables_skipped'] = true;
            return $out;
        }
        $not = self::notInSchemas();
        $n   = self::AUDIT_LIST;

        // MyISAM: العدد من محركات التخزين، والقائمة الأكبر أولاً
        foreach ($storage['engines'] ?? [] as $e) {
            if (strcasecmp((string) $e['engine'], 'MyISAM') === 0) {
                $out['myisam']['count'] = (int) $e['tables'];
            }
        }
        if ($out['myisam']['count'] > 0) {
            foreach ($this->query(
                "SELECT TABLE_SCHEMA, TABLE_NAME, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH AS SZ FROM information_schema.TABLES"
                . " WHERE TABLE_SCHEMA NOT IN ({$not}) AND ENGINE = 'MyISAM' AND TABLE_TYPE = 'BASE TABLE' ORDER BY SZ DESC LIMIT {$n}"
            ) ?? [] as $r) {
                $b = (int) ($r[3] ?? 0);
                $out['myisam']['tables'][] = ['database' => (string) $r[0], 'table' => (string) $r[1],
                                              'rows' => (int) ($r[2] ?? 0), 'bytes' => $b, 'mb' => round($b / 1048576, 1)];
            }
        }

        // التجزئة: DATA_FREE. InnoDB في tablespace مشترك يُبلغ نفس DATA_FREE لكل جداوله (مساحة ibdata1
        // الحرة لا الجدول) — فتُستبعد قيم InnoDB المتكررة، وكل InnoDB إن كان file_per_table مطفأ.
        $fpt  = isset($v['innodb_file_per_table']) ? self::normalize($v['innodb_file_per_table']) === '1' : true;
        $min  = self::FRAG_MIN_BYTES;
        $rows = $this->query(
            "SELECT TABLE_SCHEMA, TABLE_NAME, ENGINE, DATA_LENGTH + INDEX_LENGTH AS SZ, DATA_FREE FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA NOT IN ({$not}) AND TABLE_TYPE = 'BASE TABLE' AND DATA_FREE >= {$min}"
            . " ORDER BY DATA_FREE DESC LIMIT 200"
        ) ?? [];
        $freq = [];
        foreach ($rows as $r) {
            if (strcasecmp((string) ($r[2] ?? ''), 'InnoDB') === 0) {
                $freq[(string) $r[4]] = ($freq[(string) $r[4]] ?? 0) + 1;
            }
        }
        foreach ($rows as $r) {
            $engine = (string) ($r[2] ?? '');
            $size   = (int) ($r[3] ?? 0);
            $free   = (int) ($r[4] ?? 0);
            $innodb = strcasecmp($engine, 'InnoDB') === 0;
            if ($innodb && (!$fpt || ($freq[(string) $r[4]] ?? 0) > 1)) {
                continue;
            }
            $pct = $size + $free > 0 ? $free / ($size + $free) * 100 : 0;
            if ($pct < self::FRAG_MIN_PCT || count($out['fragmented']) >= $n) {
                continue;
            }
            $out['fragmented'][] = ['database' => (string) $r[0], 'table' => (string) $r[1], 'engine' => $engine,
                                    'bytes' => $size, 'mb' => round($size / 1048576, 1), 'free_bytes' => $free,
                                    'free_mb' => round($free / 1048576, 1), 'free_pct' => round($pct, 1)];
        }

        // InnoDB بلا مفتاح أساسي
        $lim  = $n + 1;
        $rows = $this->query(
            "SELECT t.TABLE_SCHEMA, t.TABLE_NAME, t.TABLE_ROWS FROM information_schema.TABLES t"
            . " LEFT JOIN information_schema.TABLE_CONSTRAINTS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA"
            . " AND c.TABLE_NAME = t.TABLE_NAME AND c.CONSTRAINT_TYPE = 'PRIMARY KEY'"
            . " WHERE t.TABLE_SCHEMA NOT IN ({$not}) AND t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB'"
            . " AND c.CONSTRAINT_NAME IS NULL ORDER BY t.TABLE_ROWS DESC LIMIT {$lim}"
        ) ?? [];
        $out['no_pk']['truncated'] = count($rows) > $n;
        foreach (array_slice($rows, 0, $n) as $r) {
            $out['no_pk']['tables'][] = ['database' => (string) $r[0], 'table' => (string) $r[1], 'rows' => (int) ($r[2] ?? 0)];
        }

        // AUTO_INCREMENT: القيمة التالية مقابل أقصى قيمة لنوع العمود
        foreach ($this->query(
            "SELECT t.TABLE_SCHEMA, t.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_TYPE, t.AUTO_INCREMENT FROM information_schema.TABLES t"
            . " JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME"
            . " AND c.EXTRA LIKE '%auto_increment%'"
            . " WHERE t.TABLE_SCHEMA NOT IN ({$not}) AND t.AUTO_INCREMENT IS NOT NULL"
        ) ?? [] as $r) {
            $max  = DbAudit::intTypeMax((string) ($r[3] ?? ''));
            $next = is_numeric($r[4] ?? null) ? (float) $r[4] : null;
            if ($max === null || $next === null || $max <= 0) {
                continue;
            }
            $pct = $next / $max * 100;
            if ($pct < self::AUTOINC_LIST_PCT) {
                continue;
            }
            $out['autoinc'][] = ['database' => (string) $r[0], 'table' => (string) $r[1], 'column' => (string) $r[2],
                                 'type' => (string) $r[3], 'next' => (string) $r[4], 'max' => (string) $max, 'pct' => round($pct, 1)];
        }
        usort($out['autoinc'], static fn (array $a, array $b): int => $b['pct'] <=> $a['pct']);
        $out['autoinc'] = array_slice($out['autoinc'], 0, $n);
        return $out;
    }

    /**
     * حسابات MySQL: مجهولون، بلا كلمة سر، root من الخارج. لا تُعاد أي بصمة كلمة سر — فقط user@host.
     *
     * @return array<string, mixed>
     */
    private function auditUsers(string $hostname): array
    {
        // MariaDB < 10.4 تحفظ البصمة في Password؛ MySQL 5.7+ لا عمود Password
        $before = count($this->notes);
        $rows = $this->query('SELECT User, Host, plugin, authentication_string, Password FROM mysql.user');
        if ($rows === null) {
            array_splice($this->notes, $before);   // الفشل متوقّع على MySQL 5.7+ — ليس ملاحظة للمستخدم
            $rows = $this->query('SELECT User, Host, plugin, authentication_string FROM mysql.user');
        }
        if (!is_array($rows)) {
            $this->note(Lang::t('تعذّرت قراءة mysql.user — فحص أمان الحسابات غير متاح (يحتاج صلاحية root)'));
            return ['available' => false];
        }
        $local = array_merge(self::LOCAL_HOSTS, $hostname !== '' ? [$hostname] : []);
        $out = ['available' => true, 'total' => count($rows), 'anonymous' => [], 'empty_password' => [],
                'remote_root' => [], 'wildcard_hosts' => 0];
        foreach ($rows as $r) {
            $user = (string) ($r[0] ?? '');
            $host = (string) ($r[1] ?? '');
            $plugin = strtolower((string) ($r[2] ?? ''));
            $hash = (string) ($r[3] ?? '') . (string) ($r[4] ?? '');
            if ($user === '') {
                $out['anonymous'][] = $host;
                continue;
            }
            if (in_array($user, self::LOCKED_SYSTEM_USERS, true)) {
                continue;
            }
            if ($host === '%') {
                $out['wildcard_hosts']++;
            }
            if ($hash === '' && in_array($plugin, self::PASSWORD_PLUGINS, true)) {
                $out['empty_password'][] = $user . '@' . $host;
            }
            if ($user === 'root' && !in_array(strtolower($host), $local, true)) {
                $out['remote_root'][] = $host;
            }
        }
        return $out;
    }

    /**
     * ذيل سجل الأخطاء: عدد [ERROR]/[Warning] في آخر ERRLOG_DAYS يوماً وآخر الأخطاء.
     *
     * @param array<string, string> $v
     * @return array<string, mixed>
     */
    private function errorLog(array $v): array
    {
        $file = trim((string) ($v['log_error'] ?? ''));
        if ($file !== '' && $file[0] !== '/' && isset($v['datadir'])) {
            $file = rtrim((string) $v['datadir'], '/') . '/' . ltrim($file, './');
        }
        $out = ['file' => $file !== '' ? $file : null, 'readable' => false, 'size_bytes' => null,
                'recent_errors' => 0, 'recent_warnings' => 0, 'last_errors' => []];
        if ($file === '' || $file[0] !== '/') {
            return $out;
        }
        $abs = $this->p($file);
        if (!@is_file($abs) || !@is_readable($abs)) {
            return $out;
        }
        $size = (int) @filesize($abs);
        $out['size_bytes'] = $size;
        $out['readable']   = true;
        $fh = @fopen($abs, 'rb');
        if ($fh === false) {
            return $out;
        }
        $start = max(0, $size - self::ERRLOG_MAX_BYTES);
        if ($start > 0) {
            @fseek($fh, $start);
        }
        $data = (string) @stream_get_contents($fh, self::ERRLOG_MAX_BYTES);
        @fclose($fh);
        $this->bytesRead += strlen($data);
        $since = $this->now - self::ERRLOG_DAYS * 86400;
        $errors = [];
        foreach (explode("\n", $data) as $line) {
            $isErr  = stripos($line, '[ERROR]') !== false;
            $isWarn = !$isErr && stripos($line, '[Warning]') !== false;
            if (!$isErr && !$isWarn) {
                continue;
            }
            $ts = self::logLineTime($line);
            if ($ts === null || $ts < $since) {
                continue;
            }
            if ($isErr) {
                $out['recent_errors']++;
                $errors[] = mb_strimwidth(trim($line), 0, 300, '…', 'UTF-8');
            } else {
                $out['recent_warnings']++;
            }
        }
        $out['last_errors'] = array_slice($errors, -self::ERRLOG_SHOW);
        return $out;
    }

    /** وقت سطر سجل الأخطاء: «2026-12-01 10:22:33» أو «2026-12-01T10:22:33.1Z» أو «261201 10:22:33» القديم */
    public static function logLineTime(string $line): ?int
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $line, $m)) {
            $t = strtotime($m[1] . ' ' . $m[2] . ' UTC');
            return $t === false ? null : $t;
        }
        if (preg_match('/^\s?(\d{2})(\d{2})(\d{2})\s+(\d{1,2}:\d{2}:\d{2})/', $line, $m)) {
            $t = strtotime("20{$m[1]}-{$m[2]}-{$m[3]} {$m[4]} UTC");
            return $t === false ? null : $t;
        }
        return null;
    }

    // ── ووردبريس: autoload لكل موقع ────────────────────────────────────────

    /**
     * جداول *options في كل قاعدة (أي بادئة) → عدد صفوف autoload وحجمها وأثقل الخيارات.
     *
     * @param array<string, mixed> $storage
     * @return array<string, mixed>
     */
    private function wordpress(bool $online, array $storage): array
    {
        $out = ['sites' => [], 'scanned' => 0, 'skipped' => [], 'total_autoload_bytes' => 0];
        if (!$online) {
            return $out;
        }
        if (($storage['skipped'] ?? false) === true) {
            $this->note(Lang::t('تُخطّى قراءة autoload ووردبريس (عدد الجداول تجاوز الحد)'));
            return $out;
        }
        $not  = self::notInSchemas();
        $rows = $this->query(
            "SELECT TABLE_SCHEMA, TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA NOT IN ({$not}) AND TABLE_NAME LIKE '%options'"
            . " ORDER BY TABLE_SCHEMA, TABLE_NAME"
        );
        if (!is_array($rows)) {
            $this->note(Lang::t('تعذّر البحث عن جداول options'));
            return $out;
        }
        $yes = "'" . implode("','", self::AUTOLOAD_YES) . "'";
        foreach ($rows as $r) {
            $db  = self::safeIdent((string) ($r[0] ?? ''));
            $tbl = self::safeIdent((string) ($r[1] ?? ''));
            $est = is_numeric($r[2] ?? null) ? (int) $r[2] : 0;
            if ($db === null || $tbl === null) {
                continue;
            }
            if ($est > self::WP_MAX_ROWS) {
                $out['skipped'][] = ['database' => (string) $r[0], 'table' => (string) $r[1],
                                     'reason' => Lang::t('عدد الصفوف التقديري {0} غير معقول لجدول options', $est)];
                continue;
            }
            if ($out['scanned'] >= self::WP_MAX_SITES) {
                $out['skipped'][] = ['database' => (string) $r[0], 'table' => (string) $r[1],
                                     'reason' => Lang::t('تجاوز حدّ عدد المواقع المفحوصة')];
                continue;
            }
            $out['scanned']++;
            $sum = $this->query(
                "SELECT COUNT(*), COALESCE(SUM(LENGTH(option_value)), 0) FROM `{$db}`.`{$tbl}` WHERE autoload IN ({$yes})"
            );
            if (!is_array($sum) || $sum === []) {
                $out['skipped'][] = ['database' => $db, 'table' => $tbl, 'reason' => Lang::t('ليس جدول options ووردبريس (لا عمود autoload)')];
                continue;
            }
            $count = (int) ($sum[0][0] ?? 0);
            $bytes = (int) ($sum[0][1] ?? 0);
            $topN  = self::AUTOLOAD_TOP;
            $top   = [];
            foreach ($this->query(
                "SELECT option_name, LENGTH(option_value) AS L FROM `{$db}`.`{$tbl}`"
                . " WHERE autoload IN ({$yes}) ORDER BY L DESC LIMIT {$topN}"
            ) ?? [] as $t) {
                $top[] = ['option' => (string) ($t[0] ?? ''), 'bytes' => (int) ($t[1] ?? 0),
                          'kb' => round(((int) ($t[1] ?? 0)) / 1024, 1)];
            }
            $out['sites'][] = [
                'database'       => $db,
                'table'          => $tbl,
                'prefix'         => substr($tbl, 0, max(0, strlen($tbl) - strlen('options'))),
                'autoload_rows'  => $count,
                'autoload_bytes' => $bytes,
                'autoload_kb'    => round($bytes / 1024, 1),
                'top_options'    => $top,
            ];
            $out['total_autoload_bytes'] += $bytes;
        }
        usort($out['sites'], static fn (array $a, array $b): int => $b['autoload_bytes'] <=> $a['autoload_bytes']);
        return $out;
    }

    // ── سجل الاستعلامات البطيئة ─────────────────────────────────────────────

    /**
     * @param array<string, string> $v
     * @param array<string, string> $s
     * @return array<string, mixed>
     */
    private function slowlog(array $v, array $s): array
    {
        $on   = isset($v['slow_query_log']) && self::normalize($v['slow_query_log']) === '1';
        $lqt  = isset($v['long_query_time']) && is_numeric($v['long_query_time']) ? (float) $v['long_query_time'] : null;
        $path = $v['slow_query_log_file'] ?? null;
        $out  = [
            'enabled'         => $on,
            'long_query_time' => $lqt,
            'output'          => $v['log_output'] ?? null,
            'file'            => $path,
            'size_bytes'      => null,
            'readable'        => false,
            'slow_queries'    => isset($s['slow_queries']) && is_numeric($s['slow_queries']) ? (int) $s['slow_queries'] : null,
            'parsed'          => null,
        ];
        if (!is_string($path) || $path === '') {
            return $out;
        }
        $abs = $this->p($path);
        if (!@is_file($abs) || !@is_readable($abs)) {
            return $out;
        }
        $size = @filesize($abs);
        $out['size_bytes'] = $size === false ? null : $size;
        $out['size_mb']    = $size === false ? null : round($size / 1048576, 2);
        $out['readable']   = true;
        $cap   = min($this->slowlogMaxBytes, $size === false ? $this->slowlogMaxBytes : $size);
        $fh    = @fopen($abs, 'rb');
        if ($fh === false) {
            return $out;
        }
        $start = max(0, ($size === false ? 0 : $size) - $cap);
        if ($start > 0) {
            @fseek($fh, $start);
        }
        $data = @stream_get_contents($fh, $cap);
        @fclose($fh);
        if (!is_string($data)) {
            return $out;
        }
        $this->bytesRead += strlen($data);
        if ($start > 0) {
            $nl   = strpos($data, "\n");
            $data = $nl === false ? '' : substr($data, $nl + 1);
        }
        $out['parsed'] = self::parseSlowLog($data, $start > 0);
        return $out;
    }

    /**
     * تحليل سجل البطء: تجميع حسب النمط المُطبَّع (الثوابت وقوائم IN → ?).
     *
     * @return array<string, mixed>
     */
    public static function parseSlowLog(string $text, bool $truncated = false): array
    {
        $entries   = 0;
        $patterns  = [];
        $cur       = null;
        $sqlBuf    = '';
        $flush = static function () use (&$cur, &$sqlBuf, &$patterns, &$entries): void {
            if ($cur === null) {
                return;
            }
            $sql = trim($sqlBuf);
            if ($sql !== '') {
                $norm = self::normalizeQuery($sql);
                $key  = md5($norm);
                if (!isset($patterns[$key])) {
                    $patterns[$key] = ['pattern' => $norm, 'count' => 0, 'total_time_s' => 0.0, 'max_time_s' => 0.0,
                                       'rows_examined' => 0, 'rows_sent' => 0, 'databases' => []];
                }
                $p = &$patterns[$key];
                $p['count']++;
                $p['total_time_s']  += $cur['time'];
                $p['max_time_s']     = max($p['max_time_s'], $cur['time']);
                $p['rows_examined'] += $cur['examined'];
                $p['rows_sent']     += $cur['sent'];
                if ($cur['db'] !== null && !in_array($cur['db'], $p['databases'], true)) {
                    $p['databases'][] = $cur['db'];
                }
                unset($p);
                $entries++;
            }
            $cur    = null;
            $sqlBuf = '';
        };

        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            if ($entries >= self::SLOWLOG_MAX_ENTRIES) {
                $truncated = true;
                break;
            }
            if (str_starts_with($line, '# Time:')) {
                $flush();
                continue;
            }
            if (str_starts_with($line, '# User@Host:')) {
                $flush();
                $cur = ['time' => 0.0, 'examined' => 0, 'sent' => 0, 'db' => null];
                continue;
            }
            if (str_starts_with($line, '# Thread_id:') || str_starts_with($line, '# Schema:')) {
                if ($cur !== null && preg_match('/Schema:\s*(\S+)/', $line, $m) && $m[1] !== '') {
                    $cur['db'] = $m[1];
                }
                continue;
            }
            if (str_starts_with($line, '# Query_time:')) {
                if ($cur === null) {
                    $cur = ['time' => 0.0, 'examined' => 0, 'sent' => 0, 'db' => null];
                }
                if (preg_match('/Query_time:\s*([\d.]+)/', $line, $m)) {
                    $cur['time'] = (float) $m[1];
                }
                if (preg_match('/Rows_examined:\s*(\d+)/', $line, $m)) {
                    $cur['examined'] = (int) $m[1];
                }
                if (preg_match('/Rows_sent:\s*(\d+)/', $line, $m)) {
                    $cur['sent'] = (int) $m[1];
                }
                continue;
            }
            if ($line !== '' && $line[0] === '#') {
                continue;
            }
            if ($cur === null) {
                continue;
            }
            $t = ltrim($line);
            if (preg_match('/^(use\s|SET\s+timestamp|SET\s+NAMES|\/\*)/i', $t)) {
                if (preg_match('/^use\s+`?([A-Za-z0-9_$]+)`?/i', $t, $m)) {
                    $cur['db'] = $m[1];
                }
                continue;
            }
            $sqlBuf .= ' ' . $t;
        }
        $flush();

        foreach ($patterns as &$p) {
            $p['total_time_s'] = round($p['total_time_s'], 3);
            $p['max_time_s']   = round($p['max_time_s'], 3);
            $p['avg_time_s']   = round($p['total_time_s'] / max(1, $p['count']), 3);
            $p['avg_examined'] = (int) round($p['rows_examined'] / max(1, $p['count']));
            $p['avg_sent']     = (int) round($p['rows_sent'] / max(1, $p['count']));
        }
        unset($p);
        $list = array_values($patterns);

        $byCount = $list;
        usort($byCount, static fn (array $a, array $b): int => [$b['count'], $b['total_time_s']] <=> [$a['count'], $a['total_time_s']]);
        $byTime = $list;
        usort($byTime, static fn (array $a, array $b): int => [$b['total_time_s'], $b['count']] <=> [$a['total_time_s'], $a['count']]);

        return [
            'entries'    => $entries,
            'patterns'   => count($list),
            'truncated'  => $truncated,
            'by_count'   => array_slice($byCount, 0, self::SLOWLOG_TOP),
            'by_time'    => array_slice($byTime, 0, self::SLOWLOG_TOP),
        ];
    }

    /** تطبيع استعلام: الثوابت والنصوص وقوائم IN → ? ، والمسافات → واحدة */
    public static function normalizeQuery(string $sql): string
    {
        $s = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        $s = rtrim($s, ';');
        $s = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", '?', $s) ?? $s;
        $s = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '?', $s) ?? $s;
        $s = preg_replace('/\b0x[0-9a-fA-F]+\b/', '?', $s) ?? $s;
        $s = preg_replace('/(?<![A-Za-z0-9_$.])-?\d+(?:\.\d+)?/', '?', $s) ?? $s;
        $s = preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?)', $s) ?? $s;
        $s = preg_replace('/(\(\s*\?(?:\s*,\s*\?)+\s*\))(\s*,\s*\(\s*\?(?:\s*,\s*\?)+\s*\))+/', '$1', $s) ?? $s;
        return trim($s);
    }

    // ── ميزانية الذاكرة عبر السيرفر كله ────────────────────────────────────

    /**
     * MemTotal مقابل: أسوأ حالة PHP-FPM + Apache + nginx + (ذاكرة MariaDB العامة + أسوأ حالة الاتصالات).
     *
     * @param array<string, string> $v
     * @return array<string, mixed>
     */
    public function budget(array $v): array
    {
        $mem     = $this->readMeminfo();
        $memTotal = isset($mem['MemTotal']) ? (int) round($mem['MemTotal'] / 1024) : 0;
        $procs   = $this->procRss();
        $php     = $this->phpWorstCase();

        $globalBytes = 0;
        $globalParts = [];
        foreach (self::GLOBAL_VARS as $g) {
            $b = self::parseBytes($v[$g] ?? null);
            if ($b !== null && $b > 0) {
                $globalParts[$g] = $b;
                $globalBytes += $b;
            }
        }
        $perConn = 0;
        foreach (self::PER_CONN_VARS as $pv) {
            $perConn += (int) self::parseBytes($v[$pv] ?? null);
        }
        $maxConn   = isset($v['max_connections']) && is_numeric($v['max_connections']) ? (int) $v['max_connections'] : 0;
        $globalMb  = round($globalBytes / 1048576, 1);
        $connMb    = round($maxConn * $perConn / 1048576, 1);
        $mysqlMb   = round($globalMb + $connMb, 1);
        $apacheMb  = $procs['apache'];
        $nginxMb   = $procs['nginx'];
        $committed = $php['worst_mb'] + $apacheMb + $nginxMb + $mysqlMb + self::OS_RESERVE_MB;
        $free      = round($memTotal - $committed, 1);

        return [
            'mem_total_mb'        => $memTotal,
            'mem_available_mb'    => isset($mem['MemAvailable']) ? (int) round($mem['MemAvailable'] / 1024) : null,
            'php_worst_mb'        => $php['worst_mb'],
            'php_source'          => $php['source'],
            'php_pools'           => $php['pools'],
            'php_max_children'    => $php['max_children'],
            'php_avg_rss_mb'      => $php['avg_rss_mb'],
            'apache_rss_mb'       => $apacheMb,
            'nginx_rss_mb'        => $nginxMb,
            'mysql_rss_mb'        => $procs['mysql'],
            'mysql_global_mb'     => $globalMb,
            'mysql_global_parts'  => $globalParts,
            'mysql_per_conn_mb'   => round($perConn / 1048576, 2),
            'mysql_conn_worst_mb' => $connMb,
            'mysql_total_mb'      => $mysqlMb,
            'os_reserve_mb'       => self::OS_RESERVE_MB,
            'committed_mb'        => round($committed, 1),
            'free_mb'             => $free,
            'used_pct'            => $memTotal > 0 ? round($committed / $memTotal * 100, 1) : null,
            'note'                => Lang::t('أسوأ حالة: كل عمليات PHP-FPM وكل اتصالات MariaDB مشغولة في اللحظة نفسها'),
        ];
    }

    /** @return array<string, int> kB */
    private function readMeminfo(): array
    {
        $out = [];
        $f   = $this->p('/proc/meminfo');
        $raw = @is_file($f) ? @file_get_contents($f, false, null, 0, 65536) : false;
        if (!is_string($raw)) {
            $this->note(Lang::t('تعذّرت قراءة /proc/meminfo — ميزانية الذاكرة غير متاحة'));
            return $out;
        }
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $out[$m[1]] = (int) $m[2];
            }
        }
        return $out;
    }

    /**
     * RSS الحالي بالميغابايت لكل نوع عملية (php/apache/nginx/mysql) + متوسط عملية PHP.
     *
     * @return array<string, float>
     */
    private function procRss(): array
    {
        $out = ['php' => 0.0, 'apache' => 0.0, 'nginx' => 0.0, 'mysql' => 0.0, 'php_procs' => 0.0];
        $dir = $this->p('/proc');
        $ents = @is_dir($dir) ? @scandir($dir) : false;
        if ($ents === false) {
            return $out;
        }
        foreach ($ents as $e) {
            if (!ctype_digit($e)) {
                continue;
            }
            $cmd = @file_get_contents("{$dir}/{$e}/cmdline", false, null, 0, 512);
            if (!is_string($cmd) || $cmd === '') {
                continue;
            }
            $info = PhpDiagnostics::classify(trim(str_replace("\0", ' ', $cmd)));
            if ($info === null || !isset($out[$info['kind']])) {
                continue;
            }
            $raw = @file_get_contents("{$dir}/{$e}/status", false, null, 0, 8192);
            $kb  = (is_string($raw) && preg_match('/^VmRSS:\s+(\d+)\s*kB/mi', $raw, $m)) ? (int) $m[1] : 0;
            $out[$info['kind']] += $kb / 1024;
            if ($info['kind'] === 'php' && $info['master'] === false) {
                $out['php_procs']++;
            }
        }
        foreach ($out as $k => $val) {
            $out[$k] = $k === 'php_procs' ? $val : round($val, 1);
        }
        return $out;
    }

    /**
     * أسوأ حالة PHP-FPM: مجموع (max_children × متوسط العملية) لكل الـ pools.
     * المصدر: كاش «تشخيص PHP» إن كان حديثاً، وإلا مسح ملفات الـ pools + /proc.
     *
     * @return array{worst_mb: float, source: string, pools: int, max_children: int, avg_rss_mb: float}
     */
    private function phpWorstCase(): array
    {
        $cache = $this->phpCacheFile;
        if ($cache !== null && @is_file($cache)) {
            $raw = @file_get_contents($cache);
            $j   = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($j) && is_array($j['data'] ?? null) && is_int($j['at'] ?? null)
                && time() - $j['at'] < self::PHP_CACHE_MAX_AGE && is_array($j['data']['domains'] ?? null)) {
                $worst = 0.0;
                $pools = 0;
                $mc    = 0;
                $rss   = [];
                foreach ($j['data']['domains'] as $d) {
                    if (!is_array($d) || !is_array($d['pool'] ?? null)) {
                        continue;
                    }
                    $children = (int) ($d['pool']['max_children'] ?? 0);
                    $avg      = (float) ($d['live']['avg_rss_mb'] ?? 0);
                    if ($avg > 0) {
                        $rss[] = $avg;
                    }
                    $worst += $children * ($avg > 0 ? $avg : self::FALLBACK_AVG_MB);
                    $mc    += $children;
                    $pools++;
                }
                return ['worst_mb' => round($worst, 1), 'source' => 'php_diag_cache', 'pools' => $pools,
                        'max_children' => $mc, 'avg_rss_mb' => $rss === [] ? (float) self::FALLBACK_AVG_MB : round(array_sum($rss) / count($rss), 1)];
            }
        }

        // مسح مبسّط: كل ملفات pools EA4 + متوسط RSS من /proc
        $mc    = 0;
        $pools = 0;
        foreach (@glob($this->p('/opt/cpanel/ea-php*/root/etc/php-fpm.d/*.conf')) ?: [] as $f) {
            $raw = @file_get_contents($f, false, null, 0, 65536);
            if (!is_string($raw)) {
                continue;
            }
            $this->bytesRead += strlen($raw);
            $pools++;
            $mc += preg_match('/^\s*pm\.max_children\s*=\s*(\d+)/mi', $raw, $m) ? (int) $m[1] : 5;
        }
        $procs = $this->procRss();
        $avg   = $procs['php_procs'] > 0 ? round($procs['php'] / $procs['php_procs'], 1) : (float) self::FALLBACK_AVG_MB;
        if ($avg <= 0) {
            $avg = (float) self::FALLBACK_AVG_MB;
        }
        if ($pools === 0) {
            return ['worst_mb' => round($procs['php'], 1), 'source' => 'proc_only', 'pools' => 0, 'max_children' => 0, 'avg_rss_mb' => $avg];
        }
        return ['worst_mb' => round($mc * $avg, 1), 'source' => 'pool_scan', 'pools' => $pools, 'max_children' => $mc, 'avg_rss_mb' => $avg];
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 160 ? substr($s, 0, 160) . '…' : $s;
    }
}
