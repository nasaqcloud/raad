<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * تقرير ووردبريس وقواعد المواقع — قراءة فقط. يجمع ما يبطئ الموقع أو يكبّر قاعدته بلا فائدة، والقواعد في
 * DbWpRules تحوّله إلى توصيات، بعضها بزر تنظيف اختياري.
 *
 * لا يقترح فهارس جديدة لجداول ووردبريس، ولا يحذف قاعدة، ولا يعيد أي قيمة من جداول الموقع إلا أسماء
 * الخيارات وأحجامها.
 */
final class DbWpReport
{
    /** جداول ووردبريس الأصلية وفهارسها: لا يُقترح حذف أي منها أبداً. نسخة مطابقة في db_maintain.sh */
    public const CORE_INDEXES = [
        'options'            => ['option_name', 'autoload'],
        'posts'              => ['post_name', 'type_status_date', 'type_status_author', 'post_parent', 'post_author'],
        'postmeta'           => ['post_id', 'meta_key'],
        'comments'           => ['comment_post_ID', 'comment_approved_date_gmt', 'comment_date_gmt', 'comment_parent', 'comment_author_email'],
        'commentmeta'        => ['comment_id', 'meta_key'],
        'terms'              => ['slug', 'name'],
        'termmeta'           => ['term_id', 'meta_key'],
        'term_taxonomy'      => ['term_id_taxonomy', 'taxonomy'],
        'term_relationships' => ['term_taxonomy_id'],
        'users'              => ['user_login_key', 'user_nicename', 'user_email'],
        'usermeta'           => ['user_id', 'meta_key'],
        'links'              => ['link_visible'],
        'blogs'              => ['domain', 'lang_id'],
        'site'               => ['domain'],
        'sitemeta'           => ['meta_key', 'site_id'],
        'signups'            => ['activation_key', 'user_email', 'user_login_email', 'domain_path'],
    ];

    /** خيارات النواة: ووردبريس يحتاجها في كل طلب، فلا يُعرض إيقاف تحميلها. نسخة مطابقة في db_maintain.sh */
    public const CORE_OPTIONS = ['siteurl', 'home', 'blogname', 'blogdescription', 'active_plugins', 'template', 'stylesheet',
        'cron', 'rewrite_rules', 'sidebars_widgets', 'permalink_structure', 'sticky_posts', 'uninstall_plugins',
        'current_theme', 'default_role', 'db_version', 'initial_db_version', 'wp_page_for_privacy_policy',
        'active_sitewide_plugins', 'can_compress_scripts', 'recently_activated', 'nav_menu_options'];

    /** أسماء يقبلها db_maintain.sh كخيار (بلا مسافات ولا علامات تنصيص) */
    public const OPTION_RE = '/^[A-Za-z0-9_.:-]{1,191}$/';

    public const BIG_OPTION_BYTES = 51200;
    /** أصغر فهرس يستحق الذكر منفرداً */
    public const DUP_MIN_BYTES    = 262144;
    private const LIST            = 25;
    /** ذيل كل سجل، وسقف كل السجلات معاً (سيرفر بمئات المواقع) */
    private const LOG_TAIL        = 4194304;
    private const LOG_BUDGET      = 67108864;
    /** بداية كتلة رعد في wp-config.php — يكتبها modules/cache_manager/wp_cron.sh */
    public const CRON_BEGIN       = '/* ══ BEGIN Raad (رعد) — مهام ووردبريس ══ */';
    public const UNDO_FILE        = 'db_undo.tsv';

    /** اسم قاعدة فيه ما يدل على نسخة: old_x أو x_backup أو x_20240801 */
    private const COPY_RE = '/(?:^|_)(?:old|bak|backup|copy|orig|archive|20\d{6})(?=_|$)/i';

    /** @var callable(string): ?array */
    private $sql;
    private string $root;
    private int $now;
    private string $stateDir;
    private int $logRead = 0;

    /** @param callable(string): ?array $sql @param array<string, mixed> $opts root, now, state_dir */
    public function __construct(callable $sql, array $opts = [])
    {
        $this->sql      = $sql;
        $this->root     = rtrim((string) ($opts['root'] ?? ''), '/');
        $this->now      = (int) ($opts['now'] ?? time());
        $this->stateDir = rtrim((string) ($opts['state_dir'] ?? ''), '/');
    }

    /** @return array<int, array<int, ?string>> */
    private function rows(string $q): array
    {
        return ($this->sql)($q) ?? [];
    }

    /**
     * @param array<string, string> $vars SHOW GLOBAL VARIABLES
     * @param array<string, mixed> $wp ناتج DbDiagnostics::wordpress()
     * @param array<string, mixed> $slowlog
     * @return array<string, mixed>
     */
    public function collect(array $vars, array $wp, array $slowlog): array
    {
        $files  = $this->siteFiles();
        $tables = $this->tables();
        $sites  = [];
        foreach (is_array($wp['sites'] ?? null) ? $wp['sites'] : [] as $s) {
            $site = $this->site($s, $tables, $files);
            if ($site !== null) {
                $sites[] = $site;
            }
        }
        $copies  = $this->oldCopies($tables, $sites, $files);
        $isCopy  = array_fill_keys(array_column($copies, 'database'), true);
        $domains = [];
        foreach ($sites as &$s) {
            $s['old_copy'] = isset($isCopy[$s['database']]);
            if ($s['domain'] !== null) {
                $domains[$s['database']][] = $s['domain'];
            }
        }
        unset($s);
        return [
            'available'      => true,
            'sites'          => $sites,
            'unread_configs' => count(array_filter($files, static fn (array $f): bool => $f['db'] === null)),
            'domains'        => array_map(static fn (array $d): array => array_values(array_unique($d)), $domains),
            'old_copies'     => $copies,
            'dup_indexes'    => $this->duplicateIndexes($vars, $isCopy),
            'deadlock'       => $this->deadlock(),
            'slow_writes'    => $slowlog['parsed']['option_writes'] ?? [],
            'sample'         => DbQuerySample::load($this->stateDir, $this->now),
            'undo'           => $this->undo(),
        ];
    }

    // ── ملفات المواقع ───────────────────────────────────────────────────────

    /**
     * كل موقع ووردبريس على القرص مع قاعدته: من wp-config.php (الاسم والبادئة وثلاثة تعريفات فقط).
     *
     * @return array<int, array<string, mixed>>
     */
    private function siteFiles(): array
    {
        $php   = new PhpDiagnostics(['root' => $this->root, 'now' => $this->now]);
        $state = json_decode((string) @file_get_contents($this->stateDir . '/webserver_state.json'), true);
        $barq  = is_array($state['barq']['active'] ?? null) ? $state['barq']['active'] : [];
        $out   = [];
        foreach ($php->siteRoots() as $s) {
            if (!$s['is_wordpress'] || $s['wp_root'] === null) {
                continue;
            }
            $dir = (string) $s['wp_root'];
            $cfg = $this->read($dir . '/wp-config.php') ?? $this->read(dirname($dir) . '/wp-config.php');
            [$db, $prefix] = $cfg !== null ? SecurityScan::parseDbIdentity($cfg) : [null, 'wp_'];
            $src = $cfg !== null ? (preg_replace(['~/\*.*?\*/~s', '~^\s*(?://|#).*$~m'], '', $cfg) ?? '') : '';
            $out[] = [
                'domain' => (string) $s['domain'], 'user' => (string) $s['user'], 'root' => $dir, 'db' => $db, 'prefix' => $prefix,
                'cron_off'   => $cfg !== null ? PhpDiagnostics::parseWpConfig($cfg)['disable_wp_cron'] : null,
                'cron_fixed' => preg_match('/define\s*\(\s*[\'"]DISABLE_WP_CRON[\'"]/i', $src) === 1,
                'raad_cron'  => $cfg !== null && str_contains($cfg, self::CRON_BEGIN),
                'multisite'  => preg_match('/define\s*\(\s*[\'"]MULTISITE[\'"]\s*,\s*(?:true|1)/i', $src) === 1,
                'real_cron'  => $this->realCron((string) $s['user'], $dir, (string) $s['domain']),
                'object_cache' => @is_file($this->root . $dir . '/wp-content/object-cache.php'),
                'barq'       => in_array($s['domain'], $barq, true),
                'litespeed'  => $this->litespeed($dir),
                'hits'       => $this->accessLog((string) $s['domain']),
            ];
        }
        return $out;
    }

    private function read(string $abs, int $max = 262144): ?string
    {
        $f = $this->root . $abs;
        if (!@is_file($f)) {
            return null;
        }
        $s = @file_get_contents($f, false, null, 0, $max);
        return is_string($s) ? $s : null;
    }

    /** هل تشغّل مهمة cron حقيقية wp-cron لهذا الموقع؟ */
    private function realCron(string $user, string $dir, string $domain): bool
    {
        $own = $this->read('/var/spool/cron/' . $user) ?? $this->read('/var/spool/cron/crontabs/' . $user) ?? '';
        $all = $own . "\n" . ($this->read('/var/spool/cron/root') ?? '') . "\n" . ($this->read('/etc/crontab') ?? '');
        foreach (@glob($this->root . '/etc/cron.d/*') ?: [] as $f) {
            $all .= "\n" . (string) @file_get_contents($f, false, null, 0, 65536);
        }
        foreach (explode("\n", $all) as $line) {
            $l = ltrim($line);
            if ($l === '' || $l[0] === '#' || !preg_match('~wp-cron\.php|\bcron\s+event\s+run\b~', $l)) {
                continue;
            }
            // «example.com» داخل «shop.example.com» أو «/home/u/public_html» داخل «/home/u/public_html2» موقع آخر
            if (preg_match('~' . preg_quote($dir, '~') . '(?=["\'\s;]|/wp-cron\.php|/?$)~', $l)
                || preg_match('~(?<![A-Za-z0-9.-])(?:www\.)?' . preg_quote($domain, '~') . '(?![A-Za-z0-9.-])~i', $l)) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] ما تركته إضافة LiteSpeed Cache في الموقع */
    private function litespeed(string $dir): array
    {
        $out = [];
        foreach (['wp-content/plugins/litespeed-cache', 'wp-content/litespeed', 'guest.vary.php'] as $p) {
            if (@file_exists($this->root . "{$dir}/{$p}")) {
                $out[] = $p;
            }
        }
        foreach (['wp-content/advanced-cache.php', 'wp-content/object-cache.php'] as $p) {
            if (stripos($this->read("{$dir}/{$p}", 16384) ?? '', 'litespeed') !== false) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * طلبات xmlrpc.php وguest.vary.php في ذيل سجل الموقع.
     *
     * @return array{xmlrpc: int, xmlrpc_ok: int, vary: int, total: int, hours: ?float}|null
     */
    private function accessLog(string $domain): ?array
    {
        $r = ['xmlrpc' => 0, 'xmlrpc_ok' => 0, 'vary' => 0, 'total' => 0, 'hours' => null];
        $from = $to = null;
        $seen = [];
        foreach (AccessLogAnalyzer::DOMLOG_DIRS as $dir) {
            foreach (["{$domain}-ssl_log", $domain] as $n) {
                $real = @realpath($this->root . "{$dir}/{$n}");
                if ($real === false || isset($seen[$real]) || !@is_file($real) || $this->logRead >= self::LOG_BUDGET || ($fh = @fopen($real, 'rb')) === false) {
                    continue;
                }
                $seen[$real] = true;
                $size = (int) @filesize($real);
                $this->logRead += min($size, self::LOG_TAIL);
                if ($size > self::LOG_TAIL) {
                    fseek($fh, $size - self::LOG_TAIL);
                    fgets($fh);
                }
                $last = null;
                $first = true;
                while (($line = fgets($fh, 65536)) !== false) {
                    if ($first && ($ts = PhpDiagnostics::logTs($line)) !== null) {
                        $from  = $from === null ? $ts : min($from, $ts);
                        $first = false;
                    }
                    $last = $line;
                    $r['total']++;
                    if (preg_match('~"POST /+xmlrpc\.php[^"]*" (\d{3})~', $line, $m)) {
                        $r['xmlrpc']++;
                        $r['xmlrpc_ok'] += $m[1] === '200' ? 1 : 0;
                    } elseif (str_contains($line, 'guest.vary.php')) {
                        $r['vary']++;
                    }
                }
                fclose($fh);
                $ts = $last !== null ? PhpDiagnostics::logTs($last) : null;
                $to = $ts !== null ? max($to ?? $ts, $ts) : $to;
            }
        }
        if ($seen === []) {
            return null;
        }
        $r['hours'] = $from !== null && $to !== null ? round(max(0, $to - $from) / 3600, 2) : null;
        return $r;
    }

    // ── القواعد ─────────────────────────────────────────────────────────────

    /** @return array<string, array<string, array{rows: int, bytes: int, updated: ?string, engine: string}>> */
    private function tables(): array
    {
        $not = "'" . implode("','", DbDiagnostics::SYSTEM_SCHEMAS) . "'";
        $out = [];
        foreach ($this->rows("SELECT TABLE_SCHEMA, TABLE_NAME, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH, UPDATE_TIME, ENGINE"
            . " FROM information_schema.TABLES WHERE TABLE_TYPE = 'BASE TABLE' AND TABLE_SCHEMA NOT IN ({$not})") as $r) {
            $out[(string) $r[0]][(string) $r[1]] = ['rows' => (int) ($r[2] ?? 0), 'bytes' => (int) ($r[3] ?? 0),
                                                    'updated' => $r[4] ?? null, 'engine' => (string) ($r[5] ?? '')];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, array<string, array<string, mixed>>> $tables
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>|null null = جدول options لتطبيق آخر
     */
    private function site(array $s, array $tables, array $files): ?array
    {
        $db = (string) $s['database'];
        $px = (string) $s['prefix'];
        $t  = $tables[$db] ?? [];
        // poll_options في تطبيق آخر ليس ووردبريس: نشترط الجداول الثلاثة بالبادئة نفسها
        if (!isset($t[$px . 'options'], $t[$px . 'posts'], $t[$px . 'postmeta'])
            || preg_match(DbAudit::IDENT_RE, $db) !== 1 || preg_match(DbAudit::IDENT_RE, $px . 'postmeta') !== 1) {
            return null;
        }
        $file = null;
        foreach ($files as $f) {
            // مواقع الشبكة (wp_2_) تتبع wp-config الأصل
            if ($f['db'] === $db && ($f['prefix'] === $px || preg_match('/^' . preg_quote($f['prefix'], '/') . '\d+_$/', $px) === 1)) {
                $file = $f;
                break;
            }
        }
        $o    = "`{$db}`.`{$px}options`";
        $home = $this->rows("SELECT option_value FROM {$o} WHERE option_name = 'home' LIMIT 1")[0][0] ?? null;
        $host = is_string($home) ? strtolower((string) parse_url($home, PHP_URL_HOST)) : '';

        // نفس شرط ووردبريس (delete_expired_transients)
        $day = $this->now - 86400;
        $exp = $this->rows("SELECT COUNT(*), COALESCE(SUM(option_value + 0 < {$day}), 0) FROM {$o} WHERE (option_name LIKE '\\_transient\\_timeout\\_%'"
            . " OR option_name LIKE '\\_site\\_transient\\_timeout\\_%') AND option_value REGEXP '^[0-9]+$'"
            . " AND option_value + 0 < {$this->now}")[0] ?? [0, 0];
        $oe  = $this->rows("SELECT COUNT(*), COALESCE(SUM(LENGTH(post_content)), 0) FROM `{$db}`.`{$px}posts` WHERE post_type = 'oembed_cache'")[0] ?? [0, 0];

        $yes = "'" . implode("','", DbDiagnostics::AUTOLOAD_YES) . "'";
        $big = [];
        foreach ($this->rows("SELECT option_name, LENGTH(option_value) AS L FROM {$o} WHERE autoload IN ({$yes}) AND LENGTH(option_value) >= "
            . self::BIG_OPTION_BYTES . ' ORDER BY L DESC LIMIT ' . self::LIST) as $r) {
            $name  = (string) ($r[0] ?? '');
            $big[] = ['option' => $name, 'bytes' => (int) ($r[1] ?? 0), 'can_disable' => self::canDisable($name, $px),
                      'hint' => WpQueryHints::source("SELECT 1 FROM x WHERE option_name = '" . $name . "'")];
        }
        $terms = ($t[$px . 'term_taxonomy']['rows'] ?? 0) > 0 && $t[$px . 'term_taxonomy']['rows'] <= 500000
            ? ($this->rows("SELECT MAX(`count`), COUNT(*) FROM `{$db}`.`{$px}term_taxonomy`")[0] ?? null) : null;
        return [
            'database' => $db, 'prefix' => $px, 'linked' => $file !== null,
            'domain'   => $file['domain'] ?? null,
            'home'     => preg_match('/^[a-z0-9.-]{3,253}$/', $host) === 1 ? $host : null,
            'files'    => $file, 'subsite' => $file !== null && $file['prefix'] !== $px,
            'expired_transients' => (int) $exp[0],
            'overdue_transients' => (int) $exp[1],
            'options_rows' => (int) $t[$px . 'options']['rows'],
            'oembed'   => ['count' => (int) ($oe[0] ?? 0), 'bytes' => (int) ($oe[1] ?? 0)],
            'big_options'  => $big,
            'biggest_term' => $terms !== null ? (int) ($terms[0] ?? 0) : null,
            'posts_rows'   => (int) $t[$px . 'posts']['rows'],
        ];
    }

    /** خيار يجوز عرض إيقاف تحميله؟ خيارات النواة والأسماء غير المعتادة لا */
    public static function canDisable(string $name, string $prefix): bool
    {
        return preg_match(self::OPTION_RE, $name) === 1 && !in_array($name, self::CORE_OPTIONS, true)
            && $name !== $prefix . 'user_roles' && !str_starts_with($name, 'theme_mods_')
            && !str_starts_with($name, 'widget_') && preg_match('/^_(site_)?transient_/', $name) !== 1;
    }

    /**
     * قواعد تبدو نسخاً قديمة. تنبيه فقط: لا نحذف قاعدة.
     *
     * @param array<string, array<string, array<string, mixed>>> $tables
     * @param array<int, array<string, mixed>> $sites
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private function oldCopies(array $tables, array $sites, array $files): array
    {
        $used = array_filter(array_column($files, 'db'));
        $home = [];
        foreach ($sites as $s) {
            if ($s['linked'] && $s['home'] !== null) {
                $home[$s['home']] = $s['database'];
            }
        }
        $out = [];
        foreach ($tables as $db => $t) {
            $db = (string) $db;
            if (in_array($db, $used, true) || $t === []) {
                continue;
            }
            $of   = null;
            $base = trim(preg_replace(['/' . trim(self::COPY_RE, '/i') . '/i', '/__+/'], ['', '_'], $db) ?? $db, '_');
            if ($base !== $db && $base !== '') {
                foreach ($tables as $other => $ot) {
                    $other = (string) $other;
                    // cPanel يضيف اسم الحساب: old_acc_wp وacc_wp، أو acc_wp_old وacc_wp
                    if ($other !== $db && $other === $base
                        && count(array_intersect_key($t, $ot)) >= 0.7 * count($t)) {
                        $of = $other;
                        break;
                    }
                }
            }
            if ($of === null) {
                foreach ($sites as $s) {
                    if ($s['database'] === $db && !$s['linked'] && $s['home'] !== null && isset($home[$s['home']])) {
                        $of = $home[$s['home']];
                        break;
                    }
                }
            }
            if ($of === null) {
                continue;
            }
            $upd = array_filter(array_column($t, 'updated'));
            $out[] = ['database' => $db, 'copy_of' => $of, 'tables' => count($t), 'bytes' => array_sum(array_column($t, 'bytes')),
                      'last_write' => $upd !== [] ? max($upd) : null];
        }
        usort($out, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        return array_slice($out, 0, self::LIST);
    }

    /**
     * فهارس تكرر غيرها: مطابقة لفهرس آخر، أو بداية فهرس أطول. المستبعد: PRIMARY وUNIQUE وفهارس
     * ووردبريس الأصلية وكل فهرس يبدأ بعمود في مفتاح أجنبي.
     *
     * @param array<string, string> $vars
     * @param array<string, bool> $skipDb
     * @return array{items: array<int, array<string, mixed>>, small: int}
     */
    private function duplicateIndexes(array $vars, array $skipDb): array
    {
        $not  = "'" . implode("','", DbDiagnostics::SYSTEM_SCHEMAS) . "'";
        // فهرس مخفي عن المخطِّط لا يغني عن غيره. العمود يختلف: MySQL ‏IS_VISIBLE، وMariaDB ‏IGNORED (10.6)
        $vis  = "'YES'";
        foreach ($this->rows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'information_schema'"
            . " AND TABLE_NAME = 'STATISTICS' AND COLUMN_NAME IN ('IS_VISIBLE', 'IGNORED')") as $r) {
            $vis = strtoupper((string) $r[0]) === 'IS_VISIBLE' ? 'IS_VISIBLE' : "IF(IGNORED = 'YES', 'NO', 'YES')";
        }
        $tables = [];
        foreach ($this->rows("SELECT TABLE_SCHEMA, TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, COLLATION, {$vis}, INDEX_TYPE"
            . " FROM information_schema.STATISTICS WHERE TABLE_SCHEMA NOT IN ({$not})"
            . ' ORDER BY TABLE_SCHEMA, TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX') as $r) {
            $i = &$tables[$r[0] . '.' . $r[1]][(string) $r[2]];
            $i ??= ['db' => (string) $r[0], 'table' => (string) $r[1], 'unique' => (string) $r[3] === '0',
                    'ok' => strtoupper((string) $r[8]) === 'BTREE' && $r[7] === 'YES', 'cols' => [], 'names' => []];
            $i['ok']      = $i['ok'] && $r[4] !== null;   // فهرس على تعبير: لا اسم عمود
            $i['cols'][]  = $r[4] . ':' . ($r[5] ?? '') . ':' . ($r[6] ?? '');
            $i['names'][] = $r[4] . ($r[5] !== null ? "({$r[5]})" : '');
            unset($i);
        }
        $fk = [];
        foreach ($this->rows("SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME"
            . " FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_SCHEMA NOT IN ({$not})") as $r) {
            $fk["{$r[0]}.{$r[1]}.{$r[2]}"] = $fk["{$r[3]}.{$r[4]}.{$r[5]}"] = true;
        }
        $found = [];
        foreach ($tables as $key => $idx) {
            foreach ($idx as $name => $i) {
                $name = (string) $name;
                if (!$i['ok'] || $i['unique'] || isset($skipDb[$i['db']]) || self::isCoreIndex($i['table'], $name)
                    || preg_match(DbAudit::IDENT_RE, $i['db']) !== 1 || preg_match(DbAudit::IDENT_RE, $i['table']) !== 1
                    || preg_match(DbAudit::IDENT_RE, $name) !== 1 || isset($fk[$key . '.' . explode(':', $i['cols'][0])[0]])) {
                    continue;
                }
                foreach ($idx as $other => $j) {
                    $other = (string) $other;
                    $n     = count($i['cols']);
                    if ($other === $name || !$j['ok'] || array_slice($j['cols'], 0, $n) !== $i['cols']) {
                        continue;
                    }
                    $exact = count($j['cols']) === $n;
                    // توأمان عاديان: يُعرض أحدهما فقط، ويبقى الأول أبجدياً
                    if ($exact && !$j['unique'] && !self::isCoreIndex($j['table'], $other) && strcmp($name, $other) < 0) {
                        continue;
                    }
                    $found[] = ['database' => $i['db'], 'table' => $i['table'], 'index' => $name, 'columns' => implode(', ', $i['names']),
                                'covered_by' => $other, 'covered_columns' => implode(', ', $j['names']), 'exact' => $exact];
                    break;
                }
            }
        }
        if ($found === []) {
            return ['items' => [], 'small' => 0];
        }
        $page = is_numeric($vars['innodb_page_size'] ?? null) ? (int) $vars['innodb_page_size'] : 16384;
        $size = [];
        foreach ($this->rows("SELECT database_name, table_name, index_name, stat_value FROM mysql.innodb_index_stats WHERE stat_name = 'size'") as $r) {
            $size["{$r[0]}.{$r[1]}.{$r[2]}"] = (int) $r[3] * $page;
        }
        $small = 0;
        $items = [];
        foreach ($found as $f) {
            $b = $size["{$f['database']}.{$f['table']}.{$f['index']}"] ?? null;
            if ($b !== null && $b < self::DUP_MIN_BYTES) {
                $small++;
                continue;
            }
            $items[] = $f + ['bytes' => $b];
        }
        usort($items, static fn (array $a, array $b): int => ($b['bytes'] ?? 0) <=> ($a['bytes'] ?? 0));
        return ['items' => array_slice($items, 0, self::LIST), 'small' => $small];
    }

    public static function isCoreIndex(string $table, string $index): bool
    {
        foreach (self::CORE_INDEXES as $suffix => $names) {
            if (str_ends_with($table, $suffix) && in_array($index, $names, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * آخر deadlock في InnoDB إن كان على جدول options: اسم القاعدة والخيار فقط.
     *
     * @return array{database: string, table: string, options: string[], at: ?string}|null
     */
    private function deadlock(): ?array
    {
        $txt = (string) ($this->rows('SHOW ENGINE INNODB STATUS')[0][2] ?? '');
        if (!preg_match('/LATEST DETECTED DEADLOCK\s*-+\s*(.*?)(?:\n-{4,}\n[A-Z ]+\n-{4,}|$)/s', $txt, $m)
            || !preg_match('/of table `([A-Za-z0-9_$]{1,64})`\.`([A-Za-z0-9_$]*options)`/', $m[1], $t)) {
            return null;
        }
        $opts = [];
        if (preg_match_all("/option_name`?\\s*=\\s*'([^'\\\\]{1,191})'/", $m[1], $o)) {
            foreach ($o[1] as $n) {
                $opts[] = WpQueryHints::cleanOption($n);
            }
        }
        return ['database' => $t[1], 'table' => $t[2], 'options' => array_values(array_unique(array_filter($opts))),
                'at' => preg_match('/^(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d|\d{6}\s+\d{1,2}:\d\d:\d\d)/', $m[1], $d) ? $d[1] : null];
    }

    /**
     * ما نفّذه رعد ويمكن التراجع عنه، بعد التأكد من حالته الآن.
     *
     * @return array{options: array<int, array<string, mixed>>, indexes: array<int, array<string, mixed>>}
     */
    private function undo(): array
    {
        $out  = ['options' => [], 'indexes' => []];
        $last = [];
        $raw  = (string) @file_get_contents($this->stateDir . '/' . self::UNDO_FILE, false, null, 0, 1048576);
        foreach (explode("\n", $raw) as $line) {
            $f = explode("\t", $line);
            if (count($f) === 6 && preg_match(DbAudit::IDENT_RE, $f[2]) === 1 && preg_match(DbAudit::IDENT_RE, $f[3]) === 1) {
                $last[implode("\t", array_slice($f, 1, 4))] = $f;
            }
        }
        foreach (array_slice(array_reverse($last), 0, 50) as [$at, $kind, $db, $table, $name, $extra]) {
            if ($kind === 'autoload' && preg_match(self::OPTION_RE, $name) === 1) {
                $v = $this->rows("SELECT autoload, LENGTH(option_value) FROM `{$db}`.`{$table}` WHERE option_name = '{$name}' LIMIT 1")[0] ?? null;
                if ($v !== null && in_array($v[0], ['no', 'off'], true)) {
                    $out['options'][] = ['database' => $db, 'table' => $table, 'option' => $name, 'bytes' => (int) $v[1], 'at' => (int) $at];
                }
            } elseif ($kind === 'index' && preg_match(DbAudit::IDENT_RE, $name) === 1) {
                $n = $this->rows("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '{$db}' AND TABLE_NAME = '{$table}' AND INDEX_NAME = '{$name}'")[0][0] ?? null;
                if ($n !== null && (int) $n === 0) {
                    $out['indexes'][] = ['database' => $db, 'table' => $table, 'index' => $name, 'at' => (int) $at,
                                         'line' => "ALTER TABLE `{$db}`.`{$table}` ADD {$extra};"];
                }
            }
        }
        return $out;
    }
}
