<?php
/**
 * Raad — مولّد إعداد Nginx أمام Apache (نمط nginx_apache).
 *
 * يُستدعى من nginx_sync.sh فقط:
 *   php nginx_sync.php generate <staging_dir>
 *
 * يقرأ:
 *   - config/webserver.schema.json + config/webserver.json  (إعدادات الواجهة)
 *   - httpd.conf الذي يولّده cPanel                         (الدومينات والشهادات)
 * ويكتب في staging_dir ملفات بنفس مساراتها النسبية تحت /etc/nginx:
 *   nginx.conf, raad/*.conf, conf.d/raad.conf
 * ويطبع على stdout ملخصًا JSON (القيم الفعلية، الأعداد، بصمة الشهادات، التحذيرات).
 *
 * لا يلمس /etc/nginx مباشرة: nginx_sync.sh يقارن ويختبر (nginx -t) ويستبدل ويتراجع.
 *
 * الفرق عن Engintron عمدًا:
 *   - الوجهة IP الحساب من httpd.conf لا حل DNS لـ $host (لا وسيط مفتوح، لا مشاكل Cloudflare)
 *   - الكاش لا يخزن ردًا فيه Set-Cookie أو Cache-Control خاص ولا طلبًا فيه Authorization
 *   - WebSocket مدعوم (Terminal/Webmail في cPanel)
 *   - دومين بشهادة تالفة يُتخطى بتحذير ولا يُسقط Nginx كله
 */

declare(strict_types=1);

const GENERATED_HEADER = "# ══ Raad (رعد) من نسق Nasaq — https://nasaqcloud.com/raad/ ══\n"
    . "# مولَّد تلقائيًا، لا تعدّله يدويًا (يُعاد توليده كل دقيقة)\n"
    . "# الإعدادات من WHM ← Raad ← إعدادات الويب سيرفر. قواعدك الخاصة: /etc/nginx/raad/custom_rules.conf\n";

/**
 * ترويسة ملفات برق (Barq) المولَّدة.
 *
 * ⚠ درس v2.7.2 (ومثله عطب حماية البوتات قبله): كل ملف تحت /etc/nginx أو تحت
 * /etc/apache2/conf.d/userdata/ يخصّ برق **يُصدره هذا المولّد نفسه** ويدخل
 * MANAGED_FILES في nginx_sync.sh. ملف مُضمَّن لا يولّده المولّد غير مرئي
 * لمقارنته البايتية (cmp -s)، فلا يحدث reload والتغيير لا يسري وهو يبدو ناجحًا.
 * ولهذا أيضًا تُكتب ملفات برق الثلاثة في **كل** توليد — حتى وبرق مطفأ — بتعليق
 * يقول إنها معطَّلة: ملف مُدار لا يجوز أن يظهر ويختفي بين دورتين.
 */
const BARQ_HEADER = "# ══ برق (Barq) — مولَّد من موديول barq في رعد. لا تعدّله يدويًا ══\n";

function env(string $name, string $default): string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

$INSTALL_DIR = env('RAAD_INSTALL_DIR', '/opt/raad');
$HTTPD_CONF  = env('RAAD_HTTPD_CONF', '/etc/apache2/conf/httpd.conf');
$CPANEL_CFG  = env('RAAD_CPANEL_CONFIG', '/var/cpanel/cpanel.config');
$MAINIP_FILE = env('RAAD_MAINIP_FILE', '/var/cpanel/mainip');
$HOST_PEMS   = [env('RAAD_HOSTNAME_PEM_DIR', '/var/cpanel/ssl/cpanel') . '/mycpanel.pem',
                env('RAAD_HOSTNAME_PEM_DIR', '/var/cpanel/ssl/cpanel') . '/cpanel.pem'];
$SSL_DIR     = env('RAAD_SSL_DIR', '/etc/ssl/raad');
$CACHE_DIR   = env('RAAD_NGINX_CACHE_DIR', '/var/cache/nginx');
$NGINX_DIR   = env('RAAD_NGINX_DIR', '/etc/nginx');
$USERDATA    = env('RAAD_USERDATADOMAINS', '/etc/userdatadomains');
// جذر فارغ لأي دومين لا نعرف DocumentRoot له: لا ملف يُطابق فيه فيذهب كل شيء إلى Apache
$EMPTY_ROOT  = env('RAAD_EMPTY_ROOT', '/var/lib/raad/empty');
$NGINX_VER   = env('RAAD_NGINX_VERSION', '1.20.0');
// حماية البوتات: الفئات تعيش في current_config داخل metrics.db، والملف المولَّد في templates/nginx
$METRICS_DB  = env('RAAD_METRICS_DB', "$INSTALL_DIR/data/metrics.db");
$BOT_CONF    = env('RAAD_BOT_CONF', "$INSTALL_DIR/templates/nginx/bot_protection.conf");
// برق (Barq): الدومينات المفعَّلة تعيش في نفس current_config (صفوف barq_host_<domain>)،
// والسرّ المشترك مع Apache في barq.yaml. secret.previous يوجد أثناء تدوير السرّ فقط.
$BARQ_YAML      = env('RAAD_BARQ_YAML', '/etc/barq/barq.yaml');
$BARQ_PREV_FILE = env('RAAD_BARQ_SECRET_PREV', '/etc/barq/secret.previous');
$APACHE_UD      = env('RAAD_APACHE_USERDATA', '/etc/apache2/conf.d/userdata');
// إعداد الكاش لكل دومين (WHM ← رعد ← الكاش ← «الكاش لكل دومين» / raad cache set)
$HOST_CACHE_FILE = env('RAAD_HOST_CACHE_FILE', "$INSTALL_DIR/config/cache_hosts.json");
// تنبيه PHP بلا سقف عمليات (warn_php_cgi): معالج PHP لكل دومين من بيانات cPanel EA4
$CP_USERDATA_DIR = env('RAAD_CPANEL_USERDATA_DIR', '/var/cpanel/userdata');
$EA4_PHP_CONF    = env('RAAD_EA4_PHP_CONF', '/etc/cpanel/ea4/php.conf');
$HAS_IPV6    = env('RAAD_IPV6', is_readable('/proc/net/if_inet6') && trim((string) @file_get_contents('/proc/net/if_inet6')) !== '' ? '1' : '0') === '1';

$warnings = [];

function fail(string $msg): never
{
    fwrite(STDERR, "nginx_sync: $msg\n");
    exit(2);
}

// ── الإعدادات ───────────────────────────────────────────────────────────────

/** يدمج الإعدادات المحفوظة فوق الافتراضية ويتحقق منها بنفس قواعد الواجهة. */
function load_settings(string $installDir, array &$warnings): array
{
    $schemaFile = "$installDir/config/webserver.schema.json";
    $schema = json_decode((string) @file_get_contents($schemaFile), true);
    if (!is_array($schema) || !isset($schema['settings'])) {
        fail("schema غير صالح: $schemaFile");
    }
    $saved = [];
    $savedFile = "$installDir/config/webserver.json";
    if (is_file($savedFile)) {
        $saved = json_decode((string) file_get_contents($savedFile), true);
        if (!is_array($saved)) {
            fail("webserver.json ليس JSON صالحًا — آخر إعداد سليم يبقى فعّالًا");
        }
    }
    // ترحيل صامت: bot_protection كان bool قبل أن يصبح ثلاثي الحالة (auto/on/off).
    // false كان هو الافتراضي المُعطَّل (سبب عطب «الحماية مولَّدة ولا تُدرَج») ← auto ليتبع الفئات،
    // و true كان تفعيلاً صريحاً ← on. لا تحذير: هذه ترقية لا خطأ من المدير.
    if (array_key_exists('bot_protection', $saved) && is_bool($saved['bot_protection'])) {
        $saved['bot_protection'] = $saved['bot_protection'] ? 'on' : 'auto';
    }
    $values = [];
    foreach ($schema['settings'] as $key => $def) {
        $v = array_key_exists($key, $saved) ? $saved[$key] : $def['default'];
        if (!setting_valid($def, $v)) {
            $warnings[] = "قيمة غير صالحة لـ $key — استُخدمت الافتراضية";
            $v = $def['default'];
        }
        $values[$key] = $v;
    }
    foreach (array_diff(array_keys($saved), array_keys($schema['settings'])) as $unknown) {
        $warnings[] = "مفتاح غير معروف في webserver.json تم تجاهله: $unknown";
    }
    return $values;
}

function setting_valid(array $def, mixed $v): bool
{
    if ($def['type'] === 'bool') {
        return is_bool($v);
    }
    if ($def['type'] === 'enum') {
        return is_string($v) && in_array($v, array_column($def['options'] ?? [], 'value'), true);
    }
    // string: نمط صارم إجباري. لا يُقبل إعداد نصي بلا pattern — القيمة تُكتب حرفيًا
    // في إعداد Nginx، فأي محرف غير مُتحقَّق منه هو حقن إعداد.
    if ($def['type'] === 'string') {
        return is_string($v)
            && is_string($def['pattern'] ?? null)
            && strlen($v) <= (int) ($def['maxlen'] ?? 128)
            && (bool) preg_match('/^(?:' . $def['pattern'] . ')$/D', $v);
    }
    if ($v === 'auto') {
        return !empty($def['auto']);
    }
    return is_int($v) && $v >= $def['min'] && $v <= $def['max'];
}

// ── حماية البوتات: مصدر حقيقة واحد ─────────────────────────────────────────

/**
 * الفئات المحفوظة في current_config (metrics.db) — مصدر الحقيقة لتبويب «حماية البوتات».
 *
 * «محفوظة» تعني أن المدير زار التبويب وحفظ فعلاً: صف bot_* موجود في الجدول.
 * غياب كل الصفوف ≠ كل الفئات مُفعّلة: السيرفر الذي لم يُلمَس تبويبه لا يُدرَج له شيء،
 * وإلا لانفجر حظر جديد على كل مواقع كل العملاء بمجرد التحديث. هذا هو معنى auto.
 *
 * لا نرمي أبداً: قاعدة مفقودة/تالفة أو بلا امتداد sqlite ← صفر فئات + تحذير.
 *
 * @return array{saved: int, enabled: int, names: array<int, string>, error: ?string}
 */
function bot_categories(string $dbPath): array
{
    $out = ['saved' => 0, 'enabled' => 0, 'names' => [], 'error' => null];
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $out['error'] = 'امتداد pdo_sqlite غير محمَّل — تعذّر قراءة فئات حماية البوتات';
        return $out;
    }
    if (!is_file($dbPath) || !is_readable($dbPath)) {
        $out['error'] = "قاعدة المقاييس غير موجودة أو غير مقروءة: $dbPath";
        return $out;
    }
    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        // قراءة فقط — المولّد لا يكتب في قاعدة اللوحة أبداً
        $rows = $pdo->query("SELECT key, value FROM current_config WHERE key LIKE 'bot\_%' ESCAPE '\\'")
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $out['error'] = 'تعذّرت قراءة current_config: ' . $e->getMessage();
        return $out;
    }
    foreach ($rows as $r) {
        $key = (string) ($r['key'] ?? '');
        // bot_protection ليس فئة (إعداد ويب سيرفر) — والفئات كلها bot_<slug>
        if ($key === '' || $key === 'bot_protection') {
            continue;
        }
        $out['saved']++;
        if ((string) ($r['value'] ?? '') === '1') {
            $out['enabled']++;
            $out['names'][] = substr($key, 4);
        }
    }
    sort($out['names']);
    return $out;
}

/**
 * ملف الحظر المولَّد: هل هو صالح للإدراج؟
 * موجود، غير فارغ، وفيه سطر توجيه واحد على الأقل (ليس ترويسة تعليقات فقط).
 *
 * @return array{exists: bool, bytes: int, rules: int}
 */
function bot_conf_state(string $confFile): array
{
    clearstatcache(true, $confFile);
    if (!is_file($confFile) || !is_readable($confFile)) {
        return ['exists' => false, 'bytes' => 0, 'rules' => 0];
    }
    $raw   = (string) @file_get_contents($confFile);
    $rules = 0;
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if ($line !== '' && $line[0] !== '#') {
            $rules++;
        }
    }
    return ['exists' => true, 'bytes' => strlen($raw), 'rules' => $rules];
}

/**
 * القرار الوحيد: هل يُدرَج include لملف حظر البوتات في locations.conf؟
 *
 * ترتيب الأولوية (أول ما ينطبق يفوز) — نفسه حرفياً في وصف bot_protection في
 * config/webserver.schema.json وفي BotProtectionController::effectiveState():
 *
 *   1. الملف مفقود أو فارغ أو بلا أي توجيه ← لا إدراج، دائماً وبلا استثناء.
 *      include لملف غير موجود يجعل «nginx -t» يفشل فلا يقلع الويب سيرفر إطلاقاً،
 *      وهذا أسوأ بما لا يُقاس من زاحف غير محظور. لا تُزل هذا الشرط.
 *   2. bot_protection = off ← لا إدراج (تجاوز صريح يغلب الفئات).
 *   3. bot_protection = on  ← إدراج (تجاوز صريح يغلب الفئات).
 *   4. bot_protection = auto (الافتراضي) ← إدراج إن كانت أي فئة محفوظة ومُفعّلة.
 *
 * كان العطب قبل v2.7.0: الخطوة 4 لم تكن موجودة، وكان الشرط الوحيد هو مفتاح
 * bool منفصل افتراضه false. فتُولَّد الحماية كاملة، ويقول التبويب «مُفعّلة»،
 * ولا يحتوي Nginx أي قاعدة حظر. مفتاحان منفصلان لميزة واحدة.
 *
 * @return array<string, mixed>
 */
function bot_decision(array $s, string $confFile, string $dbPath): array
{
    $mode = is_string($s['bot_protection'] ?? null) ? $s['bot_protection'] : 'auto';
    $cats = bot_categories($dbPath);
    $conf = bot_conf_state($confFile);

    $d = [
        'mode'               => $mode,
        'include'            => false,
        'reason'             => '',
        'conf_file'          => $confFile,
        'conf_exists'        => $conf['exists'],
        'conf_bytes'         => $conf['bytes'],
        'conf_rules'         => $conf['rules'],
        'categories_saved'   => $cats['saved'],
        'categories_enabled' => $cats['enabled'],
        'categories'         => $cats['names'],
        'db_error'           => $cats['error'],
    ];

    if (!$conf['exists']) {
        $d['reason'] = 'ملف حظر البوتات غير موجود — لم يُدرَج (include لملف مفقود يُسقط Nginx)';
        return $d;
    }
    if ($conf['bytes'] === 0 || $conf['rules'] === 0) {
        $d['reason'] = $conf['bytes'] === 0
            ? 'ملف حظر البوتات فارغ — لم يُدرَج'
            : 'ملف حظر البوتات ترويسة تعليقات بلا أي قاعدة — لم يُدرَج (لا شيء يحظره)';
        return $d;
    }
    if ($mode === 'off') {
        $d['reason'] = 'الإعداد العام «مطفأ دائماً» — تجاوز صريح يغلب الفئات، لم يُدرَج';
        return $d;
    }
    if ($mode === 'on') {
        $d['include'] = true;
        $d['reason']  = 'الإعداد العام «مُفعّل دائماً» — تجاوز صريح، أُدرِج';
        return $d;
    }
    if ($cats['enabled'] > 0) {
        $d['include'] = true;
        $d['reason']  = "تابع التبويب: {$cats['enabled']} فئة مُفعّلة (" . implode('، ', $cats['names']) . ') — أُدرِج';
        return $d;
    }
    $d['reason'] = $cats['saved'] > 0
        ? 'تابع التبويب: كل الفئات مطفأة — لم يُدرَج'
        : 'تابع التبويب: لم تُحفظ أي فئة بعد في تبويب «حماية البوتات» — لم يُدرَج'
          . ($cats['error'] !== null ? ' (' . $cats['error'] . ')' : '');
    return $d;
}

// ── برق (Barq): مصدر حقيقة واحد كذلك ───────────────────────────────────────

/**
 * الدومينات المفعَّلة لبرق — صفوف `barq_host_<domain>` = '1' في current_config
 * داخل metrics.db. **نفس نمط `bot_<slug>` حرفيًا**: لا مخزن جديد ولا مخطط جديد،
 * والمولّد يقرأ ولا يكتب أبدًا في قاعدة اللوحة.
 *
 * غياب كل الصفوف = لا دومين مفعَّل (وهو الوضع الافتراضي لكل سيرفر لم يُلمس).
 * اسم لا يصلح server_name، أو فيه حرف بدل، يُرفض ويُذكر في التحذيرات: الاسم
 * يُكتب حرفيًا في إعداد Nginx وفي مسار ملف Apache.
 *
 * @return array{names: list<string>, saved: int, rejected: list<string>, error: ?string}
 */
function barq_hosts(string $dbPath): array
{
    $out = ['names' => [], 'saved' => 0, 'rejected' => [], 'error' => null];
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $out['error'] = 'امتداد pdo_sqlite غير محمَّل — تعذّرت قراءة دومينات برق';
        return $out;
    }
    if (!is_file($dbPath) || !is_readable($dbPath)) {
        $out['error'] = "قاعدة المقاييس غير موجودة أو غير مقروءة: $dbPath";
        return $out;
    }
    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        $rows = $pdo->query("SELECT key, value FROM current_config WHERE key LIKE 'barq\_host\_%' ESCAPE '\\'")
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $out['error'] = 'تعذّرت قراءة current_config: ' . $e->getMessage();
        return $out;
    }
    foreach ($rows as $r) {
        $name = strtolower(trim(substr((string) ($r['key'] ?? ''), strlen('barq_host_'))));
        if ($name === '') {
            continue;
        }
        $out['saved']++;
        if ((string) ($r['value'] ?? '') !== '1') {
            continue;
        }
        if (!valid_server_name($name) || str_contains($name, '*') || strlen($name) > 253) {
            $out['rejected'][] = $name;
            continue;
        }
        $out['names'][] = $name;
    }
    $out['names'] = array_values(array_unique($out['names']));
    sort($out['names']);
    sort($out['rejected']);
    return $out;
}

/**
 * السرّ المشترك بين المحرك وApache من barq.yaml (ADR-010).
 * يُقبل فقط [A-Za-z0-9_-]{32,128}: القيمة تُكتب حرفيًا داخل تعبير SetEnvIf.
 */
function barq_secret(string $yamlFile): ?string
{
    if (!is_file($yamlFile) || !is_readable($yamlFile)) {
        return null;
    }
    $raw = (string) @file_get_contents($yamlFile);
    return preg_match('/^\s*serve_origin_secret:\s*["\']?([A-Za-z0-9_-]{32,128})["\']?\s*$/m', $raw, $m)
        ? $m[1] : null;
}

/**
 * نطاق السرّ الذي يرسله المحرك (engine.serve_origin_secret_scope، ADR-011 في برق):
 *   shared  السرّ نفسه لكل المواقع (إعداد قديم أو محرك قبل 0.12)
 *   site    قيمة مشتقة لكل اسم: صاحب موقع يقرأ إثبات موقعه من ‎.htaccess فلا يفيده على غيره
 */
function barq_secret_scope(string $yamlFile): string
{
    $raw = is_file($yamlFile) && is_readable($yamlFile) ? (string) @file_get_contents($yamlFile) : '';
    return preg_match('/^\s*serve_origin_secret_scope:\s*["\']?site["\']?\s*(?:#.*)?$/m', $raw) ? 'site' : 'shared';
}

/** إثبات اسم واحد — نفس معادلة serve.SiteSecret في المحرك (docs/serve.md): أي فرق يُسقط BARQ_EDGE. */
function barq_site_secret(string $secret, string $host): string
{
    return hash_hmac('sha256', 'barq-origin:v1:' . strtolower($host), $secret);
}

/**
 * socket المحرك من barq.yaml (serve_listen: unix:/path)، أو null إن كان يستمع على منفذ.
 * المصدر barq.yaml لا إعداد الواجهة: Nginx يتبع ما يستمع عليه المحرك فعلًا.
 */
function barq_engine_socket(string $yamlFile): ?string
{
    $raw = is_file($yamlFile) && is_readable($yamlFile) ? (string) @file_get_contents($yamlFile) : '';
    return preg_match('#^\s*serve_listen:\s*["\']?(unix:/[A-Za-z0-9._/-]+)["\']?\s*(?:\#.*)?$#m', $raw, $m) ? $m[1] : null;
}

/**
 * قرار برق كما يُعرض خارج المولّد (ملف الحالة، استجابات API، مخرجات generate):
 * كل مفتاح يحمل السرّ المشترك مع Apache يُحذف. السرّ يُكتب في ملفات Apache الخاصة
 * (0600) وحدها؛ مَن يعرفه يستطيع انتحال المحرك أمام PHP (BARQ_EDGE/BARQ_INTERNAL).
 */
function barq_public(mixed $barq): mixed
{
    if (!is_array($barq)) {
        return $barq;
    }
    unset($barq['apache_secrets'], $barq['secret'], $barq['secrets']);
    return $barq;
}

/**
 * إثبات إضافي يقبله Apache مؤقتًا (ملف موجود أثناء التدوير أو الانتقال فقط) — انظر barq_ctl.sh وbarq_lib.sh.
 *   <سرّ>          تدوير: السرّ السابق بالنطاق الحالي نفسه
 *   shared:<سرّ>   انتقال: القيمة المشتركة كما هي
 *   site:<سرّ>     انتقال: القيم المشتقة
 *
 * @return array{scope: string, secret: string}|null
 */
function barq_prev_key(string $file, string $scope): ?array
{
    if (!is_file($file) || !is_readable($file)) {
        return null;
    }
    $v = trim((string) @file_get_contents($file));
    return preg_match('/^(?:(shared|site):)?([A-Za-z0-9_-]{32,128})$/D', $v, $m)
        ? ['scope' => $m[1] !== '' ? $m[1] : $scope, 'secret' => $m[2]] : null;
}

/**
 * دومين → اسم مستخدم cPanel من /etc/userdatadomains (الحقل الأول).
 * لازم لمسار ملف Apache: conf.d/userdata/{std,ssl}/2_4/<user>/<domain>/barq.conf
 *
 * @return array<string, string>
 */
function userdata_users(string $file): array
{
    $out = [];
    foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $p = strpos($line, ':');
        if ($p === false) {
            continue;
        }
        $domain = strtolower(trim(substr($line, 0, $p)));
        $f = explode('==', substr($line, $p + 1));
        $user = trim($f[0] ?? '');
        if ($domain !== '' && $user !== '' && preg_match('/^[a-z0-9_][a-z0-9_-]{0,31}$/D', $user)) {
            $out[$domain] ??= $user;
        }
    }
    return $out;
}

/**
 * محتوى /etc/apache2/conf.d/userdata/{std,ssl}/2_4/<user>/<domain>/barq.conf
 *
 * إشارتا برق إلى PHP — BARQ_EDGE (الكشف) وBARQ_INTERNAL (امتياز /_barq/frag/) —
 * **متغيّرا بيئة لا هيدرا HTTP**. على cPanel المصدر Apache يُطلب عبر HTTP، فلا
 * تعبران إلا هيدرات وPHP يراها HTTP_BARQ_* — وقبولها بهذا الشكل تصعيد صلاحية
 * (أي زائر يرسل هيدرًا). فالمحرك يرسل السرّ المشترك، وApache وحده يترجمه.
 *
 * اللاتماثل مقصود: الكشف يفشل **مفتوحًا** (لا BARQ_EDGE ⇒ كاش بالـ TTL وحده
 * والموقع سليم)، والامتياز يفشل **مغلقًا** (لا BARQ_INTERNAL ⇒ /_barq/frag/
 * غير متاح). لا يُمنح وصول عند الشك أبدًا، ولا يُعطَّل موقع بسبب ملف إعداد.
 *
 * @param list<array{scope: string, secret: string}> $keys الحالي، ويسبقه المؤقت أثناء التدوير أو الانتقال
 * @param list<string> $names أسماء الموقع (ServerName وServerAlias): لكل اسم قيمته المشتقة
 */
function barq_apache_conf(array $keys, array $names): string
{
    $out = "# مولَّد لموديول Barq في رعد — لا تعدّله يدويًا (يُعاد توليده مع كل apply)\n"
        . "#\n"
        . "# إشارتا برق إلى PHP متغيّرا بيئة لا هيدرا HTTP. المحرك يرسل السرّ المشترك في قيمة\n"
        . "# الهيدر، وهذان السطران هما الموضع الوحيد الذي يتحوّل فيه إلى متغيّر بيئة — ولهذا\n"
        . "# الدومين وحده. زائر لا يعرف السرّ، والمحرك يمحو كل هيدر برق من طلب الزائر عند بابه.\n"
        . "#\n"
        . "# ملاحظة: لا UnsetEnv هنا. mod_env يعمل في طور fixups، بعد header_parser الذي يعمل فيه\n"
        . "# mod_setenvif — فـ UnsetEnv كان سيمحو ما ضبطناه. ولا حاجة إليه أصلًا: متغيّر بيئة بلا\n"
        . "# بادئة HTTP_ لا يستطيع زائر صنعه.\n";

    if ($keys === []) {
        // لا سرّ بعد (لم يُثبَّت المحرك، أو barq.yaml غير مقروء): الملف يُكتب فارغًا من
        // القواعد عمدًا كي لا يظهر ويختفي ملف مُدار بين دورتين. الأثر: الكشف يفشل
        // مفتوحًا — كاش بالـ TTL وحده، ولا إبطال بالوسوم. التحذير يظهر في الواجهة.
        return $out . "#\n# ⚠ لا سرّ مشترك في barq.yaml بعد — لا قاعدة هنا. الكاش يعمل بالـ TTL وحده\n"
            . "#   ولا يعمل الإبطال بالوسوم. شغّل: modules/barq/barq_ctl.sh install\n";
    }

    // ترتيب ثابت (المشترك ثم المشتق): حين يبدّل الانتقال أيهما الحالي وأيهما المؤقت يبقى الملف حرفيًا كما هو،
    // فلا يُعاد تحميل Apache بلا تغيير في ما يقبله
    usort($keys, static fn(array $a, array $b): int => strcmp($a['scope'], $b['scope']));
    $values = [];
    foreach ($keys as $k) {
        // بصمة لا سرّ: بها يتحقق barq_ctl.sh أن Apache أخذ هذا المفتاح قبل أن يبدّله المحرك
        $out .= '# barq-key: ' . substr(hash('sha256', "barq-key:v1:{$k['scope']}:{$k['secret']}"), 0, 16) . "\n";
        if ($k['scope'] === 'site') {
            foreach ($names as $n) {
                $values[] = barq_site_secret($k['secret'], $n);
            }
        } else {
            $values[] = $k['secret'];
        }
    }
    $values = array_values(array_unique($values));
    $out .= "<IfModule mod_setenvif.c>\n";
    foreach ($values as $v) {
        $out .= "    SetEnvIf Barq-Proof    \"^{$v}\$\" BARQ_EDGE=1\n";
    }
    foreach ($values as $v) {
        $out .= "    SetEnvIf Barq-Internal \"^{$v}\$\" BARQ_INTERNAL=1\n";
    }
    // عندما يزور العميل HTTPS فإن Nginx يمرّر X-Forwarded-Proto: https عبر برق (HTTP) إلى
    // Apache:8080 — نترجمها إلى HTTPS=on لـ WordPress فقط بشرط تطابق Barq-Proof السري.
    // req_novary لا req: الثانية تضيف «Vary: Barq-Proof» إلى رد الزائر، فيظهر له اسم الهيدر.
    foreach ($values as $v) {
        $out .= "    SetEnvIfExpr \"req_novary('Barq-Proof') == '{$v}' && req_novary('X-Forwarded-Proto') == 'https'\" HTTPS=on\n";
    }
    $out .= "</IfModule>\n\n";
    $out .= "# السرّ لا يصل التطبيق: mod_headers يعمل في fixups، أي بعد ضبط متغيّر البيئة وقبل أن\n"
        . "# يبني mod_php/mod_proxy_fcgi الـ \$_SERVER.\n"
        . "<IfModule mod_headers.c>\n"
        . "    RequestHeader unset Barq-Proof\n"
        . "    RequestHeader unset Barq-Internal\n"
        . "    RequestHeader unset Barq-Edge\n"
        . "</IfModule>\n";
    return $out;
}

/** يحسب قيم auto من موارد السيرفر (SPEC: إعداد تلقائي حسب كل سيرفر). */
function resolve_auto(array $s, string $cacheDir, string $liveHttpConf): array
{
    $memKb = 0;
    if (preg_match('/^MemTotal:\s+(\d+)/m', (string) @file_get_contents(env('RAAD_MEMINFO', '/proc/meminfo')), $m)) {
        $memKb = (int) $m[1];
    }
    $memGb = max(1, (int) round($memKb / 1048576));
    // RAAD_DISK_FREE (بايت): للاختبارات فقط — المساحة الحرة تتغير بين توليدين متتاليين
    $freeEnv = (string) env('RAAD_DISK_FREE', '');
    $free    = ctype_digit($freeEnv) ? (float) $freeEnv
        : (@disk_free_space(is_dir($cacheDir) ? $cacheDir : '/') ?: 20 * 1024 ** 3);

    // 5% من المساحة الحرة لكل نوع كاش، بين 256MB و4GB
    $size = (int) min(4096, max(256, floor($free / 1048576 * 0.05)));
    // المساحة الحرة تتغير كل دقيقة: نُبقي الحجم المطبَّق ما دام الفرق ≤ 10%، وإلا أعادت
    // المزامنة تحميل Nginx لفرق 1MB. (التقريب وحده لا يكفي: القيمة تتأرجح حول حدّه.)
    if (preg_match('/^proxy_cache_path .*keys_zone=raad_static:.* max_size=(\d+)m /m', (string) @file_get_contents($liveHttpConf), $m)) {
        $live = (int) $m[1];
        if ($live >= 256 && $live <= 4096 && abs($size - $live) * 10 <= $live) {
            $size = $live;
        }
    }

    $auto = [
        'client_max_body_mb' => 1024,
        'proxy_timeout_s'    => 300,
        'worker_connections' => min(65535, max(4096, 4096 * $memGb)),
        'cache_size_mb'      => $size,
    ];
    foreach ($auto as $k => $v) {
        if (($s[$k] ?? null) === 'auto') {
            $s[$k] = $v;
        }
    }
    return $s;
}

// ── قراءة httpd.conf ────────────────────────────────────────────────────────

function apache_ports(string $cpanelCfg): array
{
    $http = 8080;
    $https = 8443;
    foreach (@file($cpanelCfg, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^apache_port=.*:(\d+)$/', $line, $m)) {
            $http = (int) $m[1];
        }
        if (preg_match('/^apache_ssl_port=.*:(\d+)$/', $line, $m)) {
            $https = (int) $m[1];
        }
    }
    return [$http, $https];
}

/**
 * يستخرج VirtualHosts من httpd.conf.
 * @return list<array{ip:string,port:int,names:list<string>,docroot:?string,cert:?string,key:?string,ca:?string}>
 */
function parse_vhosts(string $httpdConf, string $mainIp): array
{
    $conf = (string) @file_get_contents($httpdConf);
    if ($conf === '') {
        fail("لا يمكن قراءة $httpdConf");
    }
    preg_match_all('#<VirtualHost\s+([^>]+)>(.*?)</VirtualHost>#si', $conf, $blocks, PREG_SET_ORDER);
    $out = [];
    foreach ($blocks as [, $addrs, $body]) {
        $ip = null;
        $port = null;
        foreach (preg_split('/\s+/', trim($addrs)) as $addr) {
            if (!preg_match('/^(\[[0-9a-f:]+\]|[0-9.]+|\*|_default_):(\d+)$/i', $addr, $m)) {
                continue;
            }
            $port = (int) $m[2];
            if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ip = $m[1];
                break;
            }
        }
        if ($port === null) {
            continue;
        }
        $names = [];
        if (preg_match('/^\s*ServerName\s+(\S+)/mi', $body, $m)) {
            $names[] = $m[1];
        }
        preg_match_all('/^\s*ServerAlias\s+(.+)$/mi', $body, $aliases);
        foreach ($aliases[1] as $line) {
            foreach (preg_split('/\s+/', trim($line)) as $a) {
                $names[] = $a;
            }
        }
        $names = array_values(array_unique(array_filter(array_map('strtolower', $names), 'valid_server_name')));
        if (!$names) {
            continue;
        }
        $directive = static function (string $name) use ($body): ?string {
            return preg_match('/^\s*' . $name . '\s+"?([^"\s]+)"?/mi', $body, $m) ? $m[1] : null;
        };
        $docroot = null;
        if (preg_match('/^\s*DocumentRoot\s+(?:"([^"\r\n]*)"|(\S+))/mi', $body, $m)) {
            $docroot = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
        }
        $out[] = [
            'ip'      => $ip ?? $mainIp,
            'port'    => $port,
            'names'   => $names,
            'docroot' => $docroot,
            'cert'    => $directive('SSLCertificateFile'),
            'key'     => $directive('SSLCertificateKeyFile'),
            'ca'      => $directive('SSLCACertificateFile'),
        ];
    }
    return $out;
}

/** اسم يصلح لـ server_name وmap hostnames: حروف/أرقام/نقاط/شرطات مع * في طرف واحد. */
function valid_server_name(string $n): bool
{
    return (bool) preg_match('/^(\*\.)?[a-z0-9_-]+(\.[a-z0-9_-]+)*(\.\*)?$/', $n) && substr_count($n, '*') <= 1;
}

function version_ge(string $v, string $min): bool
{
    return version_compare($v, $min, '>=');
}

// ── جذور المستندات (docroots.map) ───────────────────────────────────────────

/**
 * جذر مستندات يصلح لتقديم الملفات من القرص. لا نخمّن أبدًا: أي شكّ يعني رفض الدومين
 * ورجوعه لسلوك «كل شيء إلى Apache».
 *
 * يُرفض: مسار غير مطلق أو خارج /home/، مسار فيه .. أو . كمقطع، محارف قد تُفسَّر في
 * إعداد Nginx ($ " ; \ سطر جديد...)، ووصلة رمزية (أو مكوّن منها) تخرج من /home.
 *
 * @return array{0:?string,1:string} [الجذر المقبول أو null, سبب الرفض]
 */
function safe_docroot(?string $path): array
{
    $raw = $path === null ? '' : trim($path);
    if ($raw === '') {
        return [null, 'لا DocumentRoot في httpd.conf'];
    }
    $clean = rtrim($raw, '/');
    // cPanel يوزّع الحسابات على /home و/home2 و/home3... (HOMEMATCH=home في wwwacct.conf)
    if (!preg_match('#^/home[0-9]*/#', $clean)) {
        return [null, "الجذر ليس تحت /home: {$raw}"];
    }
    // مسافة مسموحة (مجلدات فيها مسافات موجودة فعلًا)، وتُقتبس في الخريطة
    if (!preg_match('#^/home[0-9]*/[A-Za-z0-9._ -]+(?:/[A-Za-z0-9._ -]+)*$#', $clean)) {
        return [null, "الجذر فيه محارف غير مقبولة: {$raw}"];
    }
    foreach (explode('/', $clean) as $seg) {
        if ($seg === '.' || $seg === '..') {
            return [null, "الجذر فيه مقطع . أو ..: {$raw}"];
        }
    }
    // disable_symlinks if_not_owner يرفض جذرًا يمر برابط مالكه غير مالك هدفه (root ربط /home/u بقرص
    // آخر مثلًا): في strict يصير كل ملف ثابت 404. دومين كهذا يبقى على Apache.
    $part = '';
    foreach (array_slice(explode('/', $clean), 1) as $seg) {
        $part .= '/' . $seg;
        $l = @lstat($part);
        if ($l !== false && ($l['mode'] & 0170000) === 0120000) {
            $t = @stat($part);
            if ($t === false || $t['uid'] !== $l['uid']) {
                return [null, "وصلة رمزية مالكها غير مالك هدفها: {$part}"];
            }
        }
    }
    $real = @realpath($clean);
    if ($real !== false && !preg_match('#^/home[0-9]*/#', rtrim($real, '/') . '/')) {
        return [null, "وصلة رمزية تخرج من /home: {$clean} ← {$real}"];
    }
    return [$clean, ''];
}

/**
 * دومين → جذر من /etc/userdatadomains (الحقل الخامس) للتقاطع مع httpd.conf.
 * الصيغة: domain: user==owner==type==maindomain==docroot==ip...
 *
 * @return array<string, string>
 */
function userdata_docroots(string $file): array
{
    $out = [];
    foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $p = strpos($line, ':');
        if ($p === false) {
            continue;
        }
        $domain = strtolower(trim(substr($line, 0, $p)));
        $f = explode('==', substr($line, $p + 1));
        if ($domain === '' || count($f) < 5) {
            continue;
        }
        $dr = rtrim(trim($f[4]), '/');
        if ($dr !== '') {
            $out[$domain] = $dr;
        }
    }
    return $out;
}

/** سطر خريطة: القيمة تُقتبس إن كان فيها مسافة (صيغة map في Nginx) */
function map_value(string $v): string
{
    return str_contains($v, ' ') ? '"' . $v . '"' : $v;
}

// ── الشهادات ────────────────────────────────────────────────────────────────

/**
 * يجهز مسارَي الشهادة والمفتاح لـ Nginx. cPanel EA4 يستخدم ملف combined (شهادة+مفتاح+سلسلة)؛
 * الصيغة القديمة (شهادة منفصلة + CA) تُدمج في fullchain خاص بنا كما يفعل Engintron.
 * @return array{0:string,1:string}|null
 */
function prepare_cert(array $vh, string $sslDir, array &$warnings): ?array
{
    $cert = $vh['cert'];
    $key  = $vh['key'] ?? $cert;
    $label = $vh['names'][0];
    if (!$cert || !is_readable($cert) || !$key || !is_readable($key)) {
        $warnings[] = "تُخطي HTTPS لـ $label: ملف الشهادة أو المفتاح غير موجود";
        return null;
    }
    $certPem = (string) file_get_contents($cert);
    $keyPem  = (string) file_get_contents($key);
    if (!str_contains($certPem, 'BEGIN CERTIFICATE') || !preg_match('/BEGIN (RSA |EC )?PRIVATE KEY/', $keyPem)) {
        $warnings[] = "تُخطي HTTPS لـ $label: ملف الشهادة أو المفتاح ليس PEM صالحًا";
        return null;
    }
    if (function_exists('openssl_x509_check_private_key')
        && !@openssl_x509_check_private_key($certPem, $keyPem)) {
        $warnings[] = "تُخطي HTTPS لـ $label: المفتاح لا يطابق الشهادة";
        return null;
    }
    $ca = $vh['ca'];
    if ($ca && is_readable($ca)) {
        if (!is_dir($sslDir)) {
            mkdir($sslDir, 0700, true);
        }
        $chain = rtrim($certPem) . "\n" . rtrim((string) file_get_contents($ca)) . "\n";
        $dest = "$sslDir/" . sha1($cert) . '.pem';
        if (@file_get_contents($dest) !== $chain) {
            file_put_contents($dest, $chain);
            chmod($dest, 0600);
        }
        return [$dest, $key];
    }
    return [$cert, $key];
}

// ── التوليد ─────────────────────────────────────────────────────────────────

function onoff(bool $b): string
{
    return $b ? 'on' : 'off';
}

function nginx_conf(array $s): string
{
    $gz = (int) $s['gzip_level'];
    return GENERATED_HEADER . <<<CONF
user nginx;
worker_processes auto;
worker_rlimit_nofile 65535;
pid /run/nginx.pid;
error_log /var/log/nginx/error.log warn;

# وحدات إضافية (brotli...) — تكتبها سكربتات Raad هنا لا في هذا الملف
include /etc/nginx/raad/main.d/*.conf;

events {
    worker_connections {$s['worker_connections']};
    multi_accept on;
    use epoll;
}

http {
    include      /etc/nginx/mime.types;
    default_type application/octet-stream;

    log_format raad '\$remote_addr - [\$time_local] "\$request_method \$scheme://\$host\$request_uri \$server_protocol" '
                           '\$status \$body_bytes_sent "\$http_referer" "\$http_user_agent" '
                           'cache=\$upstream_cache_status rt=\$request_time';
    access_log /var/log/nginx/access.log raad buffer=64k flush=5s;

    sendfile                  on;
    tcp_nopush                on;
    tcp_nodelay               on;
    keepalive_timeout         30s;
    reset_timedout_connection on;
    server_tokens             off;
    port_in_redirect          off;
    server_name_in_redirect   off;

    client_max_body_size      {$s['client_max_body_mb']}m;
    client_body_buffer_size   128k;
    client_body_timeout       60s;
    client_header_timeout     30s;
    send_timeout              {$s['proxy_timeout_s']}s;

    # آلاف الدومينات في خادم cPanel واحد تحتاج جداول hash أكبر من الافتراضي
    server_names_hash_max_size    262144;
    server_names_hash_bucket_size 256;
    map_hash_max_size             262144;
    map_hash_bucket_size          256;
    types_hash_max_size           2048;

    open_file_cache          max=200000 inactive=20s;
    open_file_cache_valid    30s;
    open_file_cache_min_uses 2;
    open_file_cache_errors   on;

    gzip              on;
    gzip_comp_level   $gz;
    gzip_min_length   256;
    gzip_proxied      any;
    gzip_vary         on;
    gzip_types        application/atom+xml application/javascript application/json application/ld+json
                      application/manifest+json application/rss+xml application/xhtml+xml application/xml
                      font/opentype image/svg+xml image/x-icon text/css text/javascript text/plain text/xml;

    include /etc/nginx/raad/http.conf;
    include /etc/nginx/conf.d/*.conf;
}

CONF;
}

/** إعداد مستوى http: الخرائط، الكاش، الحدود، Cloudflare. */
/**
 * @param list<string> $trusted عناوين السيرفر نفسه (server_ips()) — مستثناة من حدود الهجمات
 */
function http_conf(array $s, string $mainIp, string $cacheDir, string $emptyRoot = '/var/lib/raad/empty', array $trusted = [], array $hostCache = []): string
{
    $size = (int) $s['cache_size_mb'];
    $rate = (int) $s['login_rate_per_min'];
    $out = GENERATED_HEADER . <<<CONF

# ── وجهة Apache لكل دومين: IP الحساب من httpd.conf (لا DNS) ──────────────────
# دومين غير معروف (حساب جديد قبل المزامنة التالية، IP السيرفر...) → IP السيرفر الرئيسي،
# وApache يختار الـ vhost بنفسه بـ Host. لا يمكن تمرير الطلب لأي عنوان خارجي.
map \$host \$raad_backend_ip {
    hostnames;
    default $mainIp;
    include /etc/nginx/raad/backends.map;
}

# دومينات لها شهادة SSL (لتحويل HTTP → HTTPS عند تفعيله)
map \$host \$raad_has_ssl {
    hostnames;
    default 0;
    include /etc/nginx/raad/ssl_hosts.map;
}

# نطاقات خدمات cPanel (cpanel. webmail. ...) لا تُكاش أبدًا، وcpanel./webmail. بلا X-Forwarded-Host
map \$host \$raad_cpanel_service {
    default 0;
    ~*^(cpanel|cpcalendars|cpcontacts|webdisk|webmail|whm|autodiscover|autoconfig)\. 1;
}
map \$host \$raad_forwarded_host {
    default \$host;
    ~*^(cpanel|webmail)\. "";
}

# WebSocket (Terminal وWebmail في cPanel، وتطبيقات Node) — Engintron يحذف Upgrade فتتعطل
map \$http_upgrade \$raad_connection {
    default upgrade;
    ""      "";
}

# نسخة الجوال مفتاح منفصل: قوالب تعرض HTML مختلفًا للجوال
map \$http_user_agent \$raad_mobile {
    default "";
    "~*(iPhone|iPod|iPad|Android|Mobile|Tablet)" "m_";
}

# ── متى لا يُستخدم الكاش (قبل الطلب) ──────────────────────────────────────────
# مسجّلو الدخول، سلال الشراء، الجلسات، طلبات بمصادقة
map \$http_cookie \$raad_bypass_cookie {
    default 0;
    "~*(wordpress_(?!test_)[a-z0-9_]+|wp-postpass|comment_author_|woocommerce_cart_hash|woocommerce_items_in_cart|wp_woocommerce_session_|joomla_[a-z0-9_]+|PrestaShop-|SESS[a-z0-9]+|PHPSESSID|sid_customer_|sid_admin_|NO_CACHE|external_no_cache|adminhtml|private_content_version)" 1;
}
map \$request_uri \$raad_bypass_uri {
    default 0;
    "~*(/wp-admin|/wp-login\.php|/xmlrpc\.php|/wp-json/|/administrator|/admin|/cart|/checkout|/my-account|/wc-api|add-to-cart=|/login|/logout|/register|/signin|/signup|/user/|/users/|preview=true|nocache)" 1;
}
map "\$raad_bypass_cookie\$raad_bypass_uri\$raad_cpanel_service" \$raad_bypass_dynamic {
    default 1;
    "000"   0;
}
map "\$http_authorization\$raad_cpanel_service" \$raad_bypass_static {
    default 1;
    "0"     0;
}

# ── متى لا يُخزَّن الرد (بعد الرد) ─────────────────────────────────────────────
# رد خاص بالمستخدم لا يُخزَّن أبدًا حتى لو لم نتعرف على الكوكي (Engintron يتجاهل هذه)
map \$upstream_http_cache_control \$raad_resp_private {
    default 0;
    "~*(private|no-store|no-cache)" 1;
}

# ── مسارات الكاش ──────────────────────────────────────────────────────────────
proxy_cache_path $cacheDir/raad_dynamic levels=1:2 keys_zone=raad_dynamic:64m max_size={$size}m inactive=12h use_temp_path=off;
proxy_cache_path $cacheDir/raad_static  levels=1:2 keys_zone=raad_static:64m  max_size={$size}m inactive=12h use_temp_path=off;
proxy_temp_path  $cacheDir/raad_temp;

# ── حد محاولات الدخول ─────────────────────────────────────────────────────────
limit_req_zone \$binary_remote_addr zone=raad_login:10m rate={$rate}r/m;
limit_req_status 429;

CONF;
    $out .= attack_http_conf($s, $trusted);
    if (static_mode($s) !== 'proxy') {
        $out .= <<<CONF

# ── جذر مستندات كل دومين (DocumentRoot من httpd.conf) ────────────────────────
# دومين لا نعرف جذره (أو جذره مرفوض) → مجلد فارغ: لا يُطابق أي ملف على القرص
# فيذهب كل شيء إلى Apache كما في النمط الافتراضي. لا نخمّن مسارًا أبدًا.
map \$host \$raad_docroot {
    hostnames;
    default $emptyRoot;
    include /etc/nginx/raad/docroots.map;
}

# هل جذر هذا الدومين معروف؟ (strict لا يرد 404 من Nginx إلا لدومين معروف الجذر)
map \$raad_docroot \$raad_docroot_known {
    default     1;
    $emptyRoot  0;
}

CONF;
    }
    if ($s['cloudflare_real_ip']) {
        $out .= "\n# IP الزائر الحقيقي خلف Cloudflare\ninclude /etc/nginx/raad/cloudflare.conf;\n";
    }
    return $out . host_cache_http($hostCache);
}

// ── الحماية من الهجمات ──────────────────────────────────────────────────────
//
// درس 2026-12-05 (سيرفر إنتاج سقط بنفاد الذاكرة): إغراق POST على xmlrpc.php من IP
// واحد، والموقع على php-cgi (عملية لكل طلب بلا سقف). حد الدخول كان على wp-login.php
// وحده، وPOST لا يُكاش، فوصل كل طلب إلى PHP. هذه الطبقة تقطع ذلك في Nginx نفسه.
// fail2ban/iptables لا يصلحان خلف Cloudflare (يحظران عناوين Cloudflare)، أما
// limit_req/limit_conn فتعمل على IP الزائر الحقيقي بعد real_ip (cloudflare.conf).

/**
 * عناوين السيرفر نفسه: لا تُحد أبدًا. wp-cron وطلبات الموقع لنفسه تأتي منها
 * (سُجّل 2514 طلب wp-cron من IPv6 السيرفر في يوم واحد) — حدّها يعطّل المهام المجدولة.
 *
 * @param list<array{ip:string}> $vhosts
 * @return list<string> مرتبة (ثبات المخرجات بين الدورات)
 */
function server_ips(string $mainIp, array $vhosts): array
{
    $ips = [$mainIp];
    foreach ($vhosts as $vh) {
        $ips[] = (string) ($vh['ip'] ?? '');
    }
    if (function_exists('net_get_interfaces')) {
        foreach (@net_get_interfaces() ?: [] as $if) {
            foreach ($if['unicast'] ?? [] as $u) {
                $ips[] = (string) ($u['address'] ?? '');
            }
        }
    }
    $out = [];
    foreach ($ips as $ip) {
        $ip = strtolower(trim($ip));
        // link-local (fe80::%eth0) لا يصل منه زائر ولا يُكتب في geo؛ loopback مكتوب دائمًا
        if ($ip === '' || str_contains($ip, '%') || str_starts_with($ip, 'fe80:')
            || str_starts_with($ip, '127.') || $ip === '::1'
            || !filter_var($ip, FILTER_VALIDATE_IP)) {
            continue;
        }
        $out[$ip] = true;
    }
    $out = array_keys($out);
    sort($out, SORT_STRING);
    return $out;
}

/** هل «حماية xmlrpc.php الذكية» سارية؟ «حظر xmlrpc.php» يغلبها (403 للجميع). */
function xmlrpc_guard_on(array $s): bool
{
    return !empty($s['xmlrpc_guard']) && empty($s['block_xmlrpc']);
}

/**
 * مناطق الحدود في سياق http. لا يُصدَر شيء لخيار مطفأ: الإعداد المولَّد مع كل
 * الخيارات مطفأة مطابق لما قبل الميزة.
 *
 * @param list<string> $trusted
 */
function attack_http_conf(array $s, array $trusted): string
{
    $post = !empty($s['post_rate_limit']);
    $conn = !empty($s['conn_limit']);
    $xml  = xmlrpc_guard_on($s);
    if (!$post && !$conn && !$xml) {
        return '';
    }
    $out = "\n# ── الحماية من الهجمات (WHM ← Raad ← إعدادات الويب سيرفر ← الأمان) ──────────\n";
    if ($post || $conn) {
        $out .= "# عناوين السيرفر نفسه لا تُحد أبدًا: wp-cron وطلبات المواقع لنفسها تأتي منها\n"
            . "geo \$raad_trusted {\n    default 0;\n    127.0.0.0/8 1;\n    ::1 1;\n";
        foreach ($trusted as $ip) {
            $out .= "    $ip 1;\n";
        }
        $out .= "}\n";
    }
    if ($post) {
        $rate = (int) $s['post_rate_per_min'];
        $out .= <<<CONF
# حد POST لكل IP: المفتاح الفارغ لا يُحد، فالحد يسري على POST وحده ومن غير السيرفر
map "\$raad_trusted:\$request_method" \$raad_post_key {
    default  "";
    "0:POST" \$binary_remote_addr;
}
limit_req_zone \$raad_post_key zone=raad_post:10m rate={$rate}r/m;

CONF;
    }
    if ($conn) {
        $out .= <<<CONF
# حد الطلبات المتزامنة إلى Apache لكل IP
map \$raad_trusted \$raad_conn_key {
    default "";
    0       \$binary_remote_addr;
}
limit_conn_zone \$raad_conn_key zone=raad_conn:10m;
limit_conn_status 429;

CONF;
    }
    if ($xml) {
        $out .= <<<CONF
# دومين جذره معروف وليس فيه xmlrpc.php (ليس ووردبريس) ← 404 من Nginx دون لمس PHP.
# دومين مجهول الجذر ← 0: يمر إلى Apache بحد الدخول، لا نخمّن أبدًا.
map \$host \$raad_xmlrpc_absent {
    hostnames;
    default 0;
    include /etc/nginx/raad/xmlrpc_absent.map;
}

CONF;
    }
    return $out;
}

/** سطور الحدود داخل كل location ديناميكي (تُلصق قبل سطور الوساطة في $dyn). */
function attack_dyn_lines(array $s): string
{
    $out = '';
    if (!empty($s['post_rate_limit'])) {
        $burst = max(5, intdiv((int) $s['post_rate_per_min'], 2));
        $out .= "    limit_req zone=raad_post burst=$burst nodelay;\n";
    }
    if (!empty($s['conn_limit'])) {
        $out .= '    limit_conn raad_conn ' . (int) $s['conn_limit_per_ip'] . ";\n";
    }
    return $out;
}

/**
 * xmlrpc_absent.map: كل دومين جذره معروف (docroots) ولا xmlrpc.php فيه. يُكتب في كل
 * دورة ولو كانت الحماية مطفأة (ملف مُدار لا يظهر ويختفي). تثبيت ووردبريس جديد يُرفع
 * من الخريطة في الدورة التالية (دقيقة) فيعمل xmlrpc.php فيه.
 *
 * @param array<string, string> $docroots
 */
function xmlrpc_absent_map(array $docroots): string
{
    $out = GENERATED_HEADER;
    foreach ($docroots as $name => $dr) {
        if (!is_file("$dr/xmlrpc.php")) {
            $out .= "$name 1;\n";
        }
    }
    return $out;
}

/**
 * الدومينات التي يعالج PHP فيها CGI أو suPHP: عملية جديدة لكل طلب **بلا سقف**، فهجوم
 * واحد يستنفد الذاكرة. للتنبيه فقط — اختيار المعالج قرار صاحب السيرفر ولا نلمسه.
 *
 * المصادر (cPanel EA4): /etc/userdatadomains للدومينات وأصحابها،
 * /var/cpanel/userdata/<user>/<domain> لسطر phpversion، وملف <domain>.php-fpm.yaml
 * بجانبه يعني أن FPM مفعَّل لهذا الدومين (يغلب معالج الإصدار)، و ea4/php.conf
 * لمعالج كل إصدار (ea-php83: cgi) والإصدار الافتراضي (default:).
 *
 * @return list<string> "domain (ea-php83: cgi)" مرتبة
 */
function php_unbounded_domains(string $userdataDomains, string $cpUserdataDir, string $phpConf): array
{
    $handlers = [];
    foreach (@file($phpConf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (preg_match('/^\s*([A-Za-z0-9_.-]+)\s*:\s*[\'"]?([A-Za-z0-9_.-]+)/', $line, $m)) {
            $handlers[$m[1]] = $m[2];
        }
    }
    if ($handlers === []) {
        return [];
    }
    $out = [];
    foreach (@file($userdataDomains, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $p = strpos($line, ':');
        if ($p === false) {
            continue;
        }
        $domain = strtolower(trim(substr($line, 0, $p)));
        $f = explode('==', substr($line, $p + 1));
        $user = trim($f[0] ?? '');
        $type = trim($f[2] ?? '');
        // parked يتبع دومينه الرئيسي؛ والأسماء تُتحقق قبل أن تصير مسارًا
        if (!in_array($type, ['main', 'sub', 'addon'], true)
            || !preg_match('/^[a-z0-9_-]+$/i', $user)
            || !preg_match('/^[a-z0-9][a-z0-9.-]*$/', $domain)) {
            continue;
        }
        $ud = "$cpUserdataDir/$user/$domain";
        if (!is_file($ud) || is_file("$ud.php-fpm.yaml")) {
            continue;
        }
        $ver = '';
        if (preg_match('/^phpversion:\s*[\'"]?([A-Za-z0-9_.-]+)/m', (string) @file_get_contents($ud), $m)) {
            $ver = $m[1];
        }
        if ($ver === '' || $ver === 'inherit') {
            $ver = $handlers['default'] ?? '';
        }
        $h = strtolower($handlers[$ver] ?? '');
        if ($h === 'cgi' || $h === 'suphp') {
            $out[] = "$domain ($ver: $h)";
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

/** قيمة static_files الفعلية: proxy (الافتراضي) | serve | strict */
function static_mode(array $s): string
{
    $m = $s['static_files'] ?? 'proxy';
    return in_array($m, ['proxy', 'serve', 'strict'], true) ? $m : 'proxy';
}

/**
 * هيدرات الوساطة المشتركة. `$barq = true` يُنتج raad/proxy_barq.conf: **نفس** الملف
 * حرفيًا إلا الوجهة ومهلة الاتصال وهيدرَي برق — مصدر واحد كي لا ينحرف الملفان.
 *
 * لماذا كتلة server لكل دومين ولا «if»: `proxy_connect_timeout` **لا يُسمح داخل if**،
 * وبلا مهلة قصيرة يأخذ fail-open مهلة رعد (10s) في حالة السقوط الصامت — قِيست
 * 10.007s في إثبات برق، ومع هذا الملف صارت 0.0008s.
 */
function proxy_common(array $s, bool $barq = false): string
{
    $t = (int) $s['proxy_timeout_s'];
    // الوجهة: المجموعة raad_barq (المحرك، وApache خادمًا احتياطيًا) بدل Apache مباشرة
    $dest = $barq
        ? "proxy_pass                   http://raad_barq;\n"
            . "# سقوط برق يجب أن يُلحَظ فورًا لا بعد 10s: المحرك على 127.0.0.1 فالرفض فوري،\n"
            . "# وهذه المهلة تحمي من حالة السقوط الصامت (drop بلا RST).\n"
            . "proxy_connect_timeout        200ms;\n"
            . "proxy_next_upstream          error timeout http_502 http_503 http_504;\n"
            . "proxy_next_upstream_tries    2;\n"
            . "# المحرك لا يستجيب (رفض، مهلة، لا خادم حي) ⇒ Apache مباشرةً بمنفذ الطلب نفسه\n"
            . "error_page                   502 504 = @raad_barq_fallback;\n"
        : "proxy_pass                   \$raad_scheme://\$raad_backend_ip:\$raad_backend_port;\n";
    // مهلة الاتصال الطويلة تبقى لمسار Apache وحده (مسار برق ضبطها 200ms أعلاه)
    $connect = $barq ? '' : "proxy_connect_timeout        10s;\n";
    $barqHdrs = $barq
        ? "# مفتاح الكاش من إعداد رعد لا من Host الخام (SPEC §12): لا تسميم عبر هيدر Host\n"
            . "# \$raad_barq_host (map في conf.d/raad-barq.conf): الاسم الذي طلبه الزائر إن كان من\n"
            . "# أسماء دومين مفعَّل، وإلا \$server_name. \$server_name وحده كان يجمع www والدومين المجرد\n"
            . "# في مفتاح واحد (301 مخزَّن ← حلقة) ووسوم كاش نسق بـ www لا تطابق شيئًا.\n"
            . "proxy_set_header             X-Barq-Host       \$raad_barq_host;\n"
            . "# الزائر لا يزوّر إشارة «برق أمامك» ولا امتياز الأجزاء (ADR-007)\n"
            . "proxy_set_header             Barq-Edge         \"\";\n"
            . "proxy_set_header             Barq-Proof        \"\";\n"
            . "proxy_set_header             Barq-Internal     \"\";\n"
        : '';
    return GENERATED_HEADER . ($barq ? BARQ_HEADER : '') . $dest . <<<CONF
proxy_http_version           1.1;
proxy_set_header             Host              \$host;
proxy_set_header             X-Real-IP         \$remote_addr;
proxy_set_header             X-Forwarded-For   \$proxy_add_x_forwarded_for;
proxy_set_header             X-Forwarded-Proto \$scheme;
proxy_set_header             X-Forwarded-Host  \$raad_forwarded_host;
proxy_set_header             X-Forwarded-Port  \$server_port;
proxy_set_header             Upgrade           \$http_upgrade;
proxy_set_header             Connection        \$raad_connection;
proxy_set_header             Accept-Encoding   "";
proxy_set_header             Proxy             "";
{$barqHdrs}proxy_buffers                256 16k;
proxy_buffer_size            128k;
proxy_busy_buffers_size      256k;
proxy_temp_file_write_size   256k;
{$connect}proxy_send_timeout           {$t}s;
proxy_read_timeout           {$t}s;
# HTTPS إلى Apache على 8443: SNI باسم الدومين كي يختار Apache الـ vhost والشهادة الصحيحين
proxy_ssl_server_name        on;
proxy_ssl_name               \$host;
proxy_ssl_session_reuse      on;

CONF;
}

function proxy_dynamic(array $s): string
{
    if (!$s['microcache']) {
        return GENERATED_HEADER . "# الكاش اللحظي معطل من الإعدادات\nproxy_cache off;\n";
    }
    return GENERATED_HEADER . proxy_dynamic_body($s, (int) $s['microcache_ttl_s']);
}

/**
 * قواعد الكاش الديناميكي بمدة $ttl — مصدر واحد لـ proxy_dynamic.conf ولمواضع
 * «الكاش لكل دومين» (@raad_hc_t<N>) كي لا تنحرف قواعد الخصوصية بين الموضعين:
 * الفرق الوحيد هو proxy_cache_valid.
 */
function proxy_dynamic_body(array $s, int $ttl): string
{
    $stale = $s['serve_stale'] ? 'error timeout invalid_header updating http_500 http_502 http_503 http_504' : 'off';
    return <<<CONF
proxy_cache              raad_dynamic;
proxy_cache_key          "\$raad_mobile\$scheme\$host\$request_uri";
# ملفات الكاش لا تمر على open_file_cache: nginx يبقي واصف الملف المحذوف مفتوحًا حتى
# open_file_cache_valid، فيبقى المسح (حذف الملف) بلا أثر 30 ثانية. الكلفة: open واحد لكل إصابة
open_file_cache          off;
proxy_cache_methods      GET HEAD;
proxy_cache_bypass       \$raad_bypass_dynamic \$http_authorization;
# لا يُخزَّن: طلب متجاوز، طلب بمصادقة، أو رد خاص (Set-Cookie يمنع التخزين افتراضيًا لأننا لا نتجاهله)
proxy_no_cache           \$raad_bypass_dynamic \$http_authorization \$raad_resp_private;
proxy_cache_valid        200 301 {$ttl}s;
proxy_cache_lock         on;
proxy_cache_lock_timeout 5s;
proxy_cache_use_stale    $stale;
proxy_cache_background_update on;
# Expires/Cache-Control من التطبيق لا تمدد الكاش اللحظي (قرار الخصوصية أعلاه يبقى)
proxy_ignore_headers     Expires Cache-Control;

CONF;
}

function proxy_static(array $s): string
{
    if (!$s['static_cache']) {
        return GENERATED_HEADER . "# كاش الملفات الثابتة معطل من الإعدادات\nproxy_cache off;\n";
    }
    $ttl = (int) $s['static_cache_ttl_s'];
    $stale = $s['serve_stale'] ? 'error timeout invalid_header updating http_500 http_502 http_503 http_504' : 'off';
    return GENERATED_HEADER . <<<CONF
proxy_cache              raad_static;
proxy_cache_key          "\$scheme\$host\$request_uri";
# ملفات الكاش لا تمر على open_file_cache: nginx يبقي واصف الملف المحذوف مفتوحًا حتى
# open_file_cache_valid، فيبقى المسح (حذف الملف) بلا أثر 30 ثانية. الكلفة: open واحد لكل إصابة
open_file_cache          off;
proxy_cache_methods      GET HEAD;
# المجلدات المحمية بكلمة مرور (Directory Privacy): طلب بمصادقة لا يُقرأ ولا يُخزَّن
proxy_cache_bypass       \$raad_bypass_static \$raad_bypass_uri;
proxy_no_cache           \$raad_bypass_static \$raad_bypass_uri \$raad_resp_private;
proxy_cache_valid        200 {$ttl}s;
proxy_cache_lock         on;
proxy_cache_revalidate   on;
proxy_cache_use_stale    $stale;
proxy_cache_background_update on;
access_log               off;

CONF;
}

// ── الكاش لكل دومين ─────────────────────────────────────────────────────────
//
// config/cache_hosts.json (يكتبه CacheHosts.php من الواجهة و raad cache set):
//   {"version":1,"hosts":{"a.com":{"cache":"off"},"b.com":{"cache":"ttl","ttl":3600}}}
//
// proxy_cache_valid لا يقبل متغيّرات، ولا يُسمح داخل if. لذلك: خريطة $host ← صنف،
// وفي location / سطر «if (صنف) { return 47x; }» + error_page 47x = @raad_hc_<صنف>،
// وموضع مسمّى لكل صنف بقواعد proxy_dynamic نفسها إلا المدة. return وحده هو الآمن
// داخل if في location، والموضع المسمّى يحفظ الـ URI كما هو (لا إعادة كتابة).
// لا تجاوز ⇒ لا خريطة ولا سطر واحد زائد: المخرجات مطابقة بايتيًا لغياب الميزة.

/** المدد المسموحة (ثوانٍ) — نفس القائمة في CacheHosts::TTL_PRESETS (اختبار يقارن الاثنتين) */
const HOST_CACHE_TTLS = [5, 30, 60, 300, 600, 1800, 3600, 21600, 86400];
/** off = 470، والمدة رقم i في HOST_CACHE_TTLS = 471 + i (رموز داخلية لا تصل الزائر) */
const HOST_CACHE_CODE_OFF = 470;

/**
 * @param list<array{ip:string,port:int,names:list<string>}> $vhosts
 * @param array<string, bool> $barqNames أسماء دومينات برق (لا تجاوز عليها)
 * @return array{map: array<string,string>, classes: array<string,array{code:int,ttl:?int}>, domains: array<string,string>, unknown: list<string>, barq: list<string>, warnings: list<string>}
 */
function host_cache_decision(string $file, array $vhosts, int $httpPort, int $httpsPort, array $barqNames): array
{
    $d = ['map' => [], 'classes' => [], 'domains' => [], 'unknown' => [], 'barq' => [], 'warnings' => []];
    if (!is_file($file)) {
        return $d;
    }
    $raw = json_decode((string) @file_get_contents($file), true);
    $hosts = is_array($raw) && is_array($raw['hosts'] ?? null) ? $raw['hosts'] : null;
    if ($hosts === null) {
        $d['warnings'][] = 'الكاش لكل دومين: cache_hosts.json ليس JSON صالحًا — تُجوهل (لا تجاوز لأي دومين)';
        return $d;
    }
    ksort($hosts);
    $taken = [];
    foreach ($hosts as $domain => $cfg) {
        $domain = strtolower((string) $domain);
        $mode = is_array($cfg) ? ($cfg['cache'] ?? null) : null;
        $ttl = is_array($cfg) ? ($cfg['ttl'] ?? null) : null;
        if (!valid_server_name($domain) || str_contains($domain, '*')) {
            $d['warnings'][] = "الكاش لكل دومين: اسم غير صالح تُجوهل: $domain";
            continue;
        }
        if ($mode === 'off') {
            $class = 'off';
        } elseif ($mode === 'ttl' && is_int($ttl) && in_array($ttl, HOST_CACHE_TTLS, true)) {
            $class = 't' . $ttl;
        } else {
            $d['warnings'][] = "الكاش لكل دومين: إعداد غير صالح للدومين $domain — تُجوهل";
            continue;
        }
        $vh = null;
        foreach ([$httpPort, $httpsPort] as $port) {
            foreach ($vhosts as $cand) {
                if ($cand['port'] === $port && in_array($domain, $cand['names'], true)) {
                    $vh = $cand;
                    break 2;
                }
            }
        }
        if ($vh === null) {
            $d['unknown'][] = $domain;
            continue;
        }
        $names = array_values(array_filter($vh['names'], static fn(string $n): bool => !str_contains($n, '*')));
        $isBarq = false;
        foreach ($names as $n) {
            if (isset($barqNames[$n])) {
                $isBarq = true;
            }
        }
        if ($isBarq) {
            $d['barq'][] = $domain;
            continue;
        }
        foreach ($names as $n) {
            if (!isset($taken[$n])) {
                $taken[$n] = true;
                $d['map'][$n] = $class;
            }
        }
        $d['domains'][$domain] = $class;
        if (!isset($d['classes'][$class])) {
            $d['classes'][$class] = $class === 'off'
                ? ['code' => HOST_CACHE_CODE_OFF, 'ttl' => null]
                : ['code' => HOST_CACHE_CODE_OFF + 1 + (int) array_search($ttl, HOST_CACHE_TTLS, true), 'ttl' => $ttl];
        }
    }
    if ($d['unknown'] !== []) {
        $d['warnings'][] = 'الكاش لكل دومين: دومينات غير موجودة في إعداد Apache تُجوهلت: ' . implode('، ', $d['unknown']);
    }
    if ($d['barq'] !== []) {
        $d['warnings'][] = 'الكاش لكل دومين: دومينات مفعَّل لها برق (برق هو كاشها) تُجوهل إعدادها: ' . implode('، ', $d['barq']);
    }
    ksort($d['map']);
    ksort($d['classes']);
    return $d;
}

/** raad/host_cache.map — يُكتب في كل دورة (ملف مُدار)، فارغًا حين لا تجاوز */
function host_cache_map(array $hc): string
{
    $out = GENERATED_HEADER . "# الكاش لكل دومين: اسم ← صنف (off أو t<ثوانٍ>). المصدر: config/cache_hosts.json\n";
    foreach ($hc['map'] ?? [] as $name => $class) {
        $out .= "$name $class;\n";
    }
    return $out;
}

/** خريطة $raad_host_cache في http.conf — فقط حين يوجد تجاوز واحد على الأقل */
function host_cache_http(array $hc): string
{
    if (($hc['classes'] ?? []) === []) {
        return '';
    }
    return "\n# ── الكاش لكل دومين (WHM ← رعد ← الكاش) — الأسماء في raad/host_cache.map ──\n"
        . "map \$host \$raad_host_cache {\n    hostnames;\n    default \"\";\n"
        . "    include /etc/nginx/raad/host_cache.map;\n}\n";
}

/** سطور التوجيه في أول location / (وموضع .php في serve/strict) */
function host_cache_dispatch(array $hc): string
{
    $classes = $hc['classes'] ?? [];
    if ($classes === []) {
        return '';
    }
    $out = "    # الكاش لكل دومين: error_page هنا يُلغي وراثة error_page من مستوى server لهذا الموضع\n";
    foreach ($classes as $class => $c) {
        $out .= "    error_page {$c['code']} = @raad_hc_{$class};\n";
    }
    foreach ($classes as $class => $c) {
        $out .= "    if (\$raad_host_cache = \"{$class}\") {\n        return {$c['code']};\n    }\n";
    }
    return $out;
}

/** موضع مسمّى لكل صنف: حدود الهجمات + الوساطة نفسها + قواعد الكاش بمدته (أو بلا كاش) */
function host_cache_locations(array $s, array $hc): string
{
    $out = '';
    foreach ($hc['classes'] ?? [] as $class => $c) {
        $cache = $c['ttl'] === null
            ? "    # كاش رعد مطفأ لهذا الدومين\n    proxy_cache off;\n"
            : preg_replace('/^(?=.)/m', '    ', proxy_dynamic_body($s, (int) $c['ttl']));
        $label = $c['ttl'] === null ? 'بلا كاش' : "كاش {$c['ttl']} ثانية";
        $out .= "\n# الكاش لكل دومين: $label\nlocation @raad_hc_{$class} {\n"
            . attack_dyn_lines($s)
            . "    include /etc/nginx/raad/proxy_common.conf;\n"
            . $cache . "}\n";
    }
    return $out;
}

/**
 * المواقع (locations) المشتركة بين كل خوادم HTTP/HTTPS.
 *
 * @param array<string, mixed> $bot قرار bot_decision() — لا يُعاد حسابه هنا كي يكون
 *        السطر المُدرَج وحالة المولّد المعروضة في الواجهة من قرار واحد بعينه.
 * @param bool $barq يُنتج raad/locations_barq.conf: الطلبات الديناميكية وحدها تُحوَّل
 *        إلى المحرك. **raad/locations.conf نفسه لا يُمَس أبدًا** — فالمطابقة البايتية
 *        لكل دومين غير مفعَّل نتيجةُ البنية لا نتيجةُ اختبار.
 */
function locations_conf(array $s, array $bot, bool $barq = false, array $hostCache = []): string
{
    $out = GENERATED_HEADER;
    if ($barq) {
        $out .= BARQ_HEADER
            // SPEC §12: مسارات المحرك الداخلية لا تُقبل من الإنترنت أبدًا
            . "\n# مسارات المحرك الداخلية لا تُقبل من الإنترنت أبدًا (SPEC §12)\n"
            . "location ^~ /_barq/ {\n    return 404;\n}\n"
            . "\n# المحرك لا يستجيب: المسار نفسه لدومين غير مفعَّل — Apache على \$raad_scheme و\n"
            . "# \$raad_backend_port (HTTPS إلى منفذ Apache الآمن، فلا حلقة 301 في ووردبريس).\n"
            . "# طلب غير GET/HEAD **وصل** المحرك (bytes_sent > 0) لا يُعاد إرساله: لا POST مكرر.\n"
            . "location @raad_barq_fallback {\n"
            . "    set \$raad_barq_retry \"\$request_method:\$upstream_bytes_sent\";\n"
            . "    if (\$raad_barq_retry !~ \"^(GET|HEAD):|:0\$\") {\n        return 502;\n    }\n"
            . "    include /etc/nginx/raad/proxy_common.conf;\n"
            . "    include /etc/nginx/raad/proxy_dynamic.conf;\n}\n"
            ;
        // AutoSSL لا يجوز أن يعتمد على محرك كاش: رمز تحقق ACME مُكاش = شهادة لا تُجدَّد.
        // الموضع ^~ يسبق أي تعبير نمطي في nginx بصرف النظر عن ترتيب الأسطر.
        // في serve/strict يُصدِره static_locations() أصلًا، فلا نكرّره (location مكرر = emerg).
        if (static_mode($s) === 'proxy') {
            $out .= "\n# /.well-known إلى Apache مباشرة دائمًا: تحقق AutoSSL لا يمر على برق\n"
                . "location ^~ /.well-known/ {\n"
                . "    include /etc/nginx/raad/proxy_common.conf;\n"
                . "    include /etc/nginx/raad/proxy_dynamic.conf;\n}\n";
        }
    }
    // الطلب الديناميكي: إلى Apache عبر كاش رعد اللحظي، أو إلى محرك برق. سطر واحد
    // يُستعمل في كل مواضع الطلبات الديناميكية هنا وفي static_locations().
    // حدود الهجمات (POST والطلبات المتزامنة) في كل موضع ديناميكي — لا في الملفات
    // الثابتة: هذه تُقدَّم من الكاش أو القرص ولا تُقلع PHP.
    $dyn = attack_dyn_lines($s) . ($barq
        ? "    include /etc/nginx/raad/proxy_barq.conf;\n"
            . "    # لا كاش لحظي في nginx: برق هو كاش هذا الدومين\n"
        : "    include /etc/nginx/raad/proxy_common.conf;\n"
            . "    include /etc/nginx/raad/proxy_dynamic.conf;\n");
    $out .= "\n# ── قواعدك الخاصة (لا تُمس عند التحديث) ──\ninclude /etc/nginx/raad/custom_rules.conf;\n";
    // حماية البوتات: القرار كامل في bot_decision() — انظر ترتيب الأولوية هناك
    $out .= '# حماية البوتات: ' . $bot['reason'] . "\n";
    if ($bot['include']) {
        $out .= 'include ' . $bot['conf_file'] . ";\n";
    }
    // تحصين ووردبريس: يُدرَج قبل أي location بتعبير نمطي — nginx يختار أول نمط مطابق،
    // فإدراجه بعد نمط .php العام يجعل منع تنفيذ PHP في uploads بلا أثر إطلاقاً
    $out .= "include /etc/nginx/raad/wp_hardening.conf;\n";
    $out .= "\nadd_header X-Raad-Cache \$upstream_cache_status;\n";
    if ($s['powered_by_header']) {
        $out .= "add_header X-Server-Powered-By \"Raad (nasaqcloud.com)\";\n";
    }

    if ($s['block_xmlrpc']) {
        $out .= "\nlocation = /xmlrpc.php {\n    return 403;\n}\n";
    } elseif (xmlrpc_guard_on($s)) {
        $burst = max(1, intdiv((int) $s['login_rate_per_min'], 2));
        $out .= <<<CONF

# حماية xmlrpc.php الذكية: الموقع الذي ليس ووردبريس يُرد عليه 404 هنا دون PHP،
# وموقع ووردبريس يبقى xmlrpc فيه يعمل (Jetpack، تطبيق الجوال) بحد محاولات الدخول
location = /xmlrpc.php {
    if (\$raad_xmlrpc_absent) {
        return 404;
    }
    limit_req zone=raad_login burst=$burst nodelay;
{$dyn}}

CONF;
    }
    if ($s['login_rate_limit']) {
        $burst = max(1, intdiv((int) $s['login_rate_per_min'], 2));
        $out .= <<<CONF

location = /wp-login.php {
    limit_req zone=raad_login burst=$burst nodelay;
{$dyn}}

CONF;
    }
    // الكاش لكل دومين: لا يدخل كتل برق أبدًا (برق هو كاش دومينه)
    $dispatch = $barq ? '' : host_cache_dispatch($hostCache);
    $out .= <<<CONF

# كل شيء يمر عبر Apache: .htaccess والمجلدات المحمية وmod_security تبقى فعّالة
location / {
{$dispatch}{$dyn}}

CONF;
    $out .= static_locations($s, $dyn, $dispatch);
    if (!$barq) {
        $out .= host_cache_locations($s, $hostCache);
    }
    return $out;
}

/**
 * مواقع الملفات الثابتة حسب إعداد static_files:
 *
 *   proxy  (الافتراضي) — كما كان دائمًا: كل ملف ثابت إلى Apache ثم كاش Nginx.
 *   serve  — الملف الموجود على قرص الموقع يُقدَّم من Nginx، والمفقود يكمل إلى Apache كما اليوم.
 *   strict — مثل serve، لكن المفقود يُرد عليه 404 من Nginx ولا يلمس Apache ولا PHP.
 *
 * serve/strict تعمل فقط لدومين جذره معروف في docroots.map؛ غيره يسلك سلوك proxy.
 *
 * @param string $dyn سطور الطلب الديناميكي (Apache أو محرك برق) — انظر locations_conf()
 */
function static_locations(array $s, string $dyn, string $dispatch = ''): string
{
    $ext = 'css|js|mjs|jpe?g|png|gif|webp|avif|ico|svg|svgz|woff2?|ttf|otf|eot|mp4|webm|mp3|pdf';
    $mode = static_mode($s);
    if ($mode === 'proxy') {
        return <<<CONF

location ~* \.(?:$ext)$ {
    include /etc/nginx/raad/proxy_common.conf;
    include /etc/nginx/raad/proxy_static.conf;
}

CONF;
    }

    // strict: 404 من Nginx نفسه — لا وسيط، لا PHP، ولا تخزين رد 200 مكانه
    $strict = $mode === 'strict' ? <<<CONF
    # الجذر معروف والملف غير موجود فعلًا → 404 من Nginx: لا Apache ولا PHP
    if (\$raad_docroot_known) {
        return 404;
    }

CONF : '';

    return <<<CONF

# /.well-known دائمًا إلى Apache: تحقق AutoSSL وsecurity.txt لا يُحجبان ولا يُرد عليهما 404
# ولا يمر على برق أبدًا: رمز تحقق ACME مُكاش = شهادة لا تُجدَّد.
location ^~ /.well-known/ {
    include /etc/nginx/raad/proxy_common.conf;
    include /etc/nginx/raad/proxy_dynamic.conf;
}

# ملفات مخفية (.env .git .htaccess .user.ini) لا تُقرأ من القرص أبدًا
location ~ /\. {
    deny all;
}

# كل ما يُنفَّذ على السيرفر يبقى من نصيب Apache/PHP — لا يُقدَّم من القرص كملف أبدًا
location ~* \.(?:php[0-9]?|phtml|phps|phar|pl|py|cgi|rb|sh|lua|asp|aspx|jsp)$ {
{$dispatch}{$dyn}}

# ملف ثابت موجود على قرص الموقع → من Nginx مباشرة بلا Apache ولا PHP
location ~* \.(?:$ext)$ {
    root      \$raad_docroot;
    # رابط رمزي مالكه غير مالك هدفه لا يُقدَّم من القرص: يمر إلى Apache وقواعده (أو 404 في strict).
    # Nginx يقرأ مواقع كل الحسابات، فبدون هذا السطر يضعف العزل بينها.
    disable_symlinks if_not_owner;
    # «غير موجود» لا يُحفظ في open_file_cache: صورة تُرفع بعد طلبها يجب أن تظهر فورًا،
    # لا بعد open_file_cache_valid (كلفة ذلك stat واحد، مقابل إقلاع ووردبريس كامل)
    open_file_cache_errors off;
    try_files \$uri @raad_static_miss;
    access_log off;
}

# ملف ثابت غير موجود على القرص
location @raad_static_miss {
$strict    include /etc/nginx/raad/proxy_common.conf;
    include /etc/nginx/raad/proxy_static.conf;
}

CONF;
}

/**
 * تحصين ووردبريس في طبقة Nginx — ملف مُدار واحد يُولَّد **دائماً**.
 *
 * درس v2.7.2 الذي يجب ألا يُعاد: ملف include لا يُصدِره المولّد نفسه يكون غير مرئي
 * للمقارنة البايتية في nginx_sync.sh (MANAGED_FILES)، فلا يحدث reload بعد تغييره
 * والتعديل لا يسري بصمت وأنت تظن الحماية فعّالة. لذلك:
 *   - هذا الملف في قائمة $files هنا وفي MANAGED_FILES في nginx_sync.sh؛
 *   - يُكتب في كل توليد حتى عند التعطيل (بتعليق يقول إنه معطَّل) كي لا يختلف
 *     ملف مُدار بين دورتين فيظهر «تغيير» وهمي أو يختفي من المقارنة.
 *
 * ويُدرَج **قبل** أي location بتعبير نمطي في locations.conf: nginx يختار أول نمط
 * مطابق بالترتيب، فإدراجه بعد نمط .php العام يجعل منع uploads بلا أثر.
 */
function wp_hardening_conf(array $s): string
{
    $out = GENERATED_HEADER;
    // ?? false: مخطط قديم مع مولّد جديد (تحديث جزئي) لا يجوز أن يُطلق تحذير PHP
    if (empty($s['wp_hardening']) && empty($s['block_user_enumeration'])) {
        return $out . "\n# تحصين ووردبريس معطَّل في الإعدادات — لا قاعدة هنا (الملف يُولَّد دائماً كي تبقى المقارنة البايتية صحيحة)\n";
    }

    if (!empty($s['wp_hardening'])) {
        $out .= <<<'CONF'

# ── منع تنفيذ PHP داخل مجلد الرفع ──
# الموضع الأشهر للأبواب الخلفية: يُرفع ملف ثم يُستدعى مباشرة. مستقل تماماً عن إعداد
# static_files: يسري في proxy وserve وstrict على حد سواء.
location ~* ^/wp-content/(?:uploads|blogs\.dir)/.*\.(?:php[0-9]?|phtml|phps|phar|inc)$ {
    deny all;
    access_log off;
}

# ── ملفات حساسة لا يطلبها زائر سليم أبداً ──
# wp-config.php (ونسخه)، .user.ini، readme.html/license.txt (تُعلن الإصدار)، نسخ SQL
# والنسخ الاحتياطية وملفات السجل وملفات المحرّرات المؤقتة.
location ~* /(?:wp-config\.php|\.user\.ini|readme\.html|license\.txt)$ {
    deny all;
    access_log off;
}
# ملاحظة: zip/tar مستثناة عمداً — مواقع كثيرة تقدّم ملفات تحميل مشروعة بهذه الامتدادات،
# وحجبها يكسر الموقع. القائمة هنا لما لا يُفترض أن يُطلب أبداً.
location ~* \.(?:sql|sql\.gz|bak|old|orig|save|swp|swo|log)$ {
    deny all;
    access_log off;
}
location ~* (?:~|\.php\.(?:bak|old|save|txt|swp))$ {
    deny all;
    access_log off;
}

CONF;
    }

    if (!empty($s['block_user_enumeration'])) {
        $out .= <<<'CONF'

# ── منع تعداد المستخدمين (اختياري — بعض المواقع تحتاج صفحات الكاتب فعلاً) ──
location = /wp-json/wp/v2/users {
    return 403;
}
location ^~ /wp-json/wp/v2/users/ {
    return 403;
}
if ($arg_author ~ "^[0-9]+$") {
    return 403;
}

CONF;
    }
    return $out;
}

/**
 * @param bool $barq كتلة HTTPS لدومين مفعَّل لبرق: **سطر include واحد يتغيّر**، لا أكثر.
 *                   كل ما تبقى (الشهادة، ssl_common، HSTS، المنافذ) كما هو حرفيًا.
 */
function https_block(array $s, string $listenFlags, string $http2Line, array $names, string $cert, string $key, bool $ipv6, bool $default, bool $barq = false): string
{
    $def = $default ? ' default_server' : '';
    $listen6 = $ipv6 ? "    listen [::]:443 ssl$listenFlags$def;\n" : '';
    $namesLine = implode(' ', $names);
    $hsts = $s['hsts'] ? "    add_header Strict-Transport-Security \"max-age=31536000\" always;\n" : '';
    $locInc = $barq ? 'locations_barq.conf' : 'locations.conf';
    return <<<CONF
server {
    listen 443 ssl$listenFlags$def;
$listen6$http2Line    server_name $namesLine;

    ssl_certificate     $cert;
    ssl_certificate_key $key;
    include /etc/nginx/raad/ssl_common.conf;

    set \$raad_scheme       https;
    set \$raad_backend_port \$raad_apache_https_port;
$hsts    include /etc/nginx/raad/$locInc;
}

CONF;
}

/**
 * القرار الوحيد لبرق — كما في bot_decision(): كل المنطق هنا، والواجهة تقرأ النتيجة
 * من data/webserver_state.json ولا تعيد حسابه (تكرار المنطق في موضعين هو بالضبط
 * سبب عطب «الحماية مولَّدة ولا تُدرَج»).
 *
 * المفتاح العام barq = false ⇒ لا شيء إطلاقًا: الملفات الثلاثة تُكتب بتعليق
 * «معطَّل»، وconf.d/raad.conf لا يُمَس، فالمخرجات مطابقة بايتيًا لغياب الميزة.
 *
 * @param list<array{ip:string,port:int,names:list<string>,docroot:?string,cert:?string,key:?string,ca:?string}> $vhosts
 * @return array<string, mixed>
 */
function barq_decision(
    array $s,
    array $vhosts,
    int $httpPort,
    int $httpsPort,
    string $mainIp,
    string $dbPath,
    string $yamlFile,
    string $prevFile,
    string $userdataFile
): array {
    $addr = barq_engine_socket($yamlFile)
        ?? (is_string($s['barq_engine_addr'] ?? null) && $s['barq_engine_addr'] !== '' ? $s['barq_engine_addr'] : '127.0.0.1:7080');
    $d = [
        'master'         => !empty($s['barq']),
        'enabled'        => false,
        'engine_addr'    => $addr,
        'requested'      => [],
        'active'         => [],
        'unknown'        => [],
        'rejected'       => [],
        'dedicated_ip'   => [],
        'blocks'         => [],
        'apache_files'   => [],
        'secret_present' => false,
        'secret_scope'   => 'shared',
        'rotating'       => false,
        'apache_backup'  => "$mainIp:$httpPort",
        'reason'         => '',
        'db_error'       => null,
        'warnings'       => [],
    ];
    if (!$d['master']) {
        $d['reason'] = 'المفتاح العام «برق» مطفأ — لم يُصدَر أي إعداد لبرق (المخرجات مطابقة بايتيًا لغياب الميزة)';
        return $d;
    }

    $hosts = barq_hosts($dbPath);
    $d['requested'] = $hosts['names'];
    $d['rejected']  = $hosts['rejected'];
    $d['db_error']  = $hosts['error'];
    if ($hosts['rejected'] !== []) {
        $d['warnings'][] = 'برق: أسماء دومينات غير صالحة في الإعداد تُجوهلت: ' . implode('، ', $hosts['rejected']);
    }
    if ($hosts['error'] !== null) {
        // «برق مُفعَّل ولا شيء يعمل ولا أحد يعرف لماذا» هو العطب نفسه الذي نتجنبه
        $d['warnings'][] = 'برق: ' . $hosts['error'];
    }

    // دومين → كتلة server خاصة به. الأسماء كلها أسماء vhost الدومين نفسه في Apache
    // (الدومين وكل ServerAlias له): الموقع واحد، فالكاش يجب أن يغطي أسماءه كلها.
    $taken = [];
    $ips   = [];
    foreach ($hosts['names'] as $name) {
        $vh = null;
        foreach ([$httpPort, $httpsPort] as $port) {
            foreach ($vhosts as $cand) {
                if ($cand['port'] === $port && in_array($name, $cand['names'], true)) {
                    $vh = $cand;
                    break 2;
                }
            }
        }
        if ($vh === null) {
            // دومين غير موجود في إعداد Apache: لا كتلة له إطلاقًا. حساب محذوف أو
            // اسم مكتوب يدويًا في القاعدة لا يجوز أن يولّد server_name في Nginx.
            $d['unknown'][] = $name;
            continue;
        }
        // المحرك يمرر MISS إلى serve_origin (Apache على mainip) وحده. حساب بـ IP مخصص
        // يربط Apache الـ vhost بـ IP آخر، فيرد mainip بصفحة cPanel الافتراضية ويخزّنها
        // برق للزوار. لا كتلة له حتى يدعم المحرك وجهة لكل دومين.
        if ($vh['ip'] !== $mainIp) {
            $d['dedicated_ip'][] = $name;
            continue;
        }
        // أسماء بحرف بدل تُستبعد: كتلة listen 80 باسم *.x تسرق كل نطاق فرعي
        // لم يُفعَّل له برق — وهذا بالضبط ما يجب ألا يحدث.
        $names = [];
        foreach ($vh['names'] as $n) {
            if (str_contains($n, '*') || isset($taken[$n])) {
                continue;
            }
            $taken[$n] = true;
            $names[] = $n;
        }
        if ($names === []) {
            continue;
        }
        $d['active'][] = $name;
        $ips[$vh['ip']] = true;
        // مجلد userdata في cPanel باسم الـ vhost (ServerName) لا باسم الدومين المفعَّل: دومين
        // إضافي addon.com يعيش في addon.main.com، وملف في مجلد addon.com لا يقرؤه Apache أبدًا.
        // وبلا vhost على منفذ HTTPS لا سطر Include لـ ssl فلا يُصدَر ملفه.
        $hasSsl = false;
        foreach ($vhosts as $cand) {
            if ($cand['port'] === $httpsPort && in_array($name, $cand['names'], true)) {
                $hasSsl = true;
                break;
            }
        }
        $d['blocks'][] = [
            'domain' => $name, 'names' => $names, 'ip' => $vh['ip'],
            'vhost' => str_replace('*', '_wildcard_', $vh['names'][0]), 'ssl' => $hasSsl,
        ];
    }
    if ($d['dedicated_ip'] !== []) {
        $d['warnings'][] = 'برق: دومينات على IP مخصص غير ' . $mainIp
            . ' لا يدعمها برق بعد فلم يُصدَر لها شيء (تُخدَم كما كانت): '
            . implode('، ', $d['dedicated_ip']);
    }
    if ($d['unknown'] !== []) {
        $d['warnings'][] = 'برق: دومينات مفعَّلة لا توجد في إعداد Apache فلم يُصدَر لها شيء: '
            . implode('، ', $d['unknown']);
    }

    if ($d['blocks'] === []) {
        $d['reason'] = $d['requested'] === []
            ? 'برق مُفعَّل عامًّا ولا دومين مُفعَّل بعد — لا إعداد يُصدَر'
            : 'برق مُفعَّل عامًّا ولا دومين صالح من المفعَّلين — لا إعداد يُصدَر';
        return $d;
    }

    // الاحتياطي عند سقوط المحرك هو @raad_barq_fallback: IP كل دومين من backends.map
    // ومنفذ الطلب نفسه — فلا حاجة لعنوان Apache واحد مشترك للمجموعة.

    $secret = barq_secret($yamlFile);
    $scope  = barq_secret_scope($yamlFile);
    $prev   = barq_prev_key($prevFile, $scope);
    $cur    = $secret !== null ? ['scope' => $scope, 'secret' => $secret] : null;
    $d['secret_present'] = $secret !== null;
    $d['secret_scope']   = $scope;
    $d['rotating']       = $cur !== null && $prev !== null && $prev !== $cur;
    // نافذة التدوير أو الانتقال: المؤقت والحالي مقبولان معًا
    $keys = array_values(array_filter([$prev === $cur ? null : $prev, $cur]));
    if ($secret === null) {
        $d['warnings'][] = 'برق: لا سرّ مشترك في ' . $yamlFile
            . ' — الكاش يعمل بالـ TTL وحده ولا يعمل الإبطال بالوسوم (شغّل barq_ctl.sh install)';
    }

    // ملفا Apache لكل دومين: std لكتلة 80 و ssl لكتلة 443، بنفس المحتوى.
    $users = userdata_users($userdataFile);
    foreach ($d['blocks'] as $b) {
        $user = $users[$b['domain']] ?? $users[$b['vhost']] ?? null;
        if ($user === null) {
            $d['warnings'][] = 'برق: لا مستخدم cPanel للدومين ' . $b['domain']
                . ' في ' . $userdataFile . ' — لم يُصدَر ملف Apache له (لا إبطال بالوسوم)';
            continue;
        }
        foreach ($b['ssl'] ? ['std', 'ssl'] : ['std'] as $kind) {
            $d['apache_files'][] = [
                'rel'    => "$kind/2_4/$user/{$b['vhost']}/barq.conf",
                'user'   => $user,
                'domain' => $b['domain'],
                'kind'   => $kind,
                'names'  => $b['names'],
            ];
        }
    }
    $d['apache_secrets'] = $keys;
    $d['enabled'] = true;
    $d['reason'] = 'برق سارٍ لـ ' . count($d['blocks']) . ' دومين: ' . implode('، ', $d['active']);
    return $d;
}

/**
 * conf.d/raad-barq.conf — مجموعة المحرك + كتلة server لكل دومين مفعَّل.
 *
 * كتلة `server` لا `if` ولا خريطة، لثلاثة أسباب (ADR-010 وإثبات برق):
 *   1. `proxy_connect_timeout` لا يُسمح داخل `if` — وبلا مهلة قصيرة يأخذ fail-open 10s.
 *   2. `locations.conf` المشترك يبقى بلا أي تعديل، فالمطابقة البايتية لغير المفعَّل
 *      نتيجةُ البنية لا نتيجةُ اختبار.
 *   3. `if` في سياق `location` مصيدة معروفة في nginx، وكتلة `server` هي وحدة
 *      «لكل دومين» الطبيعية فيه — ورعد يُصدر كتلة HTTPS لكل دومين أصلًا.
 *
 * @param array<string, mixed> $d قرار barq_decision()
 */
function barq_servers_conf(array $d, string $forceHttps, bool $ipv6): string
{
    $out = GENERATED_HEADER . BARQ_HEADER;
    if (!$d['enabled']) {
        return $out . "\n# " . $d['reason']
            . "\n# (الملف يُولَّد في كل دورة حتى عند التعطيل كي تبقى المقارنة البايتية صحيحة)\n";
    }
    // لا Apache «backup» في المجموعة: الاحتياطي على منفذ HTTP لا يحمل إشارة HTTPS
    // (يمنحها Barq-Proof وحده)، فكان كل موقع HTTPS يدخل حلقة 301 عند سقوط المحرك.
    // الاحتياطي الآن @raad_barq_fallback في locations_barq.conf: Apache بمنفذ الطلب نفسه.
    $out .= "\n# سقوط برق لا يُسقط الموقع (fail-open): error_page ← @raad_barq_fallback ← Apache\n"
        . "# على منفذ الطلب نفسه (HTTPS إلى منفذ Apache الآمن — لا حلقة تحويل)\n"
        . "upstream raad_barq {\n"
        . "    server {$d['engine_addr']} max_fails=2 fail_timeout=5s;\n"
        . "    keepalive 16;\n}\n";
    // اسم الكاش: الاسم المطلوب نفسه إن كان من أسماء دومين مفعَّل (كل اسم مفتاحه ووسومه
    // الخاصة — يطابق home_url() في كاش نسق)، وإلا اسم الكتلة كما كان. القائمة من
    // إعداد Apache لا من الزائر: Host مزوَّر لا يصنع مفتاحًا جديدًا.
    $map = '';
    foreach ($d['blocks'] as $b) {
        foreach ($b['names'] as $n) {
            $map .= "    $n $n;\n";
        }
    }
    $out .= "\n# X-Barq-Host: الاسم المطلوب إن كان مفعَّلًا لبرق، وإلا \$server_name\n"
        . "map \$host \$raad_barq_host {\n    default \$server_name;\n$map}\n";
    $listen6 = $ipv6 ? "    listen [::]:80;\n" : '';
    foreach ($d['blocks'] as $b) {
        $names = implode(' ', $b['names']);
        $out .= "\n# {$b['domain']}\n"
            // server_name صريح يفوز على الخادم الجامع (server_name _ default_server)
            . "server {\n    listen 80;\n$listen6    server_name $names;\n\n"
            . "    set \$raad_scheme       http;\n"
            . "    set \$raad_backend_port \$raad_apache_http_port;\n"
            . $forceHttps
            . "\n    include /etc/nginx/raad/locations_barq.conf;\n}\n";
    }
    return $out;
}

function generate(array $argv): void
{
    global $INSTALL_DIR, $HTTPD_CONF, $CPANEL_CFG, $MAINIP_FILE, $HOST_PEMS, $SSL_DIR, $CACHE_DIR, $NGINX_DIR, $NGINX_VER, $HAS_IPV6,
           $USERDATA, $EMPTY_ROOT, $METRICS_DB, $BOT_CONF, $BARQ_YAML, $BARQ_PREV_FILE, $CP_USERDATA_DIR, $EA4_PHP_CONF,
           $HOST_CACHE_FILE, $warnings;
    $staging = $argv[2] ?? fail('usage: nginx_sync.php generate <staging_dir>');

    $s = resolve_auto(load_settings($INSTALL_DIR, $warnings), $CACHE_DIR, "$NGINX_DIR/raad/http.conf");
    $bot = bot_decision($s, $BOT_CONF, $METRICS_DB);
    // المدير طلب الحظر (صراحةً أو عبر فئة مُفعّلة) ولم نستطع إدراجه ← تحذير ظاهر في الواجهة،
    // لا صمت: «أظن أن موقعي محمي» هو نفسه العطب الذي نُصلحه
    if (!$bot['include'] && ($bot['mode'] === 'on' || $bot['categories_enabled'] > 0)) {
        $warnings[] = 'حماية البوتات لم تُدرَج في Nginx — ' . $bot['reason'];
    }
    if ($bot['db_error'] !== null && $bot['mode'] === 'auto') {
        $warnings[] = 'حماية البوتات: ' . $bot['db_error'];
    }

    $mainIp = trim((string) @file_get_contents($MAINIP_FILE));
    if (!filter_var($mainIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $mainIp = '127.0.0.1';
    }
    [$httpPort, $httpsPort] = apache_ports($CPANEL_CFG);
    if ($httpPort === 80 || $httpsPort === 443) {
        fail("Apache ما زال على المنفذ 80/443 — النمط غير مفعّل");
    }

    $vhosts = parse_vhosts($HTTPD_CONF, $mainIp);
    // برق: القرار كامل في barq_decision() قبل أي توليد — الأسماء المفعَّلة تحدد
    // أي كتلة HTTPS تأخذ locations_barq.conf، فلا بد أن يُحسب قبل بناء الكتل.
    $barq = barq_decision($s, $vhosts, $httpPort, $httpsPort, $mainIp, $METRICS_DB, $BARQ_YAML, $BARQ_PREV_FILE, $USERDATA);
    $barqNames = [];   // اسم ← مفعَّل لبرق (لتحديد كتل HTTPS)
    foreach ($barq['blocks'] as $b) {
        foreach ($b['names'] as $n) {
            $barqNames[$n] = true;
        }
    }
    foreach ($barq['warnings'] as $w) {
        $warnings[] = $w;
    }
    // الكاش لكل دومين: بعد برق (دومين برق لا يأخذ تجاوزًا) وقبل بناء locations
    $hostCache = host_cache_decision($HOST_CACHE_FILE, $vhosts, $httpPort, $httpsPort, $barqNames);
    foreach ($hostCache['warnings'] as $w) {
        $warnings[] = $w;
    }
    $udRoots   = userdata_docroots($USERDATA);
    $docroots  = [];  // اسم → DocumentRoot مقبول (أول ظهور يفوز، كما في backends)
    $drSkipped = [];  // اسم → سبب التخطي (يظهر في حالة المولّد)
    $backends = [];   // اسم → IP (أول ظهور يفوز)
    $sslNames = [];
    $httpsBlocks = '';
    $certFingerprint = [];
    $httpsCount = 0;

    // HTTP/2: الصيغة تغيرت في nginx 1.25.1 (http2 on بدل listen ... http2)
    $h2 = (bool) $s['http2'];
    $newH2 = version_ge($NGINX_VER, '1.25.1');
    $listenFlags = ($h2 && !$newH2) ? ' http2' : '';
    $http2Line = ($h2 && $newH2) ? "    http2 on;\n" : '';

    foreach ($vhosts as $vh) {
        if ($vh['port'] === $httpPort || $vh['port'] === $httpsPort) {
            foreach ($vh['names'] as $n) {
                $backends[$n] ??= $vh['ip'];
                if (isset($docroots[$n]) || isset($drSkipped[$n])) {
                    continue; // أول ظهور يفوز، تمامًا كما في backends
                }
                if (str_contains($n, '*')) {
                    $drSkipped[$n] = 'اسم بحرف بدل (wildcard) لا يُربط بجذر واحد';
                    continue;
                }
                // نطاقات خدمات cPanel تُوسَّط دائمًا إلى cPanel نفسه، لا تُقرأ من قرص حساب
                if (preg_match('/^(?:cpanel|cpcalendars|cpcontacts|webdisk|webmail|whm|autodiscover|autoconfig)\./i', $n)) {
                    $drSkipped[$n] = 'نطاق خدمات cPanel — لا يُقدَّم من القرص';
                    continue;
                }
                [$dr, $why] = safe_docroot($vh['docroot']);
                if ($dr === null) {
                    $drSkipped[$n] = $why;
                    continue;
                }
                // تقاطع مع /etc/userdatadomains حين يتوفر: أي اختلاف يعني لا نعرف الجذر يقينًا
                if (isset($udRoots[$n]) && $udRoots[$n] !== $dr) {
                    $drSkipped[$n] = "جذر httpd.conf ({$dr}) يخالف userdatadomains ({$udRoots[$n]})";
                    continue;
                }
                $docroots[$n] = $dr;
            }
        }
        if ($vh['port'] !== $httpsPort) {
            continue;
        }
        $names = array_values(array_diff($vh['names'], $sslNames));
        if (!$names) {
            continue; // كل أسمائه مغطاة بـ vhost سابق
        }
        $paths = prepare_cert($vh, $SSL_DIR, $warnings);
        if ($paths === null) {
            continue;
        }
        [$cert, $key] = $paths;
        foreach ([$cert, $key] as $f) {
            $certFingerprint[$f] = @filemtime($f) . ':' . @filesize($f);
        }
        $sslNames = array_merge($sslNames, $names);
        // دومين مفعَّل لبرق: سطر include واحد يتغيّر في كتلته وحدها. اسم لا يعرفه برق (حرف بدل
        // *.site، أو اسم في الـ vhost الآمن وحده) يبقى على Apache في كتلة مستقلة: لا إثبات له
        // عند Apache فيدخل حلقة تحويل HTTPS، وX-Barq-Host له اسم الكتلة فتختلط صفحات النطاقات.
        $viaBarq = array_values(array_filter($names, static fn(string $n): bool => isset($barqNames[$n])));
        $direct  = array_values(array_diff($names, $viaBarq));
        $httpsBlocks .= "# " . $names[0] . "\n";
        foreach ([[$viaBarq, true], [$direct, false]] as [$group, $isBarq]) {
            if ($group !== []) {
                $httpsBlocks .= https_block($s, $listenFlags, $http2Line, $group, $cert, $key, $HAS_IPV6, false, $isBarq);
            }
        }
        $httpsCount++;
    }

    // الخادم الافتراضي لـ HTTPS: شهادة اسم السيرفر، أو رفض المصافحة لأسماء غير معروفة
    $defaultHttps = '';
    $hostPem = null;
    foreach ($HOST_PEMS as $p) {
        if (is_readable($p)) {
            $hostPem = $p;
            break;
        }
    }
    $listen6 = $HAS_IPV6 ? "    listen [::]:443 ssl$listenFlags default_server;\n" : '';
    if ($hostPem) {
        $certFingerprint[$hostPem] = @filemtime($hostPem) . ':' . @filesize($hostPem);
        $defaultHttps = https_block($s, $listenFlags, $http2Line, ['_'], $hostPem, $hostPem, $HAS_IPV6, true);
    } elseif (version_ge($NGINX_VER, '1.19.4')) {
        $defaultHttps = "server {\n    listen 443 ssl$listenFlags default_server;\n$listen6    server_name _;\n    ssl_reject_handshake on;\n}\n\n";
    }

    $listenHttp6 = $HAS_IPV6 ? "    listen [::]:80 default_server;\n" : '';
    $forceHttps = $s['force_https'] ? <<<CONF

    # تحويل لـ HTTPS للدومينات ذات الشهادة فقط؛ /.well-known يبقى HTTP لتحقق AutoSSL
    set \$raad_redirect \$raad_has_ssl;
    if (\$uri ~ "^/\\.well-known/") {
        set \$raad_redirect 0;
    }
    if (\$raad_redirect = 1) {
        return 301 https://\$host\$request_uri;
    }

CONF : '';

    $servers = GENERATED_HEADER . <<<CONF

# منافذ Apache الفعلية (من cpanel.config)
map "" \$raad_apache_http_port  { default $httpPort; }
map "" \$raad_apache_https_port { default $httpsPort; }

# ── HTTP: خادم واحد لكل الدومينات — أي حساب جديد يعمل فورًا دون انتظار المزامنة ──
server {
    listen 80 default_server;
$listenHttp6    server_name _;

    set \$raad_scheme       http;
    set \$raad_backend_port \$raad_apache_http_port;
$forceHttps
    location = /nginx_status {
        stub_status;
        access_log off;
        allow 127.0.0.1;
        deny all;
    }

    include /etc/nginx/raad/locations.conf;
}

# ── HTTPS: vhost لكل دومين له شهادة في httpd.conf (يُعاد توليده بعد AutoSSL) ──
$defaultHttps$httpsBlocks
CONF;

    $ssl = GENERATED_HEADER . <<<CONF
ssl_protocols             TLSv1.2 TLSv1.3;
ssl_ciphers               ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305;
ssl_prefer_server_ciphers off;
ssl_session_cache         shared:SSL:50m;
ssl_session_timeout       1d;
ssl_session_tickets       off;

CONF;

    ksort($backends);
    $backendMap = GENERATED_HEADER;
    foreach ($backends as $name => $ip) {
        $backendMap .= "$name $ip;\n";
    }
    $sslMap = GENERATED_HEADER;
    foreach (array_unique($sslNames) as $name) {
        $sslMap .= "$name 1;\n";
    }

    // docroots.map يُكتب في كل الأنماط (يُضمَّن فقط عند serve/strict) كي لا يختلف ملف مُدار بين دورتين
    ksort($docroots);
    ksort($drSkipped);
    $docrootMap = GENERATED_HEADER;
    foreach ($docroots as $name => $dr) {
        $docrootMap .= "$name " . map_value($dr) . ";\n";
    }
    $skippedList = [];
    foreach ($drSkipped as $name => $why) {
        $skippedList[] = "$name: $why";
    }

    // ── الحماية من الهجمات ──
    $trusted = server_ips($mainIp, $vhosts);
    $xmlrpcMap = xmlrpc_absent_map($docroots);
    $xmlrpcAbsent = substr_count($xmlrpcMap, "\n") - substr_count(GENERATED_HEADER, "\n");
    $phpUnbounded = !empty($s['warn_php_cgi']) ? php_unbounded_domains($USERDATA, $CP_USERDATA_DIR, $EA4_PHP_CONF) : [];
    if ($phpUnbounded !== []) {
        $names = array_map(static fn(string $d): string => strtok($d, ' '), $phpUnbounded);
        $warnings[] = 'PHP بلا سقف لعدد العمليات (CGI/suPHP) على ' . count($phpUnbounded) . ' دومين: '
            . implode('، ', array_slice($names, 0, 8)) . (count($names) > 8 ? '…' : '')
            . ' — كل طلب يُشغّل عملية PHP جديدة، فهجوم واحد قد يستنفد الذاكرة. PHP-FPM يضع سقفًا.'
            . ' حدود رعد تخفف ذلك ولا تلغيه. (تنبيه فقط؛ يُطفأ من «تنبيه: مواقع PHP بلا سقف لعدد العمليات»)';
    }

    $files = [
        'nginx.conf'                     => nginx_conf($s),
        'raad/http.conf'          => http_conf($s, $mainIp, $CACHE_DIR, $EMPTY_ROOT, $trusted, $hostCache),
        'raad/proxy_common.conf'  => proxy_common($s),
        'raad/proxy_dynamic.conf' => proxy_dynamic($s),
        'raad/proxy_static.conf'  => proxy_static($s),
        'raad/locations.conf'     => locations_conf($s, $bot, false, $hostCache),
        // يُكتب في كل دورة ولو فارغًا (ملف مُدار في MANAGED_FILES في nginx_sync.sh)
        'raad/host_cache.map'     => host_cache_map($hostCache),
        'raad/wp_hardening.conf'  => wp_hardening_conf($s),
        // ── برق: ثلاثة ملفات تُكتب في **كل** توليد (انظر BARQ_HEADER) ──
        // وكلها في MANAGED_FILES في nginx_sync.sh، و raad-barq.conf في KEEP_CONFS أيضًا.
        'raad/proxy_barq.conf'    => $barq['enabled']
            ? proxy_common($s, true)
            : GENERATED_HEADER . BARQ_HEADER . "\n# " . $barq['reason'] . "\n",
        'raad/locations_barq.conf' => $barq['enabled']
            ? locations_conf($s, $bot, true)
            : GENERATED_HEADER . BARQ_HEADER . "\n# " . $barq['reason'] . "\n",
        'conf.d/raad-barq.conf'   => barq_servers_conf($barq, $forceHttps, $HAS_IPV6),
        'raad/ssl_common.conf'    => $ssl,
        'raad/backends.map'       => $backendMap,
        'raad/ssl_hosts.map'      => $sslMap,
        'raad/docroots.map'       => $docrootMap,
        'raad/xmlrpc_absent.map'  => $xmlrpcMap,
        'conf.d/raad.conf'        => $servers,
    ];
    foreach ($files as $rel => $content) {
        $dest = "$staging/$rel";
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0755, true);
        }
        file_put_contents($dest, $content);
    }

    // ── الجانب الثاني: ملفات Apache الخاصة ببرق ───────────────────────────────
    // تُكتب في مجلد التجهيز لا في /etc/apache2 مباشرة، وmodules/barq/barq_apache.sh
    // هو من يقارنها بايتيًا ويثبّتها ويختبر ويعيد التحميل ويتراجع. البيان يُكتب
    // دائمًا (ولو فارغًا) كي يعرف السكربت أي ملفات يجب أن **تُحذف** عند التعطيل.
    $apacheRoot = "$staging/barq-apache";
    if (!is_dir($apacheRoot)) {
        mkdir($apacheRoot, 0700, true);
    }
    $manifest = [];
    foreach ($barq['apache_files'] as $af) {
        $dest = "$apacheRoot/{$af['rel']}";
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0700, true);
        }
        file_put_contents($dest, barq_apache_conf($barq['apache_secrets'] ?? [], $af['names']));
        chmod($dest, 0600);   // يحمل السرّ؛ Apache يقرأ إعداده بصلاحية root
        $manifest[] = $af['rel'];
    }
    sort($manifest);
    file_put_contents("$apacheRoot/manifest.txt", $manifest === [] ? '' : implode("\n", $manifest) . "\n");

    ksort($certFingerprint);
    echo json_encode([
        'effective'    => $s,
        'http_hosts'   => count($backends),
        'https_vhosts' => $httpsCount,
        'static_files' => static_mode($s),
        'bot_protection' => $bot,
        // قرار برق كما كان لحظة التوليد — الواجهة تقرؤه ولا تعيد حسابه.
        // بلا السرّ المشترك: هذا الملخّص يصل webserver_state.json واستجابات API وسجل المهمة
        'barq'           => barq_public($barq),
        'wp_hardening'  => !empty($s['wp_hardening']),
        'block_user_enumeration' => !empty($s['block_user_enumeration']),
        'docroot_hosts'          => count($docroots),
        'docroots_skipped_count' => count($drSkipped),
        // أول 20 دومينًا تُخطَّى مع السبب: صاحب السيرفر يرى لماذا لم يُقدَّم موقعه من القرص
        'docroots_skipped'       => array_slice($skippedList, 0, 20),
        // الحماية من الهجمات كما وُلِّدت — الواجهة تعرضها ولا تعيد حسابها
        'attack_protection'      => [
            'xmlrpc'            => !empty($s['block_xmlrpc']) ? 'block' : (xmlrpc_guard_on($s) ? 'guard' : 'off'),
            'xmlrpc_absent'     => $xmlrpcAbsent,
            'post_per_min'      => !empty($s['post_rate_limit']) ? (int) $s['post_rate_per_min'] : 0,
            'conn_per_ip'       => !empty($s['conn_limit']) ? (int) $s['conn_limit_per_ip'] : 0,
            'trusted_ips'       => count($trusted),
            'php_unbounded'     => array_slice($phpUnbounded, 0, 50),
        ],
        // الكاش لكل دومين كما وُلِّد — الواجهة تعرضه ولا تعيد حسابه
        'host_cache'       => [
            'domains' => $hostCache['domains'],
            'unknown' => $hostCache['unknown'],
            'barq'    => $hostCache['barq'],
        ],
        'cert_fingerprint' => sha1(json_encode($certFingerprint)),
        'warnings'     => $warnings,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * يكتب ملف الحالة الذي تعرضه الواجهة (data/webserver_state.json).
 * php nginx_sync.php state <summary.json|-> <ok|error|skipped> <error_text> <nginx_version> <pattern_active 0|1>
 */
function write_state(array $argv): void
{
    global $INSTALL_DIR;
    [, , $summaryFile, $result, $error, $version, $active] = array_pad($argv, 7, '');
    $summary = [];
    if ($summaryFile !== '-' && is_readable($summaryFile)) {
        $summary = json_decode((string) file_get_contents($summaryFile), true) ?: [];
    }
    $stateFile = "$INSTALL_DIR/data/webserver_state.json";
    $prev = json_decode((string) @file_get_contents($stateFile), true) ?: [];
    $state = [
        'generated_at'     => date('c'),
        'result'           => $result,
        'error'            => $error,
        'nginx_version'    => $version,
        'pattern_active'   => $active === '1',
        // عند الفشل تبقى القيم الفعلية لآخر توليد ناجح — هي ما يعمل فعلًا
        'effective'        => $result === 'ok' ? ($summary['effective'] ?? null) : ($prev['effective'] ?? null),
        'http_hosts'       => $summary['http_hosts'] ?? ($prev['http_hosts'] ?? 0),
        'https_vhosts'     => $summary['https_vhosts'] ?? ($prev['https_vhosts'] ?? 0),
        'static_files'     => $summary['static_files'] ?? ($prev['static_files'] ?? 'proxy'),
        // قرار حماية البوتات كما كان لحظة التوليد — تبويب «حماية البوتات» يقرؤه ليقول الحقيقة
        'bot_protection'   => $summary['bot_protection'] ?? ($prev['bot_protection'] ?? null),
        // قرار برق لحظة التوليد — تبويب الكاش يقرؤه ليقول الحقيقة عن كل دومين
        'barq'             => barq_public($summary['barq'] ?? ($prev['barq'] ?? null)),
        // الكاش لكل دومين كما وُلِّد آخر مرة — /api/cache/domains يعرضه في «applied»
        'host_cache'       => $summary['host_cache'] ?? ($prev['host_cache'] ?? null),
        'docroot_hosts'    => $summary['docroot_hosts'] ?? ($prev['docroot_hosts'] ?? 0),
        'docroots_skipped_count' => $summary['docroots_skipped_count'] ?? ($prev['docroots_skipped_count'] ?? 0),
        'docroots_skipped' => $summary['docroots_skipped'] ?? ($prev['docroots_skipped'] ?? []),
        'attack_protection' => $summary['attack_protection'] ?? ($prev['attack_protection'] ?? null),
        'cert_fingerprint' => $result === 'ok' ? ($summary['cert_fingerprint'] ?? '') : ($prev['cert_fingerprint'] ?? ''),
        'warnings'         => $summary['warnings'] ?? [],
    ];
    if (!is_dir(dirname($stateFile))) {
        mkdir(dirname($stateFile), 0700, true);
    }
    $tmp = $stateFile . '.tmp';
    file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    chmod($tmp, 0640);
    rename($tmp, $stateFile);
}

/**
 * بصمة **مدخلات** المولّد بلا توليد (php nginx_sync.php inputs): stat لكل ملف يقرؤه
 * generate()، وstat لكل شهادة/مفتاح يشير إليه httpd.conf، وصفوف current_config التي
 * تغيّر الإعداد (bot_* وbarq_host_*)، وإصدار Nginx وIPv6.
 *
 * يستعملها nginx_sync.sh cron ليتخطّى التوليد الكامل (تحليل httpd.conf وكل الشهادات)
 * كل 15 ثانية حين لم يتغيّر شيء. ما لا تراه البصمة (ظهور xmlrpc.php في جذر موقع،
 * تغيّر الذاكرة لإعدادات auto، ملفات /var/cpanel/userdata) يلتقطه توليد كامل إجباري
 * كل RAAD_NGINX_FULL_SYNC_SECS (افتراضي 300 ثانية)، وHooks cPanel تشغّل التوليد فورًا.
 */
function input_fingerprint(): string
{
    global $INSTALL_DIR, $HTTPD_CONF, $CPANEL_CFG, $MAINIP_FILE, $HOST_PEMS, $USERDATA, $METRICS_DB,
           $BOT_CONF, $BARQ_YAML, $BARQ_PREV_FILE, $EA4_PHP_CONF, $NGINX_VER, $HAS_IPV6, $HOST_CACHE_FILE;
    $st = static function (string $f): string {
        clearstatcache(true, $f);
        $s = @stat($f);
        return $f . '=' . ($s === false ? '-' : $s['mtime'] . '/' . $s['size'] . '/' . $s['ino']);
    };
    $parts = ['v2', $NGINX_VER, $HAS_IPV6 ? '6' : '4', (string) @filemtime(__FILE__)];
    $files = [$HTTPD_CONF, $CPANEL_CFG, $MAINIP_FILE, $USERDATA, $BOT_CONF, $BARQ_YAML, $BARQ_PREV_FILE,
              $EA4_PHP_CONF, "$INSTALL_DIR/config/webserver.json", "$INSTALL_DIR/config/webserver.schema.json",
              $HOST_CACHE_FILE];
    foreach (array_merge($files, $HOST_PEMS) as $f) {
        $parts[] = $st($f);
    }
    // AutoSSL قد يجدّد الشهادة في مكانها دون إعادة بناء httpd.conf: stat لكل مسار فيه
    $conf = (string) @file_get_contents($HTTPD_CONF);
    if (preg_match_all('/^\s*SSL(?:Certificate|CertificateKey|CACertificate)File\s+"?([^"\s]+)"?/mi', $conf, $m)) {
        $paths = array_unique($m[1]);
        sort($paths);
        foreach ($paths as $f) {
            $parts[] = $st($f);
        }
    }
    if (is_file($METRICS_DB) && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        try {
            $pdo = new PDO('sqlite:' . $METRICS_DB, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            $rows = $pdo->query("SELECT key, value FROM current_config WHERE key LIKE 'bot\_%' ESCAPE '\\'"
                . " OR key LIKE 'barq\_host\_%' ESCAPE '\\' ORDER BY key")->fetchAll(PDO::FETCH_NUM);
            $parts[] = json_encode($rows);
        } catch (Throwable $e) {
            $parts[] = 'db-error';
        }
    }
    return sha1(implode("\n", $parts));
}

/** بصمة الشهادات في آخر توليد ناجح — لمعرفة هل جدد AutoSSL شهادة يلزمها reload. */
function last_fingerprint(): void
{
    global $INSTALL_DIR;
    $prev = json_decode((string) @file_get_contents("$INSTALL_DIR/data/webserver_state.json"), true) ?: [];
    echo $prev['cert_fingerprint'] ?? '', "\n";
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    match ($argv[1] ?? '') {
        'generate'    => generate($argv),
        'state'       => write_state($argv),
        'fingerprint' => last_fingerprint(),
        'inputs'      => print(input_fingerprint() . "\n"),
        default       => fail('usage: nginx_sync.php generate <staging_dir> | state ... | fingerprint | inputs'),
    };
}
