<?php

declare(strict_types=1);

namespace Raad;

use Raad\Auth;
use Raad\ApiException;
use Raad\Controllers\SystemController;
use Raad\Controllers\StackController;
use Raad\Controllers\PhpController;
use Raad\Controllers\CacheController;
use Raad\Controllers\DomainCacheController;
use Raad\Controllers\MigrateController;
use Raad\Controllers\SecurityController;
use Raad\Controllers\MonitorController;
use Raad\Controllers\TuningController;
use Raad\Controllers\BotProtectionController;
use Raad\Controllers\MaintenanceController;
use Raad\Controllers\OptimizeController;
use Raad\Controllers\WebServerController;
use Raad\Controllers\StatusController;
use Raad\Controllers\PhpDiagnosticsController;
use Raad\Controllers\DbDiagnosticsController;
use Raad\Controllers\BarqController;
use Raad\Controllers\JobController;
use Throwable;

/**
 * Simple REST Router for Raad backend API.
 *
 * Every response follows the unified format:
 * { "success": bool, "data": mixed, "error": string|null, "timestamp": string }
 */
class Router
{
    /** @var array<string, array<string, callable>> method → path → handler */
    private array $routes = [];

    public function __construct()
    {
        $this->registerRoutes();
    }

    private function registerRoutes(): void
    {
        // ── Auth (M1 FIX: generateApiToken كانت موجودة بدون route) ─────────────
        // POST /api/auth/token — توليد API token جديد
        // B6 FIX: يجب أن يتطلب جلسة WHM فقط (REMOTE_USER=root) — أي Bearer
        //          قديم صالح لا يحق له توليد توكن جديد بدون إعادة مصادقة WHM
        $this->addRoute('POST', '/api/auth/token', function (): array {
            $remoteUser = $_SERVER['REMOTE_USER'] ?? $_ENV['REMOTE_USER'] ?? '';
            if ($remoteUser !== 'root') {
                throw new \RuntimeException('WHM session required to generate tokens (REMOTE_USER must be root).');
            }
            return ['token' => Auth::generateApiToken()];
        });
        // GET  /api/auth/status — التحقق من صلاحية الجلسة الحالية
        $this->addRoute('GET',  '/api/auth/status', function (): array {
            // B5 FIX: verifyApiToken(string $token) يتطلب معامل صريح
            // strict_types=1 → استدعاؤه بدون معامل يُحدث TypeError قاتلاً
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            $token = str_starts_with($authHeader, 'Bearer ')
                ? substr($authHeader, 7)
                : '';
            return [
                'authenticated' => Auth::verifyWhmSession(),
                'user'          => $_SERVER['REMOTE_USER'] ?? $_ENV['REMOTE_USER'] ?? 'unknown',
                'token_valid'   => Auth::verifyApiToken($token),
            ];
        });

        // ── Health (منفصل عن /api/system لأنه لا يتطلب DB) ─────────────────
        $this->addRoute('GET', '/api/health', function (): array {
            // B7 FIX: قراءة الإصدار من ملف VERSION (مصدر حقيقة واحد)
            // بدل القيمة الثابتة '1.1.0' التي تتعارض مع defaults.yaml
            $versionFile = dirname(__DIR__, 3) . '/VERSION';
            $version = is_file($versionFile)
                ? trim((string) file_get_contents($versionFile))
                : 'unknown';
            return ['status' => 'ok', 'version' => $version];
        });

        // لغة الواجهة: القراءة لزر التبديل، والحفظ في config/ui.json (الصفحة تُعاد تحميلها بعده)
        $this->addRoute('GET', '/api/ui/lang', static fn(array $r): array => [
            'lang' => \Raad\Services\Lang::current(),
            'supported' => \Raad\Services\Lang::SUPPORTED,
        ]);
        $this->addRoute('POST', '/api/ui/lang', static function (array $r): array {
            $lang = (string) ($r['_body']['lang'] ?? '');
            if (!isset(\Raad\Services\Lang::SUPPORTED[$lang])) {
                throw new \InvalidArgumentException('Unsupported language');
            }
            \Raad\Services\Lang::set($lang);
            return ['lang' => $lang];
        });

        // System
        $sys = new SystemController();
        $this->addRoute('GET',  '/api/system/profile', [$sys, 'profile']);
        $this->addRoute('GET',  '/api/system/status',  [$sys, 'status']);
        // جاهزية النشر العام: فحص التوافق (Engintron/ea-nginx/LiteSpeed)، مفتاح الأنماط التجريبية، والتحديثات
        $this->addRoute('GET',  '/api/system/compat',       [$sys, 'compat']);
        $this->addRoute('POST', '/api/system/experimental', [$sys, 'setExperimental']);
        $this->addRoute('GET',  '/api/system/update',       [$sys, 'updateCheck']);
        $this->addRoute('POST', '/api/system/update',       [$sys, 'updateAction']);

        // صفحة «الحالة والعمليات»: نظرة عامة + إعادة تشغيل الخدمات + أدوات تشخيص للقراءة فقط
        // (/api/system/status القديم يبقى لمن يستخدمه — الواجهة تستخدم overview)
        $status = new StatusController();
        $this->addRoute('GET',  '/api/status/overview', [$status, 'overview']);
        $this->addRoute('POST', '/api/status/service',  [$status, 'service']);
        $this->addRoute('POST', '/api/status/tool',     [$status, 'tool']);

        // Stack
        $stack = new StackController();
        $this->addRoute('POST', '/api/stack/install',  [$stack, 'install']);
        $this->addRoute('GET',  '/api/stack/status',     [$stack, 'status']);
        // إضافات Apache وPHP الأساسية (EasyApache 4): الناقص وسببه، ثم تثبيته أو التراجع
        $this->addRoute('GET',  '/api/stack/essentials', [$stack, 'essentials']);
        $this->addRoute('POST', '/api/stack/essentials', [$stack, 'essentialsAction']);

        // Web Server
        $php = new PhpController();
        $this->addRoute('GET',  '/api/webserver/pattern',  [$sys, 'currentPattern']);
        $this->addRoute('POST', '/api/webserver/pattern',  [$sys, 'applyPattern']);
        // AUDIT §5.2: HTTP/3 (QUIC) — خيار متقدم فوق النمط الحالي
        $this->addRoute('GET',  '/api/webserver/http3',    [$sys, 'getHttp3']);
        $this->addRoute('POST', '/api/webserver/http3',    [$sys, 'setHttp3']);
        // إعدادات Nginx أمام Apache (المخطط: config/webserver.schema.json)
        $ws = new WebServerController();
        $this->addRoute('GET',  '/api/webserver/settings',       [$ws, 'getSettings']);
        $this->addRoute('POST', '/api/webserver/settings',       [$ws, 'saveSettings']);
        $this->addRoute('POST', '/api/webserver/settings/reset', [$ws, 'resetSettings']);
        $this->addRoute('POST', '/api/webserver/purge-cache',    [$ws, 'purgeCache']);
        $this->addRoute('GET',  '/api/webserver/status',         [$ws, 'status']);

        // PHP
        $this->addRoute('POST', '/api/php/profile',        [$php, 'applyProfile']);
        $this->addRoute('GET',  '/api/php/versions',       [$php, 'versions']);
        // تشخيص PHP: أين تذهب الموارد لكل دومين (قراءة فقط) + تفعيل/إيقاف سجل البطء لدومين
        $phpDiag = new PhpDiagnosticsController();
        $this->addRoute('GET',  '/api/php/diagnostics',    [$phpDiag, 'diagnostics']);
        $this->addRoute('POST', '/api/php/slowlog',        [$phpDiag, 'slowlog']);
        // ضبط PHP-FPM لدومين واحد (max_children/max_requests/idle/pm…) — بوابة خطر ذاكرة/معالج
        $this->addRoute('GET',  '/api/php/pool/suggest',   [$phpDiag, 'poolSuggest']);
        $this->addRoute('POST', '/api/php/pool',           [$phpDiag, 'poolApply']);
        $this->addRoute('POST', '/api/php/opcache/measure', [$phpDiag, 'opcacheMeasure']);

        // قواعد البيانات: تشخيص MariaDB/MySQL + ضبط كل إعداد على حدة (بديل بروفايل tune_mysql)
        $dbDiag = new DbDiagnosticsController();
        $this->addRoute('GET',  '/api/db/diagnostics',   [$dbDiag, 'diagnostics']);
        $this->addRoute('GET',  '/api/db/suggest',       [$dbDiag, 'suggest']);
        $this->addRoute('POST', '/api/db/tune',          [$dbDiag, 'tune']);
        $this->addRoute('POST', '/api/db/slowlog',       [$dbDiag, 'slowlog']);
        $this->addRoute('POST', '/api/db/maintain',      [$dbDiag, 'maintain']);
        $this->addRoute('GET',  '/api/db/watch',         [$dbDiag, 'watch']);
        $this->addRoute('POST', '/api/db/watch',         [$dbDiag, 'setWatch']);

        // معالج «حسّن كل شيء»: فحص → خطة محفوظة 15 دقيقة → تنفيذ خطوة بمعرّفها فقط
        $opt = new OptimizeController();
        $this->addRoute('GET',  '/api/optimize/plan', [$opt, 'plan']);
        $this->addRoute('POST', '/api/optimize/step', [$opt, 'step']);

        // الصيانة: سجلات الوصول، SSL، طابور البريد، القرص، sysctl، قواعد Nginx الخاصة
        $maint = new MaintenanceController();
        $this->addRoute('GET',  '/api/maint/logs/sources', [$maint, 'logSources']);
        $this->addRoute('GET',  '/api/maint/logs',         [$maint, 'logs']);
        $this->addRoute('GET',  '/api/maint/ssl',          [$maint, 'ssl']);
        $this->addRoute('POST', '/api/maint/ssl/autossl',  [$maint, 'autossl']);
        $this->addRoute('GET',  '/api/maint/mail',         [$maint, 'mailQueue']);
        $this->addRoute('POST', '/api/maint/mail',         [$maint, 'mailAction']);
        $this->addRoute('GET',  '/api/maint/disk',         [$maint, 'disk']);
        $this->addRoute('POST', '/api/maint/disk',         [$maint, 'diskClean']);
        $this->addRoute('GET',  '/api/maint/sysctl',       [$maint, 'sysctl']);
        $this->addRoute('POST', '/api/maint/sysctl',       [$maint, 'sysctlAction']);
        $this->addRoute('GET',  '/api/maint/nginx-custom', [$maint, 'nginxCustom']);
        $this->addRoute('POST', '/api/maint/nginx-custom', [$maint, 'nginxCustomSave']);

        // Cache
        $cache = new CacheController();
        $this->addRoute('GET',  '/api/cache/level',        [$cache, 'getLevel']);
        $this->addRoute('POST', '/api/cache/level',        [$cache, 'setLevel']);
        $this->addRoute('POST', '/api/cache/flush',        [$cache, 'flush']);
        // AUDIT §5.1: Brotli + APCu — ضبط فعلي بدل وصف تسويقي فقط
        $this->addRoute('GET',  '/api/cache/advanced',     [$cache, 'getAdvanced']);
        $this->addRoute('POST', '/api/cache/brotli',       [$cache, 'setBrotli']);
        $this->addRoute('POST', '/api/cache/apcu',         [$cache, 'setApcu']);

        // الكاش لكل دومين: إعداد (بلا كاش / مدة خاصة)، مسح دومين أو رابط، وإضافة ووردبريس
        $dc = new DomainCacheController();
        $this->addRoute('GET',  '/api/cache/domains',   [$dc, 'list']);
        $this->addRoute('POST', '/api/cache/domains',   [$dc, 'set']);
        $this->addRoute('POST', '/api/cache/purge',     [$dc, 'purge']);
        $this->addRoute('POST', '/api/cache/wp-helper', [$dc, 'wpHelper']);

        // برق (Barq): كاش الصفحات بالوسوم — دومينًا دومينًا
        $barq = new BarqController();
        $this->addRoute('GET',  '/api/cache/barq',             [$barq, 'getStatus']);
        $this->addRoute('POST', '/api/cache/barq/host',        [$barq, 'toggleHost']);
        $this->addRoute('POST', '/api/cache/barq/install',     [$barq, 'install']);
        $this->addRoute('POST', '/api/cache/barq/kill-switch', [$barq, 'killSwitch']);
        $this->addRoute('POST', '/api/cache/barq/addon',       [$barq, 'addon']);

        // الانتقال من Engintron أو ea-nginx: خطة (قراءة فقط) ثم تنفيذ في الخلفية مع تراجع تلقائي
        $mig = new MigrateController();
        $this->addRoute('GET',  '/api/migrate/plan', [$mig, 'plan']);
        $this->addRoute('POST', '/api/migrate/run',  [$mig, 'run']);

        // Security
        $sec = new SecurityController();
        $this->addRoute('GET',  '/api/security/disable-functions', [$sec, 'getLevel']);
        $this->addRoute('POST', '/api/security/disable-functions', [$sec, 'applyLevel']);
        $this->addRoute('GET',  '/api/security/modsecurity',       [$sec, 'modsecStatus']);
        $this->addRoute('POST', '/api/security/modsecurity',       [$sec, 'applyModsec']);
        // فحص الأمان (قراءة فقط، كاش 15 دقيقة) — لا يُجري فحص التمويه إطلاقاً
        $this->addRoute('GET',  '/api/security/scan',              [$sec, 'scan']);
        // فحص التمويه وتسميم الخريطة: طلبات HTTP حيّة متعددة الهويات — إجراء صريح فقط
        $this->addRoute('POST', '/api/security/cloaking',          [$sec, 'cloaking']);
        // «الحماية الأساسية»: GET تقرير (لا يكتب شيئاً) · POST تطبيق (بوابة خطر + تأكيد)
        $this->addRoute('GET',  '/api/security/baseline',          [$sec, 'baselineReport']);
        $this->addRoute('POST', '/api/security/baseline',          [$sec, 'baselineApply']);

        // Monitor
        $mon = new MonitorController();
        $this->addRoute('GET', '/api/monitor/live',    [$mon, 'live']);
        $this->addRoute('GET', '/api/monitor/history', [$mon, 'history']);
        $this->addRoute('GET', '/api/monitor/changelog', [$mon, 'changelog']);

        // Tuning (Decision Engine)
        $tuning = new TuningController();
        $this->addRoute('GET',  '/api/tuning/recommendations',   [$tuning, 'list']);
        $this->addRoute('POST', '/api/tuning/apply/{id}',        [$tuning, 'apply']);
        // تجاهل توصية (status='dismissed') — منفصل عن rollback الذي يستعيد ملفات فعلياً
        $this->addRoute('POST', '/api/tuning/dismiss/{id}',      [$tuning, 'dismiss']);
        $this->addRoute('POST', '/api/rollback/{change_log_id}', [$tuning, 'rollback']);
        // AUDIT §5.2: واجهة toggle واضحة لـ Elastic FPM بدل الاعتماد فقط
        // على تطبيق توصية AI أو استدعاء API مباشر بدون تغذية راجعة في الواجهة
        $this->addRoute('GET',  '/api/tuning/elastic-fpm',       [$tuning, 'getElasticFpmStatus']);
        $this->addRoute('POST', '/api/tuning/elastic-fpm',       [$tuning, 'toggleElasticFpm']);

        // Bot Protection
        $bot = new BotProtectionController();
        $this->addRoute('GET',  '/api/security/bot-protection',      [$bot, 'getStatus']);
        $this->addRoute('POST', '/api/security/bot-protection',      [$bot, 'toggle']);
        $this->addRoute('POST', '/api/security/bot-protection/bulk', [$bot, 'bulkUpdate']);

        // Background Jobs (Live Console Streaming)
        $jobs = new JobController();
        $this->addRoute('GET', '/api/jobs',      [$jobs, 'index']);
        $this->addRoute('GET', '/api/jobs/{id}', [$jobs, 'show']);
    }

    private function addRoute(string $method, string $path, callable $handler): void
    {
        $this->routes[$method][$path] = $handler;
    }

    /**
     * Dispatch the current HTTP request.
     */
    public function dispatch(): void
    {
        // Always require auth
        Auth::requireAuth();

        $method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // ENGINTRON-STYLE FIX: عند التشغيل داخل WHM كإضافة مضمّنة (بدون منفذ
        // منفصل)، الطلبات كلها تمرّ عبر نفس index.php الواحد داخل مجلد cgi،
        // ويُمرَّر مسار الـ API عبر معامل استعلام raad_api بدل PATH الفعلي —
        // هذا أكثر ثباتاً من الاعتماد على PATH_INFO الذي لا يدعمه cpsrvd
        // بشكل مضمون. إن وُجد raad_api نستخدمه؛ وإلا نرجع للسلوك القديم
        // (REQUEST_URI) للحفاظ على توافق الوضع المستقل / الاختبارات.
        $uri = $_GET['raad_api'] ?? parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $uri = rtrim((string) $uri, '/') ?: '/';

        try {
            [$handler, $params] = $this->findRoute($method, $uri);

            if ($handler === null) {
                $this->sendResponse(false, null, "Route not found: {$method} {$uri}", 404);
                return;
            }

            // Parse JSON body for POST/PUT
            $body = [];
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                $raw = file_get_contents('php://input');
                if ($raw !== '' && $raw !== false) {
                    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                }
            }

            // Merge URL params and query string
            $request = array_merge($params, $_GET, ['_body' => $body]);

            $data = ($handler)($request);

            // نتيجة CommandRunner (أو أي controller) بـ success=false تعني فشل العملية
            // فعلياً — لا نغلّفها بـ success:true وإلا تعرض الواجهة "تم بنجاح" خطأً.
            if (is_array($data) && array_key_exists('success', $data) && $data['success'] === false) {
                $this->sendResponse(false, $data, self::failureMessage($data), 500);
                return;
            }

            $this->sendResponse(true, $data);
        } catch (ApiException $e) {
            $this->sendResponse(false, $e->data(), $e->getMessage(), $e->status());
        } catch (\InvalidArgumentException $e) {
            $this->sendResponse(false, null, $e->getMessage(), 422);
        } catch (\JsonException $e) {
            // B10 FIX: JSON غير صالح في body → 422 واضح بدل 500 عام
            $this->sendResponse(false, null, 'Invalid JSON body: ' . $e->getMessage(), 422);
        } catch (\PDOException $e) {
            // PDOException يرث RuntimeException — لا نسرّب تفاصيل SQL للواجهة
            error_log('[Raad] DB error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            $this->sendResponse(false, null, 'Database error', 500);
        } catch (\RuntimeException $e) {
            $this->sendResponse(false, null, $e->getMessage(), 500);
        } catch (Throwable $e) {
            // P6 FIX: لا تسريب تفاصيل داخلية — سجّل الخطأ فقط server-side
            error_log('[Raad] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            $this->sendResponse(false, null, 'Internal server error', 500);
        }
    }

    /**
     * Find matching route handler and extract URL parameters.
     *
     * @return array{0: callable|null, 1: array<string, string>}
     */
    private function findRoute(string $method, string $uri): array
    {
        if (!isset($this->routes[$method])) {
            return [null, []];
        }

        foreach ($this->routes[$method] as $pattern => $handler) {
            $params = [];
            $regex  = preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $pattern);
            $regex  = "@^{$regex}$@";

            if (preg_match($regex, $uri, $matches)) {
                foreach ($matches as $key => $val) {
                    if (!is_int($key)) {
                        $params[$key] = $val;
                    }
                }
                return [$handler, $params];
            }
        }

        return [null, []];
    }

    /**
     * رسالة خطأ مختصرة من نتيجة فاشلة: error صريح إن وُجد، وإلا آخر أسطر output.
     *
     * @param array<string, mixed> $data
     */
    private static function failureMessage(array $data): string
    {
        foreach (['error', 'message'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                return trim($data[$key]);
            }
        }

        $output = isset($data['output']) && is_string($data['output']) ? $data['output'] : '';
        $lines  = array_values(array_filter(
            array_map('trim', explode("\n", $output)),
            static fn (string $l): bool => $l !== ''
        ));

        if ($lines === []) {
            $code = isset($data['exit_code']) ? " (exit code {$data['exit_code']})" : '';
            return \Raad\Services\Lang::t('فشلت العملية{0}', $code);
        }

        $tail = implode("\n", array_slice($lines, -5));
        // قصّ بالبايت آمن هنا: sendResponse يستبدل أي UTF-8 مكسور (JSON_INVALID_UTF8_SUBSTITUTE)
        return strlen($tail) > 800 ? '…' . substr($tail, -800) : $tail;
    }

    /**
     * Send unified JSON response.
     *
     * @param mixed $data
     */
    private function sendResponse(
        bool $success,
        mixed $data = null,
        ?string $error = null,
        int $httpCode = 200
    ): void {
        http_response_code($httpCode);
        header('Content-Type: application/json');

        // نصوص عربية وُلِّدت خارج هذا الطلب (توصيات engine/ بـ Python، نتيجة فحص مخزَّنة
        // بالعربية، مخرجات المولّد) تُترجم هنا مرة واحدة للغة الواجهة. tr() لا يمس نصاً
        // بلا حروف عربية، ولا يعمل أصلاً في الوضع العربي.
        if (\Raad\Services\Lang::current() !== \Raad\Services\Lang::DEFAULT) {
            $data  = \Raad\Services\Lang::trDeep($data);
            $error = $error === null ? null : \Raad\Services\Lang::tr($error);
        }

        echo json_encode([
            'success'   => $success,
            'data'      => $data,
            'error'     => $error,
            'timestamp' => date('c'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
