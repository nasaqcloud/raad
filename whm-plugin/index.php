<?php

declare(strict_types=1);

/**
 * Raad — WHM Plugin Entry Point
 * Fully embedded inside WHM using standard WHM::header and WHM::footer.
 */

// ── Security: must be root ─────────────────────────────────────────────────
$remoteUser = $_ENV['REMOTE_USER'] ?? $_SERVER['REMOTE_USER'] ?? '';

if ($remoteUser !== 'root') {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error'   => 'Access denied. Root access required.',
    ], JSON_THROW_ON_ERROR);
    exit;
}

// ── الهوية ─────────────────────────────────────────────────────────────────
const RAAD_URL = 'https://nasaqcloud.com/raad/';

// ── مسار التثبيت ────────────────────────────────────────────────────────────
const RAAD_INSTALL_DIR  = '/opt/raad';
const RAAD_BACKEND_SRC  = RAAD_INSTALL_DIR . '/dashboard/backend/src';
define('RAAD_VERSION', trim((string) @file_get_contents(RAAD_INSTALL_DIR . '/VERSION')) ?: 'dev');

// ── الأصول الثابتة (ملف التصميم والخطوط) من /opt/raad/assets — قائمة بيضاء صارمة ──
// بعد فحص root أعلاه؛ لا مسارات نسبية ولا امتدادات أخرى (لا ../ ولا .php)
if (isset($_GET['raad_asset'])) {
    $asset = (string) $_GET['raad_asset'];
    $file  = RAAD_INSTALL_DIR . '/assets/' . $asset;
    if (!preg_match('~^(?:fonts/[a-z0-9-]+\.woff2|vendor/chart\.umd\.js|raad-ui\.css)$~D', $asset) || !is_file($file)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . match (pathinfo($asset, PATHINFO_EXTENSION)) {
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'text/javascript; charset=utf-8',
        default => 'font/woff2',
    });
    header('X-Content-Type-Options: nosniff');
    // الخطوط ثابتة الاسم والمحتوى؛ ملف التصميم يُطلب دائماً بـ v=<الإصدار-mtime>
    header('Cache-Control: private, max-age=31536000, immutable');
    header('Content-Length: ' . (string) filesize($file));
    readfile($file);
    exit;
}

// ── وضع الـ API: تفويض للـ Router ──────────────────────────────────────────
if (isset($_GET['raad_api'])) {
    spl_autoload_register(function (string $class): void {
        $prefix  = 'Raad\\';
        $baseDir = RAAD_BACKEND_SRC . '/';

        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $relative = substr($class, strlen($prefix));
        $file     = $baseDir . str_replace('\\', '/', $relative) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    });

    set_exception_handler(function (Throwable $e): void {
        // لا تسريب لرسائل الاستثناء الخام (مسارات/SQL) — تُسجَّل كاملة server-side
        // ويُعاد للواجهة رقم مرجعي قصير للبحث عنه في error_log
        $errorId = bin2hex(random_bytes(4));
        error_log("[Raad] [{$errorId}] Uncaught " . get_class($e) . ': ' . $e->getMessage()
            . "\n" . $e->getTraceAsString());
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'success'   => false,
            'data'      => null,
            'error'     => "Internal server error (ref: {$errorId})",
            'timestamp' => date('c'),
        ], JSON_UNESCAPED_UNICODE);
    });

    $router = new \Raad\Router();
    $router->dispatch();
    exit;
}

// ── وضع عرض الواجهة: داخل WHM Header & Footer ─────────────────────────────
// لغة الواجهة (i18n): من config/ui.json — العربية افتراضيًا. النص العربي هو المفتاح
// وlang/en.json يحمل الترجمة (tools/i18n.py يستخرج المفاتيح ويفحص اكتمالها).
require_once RAAD_BACKEND_SRC . '/Services/Lang.php';
$RAAD_LANG = \Raad\Services\Lang::current();
$RAAD_DIR  = \Raad\Services\Lang::dir($RAAD_LANG);

/** نص الهيكل الثابت مُترجَمًا ومُهرَّبًا لـ HTML */
function raad_t(string $s, mixed ...$args): string
{
    return htmlspecialchars(\Raad\Services\Lang::t($s, ...$args), ENT_QUOTES);
}

if (is_file('/usr/local/cpanel/php/WHM.php')) {
    require_once '/usr/local/cpanel/php/WHM.php';
    \WHM::header('Raad');
}
?>
<style>:root { --raad-direction: <?php echo $RAAD_DIR; ?>; }</style>
<?php
// ملف التصميم والخطوط محلية من /opt/raad/assets (لا Google Fonts) — v= يكسر كاش المتصفح بعد كل تحديث
$RAAD_CSS_V = rawurlencode(RAAD_VERSION . '-' . (int) @filemtime(RAAD_INSTALL_DIR . '/assets/raad-ui.css'));
?>
<link rel="preload" href="?raad_asset=fonts/<?php echo $RAAD_LANG === 'ar' ? 'plex-arabic' : 'inter'; ?>-500.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="?raad_asset=raad-ui.css&amp;v=<?php echo $RAAD_CSS_V; ?>">
<!-- Chart.js 4.4.0 من assets/vendor (مطابق لحزمة npm chart.js-4.4.0.tgz) لا من CDN: سيرفر أو متصفح
     لا يصل إلى الخارج كان يفقد صفحتي الأداء والمراقبة كاملتين، ومعهما سجل التغييرات والتراجع -->
<script src="?raad_asset=vendor/chart.umd.js&amp;v=4.4.0"></script>

<div id="raad-root" dir="<?php echo $RAAD_DIR; ?>" lang="<?php echo $RAAD_LANG; ?>" data-theme="light">
<script>
// الوضع (فاتح/داكن/تلقائي) قبل رسم أي عنصر — لا وميض. التلقائي يتبع إعداد نظام التشغيل.
(function () {
    var root = document.getElementById('raad-root'), pref = 'auto';
    try { pref = localStorage.getItem('raad-theme') || 'auto'; } catch (e) {}
    if (pref !== 'light' && pref !== 'dark') pref = 'auto';
    root.dataset.themePref = pref;
    root.dataset.theme = pref === 'auto'
        ? (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
        : pref;
})();
</script>
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <defs>
  <symbol id="i-bolt" viewBox="0 0 24 24"><path d="M13 2 4 14h7l-1 8 9-12h-7l1-8Z"/></symbol>
  <symbol id="i-gauge" viewBox="0 0 24 24"><path d="M12 14l4-4"/><path d="M3.3 19a10 10 0 1 1 17.4 0"/></symbol>
  <symbol id="i-chart" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="m7 14 4-4 4 4 5-6"/></symbol>
  <symbol id="i-pulse" viewBox="0 0 24 24"><path d="M3 12h4l3-8 4 16 3-8h4"/></symbol>
  <symbol id="i-globe" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18"/></symbol>
  <symbol id="i-layers" viewBox="0 0 24 24"><path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/></symbol>
  <symbol id="i-code" viewBox="0 0 24 24"><path d="m8 7-5 5 5 5"/><path d="m16 7 5 5-5 5"/></symbol>
  <symbol id="i-db" viewBox="0 0 24 24"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></symbol>
  <symbol id="i-spark" viewBox="0 0 24 24"><path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/></symbol>
  <symbol id="i-shield" viewBox="0 0 24 24"><path d="M12 3 4 6v6c0 5 3.4 8.4 8 9 4.6-.6 8-4 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/></symbol>
  <symbol id="i-bot" viewBox="0 0 24 24"><rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 4v4M9 14h.01M15 14h.01"/></symbol>
  <symbol id="i-box" viewBox="0 0 24 24"><path d="m21 8-9-5-9 5 9 5 9-5Z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/></symbol>
  <symbol id="i-cpu" viewBox="0 0 24 24"><rect x="5" y="5" width="14" height="14" rx="2"/><rect x="9" y="9" width="6" height="6"/><path d="M9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3"/></symbol>
  <symbol id="i-mem" viewBox="0 0 24 24"><rect x="3" y="7" width="18" height="10" rx="2"/><path d="M7 11v2M11 11v2M15 11v2M7 17v3M17 17v3"/></symbol>
  <symbol id="i-disk" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 14h18"/><path d="M7 17h.01"/></symbol>
  <symbol id="i-net" viewBox="0 0 24 24"><path d="M7 4v16M7 4 3 8M7 4l4 4"/><path d="M17 20V4M17 20l-4-4M17 20l4-4"/></symbol>
  <symbol id="i-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
  <symbol id="i-refresh" viewBox="0 0 24 24"><path d="M20 11a8 8 0 0 0-14.9-3.9L4 8.5"/><path d="M4 4v4.5h4.5"/><path d="M4 13a8 8 0 0 0 14.9 3.9l1.1-1.4"/><path d="M20 20v-4.5h-4.5"/></symbol>
  <symbol id="i-play" viewBox="0 0 24 24"><path d="m7 4 13 8-13 8V4Z"/></symbol>
  <symbol id="i-stop" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" rx="2"/></symbol>
  <symbol id="i-dots" viewBox="0 0 24 24"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></symbol>
  <symbol id="i-alert" viewBox="0 0 24 24"><path d="M12 3 2 20h20L12 3Z"/><path d="M12 10v4M12 17h.01"/></symbol>
  <symbol id="i-info" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></symbol>
  <symbol id="i-checkc" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></symbol>
  <symbol id="i-check" viewBox="0 0 24 24"><path d="m5 12 5 5L20 7"/></symbol>
  <symbol id="i-xc" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/></symbol>
  <symbol id="i-x" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></symbol>
  <symbol id="i-settings" viewBox="0 0 24 24"><path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/></symbol>
  <symbol id="i-lock" viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></symbol>
  <symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></symbol>
  <symbol id="i-file" viewBox="0 0 24 24"><path d="M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8l-5-5Z"/><path d="M14 3v5h5M9 13h6M9 17h6"/></symbol>
  <symbol id="i-download" viewBox="0 0 24 24"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></symbol>
  <symbol id="i-trash" viewBox="0 0 24 24"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></symbol>
  <symbol id="i-external" viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></symbol>
  <symbol id="i-server" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/></symbol>
  <symbol id="i-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></symbol>
  <symbol id="i-moon" viewBox="0 0 24 24"><path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5Z"/></symbol>
  <symbol id="i-monitor" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></symbol>
  <symbol id="i-lang" viewBox="0 0 24 24"><path d="M4 5h9M8.5 3v2M6 5c.8 3 3 5.5 6 7M11 5c-.8 3.5-3.5 6.5-7 8"/><path d="m13 21 4-9 4 9M14.5 18h5"/></symbol>
  <symbol id="i-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></symbol>
  <symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
  </defs>
</svg>
<?php
// القائمة الجانبية: مجموعات ثابتة (النصوص مُترجمة ومُهرّبة مسبقاً بـ raad_t) — data-view هو ما يقرأه navigateTo
$RAAD_NAV = [
    raad_t('نظرة عامة') => [['status', 'gauge', raad_t('الحالة')], ['optimize', 'play', raad_t('حسّن كل شيء')], ['dashboard', 'chart', raad_t('الأداء')], ['monitor', 'pulse', raad_t('المراقبة')]],
    raad_t('التسريع')   => [['webserver', 'globe', raad_t('الويب سيرفر')], ['cache', 'bolt', raad_t('الكاش')], ['php', 'code', 'PHP'],
                    ['db', 'db', raad_t('قواعد البيانات')], ['tuning', 'spark', raad_t('الضبط الذكي')]],
    raad_t('الحماية')   => [['security', 'shield', raad_t('الحماية')], ['bot-protection', 'bot', raad_t('حماية البوتات')]],
    raad_t('النظام')    => [['maint', 'settings', raad_t('الصيانة')], ['software', 'box', raad_t('البرامج والتحديثات')]],
];
$RAAD_ICON = static fn (string $n): string => '<svg class="ico" aria-hidden="true"><use href="#i-' . $n . '"/></svg>';
?>
<div class="raad-app">
    <aside class="raad-side" id="raad-side">
        <div class="raad-side-in">
            <a class="raad-brand" href="<?php echo RAAD_URL; ?>" target="_blank" rel="noopener">
                <span class="raad-logo"><?php echo $RAAD_ICON('bolt'); ?></span>
                <span>
                    <span class="raad-brand-name"><?php echo raad_t('رعد'); ?></span>
                    <span class="raad-brand-sub"><?php echo raad_t('تسريع سيرفرات cPanel'); ?></span>
                </span>
            </a>

            <nav id="raad-nav-items" aria-label="<?php echo raad_t('أقسام رعد'); ?>">
<?php foreach ($RAAD_NAV as $group => $items): ?>
                <div class="raad-nav-group">
                    <div class="raad-nav-label"><?php echo $group; ?></div>
<?php foreach ($items as [$view, $ico, $label]): ?>
                    <button type="button" class="raad-nav-btn<?php echo $view === 'status' ? ' active' : ''; ?>" data-view="<?php echo $view; ?>" data-group="<?php echo $group; ?>"><?php echo $RAAD_ICON($ico); ?><span><?php echo $label; ?></span></button>
<?php endforeach; ?>
                </div>
<?php endforeach; ?>
            </nav>

            <div class="raad-side-foot">
                <div class="raad-seg" id="raad-theme-seg" role="group" aria-label="<?php echo raad_t('المظهر'); ?>">
                    <button type="button" data-theme-pref="light" title="<?php echo raad_t('فاتح'); ?>"><?php echo $RAAD_ICON('sun'); ?></button>
                    <button type="button" data-theme-pref="dark" title="<?php echo raad_t('داكن'); ?>"><?php echo $RAAD_ICON('moon'); ?></button>
                    <button type="button" data-theme-pref="auto" title="<?php echo raad_t('حسب النظام'); ?>"><?php echo $RAAD_ICON('monitor'); ?></button>
                </div>
                <div class="raad-seg" role="group" aria-label="<?php echo raad_t('لغة الواجهة'); ?>">
<?php foreach (\Raad\Services\Lang::SUPPORTED as $code => $name): ?>
                    <button type="button" class="raad-lang-btn<?php echo $code === $RAAD_LANG ? ' on' : ''; ?>" data-lang="<?php echo $code; ?>" lang="<?php echo $code; ?>"><?php echo htmlspecialchars($name, ENT_QUOTES); ?></button>
<?php endforeach; ?>
                </div>
                <div class="raad-nav-by"><span class="mono raad-nav-ver">v<?php echo htmlspecialchars(RAAD_VERSION, ENT_QUOTES); ?></span> · <a href="https://nasaqcloud.com" target="_blank" rel="noopener"><?php echo raad_t('من نسق · Nasaq'); ?></a></div>
            </div>
        </div>
    </aside>
    <div class="raad-scrim" id="raad-scrim"></div>

    <main class="raad-main">
        <header class="raad-topbar">
            <button type="button" class="btn btn-quiet btn-icon raad-menu-btn" id="raad-menu-btn" aria-label="<?php echo raad_t('القائمة'); ?>"><?php echo $RAAD_ICON('menu'); ?></button>
            <div class="raad-crumbs"><span id="raad-crumb-group"><?php echo raad_t('نظرة عامة'); ?></span><span class="sep">/</span><b id="raad-crumb-view"><?php echo raad_t('الحالة'); ?></b></div>
            <div class="raad-topbar-end">
                <span class="server-time" id="server-time"></span>
                <span id="global-status" class="status-badge status-ok"><span class="dot"></span><?php echo raad_t('جاهز'); ?></span>
            </div>
        </header>

        <!-- Views Container -->
        <div class="views-wrapper" id="views-wrapper">
            <div class="view active" id="view-status" data-view="status"></div>
            <div class="view" id="view-webserver" data-view="webserver"></div>
            <div class="view" id="view-cache" data-view="cache"></div>
            <div class="view" id="view-php" data-view="php"></div>
            <div class="view" id="view-db" data-view="db"></div>
            <div class="view" id="view-security" data-view="security"></div>
            <div class="view" id="view-bot-protection" data-view="bot-protection"></div>
            <div class="view" id="view-dashboard" data-view="dashboard"></div>
            <div class="view" id="view-monitor" data-view="monitor"></div>
            <div class="view" id="view-tuning" data-view="tuning"></div>
            <div class="view" id="view-maint" data-view="maint"></div>
            <div class="view" id="view-optimize" data-view="optimize"></div>
            <div class="view" id="view-software" data-view="software"></div>
        </div>

        <!-- ── الهوية: رعد أداة مجانية من نسق ── -->
        <footer class="raad-footer">
            <span><strong><?php echo raad_t('رعد Raad'); ?></strong> <?php echo raad_t('— أداة مجانية لتسريع سيرفرات cPanel من'); ?>
                <a href="https://nasaqcloud.com" target="_blank" rel="noopener"><?php echo raad_t('نسق Nasaq'); ?></a></span>
            <span class="raad-footer-links">
                <a href="<?php echo RAAD_URL; ?>" target="_blank" rel="noopener"><?php echo raad_t('صفحة رعد'); ?></a>
                <a href="https://nasaqcloud.com/elmimar-cache/" target="_blank" rel="noopener"><?php echo raad_t('كاش نسق لووردبريس'); ?></a>
            </span>
        </footer>
    </main>
</div>

    <!-- Toast Notifications -->
    <div class="toast-container" id="toast-container"></div>

    <!-- Confirm Dialog -->
    <div class="modal-overlay" id="confirm-overlay" style="display:none">
        <div class="modal-box" id="confirm-box">
            <h3 class="modal-title" id="confirm-title"><?php echo raad_t('تأكيد العملية'); ?></h3>
            <p class="modal-body" id="confirm-body"></p>
            <div class="modal-actions">
                <button class="btn btn-ghost" id="confirm-cancel"><?php echo raad_t('إلغاء'); ?></button>
                <button class="btn btn-danger" id="confirm-ok"><?php echo raad_t('تأكيد'); ?></button>
            </div>
        </div>
    </div>
</div>

<script>
window.RAAD_LANG = <?php echo json_encode($RAAD_LANG); ?>;
window.RAAD_I18N = <?php echo json_encode(\Raad\Services\Lang::dict($RAAD_LANG), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}'; ?>;
window.RAAD_LANGS = <?php echo json_encode(\Raad\Services\Lang::SUPPORTED, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
</script>
<script>

(function() {
    'use strict';

    // ── i18n: نسخة مطابقة لـ dashboard/frontend/js/i18n.js (الوحدات تُنسخ هنا بلا import) ──
    const RAAD_LANG = window.RAAD_LANG || 'ar';
    const RAAD_LOCALE = RAAD_LANG === 'ar' ? 'ar' : 'en-US';
    const RAAD_DICT = window.RAAD_I18N || {};
    function t(s, ...args) {
        let out = (RAAD_LANG !== 'ar' && RAAD_DICT[s]) || s;
        if (args.length) {
            out = out.replace(/\{(\d+)\}/g, (m, i) => (i < args.length ? String(args[i] ?? '') : m));
        }
        return out;
    }
    window.t = t;

    // أيقونة من الـ sprite في الهيكل (نسخة مطابقة لـ dashboard/frontend/js/icons.js)
    function icon(name, cls = '') {
        return `<svg class="ico${cls ? ' ' + cls : ''}" aria-hidden="true"><use href="#i-${name}"/></svg>`;
    }
    window.icon = icon;

    // أزرار اللغة: تحفظ الاختيار في config/ui.json ثم تعيد تحميل الصفحة باللغة الجديدة
    document.addEventListener('click', async (ev) => {
        const btn = ev.target.closest && ev.target.closest('.raad-lang-btn');
        if (!btn || btn.dataset.lang === RAAD_LANG) return;
        btn.disabled = true;
        try {
            await apiFetch('POST', '/api/ui/lang', { lang: btn.dataset.lang });
            window.location.reload();
        } catch (err) {
            btn.disabled = false;
            if (typeof showToast === 'function') showToast(t('تعذّر تغيير اللغة: {0}', err.message), 'error');
        }
    });

    // المظهر: فاتح/داكن/حسب النظام — تفضيل لكل متصفح (localStorage). يُطلق raad:theme
    // لتعيد الرسوم البيانية قراءة ألوانها من الرموز.
    const RAAD_ROOT = document.getElementById('raad-root');
    const darkQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    function applyTheme(pref) {
        const theme = pref === 'auto' ? (darkQuery && darkQuery.matches ? 'dark' : 'light') : pref;
        RAAD_ROOT.dataset.themePref = pref;
        const changed = RAAD_ROOT.dataset.theme !== theme;
        RAAD_ROOT.dataset.theme = theme;
        document.querySelectorAll('#raad-theme-seg [data-theme-pref]').forEach(b =>
            b.classList.toggle('on', b.dataset.themePref === pref));
        if (changed) document.dispatchEvent(new CustomEvent('raad:theme', { detail: { theme } }));
    }
    document.addEventListener('click', (ev) => {
        const btn = ev.target.closest && ev.target.closest('#raad-theme-seg [data-theme-pref]');
        if (!btn) return;
        try { localStorage.setItem('raad-theme', btn.dataset.themePref); } catch (_) {}
        applyTheme(btn.dataset.themePref);
    });
    if (darkQuery && darkQuery.addEventListener) {
        darkQuery.addEventListener('change', () => {
            if (RAAD_ROOT.dataset.themePref === 'auto') applyTheme('auto');
        });
    }
    applyTheme(RAAD_ROOT.dataset.themePref || 'auto');

    // لون من رموز التصميم وألوان الرسوم البيانية (نسخة مطابقة لـ dashboard/frontend/js/icons.js)
    function cssVar(name) {
        return getComputedStyle(RAAD_ROOT).getPropertyValue(name).trim();
    }
    window.cssVar = cssVar;
    function chartColors() {
        const c = {
            grid:   cssVar('--chart-grid'),
            text:   cssVar('--text-muted'),
            accent: cssVar('--accent'),
            info:   cssVar('--info'),
            ok:     cssVar('--success'),
            warn:   cssVar('--warning'),
            font:   "'Raad Sans', system-ui, sans-serif",
        };
        if (window.Chart) {
            Chart.defaults.color = c.text;
            Chart.defaults.font.family = c.font;
            Chart.defaults.borderColor = c.grid;
        }
        return c;
    }
    window.chartColors = chartColors;

    // القائمة الجانبية على الشاشات الضيقة
    document.addEventListener('click', (ev) => {
        if (ev.target.closest && ev.target.closest('#raad-menu-btn')) {
            RAAD_ROOT.classList.toggle('raad-nav-open');
        } else if (ev.target.id === 'raad-scrim') {
            RAAD_ROOT.classList.remove('raad-nav-open');
        }
    });

    /**
     * تهريب HTML قبل حقن أي نص قادم من الـ API داخل innerHTML.
     * كانت تُستدعى ~20 مرة في هذه الصفحة دون تعريف (معرَّفة فقط في dashboard/frontend/js/app.js)
     * → ReferenceError يكسر سجل التغييرات والتوصيات.
     */
    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;',
        }[ch]));
    }
    window.escapeHtml = escapeHtml;

    // ── API Layer ──
    const API_BASE = window.location.pathname;

    async function apiFetch(method, endpoint, body = null) {
        const [path, qs] = endpoint.split('?');
        const params = new URLSearchParams(qs || '');
        params.set('raad_api', path);

        const opts = {
            method,
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        };
        if (body) opts.body = JSON.stringify(body);

        const res = await fetch(`${API_BASE}?${params.toString()}`, opts);
        let data;
        try {
            data = await res.json();
        } catch (_) {
            throw new Error(t('استجابة غير صالحة من الخادم (HTTP {0})', res.status));
        }

        // أي success=false (حتى بدون error) = فشل — كان يُعامَل كنجاح إن غاب error
        if (!data || data.success !== true) {
            const err = new Error(data?.error || t('فشلت العملية (HTTP {0})', res.status));
            // بيانات الفشل (مثل output الكامل لإعادة تشغيل خدمة) لمن يحتاج عرضها
            err.data = data?.data ?? null;
            throw err;
        }
        return data.data;
    }

    window.API = {
        getSystemProfile:   () => apiFetch('GET', '/api/system/profile'),
        getSystemStatus:    () => apiFetch('GET', '/api/system/status'),
        // صفحة الحالة والعمليات
        getStatusOverview:  () => apiFetch('GET',  '/api/status/overview'),
        serviceAction:      (service, action) => apiFetch('POST', '/api/status/service', { service, action }),
        runStatusTool:      (tool) => apiFetch('POST', '/api/status/tool', { tool }),
        installStack:       (components, opts = {}) => apiFetch('POST', '/api/stack/install', { components, ...opts }),
        getWebserverPattern: () => apiFetch('GET',  '/api/webserver/pattern'),
        setWebserverPattern: (pattern, opts = {}) => apiFetch('POST', '/api/webserver/pattern', { pattern, ...opts }),
        getHttp3:           () => apiFetch('GET',  '/api/webserver/http3'),
        setHttp3:           (enabled) => apiFetch('POST', '/api/webserver/http3', { enabled }),
        // إعدادات Nginx أمام Apache (تُبنى من config/webserver.schema.json)
        getWebserverSettings:   () => apiFetch('GET',  '/api/webserver/settings'),
        saveWebserverSettings:  (values) => apiFetch('POST', '/api/webserver/settings', { values }),
        resetWebserverSettings: () => apiFetch('POST', '/api/webserver/settings/reset'),
        purgeNginxCache:        () => apiFetch('POST', '/api/webserver/purge-cache'),
        getWebserverStatus:     () => apiFetch('GET',  '/api/webserver/status'),
        applyPhpProfile:    (profile, php_version) => apiFetch('POST', '/api/php/profile', { profile, php_version }),
        getPhpVersions:     () => apiFetch('GET', '/api/php/versions'),
        // تشخيص PHP: refresh=true يتجاوز كاش الـ 30 ثانية (يأخذ عيّنة معالج جديدة)
        getPhpDiagnostics:  (refresh = false) => apiFetch('GET', `/api/php/diagnostics${refresh ? '?refresh=1' : ''}`),
        setPhpSlowlog:      (domain, action, seconds) => apiFetch('POST', '/api/php/slowlog',
            action === 'on' ? { domain, action, seconds } : { domain, action }),
        // ضبط PHP-FPM لدومين: القيم المقترحة + التطبيق ({domain, settings} | {domain, reset:true} [, confirm_risk])
        getPhpPoolSuggest:  (domain) => apiFetch('GET', `/api/php/pool/suggest?domain=${encodeURIComponent(domain)}`),
        applyPhpPool:       (body) => apiFetch('POST', '/api/php/pool', body),
        // قياس OPcache الحقيقي لإصدار PHP (أو كل الإصدارات ذات الـ pools) — إجراء صريح من المستخدم
        measureOpcache:     (version) => apiFetch('POST', '/api/php/opcache/measure', version ? { version } : {}),
        // قواعد البيانات: تشخيص MariaDB/MySQL + ضبط كل إعداد على حدة
        getDbDiagnostics:   (refresh = false) => apiFetch('GET', `/api/db/diagnostics${refresh ? '?refresh=1' : ''}`),
        getDbSuggest:       () => apiFetch('GET', '/api/db/suggest'),
        dbMaintain:         (body) => apiFetch('POST', '/api/db/maintain', body),
        getDbWatch:         () => apiFetch('GET', '/api/db/watch'),
        setDbWatch:         (body) => apiFetch('POST', '/api/db/watch', body),
        applyDbTune:        (body) => apiFetch('POST', '/api/db/tune', body),
        setDbSlowlog:       (action, seconds) => apiFetch('POST', '/api/db/slowlog',
            action === 'on' ? { action, seconds } : { action }),
        // فحص الأمان: قراءة فقط (كاش 15 دقيقة) — لا يُجري فحص التمويه أبداً
        getSecurityScan:    (refresh = false) => apiFetch('GET', `/api/security/scan${refresh ? '?refresh=1' : ''}`),
        // فحص التمويه الحيّ — إجراء صريح من زر «فحص التمويه الآن» فقط
        runCloakingScan:    (domain) => apiFetch('POST', '/api/security/cloaking', domain ? { domain } : {}),
        // «الحماية الأساسية»: تقرير لا يكتب شيئاً ثم تطبيق ببوابة خطر
        getSecurityBaseline: (level, items) => apiFetch('GET', '/api/security/baseline'
            + (level ? `?level=${encodeURIComponent(level)}` : '')
            + (items && items.length ? `${level ? '&' : '?'}items=${encodeURIComponent(items.join(','))}` : '')),
        applySecurityBaseline: (body) => apiFetch('POST', '/api/security/baseline', body),
        // برق (Barq): كاش الصفحات بالوسوم — حالة المحرك + مفتاح لكل دومين + مفتاح الطوارئ
        getBarq:            () => apiFetch('GET',  '/api/cache/barq'),
        setBarqHost:        (domain, enabled) => apiFetch('POST', '/api/cache/barq/host', { domain, enabled }),
        installBarq:        (opts = {}) => apiFetch('POST', '/api/cache/barq/install', opts),
        setBarqKillSwitch:  (enabled) => apiFetch('POST', '/api/cache/barq/kill-switch', { enabled }),
        // جاهزية النشر العام: فحص التوافق، مفتاح الأنماط التجريبية، التحقق من التحديثات
        getCompat:          () => apiFetch('GET',  '/api/system/compat'),
        setExperimental:    (enabled) => apiFetch('POST', '/api/system/experimental', { enabled }),
        selfUpdate:         (action) => apiFetch('POST', '/api/system/update', { action, async: true }),
        // البرامج: المثبَّت وإصداره + إضافات Apache وPHP الأساسية
        getStackStatus:     () => apiFetch('GET', '/api/stack/status'),
        getEssentials:      (profile, items = []) => apiFetch('GET', `/api/stack/essentials?profile=${encodeURIComponent(profile)}${items.length ? `&items=${encodeURIComponent(items.join(','))}` : ''}`),
        essentialsAction:   (body) => apiFetch('POST', '/api/stack/essentials', { ...body, async: true }),
        getUpdateInfo:      (refresh = false) => apiFetch('GET', `/api/system/update${refresh ? '?refresh=1' : ''}`),
        // الصيانة: SSL، تحليل سجلات الوصول، طابور البريد، القرص، sysctl، قواعد Nginx الخاصة
        getMaintLogSources: () => apiFetch('GET', '/api/maint/logs/sources'),
        getMaintLogs:       (source) => apiFetch('GET', `/api/maint/logs?source=${encodeURIComponent(source)}`),
        getMaintSsl:        () => apiFetch('GET',  '/api/maint/ssl'),
        maintAutoSsl:       (body = {}) => apiFetch('POST', '/api/maint/ssl/autossl', body),
        getMaintMail:       () => apiFetch('GET',  '/api/maint/mail'),
        maintMailAction:    (body) => apiFetch('POST', '/api/maint/mail', body),
        getMaintDisk:       () => apiFetch('GET',  '/api/maint/disk'),
        maintDiskClean:     (body) => apiFetch('POST', '/api/maint/disk', body),
        getMaintSysctl:     () => apiFetch('GET',  '/api/maint/sysctl'),
        maintSysctl:        (body) => apiFetch('POST', '/api/maint/sysctl', body),
        getMaintNginx:      (file) => apiFetch('GET', `/api/maint/nginx-custom?file=${encodeURIComponent(file)}`),
        saveMaintNginx:     (body) => apiFetch('POST', '/api/maint/nginx-custom', body),
        // معالج «حسّن كل شيء»: فحص (قراءة فقط) ثم تنفيذ خطوة بمعرّفها
        getOptimizePlan:    (refresh = false) => apiFetch('GET', `/api/optimize/plan${refresh ? '?refresh=1' : ''}`),
        optimizeStep:       (body) => apiFetch('POST', '/api/optimize/step', body),
        // الكاش لكل دومين، المسح لدومين أو رابط، إضافة ووردبريس، والانتقال من Engintron/ea-nginx
        getDomainCache:     () => apiFetch('GET',  '/api/cache/domains'),
        setDomainCache:     (body) => apiFetch('POST', '/api/cache/domains', body),
        purgeCache:         (body) => apiFetch('POST', '/api/cache/purge', body),
        wpHelper:           (body) => apiFetch('POST', '/api/cache/wp-helper', body),
        getMigratePlan:     () => apiFetch('GET',  '/api/migrate/plan'),
        runMigrate:         (body) => apiFetch('POST', '/api/migrate/run', body),
        barqAddon:          (action) => apiFetch('POST', '/api/cache/barq/addon', { action, async: true }),
        getCacheLevel:      () => apiFetch('GET',  '/api/cache/level'),
        setCacheLevel:      (level, opts = {}) => apiFetch('POST', '/api/cache/level', { level, ...opts }),
        flushCache:         (warm = false) => apiFetch('POST', '/api/cache/flush', { warm }),
        getAdvancedCache:   () => apiFetch('GET',  '/api/cache/advanced'),
        setBrotli:          (enabled) => apiFetch('POST', '/api/cache/brotli', { enabled }),
        applyApcu:          (shm_size) => apiFetch('POST', '/api/cache/apcu', { shm_size }),
        getDisableFunctions: () => apiFetch('GET',  '/api/security/disable-functions'),
        applyDisableFunctions: (level) => apiFetch('POST', '/api/security/disable-functions', { level }),
        getModsecStatus:    () => apiFetch('GET',  '/api/security/modsecurity'),
        // mode: 'on' | 'learning' | 'off' — الـ backend يتوقع {mode} وليس {enabled}
        setModsecStatus:    (mode) => apiFetch('POST', '/api/security/modsecurity', { mode }),
        getFail2banStatus:  () => apiFetch('GET',  '/api/security/fail2ban'),
        unbanIp:            (ip) => apiFetch('POST', '/api/security/fail2ban/unban', { ip }),
        getLiveMetrics:     () => apiFetch('GET', '/api/monitor/live'),
        getHistory:         (range = '24h') => apiFetch('GET', `/api/monitor/history?range=${range}`),
        getChangeLog:       () => apiFetch('GET', '/api/monitor/changelog'),
        getRecommendations: () => apiFetch('GET',  '/api/tuning/recommendations'),
        applyRecommendation: (id) => apiFetch('POST', `/api/tuning/apply/${id}`),
        dismissRecommendation: (id) => apiFetch('POST', `/api/tuning/dismiss/${id}`),
        rollback:           (id) => apiFetch('POST', `/api/rollback/${id}`),
        getElasticFpmStatus: () => apiFetch('GET',  '/api/tuning/elastic-fpm'),
        setElasticFpm:      (enabled) => apiFetch('POST', '/api/tuning/elastic-fpm', { enabled }),
        getBotProtection:   () => apiFetch('GET',  '/api/security/bot-protection'),
        toggleBotCategory:  (category, enabled) => apiFetch('POST', '/api/security/bot-protection', { category, enabled }),
        bulkBotProtection:  (categories) => apiFetch('POST', '/api/security/bot-protection/bulk', { categories }),
        getJobs:            () => apiFetch('GET', '/api/jobs'),
        getJob:             (id, offset = 0) => apiFetch('GET', `/api/jobs/${encodeURIComponent(id)}?offset=${encodeURIComponent(offset)}`),
        request:            (method, endpoint, body) => apiFetch(method, endpoint, body),
    };
    const API = window.API;

    // ── Live Console Drawer & Async Job Streamer ──
    function formatElapsed(seconds) {
        const s = Math.max(0, Math.floor(seconds || 0));
        const m = String(Math.floor(s / 60)).padStart(2, '0');
        const r = String(s % 60).padStart(2, '0');
        return `${m}:${r}`;
    }

    function ensureLiveConsole() {
        let root = document.getElementById('raad-console-drawer');
        if (root) return root;

        root = document.createElement('section');
        root.id = 'raad-console-drawer';
        root.className = 'raad-console';
        root.setAttribute('aria-live', 'polite');

        const header = document.createElement('div');
        header.className = 'raad-console-header';

        const titleWrap = document.createElement('div');
        titleWrap.className = 'raad-console-title-wrap';
        const badge = document.createElement('span');
        badge.className = 'raad-console-status';
        badge.id = 'raad-console-status';
        badge.textContent = t('جاهز');
        const titleEl = document.createElement('span');
        titleEl.className = 'raad-console-title';
        titleEl.id = 'raad-console-title';
        const timerEl = document.createElement('span');
        timerEl.className = 'raad-console-timer';
        timerEl.id = 'raad-console-timer';
        timerEl.textContent = '00:00';
        titleWrap.append(badge, titleEl, timerEl);

        const actions = document.createElement('div');
        actions.className = 'raad-console-actions';
        const copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.textContent = t('نسخ السجل');
        copyBtn.addEventListener('click', () => {
            const pre = document.getElementById('raad-console-log');
            if (pre && navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(pre.textContent || '').catch(() => {});
            }
        });
        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.id = 'raad-console-toggle';
        toggleBtn.textContent = t('تصغير');
        toggleBtn.addEventListener('click', () => {
            const min = root.classList.toggle('minimized');
            toggleBtn.textContent = min ? t('توسيع') : t('تصغير');
        });
        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.textContent = '✕';
        closeBtn.title = t('إغلاق السجل');
        closeBtn.addEventListener('click', () => {
            root.classList.remove('open');
        });
        actions.append(copyBtn, toggleBtn, closeBtn);
        header.append(titleWrap, actions);

        const body = document.createElement('div');
        body.className = 'raad-console-body';
        body.id = 'raad-console-body';
        const pre = document.createElement('pre');
        pre.className = 'raad-console-log';
        pre.id = 'raad-console-log';
        body.appendChild(pre);

        root.append(header, body);
        (document.getElementById('raad-root') || document.body).appendChild(root);
        return root;
    }

    async function runLiveJob({ title, outputEl = null, fallbackText = t('تم التنفيذ بنجاح'), pollMs = 700, maxPollErrors = 12, start: optStart } = {}, startFn = null) {
        const starter = typeof startFn === 'function' ? startFn : optStart;
        if (typeof starter !== 'function') {
            throw new Error('runLiveJob requires a start function');
        }
        const drawer = ensureLiveConsole();
        const statusEl = document.getElementById('raad-console-status');
        const titleEl  = document.getElementById('raad-console-title');
        const timerEl  = document.getElementById('raad-console-timer');
        const bodyEl   = document.getElementById('raad-console-body');
        const logEl    = document.getElementById('raad-console-log');
        const toggleEl = document.getElementById('raad-console-toggle');

        drawer.classList.remove('state-completed', 'state-failed', 'minimized');
        drawer.classList.add('open');
        if (toggleEl) toggleEl.textContent = t('تصغير');

        titleEl.textContent = title || t('سجل العملية المباشر');
        statusEl.textContent = t('جارٍ البدء...');
        timerEl.textContent = '00:00';
        logEl.textContent = `⏳ ${title || t('بدء التنفيذ')}...\n`;
        if (outputEl) outputEl.textContent = logEl.textContent;

        const startedAtMs = Date.now();
        const timerHandle = setInterval(() => {
            timerEl.textContent = formatElapsed((Date.now() - startedAtMs) / 1000);
        }, 500);

        try {
            const initRes = await starter();
            if (!initRes?.async || !initRes?.job?.id) {
                const text = initRes?.output || fallbackText;
                drawer.classList.add('state-completed');
                statusEl.textContent = t('اكتمل');
                logEl.textContent = text;
                if (outputEl) outputEl.textContent = text;
                return initRes;
            }

            const jobId = initRes.job.id;
            statusEl.textContent = t('قيد التنفيذ (بث مباشر)...');
            let offset = 0;
            let fullOutput = '';
            let transientErrors = 0;

            while (true) {
                let snap;
                try {
                    snap = await API.getJob(jobId, offset);
                    transientErrors = 0;
                } catch (pollErr) {
                    transientErrors += 1;
                    if (transientErrors > maxPollErrors) {
                        throw pollErr;
                    }
                    await new Promise(r => setTimeout(r, pollMs));
                    continue;
                }

                if (typeof snap?.offset === 'number') {
                    offset = snap.offset;
                }
                if (snap?.output) {
                    const nearBottom = (bodyEl.scrollHeight - bodyEl.scrollTop - bodyEl.clientHeight) < 48;
                    if (fullOutput === '') {
                        logEl.textContent = snap.output;
                    } else {
                        logEl.textContent += snap.output;
                    }
                    fullOutput += snap.output;
                    if (outputEl) outputEl.textContent = fullOutput;
                    if (nearBottom) bodyEl.scrollTop = bodyEl.scrollHeight;
                }
                if (snap?.job?.duration_s != null) {
                    timerEl.textContent = formatElapsed(snap.job.duration_s);
                }

                if (snap?.finished) {
                    if (snap.job_success) {
                        drawer.classList.add('state-completed');
                        statusEl.textContent = t('اكتمل ({0})', formatElapsed(snap.job?.duration_s));
                        if (!fullOutput) {
                            logEl.textContent = fallbackText;
                            fullOutput = fallbackText;
                            if (outputEl) outputEl.textContent = fullOutput;
                        }
                        return { success: true, output: fullOutput, job: snap.job };
                    }

                    drawer.classList.add('state-failed');
                    const code = snap?.job?.exit_code ?? '?';
                    statusEl.textContent = t('فشل (رمز {0})', code);
                    const errLines = fullOutput.trim().split('\n').filter(Boolean);
                    const tailMsg  = errLines.length ? errLines.slice(-4).join(' | ') : t('فشلت العملية (exit code {0})', code);
                    const err = new Error(tailMsg);
                    err.jobResult = snap;
                    throw err;
                }

                await new Promise(r => setTimeout(r, pollMs));
            }
        } catch (err) {
            if (!drawer.classList.contains('state-failed')) {
                drawer.classList.add('state-failed');
                statusEl.textContent = t('فشل');
                logEl.textContent += `\n❌ ${err.message}\n`;
                if (outputEl) outputEl.textContent = logEl.textContent;
            }
            throw err;
        } finally {
            clearInterval(timerHandle);
        }
    }
    window.runLiveJob = runLiveJob;

    // ── Toast & Confirm ──
    function showToast(msg, type = 'info', duration = 4000) {
        const container = document.getElementById('toast-container');
        if (!container) return;
        const toast = document.createElement('div');
        toast.className = `toast ${type}`;
        // أيقونة ثابتة + نص عبر textContent (الرسائل قد تحوي err.message من الخادم)
        const ico = { success: 'checkc', error: 'xc', warn: 'alert', warning: 'alert' }[type] || 'info';
        toast.innerHTML = icon(ico);
        const text = document.createElement('span');
        text.textContent = String(msg ?? '');
        toast.appendChild(text);
        container.appendChild(toast);
        setTimeout(() => toast.classList.add('show'), 10);
        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => toast.remove(), 300);
        }, duration);
    }
    window.showToast = showToast;

    function showConfirm(title, message, { safe = false } = {}) {
        return new Promise(resolve => {
            const overlay = document.getElementById('confirm-overlay');
            const tEl     = document.getElementById('confirm-title');
            const bEl     = document.getElementById('confirm-body');
            const okBtn   = document.getElementById('confirm-ok');
            const cancelBtn = document.getElementById('confirm-cancel');

            tEl.textContent = title;
            bEl.textContent = message;
            okBtn.classList.toggle('btn-danger', !safe);
            okBtn.classList.toggle('btn-primary', safe);
            overlay.style.display = 'flex';

            const clean = (val) => {
                overlay.style.display = 'none';
                okBtn.onclick = null;
                cancelBtn.onclick = null;
                resolve(val);
            };
            okBtn.onclick = () => clean(true);
            cancelBtn.onclick = () => clean(false);
        });
    }
    window.showConfirm = showConfirm;

    // ── View Module: status.js ──
    const initStatus = (function() {
/**
 * status.js — صفحة «الحالة والعمليات» (الافتراضية): معلومات النظام، حالة الخدمات مع
 * إعادة التشغيل/التحميل، إجراءات سريعة، وقائمة أدوات تشخيص للقراءة فقط مع لوحة مخرجات
 * داكنة مثل الطرفية (على نمط صفحة Engintron في WHM).
 */

const POLL_MS = 15000;

let pollTimer = null;
let inflight  = false;
let queued    = false;    // طلب تحديث وصل أثناء طلب جارٍ (مثلًا بعد إعادة تشغيل خدمة)
let busyKey   = null;     // "service:action" أثناء تنفيذ عملية — زر واحد في كل مرة
let lastData  = null;

const PATTERN_LABELS = {
    nginx_apache:    'Nginx + Apache',
    apache_only:     t('Apache فقط'),
    nginx_only:      t('Nginx فقط'),
    nginx_litespeed: 'Nginx + LiteSpeed',
    full_hybrid:     t('هجين كامل'),
    adaptive_mesh:   t('شبكة تكيفية'),
};

const ACTION_LABELS = {
    'reload':        t('إعادة تحميل'),
    'restart':       t('إعادة تشغيل'),
    'force-restart': t('إعادة تشغيل إجبارية'),
};

const QUICK_ACTIONS = {
    web: { label: t('إعادة تشغيل Apache و Nginx'), icon: 'refresh',
           confirm: t('سيُعاد تشغيل PHP-FPM وApache ثم Nginx (إن كان يعمل). قد تنقطع الطلبات الجارية لثوانٍ.') },
    all: { label: t('إعادة تشغيل الخدمات الأساسية'), icon: 'server',
           confirm: t('سيُعاد تشغيل Cron وLFD وقاعدة البيانات وPHP-FPM وApache وNginx بالتتابع. قد تنقطع المواقع لثوانٍ.') },
};

// أدوات التشخيص (قراءة فقط) — المفاتيح تطابق StatusController::TOOLS
const TOOL_GROUPS = [
    { title: t('النظام'), tools: [
        { id: 'system_info', label: t('معلومات النظام'), icon: 'info' },
        { id: 'disk',        label: t('المساحة والكاش'), icon: 'disk' },
    ] },
    { title: 'Nginx', tools: [
        { id: 'nginx_test',      label: t('فحص الإعداد (nginx -t)'), icon: 'checkc' },
        { id: 'nginx_status',    label: t('الحالة (stub_status)'),   icon: 'pulse' },
        { id: 'nginx_errorlog',  label: t('سجل الأخطاء'),            icon: 'alert' },
        { id: 'nginx_accesslog', label: t('سجل الوصول'),             icon: 'file' },
    ] },
    { title: 'Apache', tools: [
        { id: 'apache_test', label: t('فحص الإعداد (httpd -t)'), icon: 'checkc' },
    ] },
    { title: t('الشبكة'), tools: [
        { id: 'connections', label: t('الاتصالات على 80/443 لكل IP'), icon: 'globe' },
    ] },
    { title: t('العمليات'), tools: [
        { id: 'top_processes', label: t('أعلى العمليات استهلاكًا'), icon: 'cpu' },
        { id: 'top_php',       label: t('عمليات PHP لكل مستخدم'),  icon: 'code' },
        { id: 'php_raw',       label: t('عينات PHP الخام (للمعايرة)'), icon: 'search' },
    ] },
];

// ── Init ───────────────────────────────────────────────────────────────────
function initStatus(container) {
    clearInterval(pollTimer);
    pollTimer = null;
    inflight  = false;
    queued    = false;
    busyKey   = null;
    lastData  = null;

    container.innerHTML = buildHTML();
    container.addEventListener('click', onClick);

    refresh();
    pollTimer = setInterval(refresh, POLL_MS);
    loadUpdate();

    // navigateTo() يُطلق viewleave قبل تبديل العرض — إيقاف التحديث الدوري
    container.addEventListener('viewleave', () => {
        clearInterval(pollTimer);
        pollTimer = null;
        queued = false;
        container.removeEventListener('click', onClick);
    }, { once: true });
}

function buildHTML() {
    const groups = TOOL_GROUPS.map(g => `
        <div class="st-op-group">
            <div class="st-op-group-title">${escapeHtml(g.title)}</div>
            ${g.tools.map(tool => `
                <button type="button" class="st-op" data-tool="${tool.id}">
                    ${icon(tool.icon, 'ico-sm')}<span>${escapeHtml(tool.label)}</span>
                </button>`).join('')}
        </div>`).join('');

    const quick = Object.entries(QUICK_ACTIONS).map(([id, q]) => `
        <button type="button" class="btn btn-sm st-quick" data-quick="${id}">${icon(q.icon, 'ico-sm')}${escapeHtml(q.label)}</button>
    `).join('');

    return `
    <h2 class="section-title">${t('حالة السيرفر')}
        <span class="section-sub" id="st-updated">${t('جارٍ التحميل…')}</span>
    </h2>

    <div class="st-sys" id="st-sys">
        ${tile(t('السيرفر'), '—', '', null, 'server')}
    </div>
    <div id="st-update"></div>

    <div class="card st-card">
        <div class="card-header">
            <div class="card-title">${icon('server')}${t('الخدمات')}</div>
            <div class="st-quick-row">${quick}</div>
        </div>
        <div class="st-table-wrap">
            <table class="st-table">
                <thead><tr>
                    <th class="st-th-dot"></th>
                    <th>${t('الخدمة')}</th>
                    <th>${t('الإصدار')}</th>
                    <th>${t('يعمل منذ')}</th>
                    <th class="st-th-end">${t('الإجراءات')}</th>
                </tr></thead>
                <tbody id="st-services"><tr><td colspan="5" class="st-muted">${t('جارٍ التحميل…')}</td></tr></tbody>
            </table>
        </div>
    </div>

    <div class="card st-card">
        <div class="card-header">
            <div class="card-title">${icon('search')}${t('العمليات والتشخيص')}</div>
            <span class="st-hint">${icon('lock', 'ico-xs')}${t('أدوات للقراءة فقط — لا تغيّر شيئًا على السيرفر')}</span>
        </div>
        <div class="st-ops">
            <nav class="st-op-list" id="st-op-list">${groups}</nav>
            <div class="st-console">
                <div class="st-console-bar">
                    <div class="st-console-title">
                        <span id="st-out-title">${t('المخرجات')}</span>
                        <span class="st-console-meta" id="st-out-meta"></span>
                    </div>
                    <div class="st-console-btns">
                        <button type="button" class="st-console-btn" id="st-copy">${t('نسخ')}</button>
                        <button type="button" class="st-console-btn" id="st-clear">${t('مسح')}</button>
                    </div>
                </div>
                <pre class="st-output" id="st-output" dir="ltr">${t('اختر عملية من القائمة لعرض نتيجتها هنا.')}</pre>
            </div>
        </div>
    </div>

    <style>
    .st-sys { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:16px; margin-bottom:24px; }
    .st-update { margin:-8px 0 24px; }
    .st-update-cmd { margin:8px 0 0; padding:8px 12px; border-radius:var(--r-md); background:var(--code-bg); color:var(--code-text); font-size:12px; direction:ltr; text-align:left; white-space:pre-wrap; user-select:all; }
    .st-tile { background:var(--bg-card); border:1px solid var(--border); border-radius:var(--r-lg); padding:16px 18px; min-width:0; box-shadow:var(--shadow-xs); }
    .st-k { display:flex; align-items:center; gap:7px; font-size:13px; font-weight:500; color:var(--text-secondary); margin-bottom:8px; }
    .st-k .ico { color:var(--text-muted); }
    .st-v { font-size:18px; font-weight:600; letter-spacing:-.01em; line-height:1.3; color:var(--text-primary); overflow-wrap:anywhere; }
    .st-v .st-mono { font-size:14px; font-weight:500; letter-spacing:0; }
    .st-v small, .st-sub { display:block; font-size:12.5px; font-weight:400; letter-spacing:0; color:var(--text-muted); margin-top:4px; }
    .st-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .st-num { font-variant-numeric:tabular-nums; direction:ltr; unicode-bidi:isolate; }
    .st-bar { height:6px; background:var(--bg-sunken); border-radius:999px; overflow:hidden; margin-top:12px; }
    .st-bar > div { height:100%; background:var(--accent); border-radius:inherit; transition:width .4s ease; }
    .st-bar > div.warn { background:var(--warning); }
    .st-bar > div.danger { background:var(--danger); }
    .st-card { margin-bottom:24px; padding:0; overflow:hidden; }
    .st-card > .card-header { padding:16px 20px; margin:0; border-bottom:1px solid var(--border); }
    .st-hint { display:inline-flex; align-items:center; gap:6px; font-size:12.5px; color:var(--text-muted); }
    .st-quick-row { display:flex; gap:8px; flex-wrap:wrap; }
    .st-table-wrap { overflow-x:auto; }
    .st-table { width:100%; min-width:680px; border-collapse:collapse; font-size:13.5px; color:var(--text-primary); }
    .st-table th { text-align:start; font-size:12px; color:var(--text-muted); font-weight:500; padding:10px 16px; background:var(--bg-subtle); border-bottom:1px solid var(--border); white-space:nowrap; }
    .st-table th.st-th-dot { width:44px; }
    .st-table th.st-th-end { text-align:end; }
    .st-table td { padding:12px 16px; border-bottom:1px solid var(--border); vertical-align:middle; }
    .st-table tbody tr:last-child td { border-bottom:0; }
    .st-table tbody tr:hover td { background:var(--hover-tint); }
    .st-table tr.st-off .st-svc-name, .st-table tr.st-off .st-unit { color:var(--text-muted); }
    .st-sm { font-size:12.5px; color:var(--text-secondary); }
    .st-dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:var(--text-muted); }
    .st-dot.on { background:var(--success); box-shadow:0 0 0 3px var(--success-soft); }
    .st-dot.off { background:var(--danger); box-shadow:0 0 0 3px var(--danger-soft); }
    .st-dot.partial { background:var(--warning); box-shadow:0 0 0 3px var(--warning-soft); }
    .st-dot.none { background:var(--border-strong); }
    .st-svc-name { font-weight:600; color:var(--text-primary); }
    .st-unit { font-size:12px; color:var(--text-muted); margin-top:1px; }
    .st-unit.st-bad { color:var(--danger); }
    .st-units { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
    .st-chip { display:inline-flex; align-items:center; gap:6px; font-size:11.5px; padding:2px 8px; border-radius:999px; background:var(--bg-subtle); border:1px solid var(--border); color:var(--text-secondary); }
    .st-chip .st-dot { width:6px; height:6px; box-shadow:none; }
    .st-actions { display:flex; gap:6px; justify-content:flex-end; flex-wrap:wrap; }
    .st-muted { color:var(--text-muted); }
    .st-spin { display:inline-block; width:12px; height:12px; border:2px solid currentColor; border-top-color:transparent; border-radius:50%; animation:st-spin .8s linear infinite; vertical-align:-2px; }
    @keyframes st-spin { to { transform:rotate(360deg); } }
    .st-ops { display:grid; grid-template-columns:260px minmax(0, 1fr); gap:0; }
    .st-op-list { display:flex; flex-direction:column; gap:16px; padding:16px 12px; border-inline-end:1px solid var(--border); background:var(--bg-subtle); }
    .st-op-group-title { font-size:12px; font-weight:600; color:var(--text-muted); margin:0 8px 6px; }
    .st-op { display:flex; align-items:center; gap:9px; width:100%; text-align:start; background:transparent; border:0; color:var(--text-secondary); padding:7px 8px; border-radius:var(--r-md); cursor:pointer; font:inherit; font-size:13px; font-weight:500; }
    .st-op .ico { color:var(--text-muted); }
    .st-op:hover { background:var(--hover-tint); color:var(--text-primary); }
    .st-op.active { background:var(--accent-dim); color:var(--accent-light); }
    .st-op.active .ico { color:var(--accent-light); }
    .st-op:disabled { opacity:.5; cursor:wait; }
    /* output pane stays dark in both themes (terminal output) */
    .st-console { display:flex; flex-direction:column; min-width:0; background:var(--code-bg); }
    .st-console-bar { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:9px 14px; background:#141a28; border-bottom:1px solid #232b3c; flex-wrap:wrap; }
    .st-console-title { font-size:13px; font-weight:600; color:#f2f4f7; display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
    .st-console-meta { font-weight:400; font-size:12px; color:#9aa3b5; }
    .st-console-meta .ok { color:#47cd89; } .st-console-meta .bad { color:#f97066; }
    .st-console-btns { display:flex; gap:6px; }
    .st-console-btn { background:rgba(255,255,255,.06); color:#d6dbe4; border:1px solid rgba(255,255,255,.14); border-radius:var(--r-sm); padding:3px 10px; font:inherit; font-size:12px; cursor:pointer; }
    .st-console-btn:hover { background:rgba(255,255,255,.12); }
    .st-output { margin:0; padding:14px 16px; min-height:340px; max-height:560px; overflow:auto; color:var(--code-text); background:var(--code-bg); font-family:var(--font-mono); font-size:12.5px; line-height:1.65; white-space:pre; text-align:left; tab-size:4; unicode-bidi:plaintext; }
    @media (max-width: 1100px) { .st-sys { grid-template-columns:repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 900px) { .st-ops { grid-template-columns:1fr; } .st-op-list { border-inline-end:0; border-bottom:1px solid var(--border); } }
    @media (max-width: 520px) { .st-sys { grid-template-columns:1fr; } }
    </style>`;
}

// ── Data ───────────────────────────────────────────────────────────────────
async function refresh() {
    if (inflight) { queued = true; return; }
    inflight = true;
    try {
        const data = await API.getStatusOverview();
        if (!document.getElementById('st-sys')) return;   // غادر المستخدم العرض
        lastData = data;
        renderSystem(data.system || {}, data.raad || {});
        renderServices(Array.isArray(data.services) ? data.services : []);
        const upd = document.getElementById('st-updated');
        if (upd) upd.textContent = t('تحديث كل 15 ثانية · آخر تحديث {0}', new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false }));
    } catch (err) {
        const upd = document.getElementById('st-updated');
        if (upd) upd.textContent = t('تعذّر التحديث: ') + (err.message || err);
    } finally {
        inflight = false;
        if (queued && pollTimer) { queued = false; refresh(); }
    }
}

function renderSystem(s, raad) {
    const el = document.getElementById('st-sys');
    if (!el) return;
    const mem   = s.mem || {};
    const swap  = s.swap || {};
    const disk  = s.disk || null;
    const load  = Array.isArray(s.load) ? s.load : [];
    const cpus  = Number(s.cpus) || 1;
    const memPct  = mem.total_mb ? (mem.used_mb / mem.total_mb) * 100 : 0;
    const swapPct = swap.total_mb ? (swap.used_mb / swap.total_mb) * 100 : 0;
    const loadPct = load.length ? (Number(load[0]) / cpus) * 100 : 0;

    const tiles = [
        tile(t('السيرفر'), `<span class="st-mono">${escapeHtml(s.hostname || '—')}</span>`, escapeHtml(s.os || ''), null, 'server'),
        tile(t('النواة / cPanel'), `<span class="st-mono">${escapeHtml(s.kernel || '—')}</span>`,
             s.cpanel_version ? `cPanel <span class="st-mono">${escapeHtml(s.cpanel_version)}</span>` : t('cPanel غير مثبت'), null, 'box'),
        tile(t('مدة التشغيل'), escapeHtml(fmtDuration(s.uptime_seconds)), '', null, 'clock'),
        tile(t('الحمل (1 / 5 / 15 د)'),
             `<span class="st-mono">${load.map(v => Number(v).toFixed(2)).join(' / ') || '—'}</span>`,
             `${escapeHtml(cpus)} ${cpus === 1 ? t('معالج') : t('معالجات')}`, loadPct, 'cpu'),
        tile(t('الذاكرة'), ltr(`${fmtMb(mem.used_mb)} / ${fmtMb(mem.total_mb)}`),
             t('متاح {0}', ltr(fmtMb(mem.available_mb))), memPct, 'mem'),
        tile('Swap', swap.total_mb ? ltr(`${fmtMb(swap.used_mb)} / ${fmtMb(swap.total_mb)}`) : t('غير مفعّل'),
             '', swap.total_mb ? swapPct : null, 'layers'),
        tile(t('القرص /'), disk ? ltr(`${disk.used_gb} / ${disk.total_gb} GB`) : '—',
             disk ? ltr(`${disk.pct}%`) : '', disk ? Number(disk.pct) : null, 'disk'),
        tile(t('رعد'), ltr(`v${raad.version || '—'}`),
             t('النمط: {0}', escapeHtml(PATTERN_LABELS[raad.pattern] || (raad.pattern && raad.pattern !== 'unknown' ? raad.pattern : t('غير محدد')))), null, 'bolt'),
    ];
    el.innerHTML = tiles.join('');
}

// إصدار أحدث من رعد؟ مرة واحدة لكل فتح للصفحة (الخادم يحفظ النتيجة 12 ساعة)، وصمت عند فشل الشبكة
async function loadUpdate() {
    let u;
    try { u = await API.getUpdateInfo(); } catch (_) { return; }
    const box = document.getElementById('st-update');
    if (!box || !u || !u.update_available) return;
    box.innerHTML = `<div class="callout info st-update">${icon('download')}<div>
        ${t('إصدار جديد من رعد متاح: {0} (المثبّت {1}).', ltr(`v${u.latest}`), ltr(`v${u.current}`))}
        <a href="#" class="btn btn-primary btn-sm" data-view="software">${t('فتح صفحة التحديث')}</a>
        <div class="st-muted">${t('أو من SSH:')}</div>
        <pre class="st-update-cmd">${escapeHtml(u.command)}</pre></div></div>`;
}

// قيمة لاتينية/رقمية معزولة الاتجاه داخل النص العربي (تمنع انقلاب «312 MB / 4.0 GB»)
function ltr(text) {
    return `<span class="st-num">${escapeHtml(text)}</span>`;
}

function tile(label, value, sub, pct = null, ico = '') {
    const bar = (pct === null || pct === undefined || Number.isNaN(pct)) ? '' : (() => {
        const p = Math.max(0, Math.min(100, pct));
        const cls = p > 90 ? 'danger' : p > 75 ? 'warn' : '';
        return `<div class="st-bar"><div class="${cls}" style="width:${p.toFixed(1)}%"></div></div>`;
    })();
    return `<div class="st-tile"><div class="st-k">${ico ? icon(ico, 'ico-sm') : ''}${escapeHtml(label)}</div>
        <div class="st-v">${value}${sub ? `<small>${sub}</small>` : ''}</div>${bar}</div>`;
}

function renderServices(services) {
    const tbody = document.getElementById('st-services');
    if (!tbody) return;
    if (services.length === 0) {
        tbody.innerHTML = `<tr><td colspan="5" class="st-muted">${t('لا توجد بيانات')}</td></tr>`;
        return;
    }
    // المثبتة أولًا بترتيبها، ثم غير المثبتة
    const sorted = [...services.filter(s => s.installed), ...services.filter(s => !s.installed)];
    tbody.innerHTML = sorted.map(svcRow).join('');
    syncBusy();
}

function svcRow(s) {
    const dot = !s.installed ? 'none' : s.state === 'partial' ? 'partial' : s.active ? 'on' : 'off';
    const dotTitle = !s.installed ? t('غير مثبت') : s.state === 'partial' ? t('يعمل جزئيًا') : s.active ? t('يعمل') : t('متوقف');
    const stateTxt = !s.installed ? t('غير مثبت') : s.active ? '' : t('متوقف ({0})', s.state);
    const units = Array.isArray(s.units) && s.units.length ? `<div class="st-units">${s.units.map(u => `
        <span class="st-chip" title="${escapeHtml(u.unit)} — ${escapeHtml(u.state)}">
            <span class="st-dot ${u.active ? 'on' : 'off'}"></span>PHP ${escapeHtml(u.version)}
        </span>`).join('')}</div>` : '';
    const actions = (Array.isArray(s.actions) ? s.actions : []).map(a => {
        const cls = a === 'force-restart' ? 'btn-danger' : a === 'reload' ? 'btn-ghost' : 'btn-primary';
        return `<button type="button" class="btn btn-sm ${cls} st-act" data-svc="${escapeHtml(s.id)}" data-act="${escapeHtml(a)}">${escapeHtml(ACTION_LABELS[a] || a)}</button>`;
    }).join('');

    return `<tr class="${s.installed ? '' : 'st-off'}" data-service="${escapeHtml(s.id)}">
        <td><span class="st-dot ${dot}" title="${dotTitle}"></span></td>
        <td>
            <div class="st-svc-name">${escapeHtml(s.label)}</div>
            <div class="st-unit st-mono">${escapeHtml(s.unit || '')}</div>
            ${stateTxt ? `<div class="st-unit${s.installed ? ' st-bad' : ''}">${escapeHtml(stateTxt)}</div>` : ''}
            ${units}
        </td>
        <td class="st-mono st-sm">${escapeHtml(s.version || '—')}</td>
        <td class="st-sm">${s.since ? `<span title="${escapeHtml(s.since)}">${escapeHtml(fmtSince(s.since))}</span>` : '<span class="st-muted">—</span>'}</td>
        <td><div class="st-actions">${actions || '<span class="st-muted">—</span>'}</div></td>
    </tr>`;
}

// ── Actions ────────────────────────────────────────────────────────────────
function onClick(e) {
    const act = e.target.closest('.st-act');
    if (act) { runService(act.dataset.svc, act.dataset.act); return; }
    const quick = e.target.closest('.st-quick');
    if (quick) { runService(quick.dataset.quick, 'restart'); return; }
    const op = e.target.closest('.st-op');
    if (op) { runTool(op.dataset.tool); return; }
    if (e.target.closest('#st-copy')) { copyOutput(); return; }
    if (e.target.closest('#st-clear')) { setOutput(t('المخرجات'), '', ''); }
}

function serviceLabel(id) {
    if (QUICK_ACTIONS[id]) return QUICK_ACTIONS[id].label;
    const s = (lastData?.services || []).find(x => x.id === id);
    return s ? s.label : id;
}

async function runService(service, action) {
    if (busyKey) {
        showToast(t('هناك عملية جارية — انتظر انتهاءها'), 'info');
        return;
    }
    const name  = serviceLabel(service);
    const title = QUICK_ACTIONS[service] ? name : `${ACTION_LABELS[action] || action}: ${name}`;
    if (action !== 'reload') {
        const msg = QUICK_ACTIONS[service]?.confirm
            || (action === 'force-restart'
                ? t('سيُوقَف {0} وتُنهى كل عملياته العالقة ثم يُشغَّل من جديد. قد تنقطع المواقع لثوانٍ.', name)
                : t('سيُعاد تشغيل {0}. قد تنقطع الطلبات الجارية لثوانٍ.', name));
        const ok = await showConfirm(title + t('؟'), msg);
        if (!ok) return;
    }

    busyKey = `${service}:${action}`;
    syncBusy();
    setOutput(title, t('جارٍ التنفيذ…'), '', true);
    try {
        const res = await API.serviceAction(service, action);
        setOutput(title, res?.output || t('(لا مخرجات)'), metaHtml(true, res?.exit_code));
        showToast(t('تم: {0}', title), 'success');
    } catch (err) {
        const out = err?.data?.output || err.message || String(err);
        setOutput(title, out, metaHtml(false, err?.data?.exit_code));
        showToast(t('فشل: {0}', title), 'error');
    } finally {
        busyKey = null;
        syncBusy();
        refresh();
    }
}

async function runTool(tool) {
    if (!tool) return;
    const def = TOOL_GROUPS.flatMap(g => g.tools).find(t => t.id === tool);
    const title = def ? def.label : tool;
    document.querySelectorAll('.st-op').forEach(b => b.classList.toggle('active', b.dataset.tool === tool));
    setOutput(title, t('جارٍ التنفيذ…'), '', true);
    const btn = document.querySelector(`.st-op[data-tool="${tool}"]`);
    if (btn) btn.disabled = true;
    try {
        const res = await API.runStatusTool(tool);
        setOutput(res?.title || title, res?.output || t('(لا مخرجات)'), metaHtml(!!res?.ok, res?.exit_code, res?.duration_ms));
    } catch (err) {
        setOutput(title, err.message || String(err), metaHtml(false));
    } finally {
        if (btn) btn.disabled = false;
    }
}

// أزرار الخدمات: الزر الجاري يعرض spinner، والبقية معطّلة حتى تنتهي العملية
function syncBusy() {
    document.querySelectorAll('.st-act, .st-quick').forEach(b => {
        const key = b.classList.contains('st-quick') ? `${b.dataset.quick}:restart` : `${b.dataset.svc}:${b.dataset.act}`;
        // المحتوى الأصلي (أيقونة + نص) يُحفظ مرة ليُستعاد بعد انتهاء العملية
        if (!b.dataset.html) b.dataset.html = b.innerHTML;
        b.disabled = !!busyKey;
        if (busyKey && key === busyKey) {
            b.innerHTML = `<span class="st-spin"></span>${escapeHtml(b.textContent.trim())}`;
        } else if (b.querySelector('.st-spin')) {
            b.innerHTML = b.dataset.html;
        }
    });
}

// ── Output pane ────────────────────────────────────────────────────────────
function metaHtml(ok, exitCode, durationMs) {
    const parts = [ok
        ? `<span class="ok">${icon('check', 'ico-xs')} ${t('نجح')}</span>`
        : `<span class="bad">${icon('x', 'ico-xs')} ${exitCode !== undefined && exitCode !== null ? t('رمز الخروج ') + escapeHtml(exitCode) : t('فشل')}</span>`];
    if (durationMs !== undefined && durationMs !== null) parts.push(`${escapeHtml(durationMs)} ms`);
    return parts.join(' · ');
}

function setOutput(title, text, meta, running = false) {
    const titleEl = document.getElementById('st-out-title');
    const m = document.getElementById('st-out-meta');
    const o = document.getElementById('st-output');
    if (!o) return;
    if (titleEl) titleEl.textContent = title;
    const stamp = text ? new Date().toLocaleString(RAAD_LOCALE, { hour12: false }) : '';
    // meta مبني من قيم مُهرَّبة فقط (metaHtml)؛ المخرجات نفسها نص خام → textContent دائمًا
    if (m) m.innerHTML = [running ? '<span class="st-spin"></span>' : '', escapeHtml(stamp), meta].filter(Boolean).join(' · ');
    o.textContent = text;
    o.scrollTop = 0;
}

async function copyOutput() {
    const text = document.getElementById('st-output')?.textContent || '';
    if (!text) return;
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
        }
        showToast(t('نُسخت المخرجات'), 'success', 2000);
    } catch {
        showToast(t('تعذّر النسخ — حدّد النص يدويًا'), 'error');
    }
}

// ── Formatting ─────────────────────────────────────────────────────────────
// صيغ الجمع العربية: 1 مفرد، 2 مثنى، 3–10 جمع، 11+ تمييز مفرد
function arCount(n, one, two, few, many) {
    // الإنجليزية: 1 minute / 52 minutes (few = صيغة الجمع: دقائق → minutes)
    if (RAAD_LANG !== 'ar') return `${n} ${(n === 1 ? one : few).toLowerCase()}`;
    if (n === 1) return one;
    if (n === 2) return two;
    if (n >= 3 && n <= 10) return `${n} ${few}`;
    return `${n} ${many}`;
}

// gen: صيغة المجرور بعد «منذ» (ساعتين بدل ساعتان)
function fmtDuration(seconds, gen = false) {
    const s = Math.max(0, Math.floor(Number(seconds) || 0));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    const days  = arCount(d, t('يوم'), gen ? t('يومين') : t('يومان'), t('أيام'), t('يومًا'));
    const hours = arCount(h, t('ساعة'), gen ? t('ساعتين') : t('ساعتان'), t('ساعات'), t('ساعة'));
    const mins  = arCount(m, t('دقيقة'), gen ? t('دقيقتين') : t('دقيقتان'), t('دقائق'), t('دقيقة'));
    if (d > 0) return h > 0 ? t('{0} و{1}', days, hours) : days;
    if (h > 0) return m > 0 ? t('{0} و{1}', hours, mins) : hours;
    if (m > 0) return mins;
    return arCount(s, t('ثانية'), gen ? t('ثانيتين') : t('ثانيتان'), t('ثوانٍ'), t('ثانية'));
}

function fmtSince(iso) {
    const ms = Date.parse(iso);
    if (Number.isNaN(ms)) return '—';
    return t('منذ ') + fmtDuration((Date.now() - ms) / 1000, true);
}

function fmtMb(mb) {
    const n = Number(mb);
    if (!Number.isFinite(n)) return '—';
    return n >= 1024 ? `${(n / 1024).toFixed(1)} GB` : `${Math.round(n)} MB`;
}
        return initStatus;
    })();

    // ── View Module: dashboard.js ──
    const initDashboard = (function() {
/**
 * dashboard.js — عرض «الأداء»: مقاييس حية، رسوم CPU/RAM، وملخص التوصيات.
 * حالة الخدمات وإعادة تشغيلها انتقلت إلى صفحة «الحالة» (status.js).
 */


let liveInterval = null;
let cpuChart = null, ramChart = null;
let recsLoaded = false;
const MAX_POINTS = 30;

const chartHistory = {
    labels: [],
    cpu:    [],
    ram:    [],
    fpm:    [],
};

// ── Render ─────────────────────────────────────────────────────────────────
function initDashboard(container) {
    clearInterval(liveInterval);
    recsLoaded = false;
    container.innerHTML = buildHTML();
    initCharts();
    fetchAndRender();
    liveInterval = setInterval(fetchAndRender, 5000);
    document.addEventListener('raad:theme', paintCharts);

    // cleanup on leaving — app.js navigateTo() يُطلق viewleave قبل تبديل العرض
    container.addEventListener('viewleave', () => {
        clearInterval(liveInterval);
        liveInterval = null;
        cpuChart?.destroy(); ramChart?.destroy();
        cpuChart = ramChart = null;
        document.removeEventListener('raad:theme', paintCharts);
    }, { once: true });
}

function buildHTML() {
    return `
    <h2 class="section-title">${t('الأداء')}
        <span class="section-sub">${t('تحديث كل 5 ثواني')}</span>
    </h2>

    <!-- Metric Cards -->
    <div class="grid-4" style="margin-bottom:24px">
        <div class="metric-card">
            <div class="metric-label">${icon('cpu', 'ico-sm')} CPU Load</div>
            <div class="metric-value"><span id="cpu-val">—</span><span class="metric-unit"> avg</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="cpu-bar" style="width:0%"></div></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('mem', 'ico-sm')} ${t('RAM المستخدم')}</div>
            <div class="metric-value"><span id="ram-val">—</span><span class="metric-unit"> MB</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="ram-bar" style="width:0%"></div></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('db', 'ico-sm')} MySQL Connections</div>
            <div class="metric-value"><span id="mysql-val">—</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="mysql-bar" style="width:0%;background:var(--warning)"></div></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('code', 'ico-sm')} PHP-FPM Active</div>
            <div class="metric-value"><span id="fpm-val">—</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="fpm-bar" style="width:0%;background:var(--success)"></div></div>
        </div>
    </div>

    <!-- Charts Row -->
    <div class="grid-2" style="margin-bottom:24px">
        <div class="chart-container">
            <div class="chart-title">${t('CPU Load — مباشر')}</div>
            <div class="chart-box"><canvas id="cpu-chart"></canvas></div>
        </div>
        <div class="chart-container">
            <div class="chart-title">${t('RAM Usage — مباشر')}</div>
            <div class="chart-box"><canvas id="ram-chart"></canvas></div>
        </div>
    </div>

    <!-- Recommendations -->
    <div class="card" id="recs-card" style="display:none">
        <div class="card-header">
            <div class="card-title">${icon('spark')}${t('توصيات الضبط الذكي')}</div>
            <a href="#" class="btn btn-ghost btn-sm" data-view="tuning">${t('عرض الكل')}</a>
        </div>
        <div id="recs-list"></div>
    </div>
    `;
}

// ── Charts Setup ───────────────────────────────────────────────────────────
function initCharts() {
    const chartOpts = (label) => ({
        type: 'line',
        data: {
            labels: [],
            datasets: [{ label, data: [], tension: 0.4, fill: true, pointRadius: 0, borderWidth: 2 }]
        },
        options: {
            animation: false,
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { display: false },
                y: { beginAtZero: true, grid: {}, ticks: { font: { family: "'Raad Mono', monospace" } } }
            }
        }
    });

    const cpuEl = document.getElementById('cpu-chart');
    const ramEl = document.getElementById('ram-chart');

    if (cpuEl) cpuChart = new Chart(cpuEl, chartOpts('CPU Load'));
    if (ramEl) ramChart = new Chart(ramEl, chartOpts('RAM MB'));
    paintCharts();
}

/** ألوان الرسمين من رموز التصميم الحالية (عند الإنشاء وعند تبديل الوضع) */
function paintCharts() {
    const c = chartColors();
    [[cpuChart, c.accent], [ramChart, c.info]].forEach(([chart, color]) => {
        if (!chart) return;
        chart.data.datasets[0].borderColor = color;
        chart.data.datasets[0].backgroundColor = color + '22';
        chart.options.scales.y.grid.color = c.grid;
        chart.options.scales.y.ticks.color = c.text;
        chart.update('none');
    });
}

// ── Fetch & Update ─────────────────────────────────────────────────────────
async function fetchAndRender() {
    try {
        const metrics = await API.getLiveMetrics().catch(() => null);
        if (metrics) updateMetrics(metrics);

        // Recommendations (load once per view init — الشرط السابق كان صحيحاً دائماً)
        if (!recsLoaded) {
            recsLoaded = true;
            loadRecommendations();
        }
    } catch (err) {
        // Silent — will retry next interval
    }
}

function updateMetrics(m) {
    const now = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });

    setMetric('cpu-val',   m.cpu_load_1m?.toFixed(2) ?? '—');
    setMetric('ram-val',   m.ram_used_mb ?? '—');
    setMetric('mysql-val', m.mysql_connections ?? '—');
    setMetric('fpm-val',   m.php_fpm_active_workers ?? '—');

    setBar('cpu-bar',   Math.min((m.cpu_load_1m || 0) * 20, 100));
    setBar('ram-bar',   Math.min((m.ram_used_mb || 0) / 81.92, 100));  // /8192MB
    setBar('mysql-bar', Math.min((m.mysql_connections || 0) * 2, 100));
    setBar('fpm-bar',   Math.min((m.php_fpm_active_workers || 0) * 5, 100));

    // Push to chart history
    chartHistory.labels.push(now);
    chartHistory.cpu.push(m.cpu_load_1m ?? 0);
    chartHistory.ram.push(m.ram_used_mb ?? 0);

    if (chartHistory.labels.length > MAX_POINTS) {
        chartHistory.labels.shift();
        chartHistory.cpu.shift();
        chartHistory.ram.shift();
    }

    if (cpuChart) {
        cpuChart.data.labels = [...chartHistory.labels];
        cpuChart.data.datasets[0].data = [...chartHistory.cpu];
        cpuChart.update('none');
    }
    if (ramChart) {
        ramChart.data.labels = [...chartHistory.labels];
        ramChart.data.datasets[0].data = [...chartHistory.ram];
        ramChart.update('none');
    }
}

async function loadRecommendations() {
    try {
        const recs = await API.getRecommendations();
        if (!recs || recs.length === 0) return;

        const card = document.getElementById('recs-card');
        const list = document.getElementById('recs-list');
        card.style.display = '';

        list.innerHTML = recs.slice(0, 3).map(r => `
            <div style="display:flex;align-items:center;justify-content:space-between;
                        padding:12px 0;border-bottom:1px solid var(--border)">
                <div>
                    <div style="font-weight:700;font-size:13.5px">${escapeHtml(r.title)}</div>
                    <div style="font-size:12px;color:var(--text-muted);margin-top:3px">${escapeHtml(r.reason)}</div>
                </div>
                <span class="status-badge status-warn">${t('{0}% ثقة', escapeHtml(r.confidence ?? '—'))}</span>
            </div>
        `).join('');
    } catch { /* silent */ }
}

// ── Helpers ────────────────────────────────────────────────────────────────
function setMetric(id, val) {
    const el = document.getElementById(id);
    if (el) el.textContent = val;
}

function setBar(id, pct) {
    const el = document.getElementById(id);
    if (!el) return;
    el.style.width = `${pct}%`;
    el.className = 'metric-bar-fill' +
        (pct > 85 ? ' danger' : pct > 65 ? ' warn' : '');
}
        return initDashboard;
    })();


    // ── View Module: webserver-composer.js ──
    const initWebserver = (function() {
/**
 * webserver-composer.js — 6 web server pattern selection cards
 * + بطاقة "إعدادات الويب سيرفر" تُبنى ديناميكياً من config/webserver.schema.json (عبر الـ API).
 */

// النمط المدعوم رسمياً على cPanel هو nginx_apache (و apache_only)؛ الباقي تجريبي
const PATTERNS = [
    {
        id: 'nginx_apache',
        name: 'Nginx + Apache',
        icon: 'layers',
        desc: t('Nginx للملفات الثابتة، Apache للـ PHP. أعلى توافق مع .htaccess وcPanel.'),
        recommended: true,
        experimental: false,
    },
    {
        id: 'apache_only',
        name: t('Apache فقط'),
        icon: 'server',
        desc: t('الإعداد الكلاسيكي. توافق كامل، أداء أقل للملفات الثابتة.'),
        recommended: false,
        experimental: false,
    },
    {
        id: 'nginx_only',
        name: t('Nginx فقط'),
        icon: 'bolt',
        desc: t('أسرع للمواقع الثابتة. يتطلب PHP-FPM مباشرة. لا يدعم .htaccess.'),
        recommended: false,
        experimental: true,
    },
    {
        id: 'nginx_litespeed',
        name: 'Nginx + LiteSpeed',
        icon: 'gauge',
        desc: t('Nginx للـ SSL، LiteSpeed للـ PHP. أداء عالٍ مع .htaccess.'),
        recommended: false,
        experimental: true,
    },
    {
        id: 'full_hybrid',
        name: 'Full Hybrid',
        icon: 'globe',
        desc: t('Nginx + Varnish + Apache/LiteSpeed. للمواقع الكبيرة جداً.'),
        recommended: false,
        experimental: true,
    },
    {
        id: 'adaptive_mesh',
        name: 'Adaptive Mesh™',
        icon: 'spark',
        desc: t('يُوزّع الطلبات ذكياً حسب الحمل الحالي. تجريبي / خوادم قوية.'),
        recommended: false,
        experimental: true,
    },
];

/** النمط الذي تُطبَّق عليه إعدادات الويب سيرفر */
const SETTINGS_PATTERN = 'nginx_apache';

const EXPERIMENTAL_WARNING = t('هذا النمط تجريبي وقد يعطل بعض المواقع على cPanel — يُنصح بـ Nginx + Apache');

/** آخر مخطط/قيم محمّلة من الـ API (لجمع القيم والتحقق قبل الإرسال) */
let wsSchema = null;
let wsBusy   = false;

/** نتيجة فحص التوافق: تعارضات تحجب أنماط Nginx + مفتاح الأنماط التجريبية */
let wsCompat = { conflicts: [], blocks_nginx: false, experimental_enabled: false };

function initWebserver(container) {
    container.innerHTML = buildHTML();
    loadCompat();
    loadCurrentPattern();
    loadHttp3();
    loadSettings();

    container.querySelectorAll('.mode-card').forEach(card => {
        card.addEventListener('click', () => applyPattern(card.dataset.pattern));
    });

    document.getElementById('http3-toggle').addEventListener('change', toggleHttp3);
    document.getElementById('ws-exp-toggle').addEventListener('change', toggleExperimental);
    document.getElementById('ws-save-btn').addEventListener('click', saveSettings);
    document.getElementById('ws-reset-btn').addEventListener('click', resetSettings);
    document.getElementById('ws-purge-btn').addEventListener('click', purgeCache);

    // تفعيل/تعطيل حقل الرقم عند تغيير "تلقائي" (تفويض حدث — النموذج يُعاد بناؤه)
    document.getElementById('ws-settings-form').addEventListener('change', onAutoToggle);
}

function buildHTML() {
    const cards = PATTERNS.map(p => `
        <div class="mode-card${p.experimental ? ' ws-is-exp' : ''}" data-pattern="${p.id}" id="pattern-${p.id}"${p.experimental ? ' hidden' : ''}>
            ${p.recommended ? `<div class="mode-recommended">${t('موصى به')}</div>` : ''}
            ${p.experimental ? `<div class="mode-recommended ws-exp">${t('تجريبي')}</div>` : ''}
            <div class="mode-icon">${icon(p.icon)}</div>
            <div class="mode-name">${p.name}</div>
            <div class="mode-desc">${p.desc}</div>
        </div>
    `).join('');

    return `
    <h2 class="section-title">${t('الويب سيرفر')}
        <span class="section-sub">${t('اختر نمط تشغيل الخوادم')}</span>
    </h2>
    <div class="card ws-card">
        <div class="card-header">
            <div class="card-title">${icon('layers')}${t('النمط الحالي')}</div>
            <span class="status-badge" id="current-pattern-badge">${t('جارٍ التحميل...')}</span>
        </div>
        <p class="ws-lead">
            ${t('التبديل بين الأنماط يُعيد تحميل خدمات الويب سيرفر تلقائياً. في حال فشل أي دومين سيتم التراجع الفوري. النمط المدعوم على cPanel هو')} <strong>Nginx + Apache</strong> ${t('(أو Apache فقط)؛ الأنماط المعلَّمة "تجريبي" قد تعطل بعض المواقع.')}
        </p>
        <div id="ws-compat"></div>
        <div class="ws-row ws-exp-row">
            <div>
                <div class="ws-label">${t('إظهار الأنماط التجريبية')}</div>
                <div class="ws-help">${t('أربعة أنماط غير مختبرة على كل سيرفرات cPanel. مخفية ومرفوضة حتى تفعّل هذا الخيار.')}</div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="ws-exp-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
    </div>
    <div class="grid-3 ws-patterns">${cards}</div>

    <!-- إعدادات الويب سيرفر — تُبنى من المخطط config/webserver.schema.json -->
    <div class="card ws-card" id="ws-settings-card">
        <div class="card-header">
            <div class="card-title">${icon('settings')}${t('إعدادات الويب سيرفر')}</div>
            <span class="status-badge status-info" id="ws-nginx-badge">Nginx: —</span>
        </div>
        <div id="ws-status-strip" class="ws-strip">
            ${t('جارٍ التحميل...')}
        </div>
        <div id="ws-pattern-note" class="callout info ws-note" style="display:none">${icon('info')}
            <div>${t('الإعدادات تُطبَّق عند تفعيل نمط Nginx + Apache. يمكنك تعديلها وحفظها الآن وستُستخدم تلقائياً عند التفعيل.')}</div>
        </div>
        <div id="ws-settings-form" class="ws-form">${t('جارٍ التحميل...')}</div>
        <div class="ws-actions">
            <button class="btn btn-primary" id="ws-save-btn">${icon('check', 'ico-sm')}${t('حفظ وتطبيق')}</button>
            <button class="btn btn-ghost" id="ws-reset-btn">${icon('refresh', 'ico-sm')}${t('استعادة الافتراضي')}</button>
            <button class="btn btn-ghost" id="ws-purge-btn">${icon('trash', 'ico-sm')}${t('مسح كاش Nginx')}</button>
        </div>
    </div>

    <!-- AUDIT §5.2: HTTP/3 (QUIC) — خيار متقدم فوق أي نمط Nginx حالي -->
    <div class="card ws-card">
        <div class="ws-row">
            <div>
                <div class="card-title ws-row-title">${icon('bolt')}${t('HTTP/3 (QUIC) — خيار متقدم')}</div>
                <div class="ws-help">
                    ${t('يقلّل زمن الاستجابة على الشبكات الخلوية (مفيد خصوصاً للجمهور في السعودية ومصر). يتطلب Nginx مبني بدعم http_v3_module — سيُرفَض تلقائياً لو غير متوفر.')}
                </div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="http3-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
    </div>

    <div class="card ws-card" id="pattern-log" style="display:none">
        <div class="card-title ws-row-title">${icon('file')}${t('مخرجات التطبيق')}</div>
        <pre id="pattern-output" class="mono ws-log"></pre>
    </div>
    <style>
    .ws-card { margin-bottom:24px; }
    .ws-lead { margin:0; color:var(--text-secondary); font-size:13.5px; line-height:1.7; }
    .ws-patterns { margin-bottom:24px; row-gap:24px; padding-top:8px; }
    .ws-exp-row { margin-top:16px; padding-top:16px; border-top:1px solid var(--border); }
    #ws-compat .callout { margin-top:16px; }
    #ws-compat ul { margin:6px 0 0; padding-inline-start:18px; line-height:1.7; }
    .mode-card.ws-blocked { opacity:.55; cursor:not-allowed; }
    .mode-card[hidden] { display:none; }
    .mode-recommended.ws-exp { background:var(--warning-soft); color:var(--warning); border:1px solid var(--warning-border); }
    .ws-strip { display:flex; flex-wrap:wrap; align-items:center; gap:8px 20px; font-size:13px; color:var(--text-secondary); background:var(--bg-subtle); border:1px solid var(--border); border-radius:var(--r-md); padding:12px 16px; margin-bottom:16px; }
    .ws-strip strong { color:var(--text-primary); font-weight:600; }
    .ws-strip details { flex-basis:100%; }
    .ws-strip summary { cursor:pointer; font-weight:500; }
    .ws-strip ul { margin:8px 0 0; padding-inline-start:20px; line-height:1.8; }
    .ws-strip .ws-warnings { color:var(--warning); }
    .ws-strip .ws-docroots-skipped { color:var(--text-muted); }
    .ws-strip .ws-state-error { flex-basis:100%; color:var(--danger); white-space:pre-wrap; }
    .ws-note { margin-bottom:16px; }
    .ws-form { color:var(--text-muted); font-size:13px; }
    .ws-group { margin-bottom:22px; }
    .ws-group-title { font-weight:600; font-size:14px; color:var(--text-primary); padding-bottom:8px; border-bottom:1px solid var(--border); }
    .ws-field { padding:12px 0; border-bottom:1px solid var(--border); }
    .ws-group .ws-field:last-child { border-bottom:0; }
    .ws-row { display:flex; align-items:center; justify-content:space-between; gap:12px 20px; flex-wrap:wrap; }
    .ws-row-title { margin-bottom:4px; }
    .ws-label { font-weight:500; font-size:13.5px; color:var(--text-primary); }
    .ws-help, .ws-opt-help { font-size:12.5px; color:var(--text-muted); margin-top:4px; line-height:1.65; }
    .ws-opt-help { margin-top:6px; }
    .ws-opt-warn { display:flex; gap:6px; align-items:flex-start; color:var(--warning); margin-top:6px; line-height:1.6; }
    .ws-opt-warn .ico { margin-top:2px; }
    .ws-range { font-size:12px; color:var(--text-muted); margin-top:2px; }
    .ws-effective { font-size:12px; color:var(--warning); margin-top:2px; }
    .ws-effective.ws-eff-info { color:var(--accent-light); }
    .ws-field .form-input { height:34px; }
    .ws-wide { min-width:240px; width:auto; }
    .ws-num { width:130px; }
    .ws-auto-box { display:flex; align-items:center; gap:6px; font-size:12.5px; color:var(--text-secondary); cursor:pointer; }
    .ws-num-wrap { display:flex; align-items:center; gap:10px; }
    .ws-bot-note { font-size:12.5px; margin-top:8px; line-height:1.7; color:var(--text-secondary); }
    .ws-bot-on { color:var(--success); margin-top:4px; }
    .ws-bot-off { color:var(--danger); margin-top:4px; }
    .ws-actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:20px; padding-top:16px; border-top:1px solid var(--border); }
    .ws-log { margin:12px 0 0; background:var(--code-bg); color:var(--code-text); padding:14px 16px; border-radius:var(--r-md); font-size:12px; max-height:300px; overflow-y:auto; white-space:pre-wrap; direction:ltr; text-align:left; }
    .ws-err { color:var(--danger); }
    </style>`;
}

async function loadCurrentPattern() {
    try {
        const data = await API.getWebserverPattern();
        const badge = document.getElementById('current-pattern-badge');
        if (badge && data?.pattern) {
            const p = PATTERNS.find(x => x.id === data.pattern);
            badge.textContent = p ? p.name : data.pattern;
            badge.className = `status-badge ${p ? 'status-ok' : 'status-warn'}`;
            const cur = document.getElementById(`pattern-${data.pattern}`);
            if (cur) { cur.classList.add('selected'); cur.hidden = false; }
        }
    } catch { /* silent */ }
}

async function loadHttp3() {
    try {
        const data = await API.getHttp3();
        const toggle = document.getElementById('http3-toggle');
        if (toggle) toggle.checked = !!data?.enabled;
    } catch { /* silent */ }
}

async function toggleHttp3(e) {
    const enabled = e.target.checked;
    try {
        const result = await API.setHttp3(enabled);
        showToast(enabled ? t('HTTP/3 مُفعَّل') : t('HTTP/3 مُعطَّل'), 'success');
        if (result?.output) showLog(result.output);
    } catch (err) {
        e.target.checked = !enabled; // تراجع عن الحالة المرئية عند الفشل
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

async function applyPattern(patternId) {
    const p = PATTERNS.find(x => x.id === patternId);
    if (!p) return;
    if (patternId !== 'apache_only' && wsCompat.blocks_nginx) {
        const why = wsCompat.conflicts.filter(c => c.severity === 'block').map(c => c.title).join(' · ');
        showToast(t('لا يمكن تفعيل نمط Nginx: {0}', why), 'error');
        return;
    }

    const confirmed = await showConfirm(
        t('تطبيق نمط: {0}', p.name),
        t('سيتم إعادة تحميل خدمات الويب سيرفر الآن. هذا يستغرق بضع ثوانٍ. المواقع ستبقى متاحة خلال الانتقال.')
    );
    if (!confirmed) return;

    // تأكيد إضافي للأنماط التجريبية
    if (p.experimental) {
        const sure = await showConfirm(t('نمط تجريبي: {0}', p.name), EXPERIMENTAL_WARNING);
        if (!sure) return;
    }

    const btn = document.querySelector(`[data-pattern="${patternId}"]`);
    if (btn) btn.style.opacity = '0.5';

    const logCard = document.getElementById('pattern-log');
    const logEl   = document.getElementById('pattern-output');
    logCard.style.display = '';
    logEl.textContent = t('جارٍ التطبيق...\n');

    try {
        const result = await runLiveJob({
            title: t('تطبيق نمط الويب سيرفر ({0})', p.name),
            outputEl: logEl,
            fallbackText: t('تم بنجاح'),
        }, () => API.setWebserverPattern(patternId, { async: true }));
        logEl.textContent = result?.output || t('تم بنجاح');

        // Update selected UI
        document.querySelectorAll('.mode-card').forEach(c => c.classList.remove('selected'));
        btn?.classList.add('selected');

        const badge = document.getElementById('current-pattern-badge');
        if (badge) { badge.textContent = p.name; badge.className = 'status-badge status-ok'; }

        showToast(t('تم تطبيق نمط {0} بنجاح', p.name), 'success');
    } catch (err) {
        logEl.textContent += t('\n❌ خطأ: {0}', err.message);
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        if (btn) btn.style.opacity = '1';
        loadSettings(); // النمط يغيّر ملاحظة "تُطبَّق عند التفعيل" وشريط الحالة
    }
}

// ── التوافق والأنماط التجريبية ─────────────────────────────────────────────

async function loadCompat() {
    try {
        wsCompat = await API.getCompat();
    } catch (_) {
        return; // الفحص إرشادي في الواجهة — الحارس الحقيقي في الـ API
    }
    renderCompat();
}

function renderCompat() {
    const box = document.getElementById('ws-compat');
    if (!box) return;
    const list = Array.isArray(wsCompat.conflicts) ? wsCompat.conflicts : [];
    const block = list.filter(c => c.severity === 'block');
    const warn  = list.filter(c => c.severity !== 'block');
    const item  = c => `<li><strong>${escapeHtml(c.title)}</strong> — ${escapeHtml(c.detail)}</li>`;
    // Engintron و ea-nginx يُنقلان إلى رعد بنقرة (نسخة احتياطية + تراجع تلقائي) — LiteSpeed لا
    const migratable = block.filter(c => c.id === 'engintron' || c.id === 'ea_nginx');
    box.innerHTML =
        (block.length ? `<div class="callout error">${icon('alert')}<div>${t('أنماط Nginx معطّلة على هذا السيرفر:')}<ul>${block.map(item).join('')}</ul>`
            + (migratable.length ? `<button class="btn btn-primary btn-sm" id="ws-migrate-btn" style="margin-top:10px">${icon('refresh', 'ico-sm')}${t('الانتقال إلى رعد')}</button>` : '')
            + `</div></div>` : '')
        + (warn.length ? `<div class="callout warn">${icon('info')}<div><ul>${warn.map(item).join('')}</ul></div></div>` : '');

    document.getElementById('ws-migrate-btn')?.addEventListener('click', runMigration);

    document.querySelectorAll('.mode-card').forEach(card => {
        card.classList.toggle('ws-blocked', !!wsCompat.blocks_nginx && card.dataset.pattern !== 'apache_only');
    });
    const tg = document.getElementById('ws-exp-toggle');
    if (tg) tg.checked = !!wsCompat.experimental_enabled;
    showExperimental(!!wsCompat.experimental_enabled);
}

async function runMigration() {
    const btn = document.getElementById('ws-migrate-btn');
    if (btn) btn.disabled = true;
    try {
        const plan = await API.getMigratePlan();
        if (!plan?.can_migrate) {
            const why = (plan?.blockers || []).join(' · ') || t('لا Engintron ولا ea-nginx على هذا السيرفر');
            showToast(t('لا يمكن الانتقال: {0}', why), 'error', 9000);
            return;
        }
        const name = plan.source === 'engintron' ? 'Engintron' : 'ea-nginx';
        const ok = await showConfirm(t('الانتقال من {0} إلى رعد', name),
            String(plan.plan || '')
            + '\n\n' + (plan.handover
                ? t('Apache لا يُعاد تشغيله، وNginx يُعاد تشغيله مرة واحدة: انقطاع نحو ثانية.')
                : t('قد تنقطع المواقع ثوانيَ معدودة أثناء نقل Apache بين المنافذ.'))
            + '\n' + t('للعودة لاحقًا: raad migrate --restore <مجلد النسخة> (يظهر في السجل).'));
        if (!ok) return;
        const r = await runLiveJob({
            title: t('الانتقال من {0} إلى رعد', name),
            fallbackText: t('اكتمل الانتقال'),
        }, () => API.runMigrate({ source: plan.source, confirm: true, async: true }));
        showToast(r?.success ? t('اكتمل الانتقال إلى رعد') : t('فشل الانتقال وأُعيد السيرفر كما كان — راجع السجل'),
            r?.success ? 'success' : 'error', 12000);
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
        loadCompat();
        loadSettings();
    }
}

function showExperimental(on) {
    document.querySelectorAll('.mode-card.ws-is-exp').forEach(card => {
        // النمط المفعّل حاليًا يبقى ظاهرًا حتى لو كان تجريبيًا — كي يرى المدير ما يعمل
        card.hidden = !on && !card.classList.contains('selected');
    });
}

async function toggleExperimental(e) {
    const enabled = e.target.checked;
    if (enabled) {
        const sure = await showConfirm(t('إظهار الأنماط التجريبية'), EXPERIMENTAL_WARNING);
        if (!sure) { e.target.checked = false; return; }
    }
    try {
        const res = await API.setExperimental(enabled);
        wsCompat.experimental_enabled = !!res?.experimental_enabled;
        showExperimental(wsCompat.experimental_enabled);
    } catch (err) {
        e.target.checked = !enabled;
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

// ── إعدادات الويب سيرفر ─────────────────────────────────────────────────────

function showLog(text) {
    const logCard = document.getElementById('pattern-log');
    const logEl   = document.getElementById('pattern-output');
    if (!logCard || !logEl) return;
    logCard.style.display = '';
    logEl.textContent = String(text ?? '');
}

async function loadSettings() {
    const form = document.getElementById('ws-settings-form');
    if (!form) return;
    try {
        const data = await API.getWebserverSettings();
        wsSchema = data?.schema || null;
        renderSettings(data);
    } catch (err) {
        wsSchema = null;
        form.innerHTML = `<div class="ws-err">${t('تعذّر تحميل الإعدادات: {0}', escapeHtml(err.message))}</div>`;
    }
    loadNginxStatus();
}

async function loadNginxStatus() {
    const badge = document.getElementById('ws-nginx-badge');
    if (!badge) return;
    try {
        const st = await API.getWebserverStatus();
        badge.className = `status-badge ${st?.nginx_running ? 'status-ok' : 'status-warn'}`;
        badge.textContent = st?.nginx_running ? t('Nginx: يعمل') : t('Nginx: متوقف');
    } catch {
        badge.className = 'status-badge status-info';
        badge.textContent = 'Nginx: —';
    }
}

function renderSettings(data) {
    const form = document.getElementById('ws-settings-form');
    if (!form) return;

    const schema    = data?.schema || {};
    const settings  = schema.settings || {};
    const values    = data?.values || {};
    const effective = data?.effective || null;
    // قرار حماية البوتات كما كان لحظة آخر توليد — يُعرض تحت مفتاح bot_protection
    // كي يرى المستخدم من هذه الصفحة أيضاً لماذا لا يُحظر شيء، بلا انتقال للتبويب الآخر
    BOT_STATE = data?.state?.bot_protection || null;
    const pattern   = data?.pattern || 'unknown';

    renderStatusStrip(pattern, data?.state || null);
    const note = document.getElementById('ws-pattern-note');
    if (note) note.style.display = pattern === SETTINGS_PATTERN ? 'none' : '';

    // تجميع حسب group بترتيب المخطط؛ أي مجموعة غير معرّفة تذهب لـ "أخرى"
    const groups = (schema.groups || []).map(g => ({ id: g.id, label: t(g.label), keys: [] }));
    const other  = { id: '_other', label: t('أخرى'), keys: [] };
    Object.keys(settings).forEach(key => {
        const g = groups.find(x => x.id === settings[key].group) || other;
        g.keys.push(key);
    });
    if (other.keys.length) groups.push(other);

    form.innerHTML = groups.filter(g => g.keys.length).map(g => `
        <div class="ws-group" data-group="${escapeHtml(g.id)}">
            <div class="ws-group-title">${escapeHtml(g.label)}</div>
            ${g.keys.map(key => renderField(key, settings[key], values[key], effective)).join('')}
        </div>
    `).join('') || `<div>${t('لا توجد إعدادات في المخطط.')}</div>`;
}

let BOT_STATE = null;

/**
 * سطر الحقيقة تحت مفتاح bot_protection: «سارٍ» أم «مولَّد وغير سارٍ» ولماذا.
 * هذا المفتاح تجاوز لا مصدر: الفئات في تبويب «حماية البوتات» هي ما يحكم افتراضياً.
 */
function botNote() {
    const d = BOT_STATE;
    const base = '<div class="ws-bot-note">'
        + `${t('هذا المفتاح')} <strong>${t('يتبع فئات تبويب «حماية البوتات»')}</strong> ${t('ما لم تتجاوزه هنا بـ «مُفعّل دائماً» أو «مطفأ دائماً».')}`;
    if (!d) {
        return base + '</div>';
    }
    const head  = d.include
        ? `${icon('checkc', 'ico-xs')} ${t('سارٍ في Nginx الآن')}`
        : `${icon('xc', 'ico-xs')} ${t('غير سارٍ في Nginx الآن')}`;
    return base
        + `<div class="${d.include ? 'ws-bot-on' : 'ws-bot-off'}">${head} — ${escapeHtml(String(d.reason || ''))}</div>`
        + (Number.isInteger(d.categories_enabled)
            ? `<div class="ws-range">${t('فئات مُفعّلة ومحفوظة: {0}', escapeHtml(String(d.categories_enabled)))}` +
              (Number.isInteger(d.conf_rules) ? t(' · أسطر قواعد في ملف الحظر: {0}', escapeHtml(String(d.conf_rules))) : '') + '</div>'
            : '')
        + '</div>';
}

function renderField(key, def, value, effective) {
    const k     = escapeHtml(key);
    const label = escapeHtml(def.label ? t(def.label) : key);
    const help  = def.help ? `<div class="ws-help">${escapeHtml(t(def.help))}</div>` : '';
    const hasEff = effective && Object.prototype.hasOwnProperty.call(effective, key);

    if (def.type === 'bool') {
        const on = value === true;
        // للقيم المنطقية: نُظهر الفعلية فقط إن اختلفت عن المحفوظة (لم تُطبَّق بعد)
        const eff = hasEff && effective[key] !== value
            ? `<div class="ws-effective">${t('القيمة الفعلية: {0}', effective[key] ? t('مفعّل') : t('معطّل'))}</div>`
            : '';
        return `
        <div class="ws-field" data-key="${k}" data-type="bool" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <label class="toggle-switch">
                    <input type="checkbox" class="ws-bool" id="ws-in-${k}" ${on ? 'checked' : ''}>
                    <span class="toggle-slider"></span>
                </label>
            </div>
            ${eff}${help}
        </div>`;
    }

    // enum: قائمة اختيار + شرح الخيار المحدد (وتنبيهه إن كان له تنبيه)
    if (def.type === 'enum') {
        const opts = Array.isArray(def.options) ? def.options : [];
        const cur  = opts.some(o => o.value === value) ? value : def.default;
        const effO = hasEff ? opts.find(o => o.value === effective[key]) : null;
        const eff  = hasEff && effective[key] !== cur
            ? `<div class="ws-effective">${t('القيمة الفعلية: {0}', escapeHtml(effO ? (effO.label ? t(effO.label) : effO.value) : effective[key]))}</div>`
            : '';
        const optHelp = opts.map(o => `
            <div class="ws-opt-help" data-value="${escapeHtml(o.value)}"${o.value === cur ? '' : ' style="display:none"'}>${escapeHtml(o.help ? t(o.help) : '')}
                ${o.warn ? `<div class="ws-opt-warn">${icon('alert', 'ico-sm')}<span>${escapeHtml(t(o.warn))}</span></div>` : ''}
            </div>`).join('');
        return `
        <div class="ws-field" data-key="${k}" data-type="enum" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <select class="form-input ws-enum ws-wide" id="ws-in-${k}">
                    ${opts.map(o => `<option value="${escapeHtml(o.value)}"${o.value === cur ? ' selected' : ''}>${escapeHtml(o.label ? t(o.label) : o.value)}</option>`).join('')}
                </select>
            </div>
            ${eff}${help}${optHelp}${key === 'bot_protection' ? botNote() : ''}
        </div>`;
    }

    // string: حقل نصي بنمط صارم من المخطط. الخادم يتحقق مجدداً بالنمط نفسه —
    // القيمة تُكتب حرفياً في إعداد Nginx، فلا تُقبل بلا تحقق في الطرفين.
    if (def.type === 'string') {
        const cur = typeof value === 'string' ? value : (def.default ?? '');
        const eff = hasEff && effective[key] !== cur
            ? `<div class="ws-effective">${t('القيمة الفعلية: {0}', escapeHtml(String(effective[key])))}</div>`
            : '';
        return `
        <div class="ws-field" data-key="${k}" data-type="string" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <input type="text" class="form-input ws-str mono ws-wide" id="ws-in-${k}"
                       maxlength="${escapeHtml(def.maxlen || 128)}" value="${escapeHtml(cur)}"
                       placeholder="${escapeHtml(def.default ?? '')}">
            </div>
            ${eff}${help}
        </div>`;
    }

    // int
    const isAuto  = value === 'auto';
    const effNum  = hasEff && Number.isInteger(effective[key]) ? effective[key] : null;
    const shown   = isAuto ? (effNum ?? '') : (Number.isInteger(value) ? value : '');
    const autoBox = def.auto ? `
        <label class="ws-auto-box">
            <input type="checkbox" class="ws-auto" ${isAuto ? 'checked' : ''}> ${t('تلقائي')}
        </label>` : '';
    const eff = hasEff
        ? `<div class="ws-effective ws-eff-info">${t('القيمة الفعلية: {0}', escapeHtml(effective[key]))}</div>`
        : '';
    return `
        <div class="ws-field" data-key="${k}" data-type="int" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <div class="ws-num-wrap">
                    ${autoBox}
                    <input type="number" class="form-input ws-num" id="ws-in-${k}"
                           min="${escapeHtml(def.min)}" max="${escapeHtml(def.max)}" step="1"
                           value="${escapeHtml(shown)}" placeholder="${isAuto ? 'auto' : ''}" ${isAuto ? 'disabled' : ''}>
                </div>
            </div>
            <div class="ws-range">${t('المدى: {0} – {1}', escapeHtml(def.min), escapeHtml(def.max))}</div>
            ${eff}${help}
        </div>`;
}

function renderStatusStrip(pattern, state) {
    const strip = document.getElementById('ws-status-strip');
    if (!strip) return;

    const p = PATTERNS.find(x => x.id === pattern);
    const items = [`<span>${t('النمط:')} <strong>${escapeHtml(p ? p.name : pattern)}</strong></span>`];

    if (!state) {
        items.push(`<span>${t('آخر توليد:')} <strong>${t('لم يُولَّد بعد')}</strong></span>`);
    } else {
        const resultMap = {
            ok:      ['status-ok',    t('نجح')],
            error:   ['status-error', t('فشل')],
            skipped: ['status-info',  t('تخطّى')],
        };
        const [cls, txt] = resultMap[state.result] || ['status-info', String(state.result ?? '—')];
        items.push(`<span>${t('آخر توليد:')} <strong class="mono">${escapeHtml(formatTime(state.generated_at))}</strong>
            <span class="status-badge ${cls}">${escapeHtml(txt)}</span></span>`);
        if (state.nginx_version) {
            items.push(`<span>Nginx: <strong class="mono">${escapeHtml(state.nginx_version)}</strong></span>`);
        }
        items.push(`<span>${t('مواقع HTTP:')} <strong>${escapeHtml(state.http_hosts ?? '—')}</strong></span>`);
        items.push(`<span>${t('مواقع HTTPS:')} <strong>${escapeHtml(state.https_vhosts ?? '—')}</strong></span>`);
        // «الملفات الثابتة» من القرص: من يُقدَّم من القرص فعلاً، ومن بقي على Apache ولماذا
        if (state.static_files && state.static_files !== 'proxy') {
            items.push(`<span class="ws-docroots">${t('تُقدَّم من القرص:')} <strong>${escapeHtml(state.docroot_hosts ?? 0)}</strong> ${t('دومين')}</span>`);
            const skipped = Array.isArray(state.docroots_skipped) ? state.docroots_skipped : [];
            if (skipped.length) {
                items.push(`<details class="ws-docroots-skipped">
                    <summary>${t('{0} دومين بقي على Apache (جذره غير معروف)', escapeHtml(state.docroots_skipped_count ?? skipped.length))}</summary>
                    <ul>${
                        skipped.map(x => `<li>${escapeHtml(x)}</li>`).join('')}</ul></details>`);
            }
        }
        // الحماية من الهجمات كما وُلِّدت فعلًا (لا كما في النموذج قبل الحفظ)
        const ap = state.attack_protection;
        if (ap) {
            const parts = [];
            if (ap.xmlrpc === 'block') parts.push(t('xmlrpc.php محظور'));
            else if (ap.xmlrpc === 'guard') parts.push(t('xmlrpc.php ذكي ({0} دومين بلا ووردبريس ← 404)', escapeHtml(ap.xmlrpc_absent ?? 0)));
            if (ap.post_per_min) parts.push(t('POST {0}/دقيقة لكل IP', escapeHtml(ap.post_per_min)));
            if (ap.conn_per_ip) parts.push(t('{0} طلبًا متزامنًا لكل IP', escapeHtml(ap.conn_per_ip)));
            items.push(`<span class="ws-attack">${t('الحماية من الهجمات:')} <strong>${parts.length ? parts.join(' · ') : t('معطّلة')}</strong></span>`);
        }
        // تحذيرات المولّد (شهادة تخطّاها، PHP بلا سقف عمليات، حماية بوتات لم تُدرَج...)
        const warns = Array.isArray(state.warnings) ? state.warnings : [];
        if (warns.length) {
            items.push(`<details class="ws-warnings"${warns.some(w => w.includes(t('PHP بلا سقف'))) ? ' open' : ''}>
                <summary>${icon('alert', 'ico-sm')} ${t('{0} تنبيه من آخر توليد', escapeHtml(warns.length))}</summary>
                <ul>${
                    warns.map(x => `<li>${escapeHtml(x)}</li>`).join('')}</ul></details>`);
        }
        if (state.result === 'error' && state.error) {
            items.push(`<div class="ws-state-error">${escapeHtml(state.error)}</div>`);
        }
    }
    strip.innerHTML = items.join('');
}

function formatTime(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(iso);
    return d.toLocaleString(RAAD_LOCALE, { hour12: false });
}

function onAutoToggle(e) {
    const box = e.target;
    // enum: إظهار شرح/تنبيه الخيار المحدد فقط
    if (box.classList?.contains('ws-enum')) {
        const f = box.closest('.ws-field');
        f?.querySelectorAll('.ws-opt-help').forEach(h => {
            h.style.display = h.dataset.value === box.value ? '' : 'none';
        });
        return;
    }
    if (!box.classList?.contains('ws-auto')) return;
    const field = box.closest('.ws-field');
    const input = field?.querySelector('.ws-num');
    if (!input) return;
    input.disabled = box.checked;
    input.placeholder = box.checked ? 'auto' : '';
    if (!box.checked && input.value === '') {
        // بداية معقولة: الافتراضي الرقمي إن وُجد، وإلا الحد الأدنى
        const def = wsSchema?.settings?.[field.dataset.key];
        input.value = Number.isInteger(def?.default) ? def.default : (def?.min ?? '');
    }
}

/**
 * يجمع كل القيم من النموذج ويتحقق منها محلياً (الخادم يتحقق مجدداً بصرامة).
 * @returns {object|null} null إن وُجد حقل غير صالح (مع toast وتركيز على الحقل)
 */
function collectValues() {
    const settings = wsSchema?.settings;
    if (!settings) return null;
    const out = {};
    for (const field of document.querySelectorAll('#ws-settings-form .ws-field')) {
        const key = field.dataset.key;
        const def = settings[key];
        if (!def) continue;

        if (def.type === 'bool') {
            out[key] = !!field.querySelector('.ws-bool')?.checked;
            continue;
        }

        if (def.type === 'enum') {
            const sel     = field.querySelector('.ws-enum');
            const v       = String(sel?.value ?? '');
            const allowed = (Array.isArray(def.options) ? def.options : []).map(o => o.value);
            if (!allowed.includes(v)) {
                showToast(t('{0}: اختر قيمة صالحة', (def.label ? t(def.label) : key)), 'error');
                sel?.focus();
                return null;
            }
            out[key] = v;
            continue;
        }

        if (def.type === 'string') {
            const input = field.querySelector('.ws-str');
            const v     = String(input?.value ?? '').trim();
            const max   = Number(def.maxlen || 128);
            let ok      = v.length > 0 && v.length <= max;
            if (ok && typeof def.pattern === 'string') {
                try { ok = new RegExp(`^(?:${def.pattern})$`).test(v); } catch { ok = true; }
            }
            if (!ok) {
                showToast(t('{0}: القيمة لا تطابق الصيغة المطلوبة', (def.label ? t(def.label) : key)), 'error');
                input?.focus();
                return null;
            }
            out[key] = v;
            continue;
        }

        const auto = field.querySelector('.ws-auto');
        if (def.auto && auto?.checked) {
            out[key] = 'auto';
            continue;
        }
        const input = field.querySelector('.ws-num');
        const raw   = String(input?.value ?? '').trim();
        const num   = Number(raw);
        if (raw === '' || !Number.isInteger(num) || num < def.min || num > def.max) {
            showToast(t('{0}: أدخل عدداً صحيحاً بين {1} و {2}', (def.label ? t(def.label) : key), def.min, def.max), 'error');
            input?.focus();
            return null;
        }
        out[key] = num;
    }
    return out;
}

function setBusy(busy) {
    wsBusy = busy;
    ['ws-save-btn', 'ws-reset-btn', 'ws-purge-btn'].forEach(id => {
        const b = document.getElementById(id);
        if (b) b.disabled = busy;
    });
}

/** نتيجة الحفظ/الاستعادة: applied=false مع reason = حُفظ فقط (النمط غير مفعّل) */
function reportSaveResult(result, okMsg) {
    if (result?.output) showLog(result.output);
    if (result?.applied) {
        showToast(okMsg, 'success');
    } else {
        showToast(t('تم الحفظ. {0}', result?.reason || '').trim(), 'info', 6000);
    }
}

async function saveSettings() {
    if (wsBusy) return;
    const values = collectValues();
    if (!values) return;

    setBusy(true);
    try {
        const result = await API.saveWebserverSettings(values);
        reportSaveResult(result, t('تم حفظ الإعدادات وتطبيقها على Nginx'));
    } catch (err) {
        // عند فشل التطبيق يعيد الخادم الإعدادات السابقة — نعرض السبب ونعيد التحميل
        showLog(`❌ ${err.message}`);
        showToast(t('فشل: {0}', err.message), 'error', 8000);
    } finally {
        setBusy(false);
        loadSettings();
    }
}

async function resetSettings() {
    if (wsBusy) return;
    const ok = await showConfirm(
        t('استعادة الإعدادات الافتراضية'),
        t('ستعود كل إعدادات الويب سيرفر إلى قيمها الافتراضية وتُطبَّق فوراً. هل تريد المتابعة؟')
    );
    if (!ok) return;

    setBusy(true);
    try {
        const result = await API.resetWebserverSettings();
        reportSaveResult(result, t('تمت استعادة الإعدادات الافتراضية وتطبيقها'));
    } catch (err) {
        showLog(`❌ ${err.message}`);
        showToast(t('فشل: {0}', err.message), 'error', 8000);
    } finally {
        setBusy(false);
        loadSettings();
    }
}

async function purgeCache() {
    if (wsBusy) return;
    setBusy(true);
    try {
        const result = await API.purgeNginxCache();
        if (result?.output) showLog(result.output);
        showToast(t('تم مسح كاش Nginx'), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        setBusy(false);
    }
}
        return initWebserver;
    })();


    // ── View Module: cache-manager.js ──
    const initCache = (function() {
/**
 * cache-manager.js — 4 cache level radio buttons with descriptions.
 */

const LEVELS = [
    { id: 'off',      icon: 'stop', num: '0', name: t('إيقاف'),     desc: t('بدون كاش. كل طلب يصل لـ PHP مباشرة.') },
    { id: 'light',    icon: 'moon', num: '1', name: t('خفيف'),      desc: t('OPcache فقط. أداء أفضل بدون تعقيد.') },
    { id: 'medium',   icon: 'bolt', num: '2', name: t('متوسط'),     desc: t('OPcache + FastCGI Cache لـ Nginx.') },
    { id: 'high',     icon: 'gauge', num: '3', name: t('عالٍ'),      desc: 'OPcache + FastCGI + Redis Object Cache.' },
    { id: 'maxturbo', icon: 'spark', num: '4', name: 'Max Turbo', desc: t('كل طبقات الكاش + APCu + Varnish TTL.') },
];

function initCache(container) {
    container.innerHTML = buildHTML();
    loadCurrentLevel();
    loadAdvanced();

    container.querySelectorAll('.cache-option').forEach(el => {
        el.addEventListener('click', () => selectLevel(el.dataset.level));
    });

    document.getElementById('apply-cache-btn').addEventListener('click', applyLevel);
    document.getElementById('flush-cache-btn').addEventListener('click', flushCache);
    document.getElementById('brotli-toggle').addEventListener('change', toggleBrotli);
    document.getElementById('apcu-apply-btn').addEventListener('click', applyApcu);

    // برق (Barq)
    loadBarq();
    document.getElementById('barq-install-btn')?.addEventListener('click', installBarq);
    document.getElementById('barq-addon-install-btn')?.addEventListener('click', () => barqAddon('install'));
    document.getElementById('barq-addon-remove-btn')?.addEventListener('click', () => barqAddon('remove'));
    document.getElementById('barq-kill-toggle')?.addEventListener('change', toggleBarqKill);
    document.getElementById('barq-hosts')?.addEventListener('change', onBarqHostToggle);

    // الكاش لكل دومين + المسح لدومين أو رابط + إضافة ووردبريس
    loadDomainCache();
    document.getElementById('dc-purge-url-btn')?.addEventListener('click', purgeUrls);
    document.getElementById('dc-table')?.addEventListener('change', onDomainCacheChange);
    document.getElementById('dc-table')?.addEventListener('click', onDomainCacheClick);
}

function buildHTML() {
    const options = LEVELS.map(l => `
        <div class="cache-option" data-level="${l.id}" id="cache-${l.id}">
            <div class="cache-level-ico">${icon(l.icon)}</div>
            <div class="cache-level-num">${l.num}</div>
            <div class="cache-level-name">${l.name}</div>
            <div class="cache-level-desc">${l.desc}</div>
        </div>
    `).join('');

    return `
    <h2 class="section-title">${t('إدارة الكاش')}
        <span class="section-sub">${t('الكاش الخماسي — اختر المستوى المناسب')}</span>
    </h2>

    <div class="card cm-card">
        <div class="card-header">
            <div class="card-title">${icon('layers')}${t('المستوى الحالي')}</div>
            <span id="current-cache-badge" class="status-badge status-info">${t('جارٍ التحميل...')}</span>
        </div>
        <div class="cache-options cm-options">${options}</div>
        <div class="cm-actions">
            <button class="btn btn-primary" id="apply-cache-btn" disabled>${icon('check', 'ico-sm')}${t('تطبيق المستوى')}</button>
            <button class="btn btn-ghost" id="flush-cache-btn">${icon('trash', 'ico-sm')}${t('مسح الكاش الكامل')}</button>
            <label class="cm-check">
                <input type="checkbox" id="flush-warm-checkbox">
                ${t('تسخين تلقائي بعد المسح (يمنع ضغط PHP المفاجئ)')}
            </label>
        </div>
    </div>

    <!-- AUDIT §5.1: Brotli + APCu — ضبط فعلي بدل وصف تسويقي فقط -->
    <div class="card cm-card">
        <div class="card-title cm-title">${icon('settings')}${t('إعدادات كاش متقدّمة')}</div>
        <div class="cm-row">
            <div>
                <div class="cm-row-title">Brotli Compression</div>
                <div class="cm-row-desc">${t('يعمل جنباً إلى جنب مع gzip — يقلّل حجم النقل 15-20% إضافية للمحتوى النصي')}</div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="brotli-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
        <div class="cm-row">
            <div>
                <div class="cm-row-title">APCu</div>
                <div class="cm-row-desc" id="apcu-status">${t('جارٍ التحميل...')}</div>
            </div>
            <button class="btn btn-ghost btn-sm" id="apcu-apply-btn">${t('ضبط الآن')}</button>
        </div>
    </div>

    <!-- الكاش لكل دومين: بلا كاش / مدة خاصة، مسح دومين أو رابط، وإضافة ووردبريس -->
    <div class="card cm-card" id="dc-card">
        <div class="card-header">
            <div class="card-title">${icon('globe')}${t('الكاش لكل دومين')}</div>
            <span class="status-badge status-info" id="dc-badge">${t('جارٍ التحميل...')}</span>
        </div>
        <div class="cm-row-desc" style="margin-bottom:12px">${t('«افتراضي» يتبع إعداد السيرفر العام. «بلا كاش» لمتجر أو لوحة لا تُكاش صفحاتها. المدة الأطول لموقع لا يتغير كثيرًا. كل تغيير يُختبر بـ nginx -t قبل إعادة التحميل.')}</div>
        <div id="dc-notes" class="cm-master"></div>
        <div class="dc-purge">
            <textarea id="dc-purge-urls" class="mono" rows="2" dir="ltr" placeholder="https://example.com/page/&#10;https://example.com/blog/*"></textarea>
            <button class="btn btn-ghost btn-sm" id="dc-purge-url-btn">${icon('trash', 'ico-sm')}${t('مسح هذه الروابط')}</button>
        </div>
        <div class="cm-row-desc" style="margin:6px 0 14px">${t('رابط في كل سطر (حتى 20). «/*» في آخره يمسح كل ما تحته. يُمسح الرابط بنسختيه http/https والجوال.')}</div>
        <div style="overflow-x:auto"><table class="data-table" id="dc-table"><tbody><tr><td>${t('جارٍ التحميل...')}</td></tr></tbody></table></div>
    </div>

    <!-- برق (Barq) غير مثبَّت: إضافة اختيارية يثبّتها المستخدم إن أراد -->
    <div class="card cm-card" id="barq-offer-card" hidden>
        <div class="card-header">
            <div class="card-title">${icon('bolt')}${t('برق (Barq) — إضافة اختيارية · تجريبي')}</div>
            <span class="status-badge status-info">${t('غير مثبَّتة')}</span>
        </div>
        <p class="cm-note">${t('محرك كاش صفحات من نسق يعمل خلف Nginx: يخدم الصفحات من الذاكرة ويمسحها بالوسوم عند النشر. رعد يعمل كاملًا بدونه.')}</p>
        <p class="cm-note">${t('التثبيت ينزّل الإضافة من nasaqcloud.com ويتحقق من بصمتها، ولا يغيّر أي موقع: برق لا يعمل لدومين قبل أن تفعّله له بنفسك. ويُزال بزر واحد.')}</p>
        <div class="cm-actions">
            <button class="btn btn-primary btn-sm" id="barq-addon-install-btn">${icon('download', 'ico-sm')}${t('تثبيت برق')}</button>
        </div>
        <pre class="mono cm-out" id="barq-addon-output" style="display:none"></pre>
    </div>

    <!-- برق (Barq): كاش صفحات بالوسوم، دومينًا دومينًا -->
    <div class="card cm-card" id="barq-card" hidden>
        <div class="card-header">
            <div class="card-title">${icon('bolt')}${t('برق (Barq) — كاش الصفحات بالوسوم · تجريبي')}</div>
            <span class="status-badge status-info" id="barq-engine-badge">${t('جارٍ التحميل...')}</span>
        </div>
        <div id="barq-notes" class="cm-notes"></div>
        <div id="barq-master" class="cm-master"></div>
        <div id="barq-hosts">${t('جارٍ التحميل...')}</div>
        <div class="cm-actions cm-actions-sep">
            <button class="btn btn-ghost btn-sm" id="barq-install-btn">${icon('download', 'ico-sm')}${t('تثبيت / تحديث المحرك')}</button>
            <button class="btn btn-ghost btn-sm" id="barq-addon-remove-btn">${icon('trash', 'ico-sm')}${t('إزالة برق')}</button>
            <label class="cm-check cm-kill">
                <input type="checkbox" id="barq-kill-toggle">
                ${t('مفتاح الطوارئ: إيقاف كاش برق فورًا لكل المواقع')}
            </label>
        </div>
        <pre class="mono cm-out" id="barq-install-output" style="display:none"></pre>
    </div>

    <!-- Cache Stats -->
    <div class="grid-3">
        <div class="metric-card">
            <div class="metric-label">${icon('gauge', 'ico-sm')} Cache Hit Rate</div>
            <div class="metric-value" id="cache-hit-rate">—</div>
            <div class="cm-row-desc">${t('آخر 24 ساعة')}</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('mem', 'ico-sm')} Redis Memory</div>
            <div class="metric-value" id="redis-mem">—</div>
            <div class="cm-row-desc">${t('الذاكرة المستخدمة')}</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('bolt', 'ico-sm')} OPcache</div>
            <div class="metric-value" id="opcache-hits">—</div>
            <div class="cm-row-desc">Hit Rate</div>
        </div>
    </div>
    <style>
    .cm-card { margin-bottom:24px; }
    .cm-title { margin-bottom:8px; }
    .cm-options { margin-bottom:20px; }
    .cache-level-ico { display:grid; place-items:center; width:40px; height:40px; margin:0 auto 8px; border-radius:var(--r-lg); background:var(--accent-dim); color:var(--accent-light); }
    .cm-actions { display:flex; gap:10px 12px; flex-wrap:wrap; align-items:center; }
    .cm-actions-sep { margin-top:16px; padding-top:16px; border-top:1px solid var(--border); }
    .cm-check { display:flex; align-items:center; gap:8px; font-size:13px; color:var(--text-secondary); cursor:pointer; }
    .cm-kill { color:var(--warning); }
    .cm-row { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:12px 0; border-bottom:1px solid var(--border); }
    .cm-row:last-child { border-bottom:0; padding-bottom:0; }
    .cm-row-title { font-weight:600; }
    .cm-row-desc { font-size:12.5px; color:var(--text-muted); margin-top:3px; }
    .metric-label .ico { color:var(--text-muted); }
    .cm-note { font-size:13px; line-height:1.85; color:var(--text-secondary); margin:0 0 10px; }
    .cm-notes { font-size:12.5px; line-height:1.9; color:var(--text-secondary); background:var(--bg-subtle); border:1px solid var(--border); border-radius:var(--r-md); padding:12px 16px; margin-bottom:14px; }
    .cm-master { font-size:12.5px; margin-bottom:14px; }
    .dc-purge { display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap; }
    .dc-purge textarea { flex:1; min-width:240px; font-size:12.5px; }
    .dc-select { min-width:130px; }
    .dc-actions { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
    .cm-out { margin-top:12px; padding:14px; background:var(--code-bg); color:var(--code-text); border-radius:var(--r-md); max-height:240px; overflow:auto; direction:ltr; text-align:left; font-size:12px; white-space:pre-wrap; }
    </style>    </div>`;
}

let selectedLevel = null;

function selectLevel(levelId) {
    selectedLevel = levelId;
    document.querySelectorAll('.cache-option').forEach(c => c.classList.remove('active'));
    document.getElementById(`cache-${levelId}`)?.classList.add('active');
    document.getElementById('apply-cache-btn').disabled = false;
}

async function loadCurrentLevel() {
    try {
        const data = await API.getCacheLevel();
        if (data?.level) {
            const badge = document.getElementById('current-cache-badge');
            const l = LEVELS.find(x => x.id === data.level);
            if (badge) badge.textContent = l?.name || data.level;
            selectLevel(data.level);
        }
        if (data?.stats) {
            const s = data.stats;
            const hitEl = document.getElementById('cache-hit-rate');
            if (hitEl) hitEl.textContent = s.hit_ratio != null ? `${(s.hit_ratio * 100).toFixed(1)}%` : '—';
            const redisEl = document.getElementById('redis-mem');
            // الـ backend يُعيد redis_mem بصيغة redis-cli البشرية (مثل "1.02M")
            if (redisEl) redisEl.textContent = s.redis_mem != null ? `${s.redis_mem}B` : '—';
        }
    } catch { /* silent */ }
}

async function applyLevel() {
    if (!selectedLevel) return;
    const l = LEVELS.find(x => x.id === selectedLevel);

    const confirmed = await showConfirm(
        t('تطبيق مستوى الكاش'),
        t('سيتم تطبيق كاش مستوى "{0}" وإعادة تحميل الخدمات المطلوبة.', l?.name)
    );
    if (!confirmed) return;

    const btn = document.getElementById('apply-cache-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ التطبيق...');

    try {
        await runLiveJob({
            title: t('تفعيل مستوى الكاش ({0})', l?.name || selectedLevel),
            fallbackText: t('مستوى الكاش "{0}" مُطبَّق', l?.name || selectedLevel),
        }, () => API.setCacheLevel(selectedLevel, { async: true }));
        showToast(t('مستوى الكاش "{0}" مُطبَّق', l?.name), 'success');
        const badge = document.getElementById('current-cache-badge');
        if (badge) badge.textContent = l?.name || '';
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تطبيق المستوى');
    }
}

async function flushCache() {
    const confirmed = await showConfirm(t('مسح الكاش الكامل'), t('سيتم حذف كل الملفات المُخزَّنة مؤقتاً. أداء الموقع سيعود تدريجياً.'));
    if (!confirmed) return;

    const warm = document.getElementById('flush-warm-checkbox')?.checked || false;

    try {
        await API.flushCache(warm);
        showToast(warm ? t('تم مسح الكاش وبدء التسخين التلقائي') : t('تم مسح الكاش بالكامل'), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

async function loadAdvanced() {
    try {
        const data = await API.getCacheAdvanced();
        const brotliToggle = document.getElementById('brotli-toggle');
        if (brotliToggle) brotliToggle.checked = !!data?.brotli_enabled;

        const apcuStatus = document.getElementById('apcu-status');
        if (apcuStatus) {
            apcuStatus.textContent = data?.apcu_shm_size
                ? t('مضبوط فعلياً — apc.shm_size={0}', data.apcu_shm_size)
                : t('غير مضبوط بعد — اضغط "ضبط الآن"');
        }
    } catch { /* silent */ }
}

async function toggleBrotli(e) {
    const enabled = e.target.checked;
    try {
        await API.setBrotli(enabled);
        showToast(enabled ? t('Brotli مُفعَّل') : t('Brotli مُعطَّل'), 'success');
    } catch (err) {
        e.target.checked = !enabled; // تراجع عن الحالة المرئية عند الفشل
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

async function applyApcu() {
    const btn = document.getElementById('apcu-apply-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ الضبط...');
    try {
        await API.setApcu();
        showToast(t('APCu مضبوط الآن'), 'success');
        await loadAdvanced();
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('ضبط الآن');
    }
}


// ── برق (Barq) ──────────────────────────────────────────────────────────────
// الحقيقة المعروضة هنا كلها من قرار المولّد في data/webserver_state.json —
// لا يُعاد حسابها في الواجهة. «مُفعَّل» و«سارٍ» شيئان مختلفان ويُعرضان مختلفين.

let BARQ = null;

async function loadBarq() {
    const box = document.getElementById('barq-hosts');
    if (!box) return;
    try {
        BARQ = await API.getBarq();
    } catch (err) {
        BARQ = null;
        return;   // البطاقة مخفية أصلًا؛ لا خطأ يُعرض عن إضافة قد لا تكون مثبَّتة
    }
    // برق إضافة اختيارية: بدونها تظهر بطاقة العرض (تثبيت) بدل بطاقة الإدارة
    const offer = document.getElementById('barq-offer-card');
    const card  = document.getElementById('barq-card');
    if (!BARQ?.addon) {
        card?.setAttribute('hidden', '');
        if (BARQ?.installable) offer?.removeAttribute('hidden');
        return;
    }
    offer?.setAttribute('hidden', '');
    card?.removeAttribute('hidden');
    const rm = document.getElementById('barq-addon-remove-btn');
    if (rm) {
        rm.disabled = !BARQ.removable;
        rm.title = BARQ.removable ? '' : t('عطّل برق لكل الدومينات أولًا');
    }
    renderBarq(BARQ);
}

function renderBarq(d) {
    const notes = document.getElementById('barq-notes');
    if (notes) {
        notes.innerHTML = (Array.isArray(d?.notes) ? d.notes : [])
            .map(n => `<div>• ${escapeHtml(n)}</div>`).join('');
    }

    const badge = document.getElementById('barq-engine-badge');
    const e = d?.engine || {};
    if (badge) {
        let cls = 'status-warn', txt = t('المحرك: غير مثبَّت');
        if (e.available && e.installed && e.running && e.listening) { cls = 'status-ok'; txt = t('المحرك: يعمل ({0})', e.engine_addr || ''); }
        else if (e.available && e.installed && e.running)           { cls = 'status-warn'; txt = t('المحرك: يعمل ولا يستمع على المنفذ'); }
        else if (e.available && e.installed)                        { cls = 'status-error'; txt = t('المحرك: مثبَّت ومتوقف'); }
        badge.className = `status-badge ${cls}`;
        badge.textContent = txt;
    }

    const kill = document.getElementById('barq-kill-toggle');
    if (kill) kill.checked = !!e.kill_switch;

    const master = document.getElementById('barq-master');
    if (master) {
        const lines = [];
        if (!d?.master) {
            lines.push(`<div style="color:var(--warning)">${t('المفتاح العام «برق» مطفأ — لا يُصدَر أي إعداد لبرق، ولا أثر لأي مفتاح دومين أدناه.')} `
                + `${t('فعّله من «الويب سيرفر ← إعدادات الويب سيرفر ← الكاش ← برق».')}</div>`);
        } else {
            lines.push(`<div style="color:var(--success)">${t('المفتاح العام «برق» مُفعَّل.')}</div>`);
        }
        if (d?.pattern && d.pattern !== 'nginx_apache') {
            lines.push(`<div style="color:var(--warning)">${t('النمط الحالي «{0}» — برق يعمل في نمط «Nginx أمام Apache» وحده.', escapeHtml(d.pattern))}</div>`);
        }
        if (e.available && e.installed && !e.secret_present) {
            lines.push(`<div style="color:var(--warning)">${t('لا سرّ مشترك بعد: الكاش سيعمل بالمدة (TTL) وحدها ولن يعمل الإبطال بالوسوم. اضغط «تثبيت / تحديث المحرك».')}</div>`);
        }
        if (e.available && e.installed && e.apache_modules === false) {
            lines.push(`<div style="color:var(--danger)">${t('mod_setenvif أو mod_headers غير محمَّل في Apache — التفعيل سيُرفض حتى تُثبَّتا (dnf install ea-apache24-mod_setenvif ea-apache24-mod_headers).')}</div>`);
        }
        if (e.rotating) {
            lines.push(`<div style="color:var(--info)">${t('تدوير السرّ جارٍ: السرّ القديم والجديد مقبولان الآن.')}</div>`);
        }
        const unknown = Array.isArray(d?.unknown) ? d.unknown : [];
        if (unknown.length) {
            lines.push(`<div style="color:var(--warning)">${t('دومينات مُفعَّلة لا توجد في إعداد Apache فلم يُصدَر لها شيء: {0}', escapeHtml(unknown.join(t('، '))))}</div>`);
        }
        if (d?.decision?.reason) {
            lines.push(`<div style="color:var(--text-muted)">${t('قرار المولّد: {0}', escapeHtml(String(d.decision.reason)))}</div>`);
        }
        master.innerHTML = lines.join('');
    }

    const box = document.getElementById('barq-hosts');
    if (!box) return;
    const hosts = Array.isArray(d?.hosts) ? d.hosts : [];
    if (!hosts.length) {
        box.innerHTML = `<div style="color:var(--text-muted);font-size:13px">${t('لا دومينات على هذا السيرفر (أو تعذّرت قراءة /etc/userdatadomains).')}</div>`;
        return;
    }
    box.innerHTML = hosts.map(h => {
        const dom = escapeHtml(h.domain);
        const state = h.enabled
            ? (h.applied
                ? `<span class="status-badge status-ok">${t('سارٍ في Nginx')}</span>`
                : `<span class="status-badge status-warn">${t('مُفعَّل وغير سارٍ')}</span>`)
            : `<span class="status-badge status-info">${t('مطفأ')}</span>`;
        return `
        <div class="barq-host" data-domain="${dom}" style="display:flex;align-items:center;justify-content:space-between;
             gap:12px;flex-wrap:wrap;padding:10px 0;border-bottom:1px solid var(--border)">
            <div style="display:flex;align-items:center;gap:10px">
                <strong class="mono" style="font-size:13.5px">${dom}</strong>${state}
            </div>
            <label class="toggle-switch">
                <input type="checkbox" class="barq-host-toggle" data-domain="${dom}" ${h.enabled ? 'checked' : ''}>
                <span class="toggle-slider"></span>
            </label>
        </div>`;
    }).join('');
}

/**
 * نص التأكيد: يقول بالضبط ما سيحدث وكيف يُلغى — ولا يُخفي أن برق غير مُجرَّب
 * تحت حمل هنا، ولا أن الإبطال بالوسوم يحتاج إضافة غير مثبَّتة بعد.
 */
function barqConfirmText(domain, on) {
    if (!on) {
        return t('سيعود {0} إلى سلوك رعد الحالي بالضبط: تُحذف كتلة Nginx الخاصة به ', domain)
            + t('وملف Apache الخاص به، ويُعاد توليد الإعداد ويُختبر بـ nginx -t قبل أي إعادة تحميل. ')
            + t('لا يتغيّر أي دومين آخر.');
    }
    return t('سيمر {0} عبر محرك برق: Nginx يُنشئ كتلة server خاصة بهذا الدومين وحده تمرّر ', domain)
        + t('الطلبات الديناميكية إلى المحرك، والمحرك يخدم من الكاش ويمرر ما لم يُكاش إلى Apache. ')
        + t('الملفات الثابتة و‎/.well-known‎ تبقى كما هي.\n\n')
        + t('• برق جديد وغير مُجرَّب تحت حمل على هذا السيرفر.\n')
        + t('• سقوط المحرك لا يُسقط الموقع: Nginx يحوّل الطلب إلى Apache مباشرةً بمنفذه الصحيح.\n')
        + t('• الإبطال بالوسوم يحتاج إضافة «كاش نسق» على الموقع، وهي غير مثبَّتة بعد — ')
        + t('فالكاش سيعمل بالمدة (TTL) وحدها، ومقال تُعدّله يبقى قديمًا حتى تنتهي مدته.\n')
        + t('• برق كاش صفحات ولا يشترط ووردبريس؛ لكن الإبطال بالوسوم يشترط الإضافة.\n\n')
        + t('للإلغاء: أطفئ المفتاح نفسه (أو احذف الدومين من هنا) — يعود السلوك السابق حرفيًا في أقل من دقيقة. ')
        + t('وللإيقاف الفوري لكل المواقع: مفتاح الطوارئ أسفل هذه البطاقة.');
}

async function onBarqHostToggle(e) {
    const box = e.target;
    if (!box.classList?.contains('barq-host-toggle')) return;
    const domain = box.dataset.domain;
    const want   = box.checked;

    const ok = await showConfirm(
        want ? t('تفعيل برق على {0}', domain) : t('تعطيل برق على {0}', domain),
        barqConfirmText(domain, want)
    );
    if (!ok) { box.checked = !want; return; }

    box.disabled = true;
    try {
        const r = await API.setBarqHost(domain, want);
        if (r?.error) showToast(r.error, 'error', 9000);
        else {
            showToast(want ? t('برق مُفعَّل على {0}', domain) : t('برق مُعطَّل على {0}', domain), 'success');
            // ملاحظات لا تمنع التفعيل (لا «كاش نسق»، إضافة كاش أخرى، ليس ووردبريس)
            for (const w of (Array.isArray(r?.warnings) ? r.warnings : [])) showToast(w, 'warning', 15000);
        }
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        box.disabled = false;
        loadBarq();
    }
}

async function installBarq() {
    const btn = document.getElementById('barq-install-btn');
    const outEl = document.getElementById('barq-install-output');
    const ok = await showConfirm(t('تثبيت محرك برق'),
        t('سيُثبَّت محرك برق كخدمة محلية (barq-engine) مع Redis/Valkey، ويُولَّد السرّ المشترك مع Apache مرة واحدة. ')
        + t('لا يتغيّر سلوك أي موقع: لا موقع يمر على برق قبل أن تفعّله له بنفسك.'));
    if (!ok) return;
    if (btn) btn.disabled = true;
    if (outEl) {
        outEl.style.display = '';
        outEl.textContent = t('جارٍ تثبيت / تحديث محرك برق...\n');
    }
    try {
        const r = await runLiveJob({
            title: t('تثبيت / تحديث محرك برق (Barq)'),
            outputEl: outEl,
            fallbackText: t('محرك برق مثبَّت'),
        }, () => API.installBarq({ async: true }));
        showToast(r?.success ? t('محرك برق مثبَّت') : t('فشل التثبيت — راجع المخرجات'), r?.success ? 'success' : 'error', 9000);
    } catch (err) {
        showToast(t('فشل التثبيت — راجع المخرجات: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
        loadBarq();
    }
}

async function barqAddon(action) {
    const install = action === 'install';
    const btn = document.getElementById(install ? 'barq-addon-install-btn' : 'barq-addon-remove-btn');
    const outEl = document.getElementById(install ? 'barq-addon-output' : 'barq-install-output');
    const ok = await showConfirm(
        install ? t('تثبيت إضافة برق') : t('إزالة إضافة برق'),
        install
            ? t('ستُنزَّل إضافة برق من nasaqcloud.com ويُتحقَّق من بصمتها SHA-256 قبل فكّها. ')
              + t('لا يتغيّر سلوك أي موقع: تفعّل برق لكل دومين بنفسك بعد التثبيت.')
            : t('سيُوقَف محرك برق وتُحذف خدمته وملفاته من رعد. إعداده في /etc/barq يبقى لإعادة التثبيت. ')
              + t('المواقع لا تتأثر: لا دومين يمرّ على برق الآن.'));
    if (!ok) return;
    if (btn) btn.disabled = true;
    if (outEl) {
        outEl.style.display = '';
        outEl.textContent = install ? t('جارٍ تثبيت إضافة برق...\n') : t('جارٍ إزالة إضافة برق...\n');
    }
    try {
        const r = await runLiveJob({
            title: install ? t('تثبيت إضافة برق (Barq)') : t('إزالة إضافة برق (Barq)'),
            outputEl: outEl,
            fallbackText: install ? t('برق مثبَّت') : t('أُزيل برق'),
        }, () => API.barqAddon(action));
        const good = !!r?.success;
        showToast(good ? (install ? t('برق مثبَّت') : t('أُزيل برق')) : t('فشلت العملية — راجع المخرجات'),
            good ? 'success' : 'error', 9000);
    } catch (err) {
        showToast(t('فشلت العملية — راجع المخرجات: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
        loadBarq();
    }
}

async function toggleBarqKill(e) {
    const want = e.target.checked;
    const ok = await showConfirm(
        want ? t('إيقاف كاش برق فورًا') : t('إعادة تشغيل كاش برق'),
        want
            ? t('سيمرر المحرك كل الطلبات إلى Apache بلا كاش، فورًا وبلا توليد إعداد ولا إعادة تحميل Nginx. ')
              + t('كتل برق تبقى في مكانها، والمواقع تعمل كما لو لم يكن هناك كاش صفحات.')
            : t('سيعود المحرك إلى الخدمة من الكاش للدومينات المفعَّلة.')
    );
    if (!ok) { e.target.checked = !want; return; }
    e.target.disabled = true;
    try {
        await API.setBarqKillSwitch(want);
        showToast(want ? t('مفتاح الطوارئ مُفعَّل') : t('مفتاح الطوارئ مُطفأ'), 'success');
    } catch (err) {
        e.target.checked = !want;
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        e.target.disabled = false;
        loadBarq();
    }
}

// ── الكاش لكل دومين ─────────────────────────────────────────────────────────

function fmtTtl(s) {
    if (s < 60) return t('{0} ث', s);
    if (s < 3600) return t('{0} د', s / 60);
    return t('{0} س', s / 3600);
}

async function loadDomainCache() {
    const table = document.getElementById('dc-table');
    if (!table) return;
    let d;
    try {
        d = await API.getDomainCache();
    } catch (err) {
        table.innerHTML = `<tbody><tr><td style="color:var(--danger)">${escapeHtml(err.message)}</td></tr></tbody>`;
        return;
    }
    const badge = document.getElementById('dc-badge');
    const active = d?.pattern === 'nginx_apache';
    if (badge) {
        badge.className = `status-badge ${active ? 'status-ok' : 'status-warn'}`;
        badge.textContent = active ? t('سارٍ في Nginx') : t('Nginx غير مفعّل');
    }
    const notes = [];
    if (!active) {
        notes.push(`<div style="color:var(--warning)">${t('النمط الحالي «{0}»: الإعداد يُحفظ ويسري حين تفعّل «Nginx أمام Apache». المسح يعمل على كاش Nginx الموجود فقط.', escapeHtml(d?.pattern || 'unknown'))}</div>`);
    }
    if (d && d.spool === false) {
        notes.push(`<div style="color:var(--warning)">${t('طابور المسح من ووردبريس (/var/spool/raad-purge) غير موجود — أعد تشغيل install.sh.')}</div>`);
    }
    const notesEl = document.getElementById('dc-notes');
    if (notesEl) notesEl.innerHTML = notes.join('');

    const presets = Array.isArray(d?.presets) ? d.presets : [];
    const rows = Array.isArray(d?.domains) ? d.domains : [];
    if (!rows.length) {
        table.innerHTML = `<tbody><tr><td style="color:var(--text-muted)">${t('لا دومينات على هذا السيرفر (أو تعذّرت قراءة /etc/userdatadomains).')}</td></tr></tbody>`;
        return;
    }
    const head = `<thead><tr><th>${t('الدومين')}</th><th>${t('الكاش')}</th><th>${t('ووردبريس')}</th><th></th></tr></thead>`;
    const body = rows.map(r => {
        const dom = escapeHtml(r.domain);
        const cur = r.cache === 'ttl' ? `ttl:${r.ttl}` : r.cache;
        const opts = [`<option value="default">${t('افتراضي')}</option>`, `<option value="off">${t('بلا كاش')}</option>`]
            .concat(presets.map(p => `<option value="ttl:${p}">${fmtTtl(p)}</option>`))
            .map(o => o.replace(`value="${cur}"`, `value="${cur}" selected`)).join('');
        const barq = r.barq ? ` <span class="status-badge status-info" title="${t('برق يدير كاش هذا الدومين')}">Barq</span>` : '';
        let wp = '<span style="color:var(--text-muted)">—</span>';
        if (r.helper) {
            wp = `<span class="status-badge status-ok">${t('المسح التلقائي مفعّل')}</span>
                  <button class="btn btn-ghost btn-sm dc-wp" data-action="remove" data-domain="${dom}">${t('إزالة')}</button>`;
        } else if (r.wp) {
            wp = `<button class="btn btn-ghost btn-sm dc-wp" data-action="install" data-domain="${dom}">${icon('download', 'ico-sm')}${t('تثبيت المسح التلقائي')}</button>`;
        }
        return `<tr>
            <td><strong class="mono" style="font-size:13px">${dom}</strong>${barq}<div class="cm-row-desc">${escapeHtml(r.user)}</div></td>
            <td><select class="dc-select" data-domain="${dom}" data-prev="${escapeHtml(cur)}" ${r.barq ? 'disabled' : ''}>${opts}</select></td>
            <td>${wp}</td>
            <td><div class="dc-actions"><button class="btn btn-ghost btn-sm dc-purge-domain" data-domain="${dom}">${icon('trash', 'ico-sm')}${t('مسح كاش الدومين')}</button></div></td>
        </tr>`;
    }).join('');
    table.innerHTML = head + `<tbody>${body}</tbody>`;
}

async function onDomainCacheChange(e) {
    const sel = e.target;
    if (!sel.classList?.contains('dc-select')) return;
    const domain = sel.dataset.domain;
    const v = sel.value;
    const body = v.startsWith('ttl:') ? { domain, mode: 'ttl', ttl: parseInt(v.slice(4), 10) } : { domain, mode: v };
    sel.disabled = true;
    try {
        const r = await API.setDomainCache(body);
        if (r?.success === false || r?.error) {
            sel.value = sel.dataset.prev;
            showToast(r?.error || r?.output || t('فشل التطبيق — أُعيد الإعداد السابق'), 'error', 9000);
        } else {
            sel.dataset.prev = v;
            showToast(t('كاش {0}: {1}', domain, sel.options[sel.selectedIndex].text), 'success');
        }
    } catch (err) {
        sel.value = sel.dataset.prev;
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        sel.disabled = false;
    }
}

async function onDomainCacheClick(e) {
    const btn = e.target.closest?.('button');
    if (!btn) return;
    const domain = btn.dataset.domain;
    if (btn.classList.contains('dc-purge-domain')) {
        btn.disabled = true;
        try {
            const r = await API.purgeCache({ domain });
            if (r?.success === false) showToast(r?.output || t('فشل المسح'), 'error', 9000);
            else showToast(t('مُسح كاش {0}: {1} ملف', domain, r?.purge?.deleted ?? 0), 'success');
        } catch (err) {
            showToast(t('فشل: {0}', err.message), 'error', 9000);
        } finally {
            btn.disabled = false;
        }
        return;
    }
    if (btn.classList.contains('dc-wp')) {
        const install = btn.dataset.action === 'install';
        const ok = await showConfirm(
            install ? t('تثبيت المسح التلقائي على {0}', domain) : t('إزالة المسح التلقائي من {0}', domain),
            install
                ? t('تُنسخ إضافة «Raad Cache Helper» (ملف واحد) إلى wp-content/mu-plugins بصلاحيات صاحب الموقع. ')
                  + t('عند نشر مقال أو تعديله، أو تغيّر مخزون منتج، أو موافقة على تعليق، تُمسح صفحاته من كاش Nginx خلال ثوانٍ. ')
                  + t('لا شبكة ولا مفاتيح: الطلب ملف محلي، ورعد لا يمسح إلا دومينات صاحب الموقع.')
                : t('يُحذف ملف الإضافة من wp-content/mu-plugins. لا يتغير شيء آخر في الموقع.')
        );
        if (!ok) return;
        btn.disabled = true;
        try {
            const r = await API.wpHelper({ domain, action: install ? 'install' : 'remove' });
            if (r?.success === false) showToast(r?.output || t('فشل'), 'error', 9000);
            else showToast(install ? t('المسح التلقائي مفعّل على {0}', domain) : t('أُزيل المسح التلقائي من {0}', domain), 'success');
        } catch (err) {
            showToast(t('فشل: {0}', err.message), 'error', 9000);
        } finally {
            loadDomainCache();
        }
    }
}

async function purgeUrls() {
    const ta = document.getElementById('dc-purge-urls');
    const btn = document.getElementById('dc-purge-url-btn');
    const urls = (ta?.value || '').split(/\s+/).map(u => u.trim()).filter(Boolean);
    if (!urls.length) { showToast(t('أدخل رابطًا واحدًا على الأقل (حتى {0})', 20), 'error'); return; }
    if (btn) btn.disabled = true;
    try {
        const r = await API.purgeCache({ urls });
        if (r?.success === false) showToast(r?.output || t('فشل المسح'), 'error', 9000);
        else showToast(t('مُسح {0} ملف من الكاش', r?.purge?.deleted ?? 0), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
    }
}
        return initCache;
    })();


    // ── View Module: php-manager.js ──
    const initPhp = (function() {
/**
 * php-manager.js — تبويب PHP:
 *   1) «🔬 تشخيص PHP» في الأعلى: أين تذهب موارد السيرفر لكل دومين (قراءة فقط، بلا تحديث دوري —
 *      كل تحميل يأخذ عيّنة معالج مدتها ثانية) + توصيات + تفعيل/إيقاف سجل البطء لدومين.
 *   2) بروفايلات PHP (light / medium / high) كما كانت.
 */

// ══ تشخيص PHP ═════════════════════════════════════════════════════════════
const PD_SEV = {
    critical: { cls: 'critical', label: t('حرج') },
    warning:  { cls: 'warning',  label: t('تحذير') },
    info:     { cls: 'info',     label: t('اقتراح') },
    ok:       { cls: 'ok',       label: t('سليم') },
};
// حكم قياس OPcache (OpcacheProbe::verdict) → نص عربي + لون
const PD_OPC_VERDICT = {
    healthy:       { cls: 'ok',       label: t('سليم') },
    files_full:    { cls: 'warning',  label: t('امتلأ بالملفات') },
    memory_full:   { cls: 'critical', label: t('امتلأت ذاكرته') },
    wasted_high:   { cls: 'warning',  label: t('مهدور عالٍ') },
    interned_full: { cls: 'warning',  label: t('مخزن النصوص ممتلئ') },
    restarts:      { cls: 'info',     label: t('أُعيد تشغيله للتو') },
    disabled:      { cls: 'critical', label: t('غير مفعّل') },
    // «بارد» ليس «سليم»: عملية وُلِّدت للفحص، أو كاش لم يخدم طلباً بعد.
    // الأرقام موجودة لكنها لا تمثّل الموقع تحت زيارات فعلية — فلا حكم منها.
    cold:          { cls: 'info',     label: t('بارد — أرقام غير ذات معنى'),
                     title: t('العمليات كانت نائمة فوُلِّدت عملية جديدة — ذاكرة OPcache فارغة، الأرقام غير ذات معنى. أعد القياس والموقع تحت زيارات فعلية') },
};
const PD_SRC = {
    default: { cls: 'def', label: t('افتراضي'), title: t('قيمة cPanel الافتراضية') },
    system:  { cls: 'sys', label: t('عام'),     title: t('من system_pool_defaults.yaml (لكل الدومينات)') },
    domain:  { cls: 'dom', label: t('مخصص'),    title: `${t('تخصيص لهذا الدومين (')}<domain>.php-fpm.yaml)` },
};
const PD_TYPES = { main: t('رئيسي'), addon: t('إضافي'), sub: t('فرعي') };
const PD_REQ = [
    ['wp_cron',    'wp-cron.php'],
    ['admin_ajax', 'admin-ajax.php'],
    ['xmlrpc',     'xmlrpc.php'],
    ['wp_login',   'wp-login.php'],
    ['wp_json',    'wp-json (REST)'],
];
// أنواع الزواحف (نفسها في PhpDiagnostics::BOT_MAP و PhpRecommendations::kindAr)
const PD_BOT_KIND = {
    ai: t('ذكاء اصطناعي'), search: t('محرك بحث'), seo: 'SEO', social: t('تواصل'),
    scanner: t('فاحص'), tool: t('أداة'), unknown: t('بلا معرّف'), other: t('زاحف'),
};
// «آخر 24 دقيقة» / «آخر 3.9 ساعة»
function pdWindowAr(hours) {
    const h = Number(hours);
    if (!isFinite(h) || h <= 0) return t('نافذة غير معروفة');
    return h < 1 ? t('آخر {0} دقيقة', Math.max(1, Math.round(h * 60))) : t('آخر {0} ساعة', Number(h.toFixed(1)));
}
const PD_POOL_ROWS = [
    ['pm', 'pm'], ['max_children', 'pm.max_children'], ['start_servers', 'pm.start_servers'],
    ['min_spare_servers', 'pm.min_spare_servers'], ['max_spare_servers', 'pm.max_spare_servers'],
    ['process_idle_timeout', 'pm.process_idle_timeout'], ['max_requests', 'pm.max_requests'],
    ['request_terminate_timeout', 'request_terminate_timeout'], ['request_slowlog_timeout', 'request_slowlog_timeout'],
    ['slowlog', 'slowlog'], ['memory_limit', 'memory_limit'], ['listen', 'listen'], ['user', 'user'],
];
const PD_EVIDENCE = {
    hits_24h: t('مرات 24 س'), hits_7d: t('مرات 7 أيام'), last: t('آخر مرة'), current: t('الحالي'), suggested: t('المقترح'),
    avg_rss_mb: t('متوسط العملية MB'), php_budget_mb: t('ميزانية PHP MB'), domain_share_pct: t('حصة الدومين %'),
    slow_7d: t('طلبات بطيئة 7 أيام'), procs: t('العمليات'), threshold: t('الحد'), top_plugins: t('الإضافات'),
    rank: t('الترتيب'), cpu_pct: 'CPU %', rss_mb: 'RAM MB', php_version: t('الإصدار'), wp_cron_hits: 'wp-cron',
    window_hours: t('نافذة السجل (س)'), admin_ajax_hits: 'admin-ajax', share_pct: t('النسبة %'), dynamic: t('طلبات PHP'),
    xmlrpc_hits: 'xmlrpc', memory_consumption: 'memory_consumption', max_accelerated_files: 'max_accelerated_files',
    version: t('الإصدار'),
    static_missing: t('ملفات ثابتة مفقودة'), total: t('كل الطلبات'), setting: t('الإعداد'),
    respawns_per_hour: t('ولادات/ساعة'), respawns_24h: t('ولادات 24 س'), avg_life_s: t('متوسط العمر (ث)'), max_requests: 'pm.max_requests',
    error_log_mb: t('حجم سجل FPM MB'), max_children: 'pm.max_children', busy_now: t('مشغولة الآن'), busy_warn_24h: t('seems busy 24 س'),
    process_idle_timeout: t('idle_timeout (ث)'), pm: 'pm', signals_24h: t('إشارات 24 س'), signals_7d: t('إشارات 7 أيام'),
    segfaults: 'SIGSEGV', sigkill: 'SIGKILL', interned_strings_buffer: 'interned_strings_buffer', suggested_files: t('الملفات المقترحة'),
};
const PD_EVIDENCE_HIDE = new Set(['avg_rss_source', 'eol_before', 'redis_running', 'top_consumer', 'loaded']);
/** ولادات/ساعة من هذا الحد فأعلى = churn عالٍ (يطابق PhpRecommendations::CHURN_PER_HOUR) */
const PD_CHURN_HIGH = 60;
Object.assign(PD_EVIDENCE, {
    memory_cap: t('حدّ الذاكرة'), cpu_cap: t('حدّ المعالج'), bound_by: t('المُقيِّد'), cores: t('الأنوية'), per_core: t('عمليات/نواة'),
    avg_req_cpu_pct: t('معالج الطلب %'), max_children_reached: t('بلوغ الحد منذ البدء'), listen_queue: t('الطابور الآن'), max_listen_queue: t('أقصى طابور'),
    estimated_per_hour: t('ولادات/ساعة (من الأعمار)'), age_n: t('عمليات حية'), age_avg_s: t('متوسط العمر (ث)'), age_median_s: t('وسيط العمر (ث)'),
    age_min_s: t('أصغر عمر (ث)'), max_spare_servers: 'max_spare_servers', suggested_max_spare: t('max_spare المقترح'), suggested_start: t('start/min_spare المقترح'),
    log_per_hour: t('من السجل/ساعة'), file: t('الملف'), handler: t('السطر الحالي'), command: t('الأمر المكافئ'),
    measured: t('مقيس'), hit_rate_pct: t('معدّل الإصابة %'), num_cached_scripts: t('ملفات مخزَّنة'), scripts_pct: t('من السعة %'),
    memory_used_mb: t('ذاكرة مستخدمة MB'), memory_free_mb: t('ذاكرة حرّة MB'), wasted_pct: t('مهدور %'), wasted_mb: t('مهدور MB'),
    total_mb: t('إجمالي MB'), oom_restarts: t('إعادات تشغيل لنفاد الذاكرة'), verdict: t('الحكم'), measured_at: t('وقت القياس'),
    suggested_memory_mb: t('الذاكرة المقترحة MB'), memory_free_pct: t('الحرّ %'), interned_used_pct: t('مخزن النصوص %'),
    domain: t('قيس عبر'),
});

let pdData = null;        // آخر نتيجة من الـ API
let pdRows = [];          // الدومينات بترتيب العرض
let pdOpen = new Set();   // الصفوف المفتوحة (بالدومين)
let pdLoading = false;
let pdBusy = null;        // دومين تجري عليه عملية سجل البطء
let pdGen = 0;            // يزيد عند مغادرة العرض → تُهمل أي استجابة متأخرة
let pdTune = new Map();   // دومين → {data: نتيجة suggest, values: قيم النموذج} — «⚙️ ضبط PHP-FPM»

// ترتيب حقول النموذج (مفاتيح YAML في cPanel) → اسم التوجيه المعروض
const PD_TUNE_FIELDS = [
    ['pm', 'pm'], ['pm_max_children', 'pm.max_children'], ['pm_max_requests', 'pm.max_requests'],
    ['pm_process_idle_timeout', 'pm.process_idle_timeout'], ['pm_start_servers', 'pm.start_servers'],
    ['pm_min_spare_servers', 'pm.min_spare_servers'], ['pm_max_spare_servers', 'pm.max_spare_servers'],
    ['request_terminate_timeout', 'request_terminate_timeout'],
];
const PD_TUNE_SPARES = new Set(['pm_start_servers', 'pm_min_spare_servers', 'pm_max_spare_servers']);
/** توصيات يُفتح منها نموذج الضبط مباشرة */
const PD_TUNE_RECS = new Set(['max_children', 'max_requests_churn', 'idle_timeout']);
const PD_TUNE_NOTE = t('راقب الموقع ساعة ثم افتح التشخيص مجددًا لمقارنة الطابور والتجدد');

function initPhp(container) {
    pdData = null;
    pdRows = [];
    pdOpen = new Set();
    pdLoading = false;
    pdBusy = null;
    pdTune = new Map();
    const gen = ++pdGen;

    container.innerHTML = buildDiagHTML() + buildHTML();
    setupSlider();

    const onClick = (e) => onDiagClick(e);
    const onChange = (e) => {
        if (e.target.matches('.pd-sec')) e.stopPropagation();
        if (e.target.matches('.pd-tune-in')) onTuneInput(e.target);
    };
    container.addEventListener('click', onClick);
    container.addEventListener('change', onChange);
    // navigateTo() يُطلق viewleave قبل تبديل العرض — لا مؤقّتات هنا، فقط إهمال الاستجابات المتأخرة
    container.addEventListener('viewleave', () => {
        pdGen++;
        container.removeEventListener('click', onClick);
        container.removeEventListener('change', onChange);
    }, { once: true });

    loadDiagnostics(false, gen);
}

function buildDiagHTML() {
    return `
    <div class="card pd-card" id="pd-card">
        <div class="card-header pd-header">
            <div class="card-title">${t('تشخيص PHP — أين تذهب موارد السيرفر؟')}</div>
            <div class="pd-head-right">
                <span class="pd-meta" id="pd-meta">${t('جارٍ القياس…')}</span>
                <button type="button" class="btn btn-ghost btn-sm" id="pd-refresh" disabled>${t('تحديث')}</button>
            </div>
        </div>
        <p class="pd-lead">${t('قبل ضبط أي شيء نقيس: كم يستهلك PHP من الذاكرة والمعالج مقارنةً بـ Apache وNginx وMySQL، وأي دومين وأي إضافة مسؤولة. قراءة فقط — لا يتغيّر شيء على السيرفر إلا بزر «سجل البطء».')}</p>
        <div id="pd-summary" class="pd-summary"></div>
        <details class="pd-sample" id="pd-sample-wrap" hidden><summary>${t('تشخيص القياس')}</summary><div class="pd-sample-line pd-mono" id="pd-sample" dir="ltr"></div></details>
        <div id="pd-recs" class="pd-recs"></div>
        <div id="pd-opcache" class="pd-opcache"></div>
        <div class="pd-table-wrap">
            <table class="pd-table">
                <thead><tr>
                    <th>${t('الدومين')}</th>
                    <th>PHP</th>
                    <th title="${t('مصدر القيمة: افتراضي / عام / مخصص')}">pm / max_children</th>
                    <th>${t('العمليات الآن')}</th>
                    <th>${t('الذاكرة (متوسط/عملية)')}</th>
                    <th>CPU</th>
                    <th title="${t('مرات بلوغ pm.max_children في سجل أخطاء PHP-FPM')}">${t('بلوغ الحد 24س / 7 أيام')}</th>
                    <th>${t('سجل البطء')}</th>
                </tr></thead>
                <tbody id="pd-body"><tr><td colspan="8" class="pd-muted">${t('جارٍ القياس (ثانية لعيّنة المعالج)…')}</td></tr></tbody>
            </table>
        </div>
        <div class="pd-out-wrap" id="pd-out-wrap" hidden>
            <div class="pd-out-title" id="pd-out-title"></div>
            <pre class="pd-out" id="pd-out" dir="ltr"></pre>
            <div class="pd-out-note" id="pd-out-note" hidden></div>
        </div>
        <ul class="pd-notes" id="pd-notes"></ul>
    </div>

    <style>
    .pd-card { margin-bottom:24px; }
    .pd-header { flex-wrap:wrap; gap:10px; }
    .pd-head-right { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
    .pd-meta { font-size:12px; color:var(--text-muted); }
    .pd-lead { font-size:12.5px; color:var(--text-secondary); margin:0 0 14px; line-height:1.7; }
    .pd-muted { color:var(--text-muted); }
    .pd-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .pd-summary { display:grid; grid-template-columns:minmax(0, 1.2fr) minmax(0, 1.2fr) minmax(0, 1fr); gap:12px; margin-bottom:16px; }
    .pd-box { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:12px 14px; min-width:0; }
    .pd-box-title { font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:8px; }
    .pd-bar-row { display:grid; grid-template-columns:70px minmax(0, 1fr) 92px; gap:8px; align-items:center; font-size:12px; margin:5px 0; }
    .pd-bar { height:8px; background:var(--bg-sunken); border-radius:4px; overflow:hidden; }
    .pd-bar > div { height:100%; border-radius:4px; background:var(--text-muted); }
    .pd-bar > div.php { background:var(--accent); }
    .pd-bar > div.mysql { background:var(--warning); }
    .pd-bar > div.apache { background:var(--info); }
    .pd-bar > div.nginx { background:var(--success); }
    .pd-bar-val { text-align:end; color:var(--text-primary); }
    .pd-kpis { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
    .pd-kpi-v { font-size:18px; font-weight:700; color:var(--text-primary); }
    .pd-kpi-k { font-size:11px; color:var(--text-muted); }
    .pd-kpi-v.bad { color:var(--error); }
    .pd-recs { display:flex; flex-direction:column; gap:8px; margin-bottom:16px; }
    .pd-rec { border:1px solid var(--border); border-inline-start:4px solid var(--info); border-radius:8px; padding:10px 12px; background:var(--bg-subtle); }
    .pd-rec.critical { border-inline-start-color:var(--error); }
    .pd-rec.warning { border-inline-start-color:var(--warning); }
    .pd-rec-head { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    .pd-rec-title { font-weight:700; font-size:13.5px; }
    .pd-rec-detail { font-size:12.5px; color:var(--text-secondary); margin-top:4px; line-height:1.7; }
    .pd-sev { font-size:10.5px; font-weight:700; padding:1px 8px; border-radius:20px; }
    .pd-sev.critical { background:var(--danger-soft); color:var(--error); }
    .pd-sev.warning { background:var(--warning-soft); color:var(--warning); }
    .pd-sev.info { background:var(--info-soft); color:var(--info); }
    .pd-rec.ok { border-inline-start-color:var(--success); }
    .pd-sev.ok { background:var(--success-soft); color:var(--success); }
    .pd-opcache { display:grid; grid-template-columns:repeat(auto-fill, minmax(320px, 1fr)); gap:12px; margin-bottom:16px; }
    .pd-opc { border:1px solid var(--border); border-radius:8px; padding:10px 12px; background:var(--bg-subtle); }
    .pd-opc-head { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-bottom:6px; }
    .pd-opc-title { font-weight:700; font-size:13.5px; }
    .pd-opc-none { font-size:12.5px; color:var(--text-muted); line-height:1.7; }
    .pd-opc .pd-kv { width:100%; }
    .pd-opc-when { font-size:11.5px; color:var(--text-muted); margin-top:6px; }
    .pd-opc-risk { font-size:11.5px; color:var(--text-muted); margin-top:6px; line-height:1.6; }
    .pd-badge.ok { background:var(--success-soft); color:var(--success); }
    .pd-badge.critical { background:var(--danger-soft); color:var(--error); }
    .pd-evs { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
    .pd-ev { font-size:11px; background:var(--bg-input); border:1px solid var(--border); border-radius:6px; padding:1px 7px; }
    .pd-ev-k { color:var(--text-muted); }
    .pd-goto { margin-inline-start:auto; }
    .pd-table-wrap { overflow-x:auto; }
    .pd-table { width:100%; min-width:860px; border-collapse:collapse; font-size:12.5px; }
    .pd-table th { text-align:start; font-size:11px; color:var(--text-muted); font-weight:600; padding:8px; border-bottom:1px solid var(--border); white-space:nowrap; }
    .pd-table td { padding:8px; border-bottom:1px solid var(--border); vertical-align:top; }
    .pd-row { cursor:pointer; }
    .pd-row:hover td { background:var(--bg-card-hover); }
    .pd-row.open td { background:var(--accent-dim); }
    .pd-row.pd-nofpm td { opacity:.6; }
    .pd-caret { display:inline-block; width:12px; color:var(--text-muted); }
    .pd-dom { font-weight:700; }
    .pd-sub { font-size:11px; color:var(--text-muted); margin-top:2px; }
    .pd-badge { display:inline-block; font-size:10.5px; font-weight:700; padding:0 7px; border-radius:20px; border:1px solid var(--border); margin-inline-start:4px; vertical-align:1px; }
    .pd-badge.eol { background:var(--danger-soft); color:var(--error); border-color:var(--danger-border); }
    .pd-badge.wp { background:var(--info-soft); color:var(--info); }
    .pd-badge.def { color:var(--text-muted); }
    .pd-badge.sys { background:var(--warning-soft); color:var(--warning); }
    .pd-badge.dom { background:var(--accent-dim); color:var(--accent-light); }
    .pd-badge.on { background:var(--success-soft); color:var(--success); }
    .pd-tune { margin-top:14px; padding-top:12px; border-top:1px dashed var(--border); }
    .pd-tune-table th { text-align:start; font-size:11px; color:var(--text-muted); font-weight:600; padding:3px 6px; }
    .pd-tune-table input, .pd-tune-table select { width:110px; background:var(--bg-input); color:var(--text-primary); border:1px solid var(--border); border-radius:6px; padding:3px 6px; font:inherit; font-size:12px; }
    .pd-tune-row.changed td { background:var(--accent-dim); }
    .pd-tune-row.pd-hide { display:none; }
    .pd-tune-why { font-size:11px; color:var(--text-muted); }
    .pd-out-note { padding:8px 12px; font-size:12px; color:var(--warning); background:#0d1117; border-top:1px solid #1f2937; }
    .pd-profile-note { font-size:12px; color:var(--text-secondary); background:var(--accent-dim); border:1px solid var(--border); border-radius:8px; padding:8px 12px; margin:-8px 0 16px; }
    .pd-badge.warming { background:var(--info-soft); color:var(--info); }
    .pd-blind { color:var(--text-secondary); margin-top:6px; }
    .pd-tune-hint { color:var(--warning); margin-top:6px; }
    .pd-badge.queue { background:var(--danger-soft); color:var(--error); border-color:var(--danger-border); }
    .pd-sample { margin:-6px 0 14px; font-size:11px; color:var(--text-muted); }
    .pd-sample summary { cursor:pointer; }
    .pd-sample-line { margin-top:4px; overflow-wrap:anywhere; text-align:left; }
    .pd-badge.churn { background:var(--warning-soft); color:var(--warning); border-color:var(--warning-border); }
    .pd-cpanel { font-size:11.5px; color:var(--text-secondary); margin-top:8px; padding-top:6px; border-top:1px dashed var(--border); }
    .pd-red { color:var(--error); font-weight:700; }
    .pd-detail > td { background:var(--bg-subtle); padding:14px; cursor:default; }
    .pd-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:14px; }
    .pd-sec-title { font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:6px; }
    .pd-kv { width:100%; border-collapse:collapse; font-size:12px; }
    .pd-kv td { padding:3px 6px; border-bottom:1px dashed var(--border); }
    .pd-kv td:first-child { color:var(--text-muted); white-space:nowrap; }
    .pd-list { list-style:none; margin:0; padding:0; font-size:12px; }
    .pd-list li { display:flex; justify-content:space-between; gap:8px; padding:3px 0; border-bottom:1px dashed var(--border); }
    .pd-list li > span:first-child { overflow-wrap:anywhere; min-width:0; }
    .pd-slow-ctl { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-top:10px; }
    .pd-slow-ctl select { background:var(--bg-input); color:var(--text-primary); border:1px solid var(--border); border-radius:6px; padding:3px 6px; font:inherit; font-size:12px; }
    .pd-out-wrap { margin-top:14px; border:1px solid #1f2937; border-radius:8px; overflow:hidden; }
    .pd-out-title { font-size:12px; font-weight:700; padding:6px 10px; background:#0d1117; color:#e5e7eb; }
    .pd-out { margin:0; padding:10px 12px; max-height:280px; overflow:auto; background:var(--code-bg); color:var(--code-text); font-family:var(--font-mono); font-size:12px; white-space:pre; text-align:left; unicode-bidi:plaintext; }
    .pd-notes { margin:12px 0 0; padding-inline-start:18px; font-size:11.5px; color:var(--text-muted); line-height:1.7; }
    @media (max-width: 1000px) { .pd-summary { grid-template-columns:1fr; } .pd-grid { grid-template-columns:1fr; } }
    </style>`;
}

// ── البيانات ───────────────────────────────────────────────────────────────
async function loadDiagnostics(refresh, gen = pdGen) {
    if (pdLoading) return;
    pdLoading = true;
    const meta = document.getElementById('pd-meta');
    const btn = document.getElementById('pd-refresh');
    if (meta) meta.textContent = refresh ? t('جارٍ القياس من جديد…') : t('جارٍ القياس…');
    if (btn) btn.disabled = true;
    try {
        const data = await API.getPhpDiagnostics(refresh);
        if (gen !== pdGen || !document.getElementById('pd-card')) return;   // غادر المستخدم العرض
        pdData = data || {};
        renderDiag();
    } catch (err) {
        if (gen !== pdGen) return;
        const m = document.getElementById('pd-meta');
        if (m) m.textContent = t('تعذّر التشخيص: ') + (err.message || err);
        const body = document.getElementById('pd-body');
        if (body && !pdData) body.innerHTML = `<tr><td colspan="8" class="pd-muted">${escapeHtml(err.message || String(err))}</td></tr>`;
    } finally {
        if (gen === pdGen) {
            pdLoading = false;
            const b = document.getElementById('pd-refresh');
            if (b) b.disabled = false;
        }
    }
}

// الترتيب: CPU% + نسبة RAM من الذاكرة الكلية (نفس score في الـ backend)
function pdScore(d, memTotal) {
    const live = d.live || {};
    const cpu = Number(live.cpu_pct) || 0;
    const ram = memTotal > 0 ? (Number(live.rss_mb) || 0) / memTotal * 100 : 0;
    return cpu + ram;
}

function renderDiag() {
    const d = pdData || {};
    const memTotal = Number(d.server?.mem_total_mb) || 0;
    const domains = Array.isArray(d.domains) ? d.domains.filter(x => x && typeof x === 'object') : [];
    pdRows = domains
        .map(x => ({ ...x, _score: pdScore(x, memTotal) }))
        .sort((a, b) => (b._score - a._score) || String(a.domain).localeCompare(String(b.domain)));

    const meta = document.getElementById('pd-meta');
    if (meta) {
        const gen = d.generated_at ? new Date(d.generated_at) : null;
        const when = gen && !Number.isNaN(gen.getTime()) ? gen.toLocaleTimeString(RAAD_LOCALE, { hour12: false }) : '—';
        meta.textContent = t('قيس {0} · {1} ms{2}', when, Number(d.duration_ms) || 0, d.cached ? t(' · من الكاش ({0} ث)', Number(d.cache_age_s) || 0) : '');
    }
    renderSummary(d.server || {}, domains);
    renderSampleInfo(d.stats?.cpu_sample);
    renderRecs(Array.isArray(d.recommendations) ? d.recommendations : []);
    renderOpcache(Array.isArray(d.versions) ? d.versions : []);
    renderTable();
    const notes = document.getElementById('pd-notes');
    if (notes) {
        const list = (Array.isArray(d.notes) ? d.notes : []).slice(0, 30);
        if (d.server?.rss_note) list.push(d.server.rss_note);
        notes.innerHTML = list.map(n => `<li>${escapeHtml(n)}</li>`).join('');
    }
}

function pdFmtMb(mb) {
    const n = Number(mb);
    if (!Number.isFinite(n)) return '—';
    return n >= 1024 ? `${(n / 1024).toFixed(1)} GB` : `${Math.round(n)} MB`;
}

function pdPct(v) {
    const n = Number(v);
    return Number.isFinite(n) ? `${n.toFixed(n >= 10 ? 1 : 2)}%` : '—';
}

function pdNum(v) {
    const n = Number(v);
    return Number.isFinite(n) ? String(n) : '—';
}

function barRow(label, pctVal, text, cls) {
    const p = Math.max(0, Math.min(100, Number(pctVal) || 0));
    return `<div class="pd-bar-row"><span>${escapeHtml(label)}</span>
        <div class="pd-bar"><div class="${cls}" style="width:${p.toFixed(1)}%"></div></div>
        <span class="pd-bar-val pd-mono">${escapeHtml(text)}</span></div>`;
}

// سطر واحد مطويّ: كيف أُخذت عيّنة المعالج (لتشخيص أرقام CPU على السيرفر الحقيقي)
function renderSampleInfo(cs) {
    const wrap = document.getElementById('pd-sample-wrap');
    const el = document.getElementById('pd-sample');
    if (!wrap || !el) return;
    if (!cs || typeof cs !== 'object') { wrap.hidden = true; return; }
    const ticks = cs.tick_deltas && typeof cs.tick_deltas === 'object'
        ? Object.entries(cs.tick_deltas).map(([k, v]) => `${k} ${v}`).join(', ') : '—';
    el.textContent = `sleep ${pdNum(cs.sleep_ms)} ms · elapsed ${pdNum(cs.elapsed_ms)} ms · Δcpu ${pdNum(cs.cpu_total_delta)} (expected ${pdNum(cs.expected_total_delta)}, ${cs.cpu_total_source || '?'}) · `
        + `${pdNum(cs.cpus)} cpu · procs ${pdNum(cs.procs_read1)}→${pdNum(cs.procs_read2)} (alive ${pdNum(cs.alive_read2)}, died ${pdNum(cs.died)}, born ${pdNum(cs.born_in_window)}) · `
        + `ticks: ${ticks} · uptime ${cs.uptime1 ?? '—'}→${cs.uptime2 ?? '—'} · ${cs.php_binary || '?'} (${cs.php_sapi || '?'} ${cs.php_version || ''})`;
    wrap.hidden = false;
}

function renderSummary(s, domains) {
    const el = document.getElementById('pd-summary');
    if (!el) return;
    const tot = Number(s.mem_total_mb) || 0;
    const ram = [['PHP-FPM', s.php_rss_mb, 'php'], ['MySQL', s.mysql_rss_mb, 'mysql'], ['Apache', s.apache_rss_mb, 'apache'], ['Nginx', s.nginx_rss_mb, 'nginx']];
    const cpu = [['PHP-FPM', s.php_cpu_pct, 'php'], ['MySQL', s.mysql_cpu_pct, 'mysql'], ['Apache', s.apache_cpu_pct, 'apache'], ['Nginx', s.nginx_cpu_pct, 'nginx']];
    const ramRows = ram.map(([l, mb, c]) => {
        const p = tot > 0 ? (Number(mb) || 0) / tot * 100 : 0;
        return barRow(l, p, `${pdFmtMb(mb)} · ${p.toFixed(0)}%`, c);
    }).join('');
    const cpuRows = cpu.map(([l, v, c]) => barRow(l, v, (c === 'php' && s.php_cpu_source === 'lifetime' ? '≈' : '') + pdPct(v), c)).join('');
    const busy = domains.reduce((a, x) => a + (Number(x.live?.busy) || 0), 0);
    const saturated = domains.filter(x => Number(x.saturation?.d1) > 0).length;
    // PHP-FPM الداخلي لـ cPanel (واجهة WHM نفسها) — خارج أرقام PHP-FPM أعلاه
    const cp = Number(s.cpanel_procs) > 0
        ? `<div class="pd-cpanel" id="pd-cpanel">${t('cPanel الداخلي:')} <span class="pd-mono">${escapeHtml(pdNum(s.cpanel_procs))}</span> ${t('عمليات ·')}
            <span class="pd-mono">${escapeHtml(pdFmtMb(s.cpanel_rss_mb))}</span> · <span class="pd-mono">${escapeHtml(pdPct(s.cpanel_cpu_pct))}</span>
            <span class="pd-muted">${t('(خارج أرقام PHP-FPM)')}</span></div>`
        : '';
    el.innerHTML = `
        <div class="pd-box"><div class="pd-box-title">${t('الذاكرة من {0}', escapeHtml(pdFmtMb(tot)))}</div>${ramRows}${cp}</div>
        <div class="pd-box"><div class="pd-box-title">${t('المعالج (من طاقة {0} أنوية، عيّنة ثانية)', escapeHtml(pdNum(s.cpus)))}</div>${cpuRows}</div>
        <div class="pd-box pd-kpis">
            <div><div class="pd-kpi-v pd-mono" id="pd-kpi-procs">${escapeHtml(pdNum(s.php_procs))}</div><div class="pd-kpi-k">${t('عمليات PHP ({0} مشغولة الآن)', escapeHtml(String(busy)))}</div></div>
            <div><div class="pd-kpi-v pd-mono ${saturated > 0 ? 'bad' : ''}" id="pd-kpi-sat">${escapeHtml(String(saturated))}</div><div class="pd-kpi-k">${t('pools بلغت الحد خلال 24 ساعة')}</div></div>
            <div><div class="pd-kpi-v pd-mono">${escapeHtml(pdFmtMb(s.mem_available_mb))}</div><div class="pd-kpi-k">${t('ذاكرة متاحة')}</div></div>
            <div><div class="pd-kpi-v pd-mono">${escapeHtml(String(domains.length))}</div><div class="pd-kpi-k">${t('دومين')}</div></div>
        </div>`;
}

function evidenceHtml(ev) {
    if (!ev || typeof ev !== 'object') return '';
    return Object.entries(ev)
        .filter(([k, v]) => !PD_EVIDENCE_HIDE.has(k) && v !== null && v !== '' && !(Array.isArray(v) && v.length === 0))
        .map(([k, v]) => {
            const val = Array.isArray(v) ? v.join(t('، ')) : typeof v === 'boolean' ? (v ? t('نعم') : t('لا')) : String(v);
            return `<span class="pd-ev"><span class="pd-ev-k">${escapeHtml(PD_EVIDENCE[k] || k)}:</span> <span class="pd-mono">${escapeHtml(val)}</span></span>`;
        }).join('');
}

function renderRecs(recs) {
    const el = document.getElementById('pd-recs');
    if (!el) return;
    if (recs.length === 0) {
        el.innerHTML = `<div class="pd-muted" style="font-size:12.5px">${t('لا توصيات — لا مؤشرات هدر واضحة في القياس الحالي.')}</div>`;
        return;
    }
    el.innerHTML = recs.map(r => {
        const sev = PD_SEV[r.severity] || PD_SEV.info;
        const idx = r.domain ? pdRows.findIndex(x => x.domain === r.domain) : -1;
        const go = idx >= 0
            ? `<button type="button" class="btn btn-ghost btn-sm pd-goto" data-idx="${idx}">↧ <span class="pd-mono">${escapeHtml(r.domain)}</span></button>`
              + (PD_TUNE_RECS.has(r.id) && pdRows[idx]?.pool
                  ? `<button type="button" class="btn btn-primary btn-sm pd-rec-apply" data-idx="${idx}">${t('تطبيق')}</button>` : '')
            : '';
        return `<div class="pd-rec ${sev.cls}">
            <div class="pd-rec-head"><span class="pd-sev ${sev.cls}">${sev.label}</span>
                <span class="pd-rec-title">${escapeHtml(r.title)}</span>${go}</div>
            <div class="pd-rec-detail">${escapeHtml(r.detail)}</div>
            <div class="pd-evs">${evidenceHtml(r.evidence)}</div>
        </div>`;
    }).join('');
}

// ── بطاقات OPcache لكل إصدار: الإعداد + القياس الحقيقي (إن وُجد) + زر القياس ──
// «لم تُقَس بعد» حالة صادقة لا نقصة: حالة OPcache تعيش داخل عمليات PHP-FPM، ولا تظهر
// من CLI ولا من صفحة الحالة. الزر وحده هو ما يقيس — ولا شيء يقيس تلقائياً.
function renderOpcache(versions) {
    const el = document.getElementById('pd-opcache');
    if (!el) return;
    const rows = versions.filter(v => v && typeof v === 'object' && v.opcache && typeof v.opcache === 'object'
        && v.opcache.config_found && ((Number(v.domains) || 0) > 0 || v.fpm_active));
    if (rows.length === 0) { el.innerHTML = ''; return; }
    el.innerHTML = rows.map(v => opcacheCard(v)).join('');
}

function opcacheCard(v) {
    const oc = v.opcache || {};
    const m = oc.measured && typeof oc.measured === 'object' ? oc.measured : null;
    const ver = String(v.version || '');
    const label = String(v.label || ver);
    const vd = m && m.ok ? (PD_OPC_VERDICT[m.verdict] || null) : null;
    const badge = vd ? `<span class="pd-badge ${vd.cls}" data-k="verdict">${escapeHtml(vd.label)}</span>` : '';
    const btn = `<button type="button" class="btn btn-ghost btn-sm pd-opc-measure" data-ver="${escapeHtml(ver)}">${t('قياس OPcache')}</button>`;
    const cfg = `<tr><td>${t('الإعداد (ini)')}</td><td class="pd-mono" data-k="cfg">${t('{0} MB · {1} ملفاً · interned {2} MB', escapeHtml(pdNum(oc.memory_consumption)), escapeHtml(pdNum(oc.max_accelerated_files)), escapeHtml(pdNum(oc.interned_strings_buffer)))}</td></tr>`;

    let body;
    if (!m || !m.ok) {
        const err = m && m.error ? `<div class="pd-opc-none" data-k="err">${t('آخر محاولة: {0}', escapeHtml(String(m.error)))}</div>` : '';
        body = `<table class="pd-kv">${cfg}
            <tr><td>${t('معدّل الإصابة')}</td><td class="pd-mono" data-k="hit">— <span class="pd-muted">${escapeHtml(oc.hit_rate_note || t('لم يُقَس بعد'))}</span></td></tr>
            </table>
            <div class="pd-opc-none" data-k="none">${t('لم تُقَس بعد — أرقام OPcache الحقيقية تعيش داخل عمليات PHP-FPM ولا تظهر من CLI ولا من صفحة حالة FPM. اضغط «قياس OPcache» لقياسها فعليًا.')}</div>${err}`;
    } else {
        const st = m.statistics || {};
        const mem = m.memory || {};
        const it = m.interned || {};
        const restarts = `${escapeHtml(pdNum(st.oom_restarts))} / ${escapeHtml(pdNum(st.hash_restarts))} / ${escapeHtml(pdNum(st.manual_restarts))}`;
        const jit = m.jit ? `<tr><td>${t('JIT (المخزن · المستخدم منه)')}</td><td class="pd-mono" data-k="jit">${escapeHtml(pdNum(m.jit.buffer_mb))} MB ·
            ${m.jit.used_pct != null ? escapeHtml(pdPct(m.jit.used_pct)) : '—'}</td></tr>` : '';
        const memTotal = Number(mem.total_mb) || 0;
        // بارد: لافتة فوق الأرقام قبل أن يقرأها أحد كأنها تشخيص. الأصفار تحتها
        // صحيحة كقياس وكاذبة كحكم — والمستخدم يجب أن يعرف ذلك قبل أن يصدّقها.
        const coldBox = m.verdict === 'cold' ? `<div class="pd-opc-none" data-k="cold">${t('العمليات كانت نائمة فوُلِّدت عملية جديدة — ذاكرة OPcache فارغة، الأرقام غير ذات معنى. أعد القياس والموقع تحت زيارات فعلية.{0}', m.spawned === true
                ? t(' (الـ pool كان نائماً: لا عملية واحدة تعمل عند القياس)') : '')}
            </div>` : '';
        body = `${coldBox}<table class="pd-kv">${cfg}
            <tr><td>${t('معدّل الإصابة (مقيس)')}</td><td class="pd-mono" data-k="hit">${st.hit_rate_pct != null ? escapeHtml(pdPct(st.hit_rate_pct)) : '—'}
                <span class="pd-muted">${t('({0} إصابة / {1} إخفاق)', escapeHtml(pdNum(st.hits)), escapeHtml(pdNum(st.misses)))}</span></td></tr>
            <tr><td>${t('الملفات المخزَّنة')}</td><td class="pd-mono" data-k="scripts">${escapeHtml(pdNum(st.num_cached_scripts))} / ${escapeHtml(pdNum(st.max_accelerated_files))}</td></tr>
            <tr><td>${t('المفاتيح')}</td><td class="pd-mono" data-k="keys">${escapeHtml(pdNum(st.num_cached_keys))} / ${escapeHtml(pdNum(st.max_cached_keys))}</td></tr>
            <tr><td>${t('الذاكرة: مستخدمة · حرّة · مهدورة')}</td><td class="pd-mono" data-k="mem">${t('{0} · {1} · {2} MB من {3} MB', escapeHtml(pdNum(mem.used_mb)), escapeHtml(pdNum(mem.free_mb)), escapeHtml(pdNum(mem.wasted_mb)), escapeHtml(pdNum(mem.total_mb)))}
                <span class="pd-muted">${t('(مهدور {0})', mem.wasted_pct != null ? escapeHtml(pdPct(mem.wasted_pct)) : '—')}</span></td></tr>
            <tr><td>${t('مخزن النصوص (interned)')}</td><td class="pd-mono" data-k="interned">${it.used_pct != null ? escapeHtml(pdPct(it.used_pct)) : '—'}
                <span class="pd-muted">${t('({0} نصاً)', escapeHtml(pdNum(it.strings)))}</span></td></tr>
            <tr><td>${t('إعادات التشغيل: نفاد ذاكرة / هاش / يدوي')}</td><td class="pd-mono${(Number(st.oom_restarts) || 0) > 0 ? ' pd-red' : ''}" data-k="restarts">${restarts}</td></tr>
            ${jit}
        </table>
        ${barRow(t('الملفات من السعة'), st.scripts_pct, st.scripts_pct != null ? pdPct(st.scripts_pct) : '—', 'php')}
        ${barRow(t('الذاكرة المستخدمة'), memTotal > 0 ? (Number(mem.used_mb) || 0) / memTotal * 100 : 0, `${pdNum(mem.used_mb)} MB`, 'mysql')}
        <div class="pd-opc-when" data-k="when">${t('قيس {0} عبر pool الدومين', escapeHtml(opcWhen(m)))}
            <span class="pd-mono">${escapeHtml(String(m.domain || '—'))}</span> · PHP ${escapeHtml(String(m.php_version || '—'))}</div>`;
    }

    return `<div class="pd-opc" data-ver="${escapeHtml(ver)}">
        <div class="pd-opc-head"><span class="pd-opc-title">${icon('bolt', 'ico-sm')} OPcache — PHP ${escapeHtml(label)}</span>${badge}${btn}</div>
        ${body}
        <div class="pd-opc-risk">${t('القياس يكتب ملفاً مؤقتاً باسم عشوائي داخل مجلد الموقع، ينفّذه عبر PHP-FPM، ثم يحذفه فورًا.')}</div>
    </div>`;
}

function opcWhen(m) {
    const sec = Number(m && m.measured_at);
    if (!Number.isFinite(sec) || sec <= 0) return '—';
    const d = new Date(sec * 1000);
    return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString(RAAD_LOCALE, { hour12: false });
}

// نص التأكيد: يقول بالضبط ما سيحدث — لا تلميح ولا تجميل.
function opcacheConfirmText(label) {
    return t('لقياس OPcache فعليًا في PHP {0} سيقوم رعد بالتالي:\n\n', label)
        + t('١) إنشاء ملف PHP مؤقت باسم عشوائي (32 خانة ست عشرية) داخل مجلد أحد مواقع هذا الإصدار — ')
        + t('هذا هو المكان الوحيد الذي يقبل PHP-FPM تشغيل ملف منه (cPanel يضبط doc_root لكل pool).\n')
        + t('٢) الملف يُنشأ بصلاحية 0600 ومملوكًا لمستخدم الموقع، ومحتواه سطر واحد: طباعة حالة OPcache. لا يقرأ أي بيانات ولا يكتب شيئًا.\n')
        + t('٣) تنفيذه عبر socket الـ pool ثم حذفه فورًا (أجزاء من الثانية)، ويُحذف أيضًا عند أي خطأ أو انتهاء مهلة.\n')
        + t('٤) خلال تلك اللحظات يكون الملف قابلًا للوصول من الويب لمن يخمّن اسمه العشوائي.\n')
        + t('٥) إن كان الـ pool المختار من نوع ondemand وبلا عمليات حيّة، فسيولّد الفحص عملية واحدة له.\n\n')
        + t('لا يتغيّر أي إعداد على السيرفر، ويُسجَّل الفحص في سجل التغييرات.');
}

async function opcacheMeasure(version) {
    if (pdBusy) return;
    const v = (pdData?.versions || []).find(x => x && x.version === version);
    const label = String(v?.label || version || '');
    const title = t('قياس OPcache: PHP {0}', label);
    const ok = await showConfirm(title + t('؟'), opcacheConfirmText(label));
    if (!ok) return;

    const gen = pdGen;
    pdBusy = version;
    showActionOutput(title, t('جارٍ القياس…'));
    try {
        const res = await API.measureOpcache(version);
        const r = res?.results?.[version] || null;
        const left = Array.isArray(res?.probe_files_left) ? res.probe_files_left : [];
        const lines = [];
        if (r && r.ok) {
            lines.push(t('قيس عبر {0} (pool {1}) — الحكم: {2}', r.domain || '—', r.pool || '—', r.verdict || '—'));
            lines.push(t('معدّل الإصابة: {0}% · المخزَّن {1} من {2}', r.statistics?.hit_rate_pct ?? '—', r.statistics?.num_cached_scripts ?? '—', r.statistics?.max_accelerated_files ?? '—'));
        } else {
            lines.push(t('تعذّر القياس: {0}', r?.error || res?.error || t('سبب غير معروف')));
        }
        lines.push(r && r.probe_file_removed === true ? t('ملف الفحص حُذف') : t('لم يُحذف ملف الفحص — احذفه يدويًا فورًا!'));
        if (left.length) lines.push(t('ملفات فحص باقية: ') + left.join(t('، ')));
        (res?.notes || []).forEach(n => lines.push('· ' + n));
        showActionOutput(title, lines.join('\n'));
        showToast(r && r.ok ? title : t('فشل: {0}', title), r && r.ok ? 'success' : 'error');
    } catch (err) {
        showActionOutput(title, err?.data?.output || err.message || String(err));
        showToast(t('فشل: {0}', title), 'error');
    } finally {
        pdBusy = null;
        if (gen === pdGen) loadDiagnostics(true, gen);
    }
}

function srcBadge(src) {
    const s = PD_SRC[src];
    return s ? `<span class="pd-badge ${s.cls}" title="${escapeHtml(s.title)}">${s.label}</span>` : '';
}

function slowBadge(sl) {
    if (!sl) return '<span class="pd-muted">—</span>';
    if (sl.enabled) {
        const n = Number(sl.entries) || 0;
        return `<span class="pd-badge on">${t('مفعّل {0}s', escapeHtml(pdNum(sl.timeout)))}</span><div class="pd-sub">${t('{0} طلب بطيء', escapeHtml(String(n)))}</div>`;
    }
    return `<span class="pd-muted">${t('معطّل')}</span>`;
}

function renderTable() {
    const body = document.getElementById('pd-body');
    if (!body) return;
    if (pdRows.length === 0) {
        body.innerHTML = `<tr><td colspan="8" class="pd-muted">${t('لا دومينات (راجع الملاحظات أدناه)')}</td></tr>`;
        return;
    }
    body.innerHTML = pdRows.map(rowHtml).join('');
}

function rowHtml(d, i) {
    const open = pdOpen.has(d.domain);
    const p = d.pool;
    const live = d.live || {};
    const sat = d.saturation;
    const fpm = !!d.fpm;
    const php = d.php_label
        ? `<span class="pd-mono">${escapeHtml(d.php_label)}</span>${d.eol ? `<span class="pd-badge eol">${t('منتهي الدعم')}</span>` : ''}`
        : '<span class="pd-muted">—</span>';
    // PHP-FPM مُعطَّل لهذا الدومين (ملف .conf.save): لا نعرض أصفاراً بلا تفسير —
    // كل ميزة ضبط لكل دومين معطّلة في هذه الحالة، فالسبب أهم من الأرقام.
    const fpmOff = d.fpm_disabled === true;
    const pm = p
        ? `<span class="pd-mono">${escapeHtml(p.pm ?? '—')}</span> / <b class="pd-mono">${escapeHtml(p.max_children ?? '—')}</b> ${srcBadge(p.sources?.max_children)}`
        : fpmOff
            ? `<span class="pd-badge warning" data-k="fpm-off" title="${escapeHtml(d.fpm_disabled_note || '')}">${t('PHP-FPM مُعطَّل')}</span>`
            : `<span class="pd-muted">${t('ليس PHP-FPM')}</span>`;
    const cgi = d.cgi ? ` <span class="pd-badge warning" title="${escapeHtml(d.cgi.file)}">${t('CGI بطيء')}</span>` : '';
    const perHour = Number(d.churn?.per_hour) || 0;
    const ageBased = pdChurnFromAges(d.churn);
    const churnBadge = (d.churn?.warming_up
        ? ` <span class="pd-badge warming" title="${t('أقل من 10 دقائق منذ إعادة تحميل PHP-FPM')}">${t('قيد الإحماء — أعد القياس بعد 10 دقائق')}</span>`
        : '') + (perHour >= PD_CHURN_HIGH
        ? ` <span class="pd-badge churn" title="${t('عمليات تُقتل وتولد من جديد: {0} مرة/ساعة{1}', escapeHtml(pdNum(perHour)), ageBased ? t(' (تقدير من أعمار العمليات الحية)') : '')}">${t('⟳ {0}{1}/س', ageBased ? '~' : '', escapeHtml(String(Math.round(perHour))))}</span>`
        : '');
    const atLimit = fpm && p && Number(p.max_children) > 0 && Number(live.procs) >= Number(p.max_children);
    const queue = Number(d.fpm_status?.listen_queue) || 0;
    const queueBadge = queue > 0
        ? ` <span class="pd-badge queue" title="${t('زوار ينتظرون الآن في طابور PHP-FPM')}">${t('طابور {0}', escapeHtml(String(queue)))}</span>`
        : '';
    const busyTitle = live.busy_source === 'fpm_status' ? t('من صفحة حالة PHP-FPM (active processes)') : t('من حالة العمليات في /proc (R)');
    const procs = fpm
        ? `<span class="pd-mono${atLimit ? ' pd-red' : ''}">${escapeHtml(pdNum(live.procs))}</span> <span class="pd-muted" title="${escapeHtml(busyTitle)}">${t('({0} مشغولة)', escapeHtml(pdNum(live.busy)))}</span>${queueBadge}${churnBadge}`
        : '—';
    const mem = fpm
        ? `<span class="pd-mono">${escapeHtml(pdFmtMb(live.rss_mb))}</span><div class="pd-sub pd-mono">${live.avg_rss_mb != null ? escapeHtml(pdFmtMb(live.avg_rss_mb)) + t(' / عملية') : '—'}</div>`
        : '—';
    const approx = live.cpu_source === 'lifetime';
    const cpu = fpm
        ? `<span class="pd-mono" ${approx ? t('title="تقدير: متوسط استهلاك العمليات منذ ولادتها (العيّنة لم تلتقط شيئاً)"') : ''}>${approx ? '≈' : ''}${escapeHtml(pdPct(live.cpu_pct))}</span>`
        : '—';
    const hits = sat
        ? `<span class="pd-mono ${Number(sat.d1) > 0 ? 'pd-red' : ''}">${escapeHtml(pdNum(sat.d1))}</span> / <span class="pd-mono ${Number(sat.d7) > 0 ? 'pd-red' : ''}">${escapeHtml(pdNum(sat.d7))}</span>${sat.partial ? `<div class="pd-sub">${t('السجل مقتطع')}</div>` : ''}`
        : '<span class="pd-muted">—</span>';
    const alias = Array.isArray(d.aliases) && d.aliases.length ? ` · +${d.aliases.length}` : '';
    return `<tr class="pd-row${open ? ' open' : ''}${fpm ? '' : ' pd-nofpm'}" data-idx="${i}">
        <td><span class="pd-caret">${open ? '▾' : '▸'}</span><span class="pd-dom pd-mono">${escapeHtml(d.domain)}</span>${d.is_wordpress ? '<span class="pd-badge wp">WP</span>' : ''}
            <div class="pd-sub">${escapeHtml(d.user || '')} · ${escapeHtml(PD_TYPES[d.type] || d.type || '')}${escapeHtml(alias)}</div></td>
        <td>${php}</td>
        <td>${pm}${cgi}</td>
        <td>${procs}</td>
        <td>${mem}</td>
        <td>${cpu}</td>
        <td>${hits}</td>
        <td>${fpm ? slowBadge(d.slowlog) : '—'}</td>
    </tr>${open ? `<tr class="pd-detail" data-detail="${i}"><td colspan="8">${detailHtml(d, i)}</td></tr>` : ''}`;
}

function listHtml(items, fmt) {
    if (!Array.isArray(items) || items.length === 0) return '<div class="pd-muted" style="font-size:12px">—</div>';
    return `<ul class="pd-list">${items.map(fmt).join('')}</ul>`;
}

function detailHtml(d, i) {
    const p = d.pool;
    // PHP-FPM مُعطَّل لهذا الدومين (.conf.save) — تُحسب هنا أيضاً: rowHtml دالة أخرى
    const fpmOff = d.fpm_disabled === true;
    const sl = d.slowlog;
    const rq = d.requests;
    const wp = d.wp;

    const poolSec = p ? `
        <div><div class="pd-sec-title">${t('إعداد الـ pool')} <span class="pd-mono pd-muted">[${escapeHtml(p.name)}]</span></div>
            <table class="pd-kv">${PD_POOL_ROWS.map(([k, label]) => `<tr><td class="pd-mono">${escapeHtml(label)}</td>
                <td class="pd-mono" style="overflow-wrap:anywhere">${escapeHtml(p[k] ?? '—')}</td><td>${srcBadge(p.sources?.[k])}</td></tr>`).join('')}</table>
            <div class="pd-sub pd-mono" style="margin-top:6px;overflow-wrap:anywhere">${escapeHtml(p.conf || '')}</div>
            ${Array.isArray(p.pending_rebuild) && p.pending_rebuild.length ? `<div class="pd-sub" style="color:var(--warning)">${t('قيم مخصصة لم تُطبَّق بعد: {0}', escapeHtml(p.pending_rebuild.join(', ')))}</div>` : ''}
        </div>` : `<div><div class="pd-sec-title">${t('إعداد الـ pool')}</div><div class="pd-muted" style="font-size:12px">${fpmOff ? t('ملف المجموعة محفوظ بـ .conf.save — لا قيمة واحدة هنا سارية المفعول الآن.') : t('لا يوجد pool لـ PHP-FPM لهذا الدومين (قد يعمل بـ CGI/LSAPI أو غير مفعّل).')}</div></div>`;

    let slowBody;
    if (!sl) {
        slowBody = '<div class="pd-muted" style="font-size:12px">—</div>';
    } else if ((Number(sl.entries) || 0) === 0) {
        slowBody = `<div class="pd-muted" style="font-size:12px">${sl.enabled ? t('مفعّل ولا طلبات بطيئة مسجّلة بعد.') : t('معطّل — فعّله لمعرفة السكربت والإضافة المسؤولة عن الطلبات البطيئة.')}</div>`;
    } else {
        const days = sl.per_day && typeof sl.per_day === 'object' ? Object.entries(sl.per_day) : [];
        slowBody = `
            <div class="pd-sub">${t('{0} طلب بطيء في السجل · {1} خلال 24 ساعة · {2} خلال 7 أيام', escapeHtml(pdNum(sl.entries)), escapeHtml(pdNum(sl.d1)), escapeHtml(pdNum(sl.d7)))}</div>
            <div class="pd-sec-title" style="margin-top:8px">${t('الإضافات/القوالب في مكدّس الاستدعاءات')}</div>
            ${listHtml(sl.top_plugins, x => `<li><span><span class="pd-mono">${escapeHtml(x.name)}</span> <span class="pd-muted">(${escapeHtml(x.type)})</span></span>
                <span class="pd-mono" title="${t('عدد الطلبات · منها الأعمق')}">${escapeHtml(pdNum(x.count))} · ${escapeHtml(pdNum(x.innermost))}</span></li>`)}
            <div class="pd-sec-title" style="margin-top:8px">${t('السكربتات')}</div>
            ${listHtml(sl.top_scripts, x => `<li><span class="pd-mono">${escapeHtml(x.name)}</span><span class="pd-mono">${escapeHtml(pdNum(x.count))}</span></li>`)}
            <div class="pd-sec-title" style="margin-top:8px">${t('الدوال (أعمق إطار)')}</div>
            ${listHtml(sl.top_functions, x => `<li><span class="pd-mono">${escapeHtml(x.name)}</span><span class="pd-mono">${escapeHtml(pdNum(x.count))}</span></li>`)}
            ${days.length ? `<div class="pd-sub" style="margin-top:6px">${t('لكل يوم:')} <span class="pd-mono">${escapeHtml(days.map(([k, v]) => `${k}: ${v}`).join(' · '))}</span></div>` : ''}`;
    }
    const busy = pdBusy === d.domain;
    let ctl = '';
    if (p) {
        ctl = sl && sl.enabled
            ? `<div class="pd-slow-ctl"><span class="pd-badge on">${t('مفعّل {0}s', escapeHtml(pdNum(sl.timeout)))}</span>
                <button type="button" class="btn btn-ghost btn-sm pd-slow-act" data-idx="${i}" data-act="off" ${pdBusy ? 'disabled' : ''}>${t('{0}إيقاف', busy ? '<span class="pd-spin"></span>' : '')}</button></div>`
            : `<div class="pd-slow-ctl"><label class="pd-sub" for="pd-sec-${i}">${t('سجّل كل طلب أبطأ من')}</label>
                <select class="pd-sec" id="pd-sec-${i}"><option value="3">${t('3 ث')}</option><option value="5" selected>${t('5 ث')}</option><option value="10">${t('10 ث')}</option></select>
                <button type="button" class="btn btn-primary btn-sm pd-slow-act" data-idx="${i}" data-act="on" ${pdBusy ? 'disabled' : ''}>${t('{0}تفعيل سجل البطء', busy ? '<span class="pd-spin"></span>' : '')}</button></div>`;
    }
    const slowSec = `<div><div class="pd-sec-title">${t('سجل البطء {0}', sl?.path ? `<span class="pd-mono pd-muted" style="font-weight:400">${escapeHtml(sl.path)}</span>` : '')}</div>${slowBody}${ctl}</div>`;

    let reqSec;
    if (rq) {
        const base = Number(rq.dynamic) > 0 ? Number(rq.dynamic) : Number(rq.total) || 0;
        reqSec = `<div><div class="pd-sec-title">${t('مزيج الطلبات')} <span class="pd-muted" style="font-weight:400">${t('({0} سطرًا · {1} · {2} طلب PHP من {3})', escapeHtml(pdNum(rq.lines)), escapeHtml(pdWindowAr(rq.hours)), escapeHtml(pdNum(rq.dynamic)), escapeHtml(pdNum(rq.total)))}</span></div>
            <div class="pd-sub">${t('الأعداد أدناه للنافذة المرصودة ({0})، لا ليوم كامل.', escapeHtml(pdWindowAr(rq.hours)))}</div>
            ${PD_REQ.map(([k, label]) => {
                const n = Number(rq[k]) || 0;
                const pc = base > 0 ? n / base * 100 : 0;
                return barRow(label, pc, `${n} · ${pc.toFixed(1)}%`, k === 'xmlrpc' || k === 'wp_cron' ? 'mysql' : 'php');
            }).join('')}
            <div class="pd-sub pd-static-miss" style="margin-top:6px">${t('ملفات ثابتة غير موجودة (301/404):')} <span class="pd-mono">${
                escapeHtml(pdNum(rq.static_missing ?? 0))}</span> ${t('طلب ·')} <span class="pd-mono">${escapeHtml(pdNum(rq.static_missing_pct ?? 0))}%</span>${
                Number(rq.static_missing_per_hour) > 0 ? ` <span class="pd-muted">${t('(~{0} طلب/ساعة)', escapeHtml(pdNum(rq.static_missing_per_hour)))}</span>` : ''
                } <span class="pd-muted">${t('— كل واحد منها يُقلع PHP اليوم')}</span></div>
            <div class="pd-sub" style="margin-top:6px">${t('بشر مقابل زواحف:')} <span class="pd-mono">${escapeHtml(pdNum(rq.bot_pct ?? 0))}%</span> ${t('زواحف{0}', 
                Number(rq.bot_per_hour) > 0 ? ` <span class="pd-muted">${t('(~{0} طلب/ساعة)', escapeHtml(pdNum(rq.bot_per_hour)))}</span>` : '')}</div>
            <div class="pd-sec-title" style="margin-top:8px">${t('أكثر الزواحف (bots)')}</div>
            ${listHtml(rq.top_bots, x => `<li><span><span class="pd-mono">${escapeHtml(t(x.name))}</span> <span class="pd-muted">(${
                escapeHtml(PD_BOT_KIND[x.kind] || PD_BOT_KIND.other)})</span></span>
                <span class="pd-mono" title="${t('عدد الطلبات في النافذة · المعدّل بالساعة')}">${escapeHtml(pdNum(x.count))}${
                x.per_hour == null ? '' : t(' · ~{0}/س', escapeHtml(pdNum(x.per_hour)))}</span></li>`)}
        </div>`;
    } else {
        reqSec = `<div><div class="pd-sec-title">${t('مزيج الطلبات')}</div><div class="pd-muted" style="font-size:12px">${d.is_wordpress
            ? t('يُحلَّل سجل الوصول لأعلى 10 مواقع ووردبريس استهلاكًا فقط (أو لم يُعثر على السجل).')
            : t('ليس موقع ووردبريس.')}</div></div>`;
    }

    const yes = (v) => v === true ? t('نعم') : v === false ? t('لا') : '—';
    const wpSec = wp ? `<div><div class="pd-sec-title">${t('إعدادات ووردبريس')}</div><table class="pd-kv">
            <tr><td class="pd-mono">DISABLE_WP_CRON</td><td>${yes(wp.disable_wp_cron)}</td></tr>
            <tr><td class="pd-mono">WP_MEMORY_LIMIT</td><td class="pd-mono">${escapeHtml(wp.wp_memory_limit ?? '—')}</td></tr>
            <tr><td class="pd-mono">WP_CACHE</td><td>${yes(wp.wp_cache)}</td></tr>
            <tr><td class="pd-mono">object-cache.php</td><td>${wp.object_cache?.present ? `${t('نعم')} <span class="pd-mono">(${escapeHtml(wp.object_cache.kind || '?')})</span>` : t('لا')}</td></tr>
        </table></div>` : '';

    const c = d.churn;
    const fs = d.fpm_status;
    let fpmSec = '';
    // أولاً: PHP-FPM مُعطَّل للدومين. في هذه الحالة p = null دائماً (لا ملف مجموعة
    // حيّ)، فلو بقي الشرط if (p) لما ظهرت الملاحطة أبداً — وهي أهم ما يحتاجه
    // المستخدم هنا: كل ميزة ضبط لكل دومين معطّلة ولا يعرف أين يُعيد التفعيل.
    if (fpmOff) {
        fpmSec = `<div class="pd-fpm"><div class="pd-sec-title">${t('PHP-FPM لهذا الدومين')}</div>
            <div data-k="fpm-off-note" style="font-size:12px;line-height:1.8">${icon('alert', 'ico-xs')} ${escapeHtml(d.fpm_disabled_note || '')}
            ${d.fpm_saved_conf ? `<div class="pd-mono pd-muted" style="margin-top:4px">${escapeHtml(d.fpm_saved_conf)}</div>` : ''}
            <div class="pd-muted" style="margin-top:4px">${t('لإعادة التفعيل: WHM ← MultiPHP Manager ← اختر الدومين ← PHP-FPM = On. حتى ذلك الحين لا يوجد ما يُقاس أو يُضبط هنا: كل أرقام المجموعة ستبقى أصفاراً بحكم اللزوم.')}</div>
            </div></div>`;
    } else if (p) {
        if (fs) {
            const pr = fs.per_request || {};
            const uriList = (rows) => listHtml(rows, x => `<li><span><span class="pd-mono">${escapeHtml(x.method || '')} ${escapeHtml(x.uri)}</span>
                <span class="pd-sub pd-mono">${escapeHtml(x.script || '')}</span></span><span class="pd-mono">${escapeHtml(pdNum(x.duration_ms))} ms</span></li>`);
            fpmSec = `<div class="pd-fpm"><div class="pd-sec-title">${t('صفحة حالة PHP-FPM (الآن)')}</div>
                <table class="pd-kv">
                    <tr><td>${t('الطابور الآن / أقصى طابور')}</td><td class="pd-mono${Number(fs.listen_queue) > 0 ? ' pd-red' : ''}" data-k="queue">${escapeHtml(pdNum(fs.listen_queue))} / ${escapeHtml(pdNum(fs.max_listen_queue))}</td></tr>
                    <tr><td>${t('مشغولة / الكل · أقصى مشغولة')}</td><td class="pd-mono" data-k="active">${escapeHtml(pdNum(fs.active))} / ${escapeHtml(pdNum(fs.total))} · ${escapeHtml(pdNum(fs.max_active))}</td></tr>
                    <tr><td>${t('بلوغ max_children منذ البدء')}</td><td class="pd-mono${Number(fs.max_children_reached) > 0 ? ' pd-red' : ''}" data-k="reached">${escapeHtml(pdNum(fs.max_children_reached))} <span class="pd-muted">${t('(منذ {0})', escapeHtml(fs.start_time || '—'))}</span></td></tr>
                    <tr><td>${t('طلبات بطيئة · مقبولة')}</td><td class="pd-mono">${escapeHtml(pdNum(fs.slow_requests))} · ${escapeHtml(pdNum(fs.accepted_conn))}</td></tr>
                    <tr><td>${t('لكل طلب: معالج متوسط / p95')}</td><td class="pd-mono" data-k="reqcpu">${pr.avg_cpu_pct != null ? escapeHtml(pdNum(pr.avg_cpu_pct)) + '%' : '—'} / ${pr.p95_cpu_pct != null ? escapeHtml(pdNum(pr.p95_cpu_pct)) + '%' : '—'}</td></tr>
                    <tr><td>${t('لكل طلب: ذاكرة · مدة')}</td><td class="pd-mono" data-k="reqmem">${pr.avg_mem_mb != null ? escapeHtml(pdNum(pr.avg_mem_mb)) + ' MB' : '—'} · ${pr.avg_duration_ms != null ? escapeHtml(pdNum(pr.avg_duration_ms)) + ' ms' : '—'}</td></tr>
                </table>
                <div class="pd-sec-title" style="margin-top:8px">${t('أبطأ الطلبات الجارية')}</div><div data-k="slow-current">${uriList(fs.slowest_current)}</div>
                <div class="pd-sec-title" style="margin-top:8px">${t('أبطأ الطلبات الأخيرة')}</div><div data-k="slow-recent">${uriList(fs.slowest_recent)}</div>
            </div>`;
        } else {
            fpmSec = `<div class="pd-fpm"><div class="pd-sec-title">${t('صفحة حالة PHP-FPM')}</div>
                <div class="pd-muted" style="font-size:12px">${t('غير متاحة:')} <span class="pd-mono">${escapeHtml(d.fpm_status_reason || '—')}</span></div></div>`;
        }
    }
    let churnSec = '';
    if (c) {
        const sig = c.signals_24h && typeof c.signals_24h === 'object' ? Object.entries(c.signals_24h) : [];
        const ver = (Array.isArray(pdData?.versions) ? pdData.versions : []).find(v => v && v.version === d.php_version);
        const el = ver?.error_log;
        const high = (Number(c.per_hour) || 0) >= PD_CHURN_HIGH;
        const ageB = pdChurnFromAges(c);
        const srcTxt = { log: t('من السجل'), ages: t('من أعمار العمليات الحية'), both: t('السجل + الأعمار') }[c.source] || '';
        churnSec = `<div class="pd-churn"><div class="pd-sec-title">${t('⟳ ولادة العمليات (churn)')} <span class="pd-muted" style="font-weight:400" data-k="source">${escapeHtml(srcTxt)}</span>
                ${c.warming_up ? `<span class="pd-badge warming">${t('قيد الإحماء — أعد القياس بعد 10 دقائق')}</span>` : ''}</div>
            <table class="pd-kv">
                <tr><td>${t('ولادات / ساعة')}</td><td class="pd-mono${high ? ' pd-red' : ''}" data-k="per_hour">${ageB ? '~' : ''}${escapeHtml(pdNum(c.per_hour))}</td></tr>
                <tr><td>${t('من السجل (منذ آخر إعادة تحميل) · من الأعمار')}</td><td class="pd-mono" data-k="rates">${escapeHtml(pdNum(c.log_per_hour))} · ${c.estimated_per_hour_from_ages != null ? '~' + escapeHtml(pdNum(c.estimated_per_hour_from_ages)) : '—'}</td></tr>
                <tr><td>${t('أعمار العمليات الحية: متوسط · وسيط · أدنى')}</td><td class="pd-mono" data-k="ages">${Number(c.age_n) > 0
                    ? `${t('{0} · {1} · {2} ث', escapeHtml(pdNum(c.age_avg_s)), escapeHtml(pdNum(c.age_median_s)), escapeHtml(pdNum(c.age_min_s)))} <span class="pd-muted">${t('({0} عمليات)', escapeHtml(pdNum(c.age_n)))}</span>`
                    : '—'}</td></tr>
                <tr><td>${t('آخر ساعة · آخر 24 ساعة')}</td><td class="pd-mono">${escapeHtml(pdNum(c.respawns_1h))} · ${escapeHtml(pdNum(c.respawns_24h))}</td></tr>
                <tr><td>${t('متوسط عمر العملية · الوسيط')}</td><td class="pd-mono" data-k="avg_life">${c.avg_life_s != null ? escapeHtml(pdNum(c.avg_life_s)) + t(' ث') : '—'} · ${c.median_life_s != null ? escapeHtml(pdNum(c.median_life_s)) + t(' ث') : '—'}</td></tr>
                <tr><td>${t('خروج برمز غير صفري')}</td><td class="pd-mono">${escapeHtml(pdNum(c.nonzero_exits_24h))}</td></tr>
                <tr><td>${t('إشارات (24 س)')}</td><td class="pd-mono${sig.length ? ' pd-red' : ''}" data-k="signals">${sig.length ? escapeHtml(sig.map(([k, v]) => `${k} × ${v}`).join(t('، '))) : '0'}${Number(c.signals_7d) > 0 ? ` <span class="pd-muted">${t('({0} خلال 7 أيام)', escapeHtml(pdNum(c.signals_7d)))}</span>` : ''}</td></tr>
                <tr><td>${t('انتهاء المهلة (request_terminate_timeout)')}</td><td class="pd-mono">${escapeHtml(pdNum(c.timeouts_24h))}</td></tr>
                ${el ? `<tr><td>${t('سجل FPM للإصدار')}</td><td class="pd-mono">${t('{0} MB · {1} إعادة تحميل/24 س', escapeHtml(pdNum(el.size_mb)), escapeHtml(pdNum(el.reloads_24h)))}</td></tr>` : ''}
            </table>
            ${c.log_blind && c.log_blind_note ? `<div class="pd-sub pd-blind" data-k="blind">ℹ️ ${escapeHtml(c.log_blind_note)}</div>` : ''}
            ${Number(c.covered_hours) < 24 ? `<div class="pd-sub">${t('نافذة السجل {0} ساعة (منذ آخر إعادة تحميل أو بداية السجل)', escapeHtml(pdNum(c.covered_hours)))}</div>` : ''}
        </div>`;
    }

    return `<div class="pd-grid">${poolSec}${fpmSec}${churnSec}${slowSec}${reqSec}${wpSec}</div>${p ? tuneHtml(d, i) : ''}`;
}

// المعدل مأخوذ من أعمار العمليات (لا من السجل) → يُعرض بـ ~
function pdChurnFromAges(c) {
    if (!c) return false;
    const est = Number(c.estimated_per_hour_from_ages);
    return Number.isFinite(est) && c.estimated_per_hour_from_ages !== null && est > 0 && est >= (Number(c.log_per_hour) || 0);
}

// ── التفاعل ────────────────────────────────────────────────────────────────
function onDiagClick(e) {
    if (e.target.closest('#pd-refresh')) { loadDiagnostics(true); return; }
    const go = e.target.closest('.pd-goto');
    if (go) {
        const d = pdRows[Number(go.dataset.idx)];
        if (!d) return;
        pdOpen.add(d.domain);
        renderTable();
        document.querySelector(`#pd-body tr.pd-row[data-idx="${Number(go.dataset.idx)}"]`)?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
        return;
    }
    const opc = e.target.closest('.pd-opc-measure');
    if (opc) { opcacheMeasure(String(opc.dataset.ver || '')); return; }
    const act = e.target.closest('.pd-slow-act');
    if (act) { slowlogAction(Number(act.dataset.idx), act.dataset.act); return; }
    const recApply = e.target.closest('.pd-rec-apply');
    if (recApply) { openTune(Number(recApply.dataset.idx), true); return; }
    const tb = e.target.closest('.pd-tune-btn');
    if (tb) {
        const idx = Number(tb.dataset.idx);
        if (tb.dataset.act === 'open') openTune(idx, false);
        else if (tb.dataset.act === 'apply') tuneApply(idx, false);
        else if (tb.dataset.act === 'reset') tuneApply(idx, true);
        else if (tb.dataset.act === 'cancel') { pdTune.delete(pdRows[idx]?.domain); renderTable(); }
        return;
    }
    if (e.target.closest('select, button, a, input, label')) return;
    const row = e.target.closest('#pd-body tr.pd-row');
    if (row) {
        const d = pdRows[Number(row.dataset.idx)];
        if (!d) return;
        if (pdOpen.has(d.domain)) pdOpen.delete(d.domain); else pdOpen.add(d.domain);
        renderTable();
    }
}

function showActionOutput(title, text) {
    const wrap = document.getElementById('pd-out-wrap');
    const titleEl = document.getElementById('pd-out-title');
    const o = document.getElementById('pd-out');
    if (!wrap || !o) return;
    wrap.hidden = false;
    if (titleEl) titleEl.textContent = title;
    o.textContent = text || t('(لا مخرجات)');   // مخرجات خام → textContent دائمًا
    const note = document.getElementById('pd-out-note');
    if (note) note.hidden = true;
}

async function slowlogAction(idx, act) {
    const d = pdRows[idx];
    if (!d || pdBusy || (act !== 'on' && act !== 'off')) return;
    let seconds = null;
    if (act === 'on') {
        seconds = Number(document.getElementById(`pd-sec-${idx}`)?.value);
        if (![3, 5, 10].includes(seconds)) return;
    }
    const title = act === 'on' ? t('تفعيل سجل البطء: {0}', d.domain) : t('إيقاف سجل البطء: {0}', d.domain);
    const msg = act === 'on'
        ? t('سيُسجَّل كل طلب PHP لهذا الدومين يتجاوز {0} ثوانٍ مع مكدّس الاستدعاءات (لمعرفة الإضافة المسؤولة). ', seconds)
          + t('يُكتب تخصيص الدومين في cPanel ويُعاد توليد إعداد الـ pool ثم تُعاد تشغيل خدمة PHP-FPM بسرعة — ')
          + t('قد تتأخر الطلبات الجارية (لهذا الموقع وغيره) لثانية أو اثنتين. يمكن التراجع من سجل التغييرات.')
        : t('سيُوقف سجل البطء لهذا الدومين ثم تُعاد تشغيل خدمة PHP-FPM بسرعة (ثانية أو اثنتان). يبقى السجل القديم على القرص.');
    const ok = await showConfirm(title + t('؟'), msg);
    if (!ok) return;

    const gen = pdGen;
    pdBusy = d.domain;
    renderTable();
    showActionOutput(title, t('جارٍ التنفيذ…'));
    try {
        const res = await API.setPhpSlowlog(d.domain, act, seconds);
        showActionOutput(title, res?.output);
        showToast(title, 'success');
    } catch (err) {
        showActionOutput(title, err?.data?.output || err.message || String(err));
        showToast(t('فشل: {0}', title), 'error');
    } finally {
        pdBusy = null;
        if (gen === pdGen) {
            renderTable();
            loadDiagnostics(true, gen);
        }
    }
}

// ══ ⚙️ ضبط PHP-FPM لهذا الموقع ══════════════════════════════════════════════
function tuneHtml(d, i) {
    const st = pdTune.get(d.domain);
    const busy = pdBusy === d.domain;
    if (!st) {
        return `<div class="pd-tune" data-domain-idx="${i}"><button type="button" class="btn btn-ghost btn-sm pd-tune-btn" data-act="open" data-idx="${i}" ${pdBusy ? 'disabled' : ''}>${t('ضبط PHP-FPM لهذا الموقع')}</button></div>`;
    }
    if (st.loading) {
        return `<div class="pd-tune"><span class="pd-muted">${t('جارٍ حساب القيم المقترحة…')}</span></div>`;
    }
    if (st.error) {
        return `<div class="pd-tune"><span class="pd-red">${escapeHtml(st.error)}</span>
            <button type="button" class="btn btn-ghost btn-sm pd-tune-btn" data-act="cancel" data-idx="${i}">${t('إغلاق')}</button></div>`;
    }
    const data = st.data || {};
    const lim = data.limits || {};
    const dyn = st.values.pm === 'dynamic';
    const rows = PD_TUNE_FIELDS.map(([k, label]) => {
        const cur = data.current?.[k] || {};
        const sug = data.suggested?.[k] || {};
        const val = st.values[k];
        const hidden = PD_TUNE_SPARES.has(k) && !dyn;
        let input;
        if (k === 'pm') {
            input = `<select class="pd-tune-in" data-k="pm" data-idx="${i}">${['ondemand', 'dynamic', 'static'].map(o =>
                `<option value="${o}"${val === o ? ' selected' : ''}>${o}</option>`).join('')}</select>`;
        } else {
            const [mn, mx] = Array.isArray(lim[k]) ? lim[k] : [0, 100000];
            input = `<input type="number" class="pd-tune-in pd-mono" data-k="${k}" data-idx="${i}" min="${Number(mn)}" max="${Number(mx)}" step="1"
                value="${val === null || val === undefined ? '' : escapeHtml(val)}" placeholder="—">`;
        }
        const changed = val !== null && val !== undefined && val !== '' && String(val) !== String(cur.value ?? '');
        return `<tr class="pd-tune-row${hidden ? ' pd-hide' : ''}${changed ? ' changed' : ''}" data-k="${k}">
            <td class="pd-mono">${escapeHtml(label)}</td>
            <td class="pd-mono">${escapeHtml(cur.value ?? '—')} ${srcBadge(cur.source)}</td>
            <td>→</td><td>${input}</td>
            <td class="pd-tune-why">${escapeHtml(sug.reason || '')}</td></tr>`;
    }).join('');
    const rk = data.risk || {};
    const calc = data.calc || {};
    return `<div class="pd-tune pd-tune-open" data-domain-idx="${i}">
        <div class="pd-sec-title">${t('ضبط PHP-FPM لهذا الموقع')} <span class="pd-muted" style="font-weight:400">${t('(القيم مقترحة من التشخيص — عدّلها قبل التطبيق)')}</span></div>
        <div class="pd-sub">${t('حدّ الذاكرة')} <span class="pd-mono">${escapeHtml(pdNum(calc.memory_cap))}</span> ${t('· حدّ المعالج')} <span class="pd-mono">${escapeHtml(pdNum(calc.cpu_cap))}</span>
            ${t('({0} × {1}) · ذاكرة كل الـ pools عند الحد للقيمة المقترحة', escapeHtml(pdNum(calc.cores)), escapeHtml(pdNum(calc.per_core)))}
            <span class="pd-mono">${escapeHtml(pdNum(rk.memory_needed_mb))} / ${escapeHtml(pdNum(rk.memory_limit_mb))} MB</span></div>
        <table class="pd-kv pd-tune-table"><thead><tr><th>${t('التوجيه')}</th><th>${t('الحالي')}</th><th></th><th>${t('الجديد')}</th><th>${t('السبب')}</th></tr></thead><tbody>${rows}</tbody></table>
        <div class="pd-sub pd-tune-hint"${dyn ? '' : ' hidden'}>${t('في dynamic: max_spare_servers أقل من max_children يجعل PHP-FPM يقتل العمليات الخاملة فوقه ثم يعيد ولادتها مع كل موجة زيارات — ولا يظهر ذلك في سجل الأخطاء.')}</div>
        <div class="pd-slow-ctl">
            <button type="button" class="btn btn-primary btn-sm pd-tune-btn" data-act="apply" data-idx="${i}" ${pdBusy ? 'disabled' : ''}>${t('{0}تطبيق', busy ? '<span class="pd-spin"></span>' : '')}</button>
            <button type="button" class="btn btn-ghost btn-sm pd-tune-btn" data-act="reset" data-idx="${i}" ${pdBusy ? 'disabled' : ''}>${t('إعادة لقيم cPanel')}</button>
            <button type="button" class="btn btn-ghost btn-sm pd-tune-btn" data-act="cancel" data-idx="${i}">${t('إلغاء')}</button>
        </div>
    </div>`;
}

async function openTune(idx, scroll) {
    const d = pdRows[idx];
    if (!d || !d.pool) return;
    pdOpen.add(d.domain);
    pdTune.set(d.domain, { loading: true, values: {} });
    renderTable();
    const gen = pdGen;
    try {
        const data = await API.getPhpPoolSuggest(d.domain);
        if (gen !== pdGen) return;
        const values = {};
        PD_TUNE_FIELDS.forEach(([k]) => {
            const v = data?.suggested?.[k]?.value;
            values[k] = v === undefined ? null : v;
        });
        pdTune.set(d.domain, { data, values });
    } catch (err) {
        if (gen !== pdGen) return;
        pdTune.set(d.domain, { error: t('تعذّر حساب الاقتراح: ') + (err.message || err), values: {} });
    }
    renderTable();
    if (scroll) {
        const i = pdRows.findIndex(x => x.domain === d.domain);
        document.querySelector(`#pd-body .pd-tune[data-domain-idx="${i}"]`)?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
    }
}

function onTuneInput(el) {
    const d = pdRows[Number(el.dataset.idx)];
    const st = d && pdTune.get(d.domain);
    if (!st || !st.values) return;
    const k = el.dataset.k;
    st.values[k] = k === 'pm' ? el.value : (el.value === '' ? null : Number(el.value));
    if (k === 'pm') {
        // حقول الاحتياط تظهر مع dynamic فقط — وتُعبّأ تلقائياً: start = min = max(2, ⌈mc/4⌉)، max_spare = mc
        const box = el.closest('.pd-tune');
        const dyn = el.value === 'dynamic';
        box?.querySelectorAll('.pd-tune-row').forEach(r => {
            if (PD_TUNE_SPARES.has(r.dataset.k)) r.classList.toggle('pd-hide', !dyn);
        });
        const hint = box?.querySelector('.pd-tune-hint');
        if (hint) hint.hidden = !dyn;
        if (dyn) {
            const mc = Math.max(1, Number(st.values.pm_max_children) || Number(st.data?.current?.pm_max_children?.value) || 5);
            const sp = pdDeriveSpares(mc);
            Object.entries(sp).forEach(([sk, sv]) => {
                st.values[sk] = sv;
                const inp = box?.querySelector(`.pd-tune-in[data-k="${sk}"]`);
                if (inp) inp.value = String(sv);
            });
        }
    }
}

// نفس PhpPoolTuning::deriveSpares
function pdDeriveSpares(mc) {
    const s = Math.min(mc, Math.max(2, Math.ceil(mc / 4)));
    return { pm_start_servers: s, pm_min_spare_servers: s, pm_max_spare_servers: mc };
}

function tuneChanges(st) {
    const cur = st.data?.current || {};
    const dyn = st.values.pm === 'dynamic';
    const out = [];
    PD_TUNE_FIELDS.forEach(([k, label]) => {
        if (PD_TUNE_SPARES.has(k) && !dyn) return;
        const v = st.values[k];
        if (v === null || v === undefined || v === '') return;
        if (String(v) === String(cur[k]?.value ?? '')) return;
        out.push({ k, label, from: cur[k]?.value ?? '—', to: v });
    });
    return out;
}

async function tuneApply(idx, reset) {
    const d = pdRows[idx];
    const st = d && pdTune.get(d.domain);
    if (!d || pdBusy || (!reset && (!st || !st.values))) return;
    let body;
    let title;
    let msg;
    const rk = st?.data?.risk || {};
    const restartNote = t('سيُعاد توليد إعداد الـ pool ثم تُعاد تشغيل خدمة PHP-FPM لكل المواقع لثوانٍ قليلة. يمكن التراجع من سجل التغييرات.');
    if (reset) {
        title = t('إعادة {0} لقيم cPanel', d.domain);
        msg = t('ستُحذف كل تخصيصات الـ pool لهذا الموقع (pm = ondemand · max_children = 5 · max_requests = 20 · idle = 10). ') + restartNote;
        body = { domain: d.domain, reset: true };
    } else {
        const changes = tuneChanges(st);
        if (changes.length === 0) { showToast(t('لا تغييرات على القيم الحالية'), 'info'); return; }
        const settings = {};
        changes.forEach(c => { settings[c.k] = c.to; });
        title = t('ضبط PHP-FPM: {0}', d.domain);
        const mcNew = Number(settings.pm_max_children ?? st.data?.current?.pm_max_children?.value);
        const riskTxt = mcNew === Number(rk.new_max_children)
            ? t(' الخطر: ذاكرة كل الـ pools عند الحد {0} من {1} MB المسموحة، max_children {2} مقابل حدّ المعالج {3}.', pdNum(rk.memory_needed_mb), pdNum(rk.memory_limit_mb), mcNew, pdNum(rk.cpu_cap))
            : t(' أرقام الخطر لهذه القيمة تُحسب عند التطبيق.');
        msg = t('التغييرات: ') + changes.map(c => `${c.label}: ${c.from} → ${c.to}`).join(t('؛ ')) + '. ' + restartNote + riskTxt;
        body = { domain: d.domain, settings };
    }
    if (!await showConfirm(title + t('؟'), msg)) return;

    const gen = pdGen;
    pdBusy = d.domain;
    renderTable();
    showActionOutput(title, t('جارٍ التنفيذ…'));
    try {
        let res;
        try {
            res = await API.applyPhpPool(body);
        } catch (err) {
            if (!err?.data?.needs_confirm) throw err;
            // 422 من بوابة الخطر: تأكيد صريح ثانٍ بالأرقام ثم إعادة الإرسال مع confirm_risk
            const r = err.data.risk || {};
            const ok = await showConfirm(t('قيمة خطرة — تأكيد صريح'),
                (Array.isArray(r.messages) ? r.messages.join(' ') : String(err.message || ''))
                + t(' (ذاكرة مطلوبة {0} MB من {1} · حدّ المعالج {2}). هل تريد التطبيق رغم ذلك؟', pdNum(r.memory_needed_mb), pdNum(r.mem_total_mb), pdNum(r.cpu_cap)));
            if (!ok) { showActionOutput(title, t('أُلغي: القيمة تتجاوز حدود السيرفر الآمنة.')); return; }
            res = await API.applyPhpPool({ ...body, confirm_risk: true });
        }
        showActionOutput(title, res?.output);
        const note = document.getElementById('pd-out-note');
        if (note) { note.textContent = PD_TUNE_NOTE; note.hidden = false; }
        showToast(title, 'success');
        pdTune.delete(d.domain);
    } catch (err) {
        showActionOutput(title, err?.data?.output || err.message || String(err));
        showToast(t('فشل: {0}', title), 'error');
    } finally {
        pdBusy = null;
        if (gen === pdGen) {
            renderTable();
            loadDiagnostics(true, gen);
        }
    }
}

// ══ بروفايلات PHP ═════════════════════════════════════════════════════════

const PROFILES = [
    { id: 'light',  label: t('خفيف'),   icon: 'moon',  desc: t('مواقع صغيرة / استضافة مشتركة'),  memory: '256M',  exec: 60 },
    { id: 'medium', label: t('متوسط'),  icon: 'gauge',  desc: t('VPS / مواقع WordPress متوسطة'),   memory: '512M',  exec: 120 },
    { id: 'high',   label: t('عالٍ'),   icon: 'bolt',  desc: t('سيرفر مخصص / WooCommerce'),        memory: '1024M', exec: 300 },
    // 'custom' أُزيل: الـ backend يقبل light|medium|high فقط
];


function buildHTML() {
    const profileCards = PROFILES.map((p, i) => `
        <div class="mode-card" data-profile="${p.id}" id="php-profile-${p.id}" 
             onclick="window._phpSelectProfile('${p.id}')">
            <div class="mode-icon">${icon(p.icon)}</div>
            <div class="mode-name">${p.label}</div>
            <div class="mode-desc">${p.desc}</div>
            ${p.memory !== '—' ? `<div style="margin-top:8px;font-size:11px;color:var(--accent-light);font-family:var(--font-mono)">memory: ${p.memory} | exec: ${p.exec}s</div>` : ''}
        </div>
    `).join('');

    const tableRows = [
        ['memory_limit',              t('الذاكرة القصوى'),          '512M'],
        ['max_execution_time',        t('مهلة التنفيذ'),             '120'],
        ['upload_max_filesize',       t('أقصى حجم رفع'),             '128M'],
        ['opcache.memory_consumption',t('OPcache الذاكرة'),          '256'],
        ['opcache.max_accelerated_files',t('OPcache الملفات'),       '20000'],
        ['opcache.validate_timestamps',t('التحقق من التعديلات'),     'On'],
        ['realpath_cache_size',       'Realpath Cache',           '8192K'],
    ].map(([key, label, val]) => `
        <tr>
            <td class="mono" style="color:var(--accent-light)">${key}</td>
            <td>${label}</td>
            <td><span class="mono" style="color:var(--text-primary)">${val}</span></td>
        </tr>
    `).join('');

    return `
    <h2 class="section-title">${t('إدارة PHP')}
        <span class="section-sub">${t('اختر البروفايل المناسب لمتطلبات مواقعك')}</span>
    </h2>
    <div class="pd-profile-note" id="php-profile-note">${t('البروفايل يضبط إعدادات PHP (INI) وOPcache للإصدار كله؛ عدد العمليات لكل موقع يُضبط من تشخيص PHP ← ضبط PHP-FPM')}</div>

    <!-- Profile Selector -->
    <div class="grid-3" style="margin-bottom:24px">${profileCards}</div>

    <!-- Version + Apply -->
    <div class="card" style="margin-bottom:24px">
        <div class="card-header">
            <div class="card-title">${t('تطبيق البروفايل')}</div>
        </div>
        <div style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap">
            <div class="form-group" style="margin:0;flex:1;min-width:160px">
                <label class="form-label">${t('البروفايل المختار')}</label>
                <div id="selected-profile-display" style="font-size:16px;font-weight:700;color:var(--accent-light)">—</div>
            </div>
            <div class="form-group" style="margin:0;flex:1;min-width:160px">
                <label class="form-label">${t('إصدار PHP')}</label>
                <select class="form-select" id="php-version-select">
                    <option value="8.3">PHP 8.3</option>
                    <option value="8.4">PHP 8.4</option>
                </select>
            </div>
            <button class="btn btn-primary" id="apply-php-btn" disabled>
                ${t('تطبيق البروفايل')}
            </button>
        </div>

        <!-- High profile warning -->
        <div id="high-profile-warning" style="display:none;margin-top:16px;
             background:var(--warning-soft);border:1px solid var(--warning-border);
             border-radius:8px;padding:12px;font-size:13px;color:var(--warning)">
            ${t('بروفايل "عالٍ": OPcache كبير مع')} <code>opcache.revalidate_freq = 60</code> ${t('— الملفات المعدّلة (تحديثات ووردبريس والإضافات) تظهر خلال دقيقة.')}
        </div>
    </div>

    <!-- Values Table -->
    <div class="card">
        <div class="card-title" style="margin-bottom:16px">${t('القيم الفعلية للبروفايل المختار')}</div>
        <table class="audit-table">
            <thead><tr>
                <th>${t('المفتاح')}</th><th>${t('الوصف')}</th><th>${t('القيمة')}</th>
            </tr></thead>
            <tbody id="php-values-table">${tableRows}</tbody>
        </table>
    </div>`;
}

let selectedProfile = null;

function setupSlider() {
    window._phpSelectProfile = (profileId) => {
        selectedProfile = profileId;

        document.querySelectorAll('[data-profile]').forEach(c => c.classList.remove('selected'));
        document.getElementById(`php-profile-${profileId}`)?.classList.add('selected');

        const p = PROFILES.find(x => x.id === profileId);
        document.getElementById('selected-profile-display').textContent =
            p ? p.label : profileId;

        document.getElementById('apply-php-btn').disabled = !PROFILES.some(x => x.id === profileId);
        document.getElementById('high-profile-warning').style.display =
            profileId === 'high' ? '' : 'none';

        updateValuesTable(profileId);
    };

    document.getElementById('apply-php-btn').addEventListener('click', applyProfile);
}

const PROFILE_VALUES = {
    light:  { memory_limit:'256M', max_execution_time:'60', upload_max_filesize:'64M', 'opcache.memory_consumption':'128', 'opcache.max_accelerated_files':'10000', 'opcache.validate_timestamps':'On', realpath_cache_size:'4096K' },
    medium: { memory_limit:'512M', max_execution_time:'120', upload_max_filesize:'128M', 'opcache.memory_consumption':'256', 'opcache.max_accelerated_files':'20000', 'opcache.validate_timestamps':'On', realpath_cache_size:'8192K' },
    high:   { memory_limit:'1024M', max_execution_time:'300', upload_max_filesize:'512M', 'opcache.memory_consumption':'512', 'opcache.max_accelerated_files':'40000', 'opcache.validate_timestamps':t('On (كل 60 ث)'), realpath_cache_size:'16384K' },
};

function updateValuesTable(profileId) {
    const vals = PROFILE_VALUES[profileId];
    if (!vals) return;
    const tbody = document.getElementById('php-values-table');
    if (!tbody) return;

    tbody.querySelectorAll('tr').forEach(tr => {
        const key = tr.cells[0].textContent.trim();
        if (vals[key]) {
            const valEl = tr.cells[2].querySelector('span');
            if (valEl) valEl.textContent = vals[key];
        }
    });
}

async function applyProfile() {
    if (!selectedProfile) return;

    const version = document.getElementById('php-version-select').value;
    const p = PROFILES.find(x => x.id === selectedProfile);

    const confirmed = await showConfirm(
        t('تطبيق بروفايل PHP'),
        t('سيتم تطبيق بروفايل "{0}" على PHP {1} وإعادة تحميل PHP-FPM.', p?.label, version)
    );
    if (!confirmed) return;

    const btn = document.getElementById('apply-php-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ التطبيق...');

    try {
        await API.applyPhpProfile(selectedProfile, version);
        showToast(t('تم تطبيق بروفايل {0} على PHP {1}', p?.label, version), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تطبيق البروفايل');
    }
}
        return initPhp;
    })();

    // ── View Module: db-manager.js ──
    const initDb = (function() {
/**
 * db-manager.js — تبويب «قواعد البيانات»:
 *   «🗄️ تشخيص قواعد البيانات» — ما الذي يستهلكه MariaDB/MySQL فعلاً، وأي إعداد يستحق التغيير
 *   ولماذا (بالرقم المقيس). قراءة فقط عدا نموذج الضبط وزر سجل البطء. بلا تحديث دوري.
 *
 * الفكرة المركزية: لا رقم هنا مشتق من نسبة مئوية من حجم الذاكرة. القيم المقترحة تأتي من
 * محرك التوصيات في الخادم (DbRecommendations) ومعها القياس الذي بُنيت عليه — بما في ذلك
 * التوصية بعدم تغيير شيء حين يكون كل شيء على ما يرام.
 */

const DD_SEV = {
    critical: { cls: 'critical', label: t('حرج') },
    warning:  { cls: 'warning',  label: t('تحذير') },
    info:     { cls: 'info',     label: t('اقتراح') },
    ok:       { cls: 'ok',       label: t('سليم') },
};
const DD_SRC = {
    default: { cls: 'def',  label: t('افتراضي'), title: t('قيمة الخادم الافتراضية — لا ملف يضبطها') },
    file:    { cls: 'file', label: 'my.cnf',  title: t('مضبوط في ملف إعداد خارج Raad') },
    raad:    { cls: 'raad', label: t('رعد'),     title: t('مضبوط في /etc/my.cnf.d/zz-raad-mysql.cnf') },
};
const DD_EVIDENCE = {
    hit_rate: t('نسبة الإصابة %'), read_requests: t('طلبات القراءة'), disk_reads: t('قراءات القرص'),
    reads_per_hour: t('قراءات/ساعة'), size: t('الحجم'), size_h: t('الحجم'), used_bytes: t('المستخدم'),
    used_h: t('المستخدم'), used_pct: t('المستخدم %'), full: t('ممتلئ'), budget_free_mb: t('المتبقي MB'),
    suggested: t('المقترح'), suggested_h: t('المقترح'), limited_by: t('المُقيِّد'), cap: t('السقف'),
    key_buffer_size: 'key_buffer_size', key_buffer_size_h: 'key_buffer_size',
    requests_per_hour: t('طلبات/ساعة'), blocks_used: t('كتل مستخدمة'), blocks_total: t('كل الكتل'),
    myisam_mb: t('بيانات MyISAM MB'), freed_mb: t('يُحرَّر MB'),
    slow_query_log: t('سجل البطء'), long_query_time: 'long_query_time', slow_queries: t('استعلامات بطيئة'),
    suggested_seconds: t('الثواني المقترحة'),
    max_connections: 'max_connections', peak_used: t('الذروة الفعلية'), peak_pct: t('الذروة %'),
    per_conn_mb: t('ذاكرة الاتصال MB'), worst_case_now_mb: t('أسوأ حالة الآن MB'), worst_case_new_mb: t('أسوأ حالة بعد MB'),
    created_tmp_tables: t('جداول مؤقتة'), created_tmp_disk_tables: t('منها على القرص'), disk_pct: t('نسبة القرص %'),
    tmp_table_size: 'tmp_table_size', tmp_table_size_h: 'tmp_table_size', max_heap_table_size: 'max_heap_table_size',
    effective: t('الفعّال'), may_not_help: t('قد لا يساعد'),
    database: t('القاعدة'), table: t('الجدول'), prefix: t('البادئة'), autoload_rows: t('صفوف autoload'),
    autoload_bytes: t('بايت autoload'), autoload_kb: t('حجم autoload KB'), threshold_kb: t('الحد KB'), threshold_rows: t('الحد صفوف'),
    query_cache_type: 'query_cache_type', query_cache_size: 'query_cache_size', query_cache_size_h: 'query_cache_size',
    fork: t('الخادم'), version: t('الإصدار'),
    current: t('الحالي'), alternative: t('البديل'), writes_per_s: t('كتابات/ثانية'), writes: t('كل الكتابات'), risk: t('الخطر'),
    innodb_log_file_size: 'innodb_log_file_size', innodb_log_file_size_h: 'innodb_log_file_size',
    written_per_hour: t('كتابة/ساعة'), written_per_hour_h: t('كتابة/ساعة'), recycles_per_hour: t('دورات/ساعة'),
    table_open_cache: 'table_open_cache', misses: t('إخفاقات'), hits: t('إصابات'), miss_pct: t('نسبة الإخفاق %'),
    misses_per_hour: t('إخفاقات/ساعة'), opened_tables: t('جداول فُتحت'), open_files_limit: 'open_files_limit',
};
Object.assign(DD_EVIDENCE, {
    eol: t('نهاية الدعم'), cycle: t('الإصدار'), days_left: t('أيام متبقية'), count: t('العدد'), listed: t('المعروض'),
    users: t('الحسابات'), aborted: t('اتصالات فاشلة'), aborted_pct: t('فاشلة %'), total: t('الإجمالي'),
    threads_created: t('خيوط أُنشئت'), connections: t('الاتصالات'), cache_hit_pct: t('إعادة الاستعمال %'),
    thread_cache_size: 'thread_cache_size', select_full_join: t('ربط بلا فهرس'), per_hour: t('في الساعة'),
    sort_merge_passes: t('مرور دمج'), sort_merge_pct: t('نسبة الفرز على القرص %'), sorts: t('عمليات الفرز'),
    table_locks_waited: t('انتظار أقفال'), waited_pct: t('انتظار %'), immediate: t('أقفال فورية'),
    log_bin: 'log_bin', expire_logs_days: 'expire_logs_days', binlog_expire_logs_seconds: 'binlog_expire_logs_seconds',
    suggested_line: t('السطر المقترح'), innodb_file_per_table: 'innodb_file_per_table', tables: t('الجداول'),
    reclaimable_bytes: t('قابل للاسترداد'), reclaimable_h: t('قابل للاسترداد'), truncated: t('القائمة مقتطعة'),
    max_pct: t('الأعلى %'), recent_errors: t('أخطاء حديثة'), recent_warnings: t('تحذيرات حديثة'), file: t('الملف'),
    user: t('الحساب'), line: t('السطر'), rows: t('الصفوف'), mb: 'MB', free_mb: t('فارغ MB'), free_pct: t('فارغ %'),
    engine: t('المحرك'), column: t('العمود'), type: t('النوع'), next: t('القيمة التالية'), max: t('الحد الأقصى'), pct: t('المستهلك %'),
});
Object.assign(DD_EVIDENCE, {
    site: t('الموقع'), option: t('الخيار'), index: t('الفهرس'), covered_by: t('يغني عنه'), match: t('التطابق'),
    small_skipped: t('مكررة صغيرة لم تُعرض'), source: t('المصدر المحتمل'), seen: t('ما رأيناه'), requests: t('الطلبات'),
    median: t('الوسيط'), p95: t('95% من الطلبات ≤'), per_request: t('مرات في الطلب'), biggest_term: t('مقالات أكبر تصنيف'),
    files: t('الملفات'), vary_hits: t('طلبات guest.vary.php'), xmlrpc: t('طلبات xmlrpc'), answered: t('رُدّ عليها بـ 200'), hours: t('خلال ساعات'),
    copy_of: t('نسخة من'), last_write: t('آخر كتابة'), at: t('التاريخ'), real_cron: t('عليه cron حقيقي'),
});
const DD_EVIDENCE_HIDE = new Set(['top_options', 'reclaimable_bytes', 'bytes', 'free_bytes']);
/** أعمدة طويلة تلتف كي يبقى زر السطر ظاهراً */
const DD_WRAP = new Set(['index', 'covered_by', 'option', 'files', 'seen']);
const DD_CAT = {
    performance: t('الأداء'),
    security:    t('الأمان'),
    resilience:  t('المتانة'),
};
const DD_FIX = {
    optimize: {
        title(db, tb) { return t('OPTIMIZE للجدول {0}', `${db}.${tb}`); },
        body:  t('سيُعاد بناء الجدول لاسترداد المساحة الفارغة داخله. يحتاج مساحة حرة بحجم الجدول، وعلى الجداول الكبيرة قد يبطئ الموقع دقائق — الأفضل خارج وقت الذروة. لا تتغير أي بيانات. متابعة؟'),
        btn:   t('OPTIMIZE'),
    },
    convert: {
        title(db, tb) { return t('تحويل {0} إلى InnoDB', `${db}.${tb}`); },
        body:  t('سنأخذ أولاً نسخة SQL كاملة من الجدول (mysqldump) إلى /opt/raad/snapshots/db، ثم ALTER TABLE … ENGINE=InnoDB، ثم نتحقق أن عدد الصفوف لم يتغير. الكتابة على الجدول متوقفة أثناء التحويل. أمر الاستعادة يُطبع في السجل. متابعة؟'),
        btn:   t('حوّل إلى InnoDB'),
    },
    remove_anonymous: {
        title() { return t('حذف مستخدمي MySQL المجهولين'); },
        body:  t('سيُحذف كل حساب باسم فارغ. تعريفاتها وصلاحياتها تُحفظ أولاً في /opt/raad/snapshots/db لإعادتها إن احتجت. لا يستعملها cPanel ولا ووردبريس. متابعة؟'),
    },
    drop_test_db: {
        title() { return t('حذف قاعدة test الفارغة'); },
        body:  t('ستُحذف قاعدة test (فارغة — لا جداول فيها) وصلاحيات test% الافتراضية التي تسمح لأي مستخدم بإنشاء قواعد test_*. متابعة؟'),
    },
    drop_index: {
        title(db, tb, a) { return t('حذف الفهرس {0}', `${db}.${tb}.${a.index}`); },
        body:  t('سيُحذف الفهرس وحده، ولا تُمس أي بيانات. نتأكد قبله من جديد أن فهرساً آخر يغني عنه، ونحفظ أمر إعادته ليظهر في هذه الصفحة. إن كان الجدول مشغولاً يتوقف الأمر بعد 10 ثوانٍ بلا تغيير. متابعة؟'),
        btn:   t('احذف الفهرس'),
    },
    clean_transients: {
        title(db) { return t('حذف القيم المؤقتة المنتهية من {0}', db); },
        body:  t('يُحذف المنتهي فقط، على دفعات صغيرة كي لا ينتظر الزوار. لا نسخة احتياطية: القيمة المنتهية لا يقرؤها ووردبريس أصلاً. متابعة؟'),
        btn:   t('احذف المنتهي'),
    },
    clean_oembed: {
        title(db) { return t('حذف صفوف oembed_cache من {0}', db); },
        body:  t('تُحفظ أولاً نسخة من هذه الصفوف في /opt/raad/snapshots/db ويُطبع أمر استعادتها في السجل، ثم تُحذف على دفعات. المقالات نفسها لا تُمس. تضمين حُذف مصدره الأصلي قد لا يعود إلا من النسخة. متابعة؟'),
        btn:   t('انسخ واحذف'),
    },
    autoload_off: {
        title(db, tb, a) { return t('إيقاف التحميل التلقائي للخيار {0}', a.option); },
        body:  t('الخيار وقيمته يبقيان كما هما، ويُقرأ عند طلبه فقط. افعل هذا لخيار لا تحتاجه كل صفحة، وافتح الموقع بعده. زر الإعادة يظهر في هذه الصفحة. متابعة؟'),
        btn:   t('أوقف تحميله'),
    },
    autoload_on: {
        title(db, tb, a) { return t('إعادة التحميل التلقائي للخيار {0}', a.option); },
        body:  t('تعود القيمة السابقة لـ autoload كما كانت قبل الإيقاف. متابعة؟'),
        btn:   t('أعده'),
    },
    cron_real: {
        title(db, tb, a) { return t('تشغيل cron حقيقي لموقع {0}', a.domain); },
        body:  t('1) تُشغَّل مهام الموقع مرة للتأكد. 2) تُضاف مهمة كل 5 دقائق في cron الحساب. 3) يُضاف سطر DISABLE_WP_CRON إلى wp-config.php بعد نسخة احتياطية. إن فشلت خطوة يعود ما قبلها كما كان. متابعة؟'),
        btn:   t('استعمل cron حقيقياً'),
    },
    cron_undo: {
        title(db, tb, a) { return t('إعادة wp-cron المعتاد لموقع {0}', a.domain); },
        body:  t('يُحذف السطر الذي أضافه رعد من wp-config.php ثم مهمة cron التي أضافها. متابعة؟'),
        btn:   t('تراجع'),
    },
    sample: {
        title(db, tb, a) { return t('عيّنة استعلامات ({0} ث)', a.seconds); },
        body:  t('يسجّل الخادم كل الاستعلامات خلال هذه المدة في ملف مؤقت، ثم يُلخَّص ويُحذف. قد يبطؤ الخادم قليلاً أثناءها. الملخص بلا أي قيم: لا نصوص ولا عناوين ولا بيانات زوار. متابعة؟'),
    },
};
let ddCatFilter = 'all';

let ddData = null;
let ddSuggest = null;
let ddWatch = null;
let ddValues = {};      // المفتاح → القيمة في النموذج
let ddLoading = false;
let ddBusy = false;
let ddGen = 0;

function initDb(container) {
    ddData = null;
    ddSuggest = null;
    ddValues = {};
    ddLoading = false;
    ddBusy = false;
    ddCatFilter = 'all';
    const gen = ++ddGen;

    container.innerHTML = buildHTML();

    const onClick = (e) => onDbClick(e);
    const onChange = (e) => {
        if (e.target.matches('.dd-in')) {
            ddValues[e.target.dataset.key] = e.target.value;
            renderTuneState();
        }
    };
    container.addEventListener('click', onClick);
    container.addEventListener('change', onChange);
    container.addEventListener('viewleave', () => {
        ddGen++;
        container.removeEventListener('click', onClick);
        container.removeEventListener('change', onChange);
    }, { once: true });

    load(false, gen);
}

function buildHTML() {
    return `
    <div class="card dd-card" id="dd-card">
        <div class="card-header dd-header">
            <div class="card-title">${t('تشخيص قواعد البيانات — ما الذي يستهلكه MariaDB فعلاً؟')}</div>
            <div class="dd-head-right">
                <span class="dd-meta" id="dd-meta">${t('جارٍ القياس…')}</span>
                <button type="button" class="btn btn-ghost btn-sm" id="dd-refresh" disabled>${t('تحديث')}</button>
            </div>
        </div>
        <p class="dd-lead">${t('لا قيمة هنا محسوبة كنسبة من حجم الذاكرة. نقيس أولاً: نسبة إصابة الـ buffer pool، وكم منه مستخدم فعلاً، وكم من key_buffer مهدور، وذروة الاتصالات الحقيقية — ثم نقترح. أحياناً تكون التوصية الصحيحة «لا تغيّر شيئاً»، وهي مذكورة هنا صراحةً.')}</p>
        <div id="dd-score" class="dd-score"></div>
        <div id="dd-summary" class="dd-summary"></div>
        <div id="dd-budget" class="dd-budget"></div>
        <div id="dd-first"></div>
        <div id="dd-watch"></div>
        <div id="dd-recs" class="dd-recs"></div>
        <div id="dd-tune" class="dd-tune"></div>
        <div id="dd-storage" class="dd-section"></div>
        <div id="dd-wp" class="dd-section"></div>
        <div id="dd-sample" class="dd-section"></div>
        <div id="dd-slow" class="dd-section"></div>
        <div class="dd-out-wrap" id="dd-out-wrap" hidden>
            <div class="dd-out-title" id="dd-out-title"></div>
            <pre class="dd-out" id="dd-out" dir="ltr"></pre>
        </div>
        <ul class="dd-notes" id="dd-notes"></ul>
    </div>
    <style>
    .dd-card { margin-bottom:24px; }
    .dd-header { flex-wrap:wrap; gap:10px; }
    .dd-head-right { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
    .dd-meta { font-size:12px; color:var(--text-muted); }
    .dd-lead { font-size:12.5px; color:var(--text-secondary); margin:0 0 14px; line-height:1.7; }
    .dd-muted { color:var(--text-muted); }
    .dd-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .dd-summary { display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; margin-bottom:14px; }
    .dd-box { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:12px 14px; min-width:0; }
    .dd-box-title { font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:8px; }
    .dd-kv { display:flex; justify-content:space-between; gap:10px; font-size:12px; padding:2px 0; }
    .dd-kv span:last-child { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .dd-good { color:var(--success); }
    .dd-warn { color:var(--warning); }
    .dd-bad  { color:var(--danger); }
    .dd-budget { margin-bottom:16px; }
    .dd-bar { display:flex; height:26px; border-radius:8px; overflow:hidden; border:1px solid var(--border); }
    .dd-bar > div { display:flex; align-items:center; justify-content:center; font-size:11px; color:#fff; min-width:0; overflow:hidden; white-space:nowrap; }
    .dd-seg-php { background:#6366f1; } .dd-seg-mysql { background:#0ea5e9; }
    .dd-seg-web { background:#a855f7; } .dd-seg-other { background:#0891b2; } .dd-seg-os { background:#64748b; } .dd-seg-free { background:#16a34a; }
    .dd-bar-legend { display:flex; flex-wrap:wrap; gap:12px; margin-top:8px; font-size:11.5px; color:var(--text-secondary); }
    .dd-bar-legend i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-inline-end:5px; }
    .dd-first { border:1px solid var(--accent); border-radius:12px; background:var(--bg-input); padding:14px 16px; margin-bottom:16px; }
    .dd-first p { font-size:12.5px; color:var(--text-secondary); line-height:1.7; margin:0 0 10px; }
    .dd-first.dd-watch { border-color:var(--border); }
    .dd-watch-state { font-size:13px; margin-top:12px; }
    .dd-watch-list { list-style:none; margin:10px 0 0; padding:0; display:grid; gap:10px; font-size:12.5px; line-height:1.7; }
    .dd-watch .dd-badge { white-space:nowrap; display:inline-block; }
    .dd-watch-change { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px; margin-top:12px; padding-top:12px; border-top:1px solid var(--border); font-size:12.5px; }
    .dd-watch-log { margin-top:12px; font-size:12.5px; }
    .dd-watch-log summary { cursor:pointer; color:var(--text-secondary); }
    .dd-first-kept { font-size:11.5px; color:var(--text-muted); line-height:1.8; margin-top:8px; }
    @media (max-width:640px) {
        .dd-first .dd-table, .dd-first tbody { display:block; min-width:0; width:100%; }
        .dd-first thead { display:none; }
        .dd-first tr { display:flex; flex-wrap:wrap; gap:4px 18px; padding:10px 0; border-bottom:1px solid var(--border); }
        .dd-first .dd-table td { display:block; border:0; padding:0; white-space:normal; }
        .dd-first .dd-table td:first-child, .dd-first .dd-table td:last-child { flex-basis:100%; }
        .dd-first td[data-h]::before { content:attr(data-h) ": "; font-size:11.5px; color:var(--text-muted); }
    }
    .dd-recs { display:flex; flex-direction:column; gap:10px; margin-bottom:18px; }
    .dd-rec { border:1px solid var(--border); border-inline-start-width:4px; border-radius:10px; padding:11px 13px; background:var(--bg-input); }
    .dd-rec.critical { border-inline-start-color:var(--danger); } .dd-rec.warning { border-inline-start-color:var(--warning); }
    .dd-rec.info { border-inline-start-color:var(--accent); }     .dd-rec.ok { border-inline-start-color:var(--success); }
    .dd-rec-head { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:5px; }
    .dd-rec-title { font-weight:700; font-size:13px; }
    .dd-sev { font-size:10.5px; padding:1px 7px; border-radius:20px; border:1px solid var(--border); }
    .dd-sev.critical { color:var(--danger); } .dd-sev.warning { color:var(--warning); }
    .dd-sev.info { color:var(--accent); }     .dd-sev.ok { color:var(--success); }
    .dd-rec-detail { font-size:12.5px; color:var(--text-secondary); line-height:1.8; }
    .dd-rec-act { display:flex; align-items:center; gap:9px; flex-wrap:wrap; margin-top:9px; }
    .dd-rec-act-hint { font-family:ui-monospace,monospace; font-size:11.5px; color:var(--text-secondary); }
    .dd-ev { display:flex; flex-wrap:wrap; gap:6px; margin-top:7px; }
    .dd-ev span { font-size:11px; background:var(--bg-card); border:1px solid var(--border); border-radius:6px; padding:1px 7px; }
    .dd-score { display:flex; gap:18px; align-items:center; flex-wrap:wrap; background:var(--bg-input); border:1px solid var(--border);
                border-radius:12px; padding:14px 16px; margin-bottom:14px; }
    .dd-ring { --p:0; --c:var(--success); width:96px; height:96px; border-radius:50%; flex:none; display:grid; place-items:center;
               background:conic-gradient(var(--c) calc(var(--p) * 1%), var(--border) 0); }
    .dd-ring > div { width:76px; height:76px; border-radius:50%; background:var(--bg-card); display:flex; flex-direction:column;
                     align-items:center; justify-content:center; }
    .dd-ring b { font-size:26px; line-height:1; font-family:var(--font-mono); }
    .dd-ring small { font-size:11px; color:var(--text-muted); margin-top:3px; }
    .dd-score-main { flex:1; min-width:220px; }
    .dd-score-title { font-weight:700; font-size:14px; margin-bottom:4px; }
    .dd-score-sub { font-size:12px; color:var(--text-secondary); margin-bottom:10px; }
    .dd-cats { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:8px 14px; }
    .dd-cat-row { font-size:12px; }
    .dd-cat-row .dd-kv { padding:0 0 3px; }
    .dd-meter { height:6px; border-radius:4px; background:var(--border); overflow:hidden; }
    .dd-meter > i { display:block; height:100%; }
    .dd-filter { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px; }
    .dd-filter button { font-size:11.5px; padding:3px 11px; border-radius:20px; border:1px solid var(--border); background:var(--bg-input);
                        color:var(--text-secondary); cursor:pointer; }
    .dd-filter button.active { border-color:var(--accent); color:var(--accent); font-weight:700; }
    .dd-cat { font-size:10.5px; padding:1px 7px; border-radius:20px; background:var(--bg-card); border:1px solid var(--border); color:var(--text-muted); }
    .dd-items { margin-top:8px; max-height:300px; overflow:auto; border:1px solid var(--border); border-radius:8px; background:var(--bg-card); }
    .dd-items table.dd-table td.dd-long { white-space:normal; overflow-wrap:anywhere; min-width:110px; }
    .dd-items table.dd-table td.dd-wrap { white-space:normal; font-family:var(--font-mono); direction:ltr; font-size:11px; min-width:320px; }
    .dd-section { margin-top:18px; }
    .dd-sec-title { font-size:13px; font-weight:700; margin-bottom:8px; }
    .dd-table-wrap { overflow-x:auto; }
    table.dd-table { width:100%; border-collapse:collapse; font-size:12px; }
    table.dd-table th, table.dd-table td { padding:6px 9px; border-bottom:1px solid var(--border); text-align:start; white-space:nowrap; }
    table.dd-table th { color:var(--text-secondary); font-weight:600; font-size:11.5px; }
    .dd-badge { unicode-bidi:isolate; font-size:10px; padding:1px 6px; border-radius:20px; border:1px solid var(--border); margin-inline-start:5px; }
    .dd-badge.def { color:var(--text-muted); } .dd-badge.file { color:var(--accent); } .dd-badge.raad { color:var(--success); }
    .dd-badge.pending { color:var(--warning); }
    .dd-badge.dyn { color:var(--success); } .dd-badge.static { color:var(--warning); }
    .dd-sel { background:var(--bg-input); border:1px solid var(--border); border-radius:6px; padding:4px 7px; color:var(--text-primary); font-size:12px; }
    .dd-in { width:130px; background:var(--bg-input); border:1px solid var(--border); border-radius:6px;
             padding:4px 7px; color:var(--text-primary); font-family:var(--font-mono); direction:ltr; font-size:12px; }
    .dd-in.changed { border-color:var(--success); }
    .dd-reason { font-size:11.5px; color:var(--text-muted); white-space:normal; max-width:420px; }
    .dd-actions { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-top:12px; }
    .dd-risk { font-size:12px; color:var(--warning); line-height:1.7; margin-top:8px; }
    .dd-out-wrap { margin-top:14px; }
    .dd-out { background:var(--code-bg); border:1px solid var(--border); border-radius:8px; padding:10px; font-size:11.5px;
              max-height:280px; overflow:auto; white-space:pre-wrap; }
    .dd-notes { margin-top:14px; padding-inline-start:18px; font-size:11.5px; color:var(--text-muted); line-height:1.8; }
    </style>`;
}

// ══ التحميل ════════════════════════════════════════════════════════════════
async function load(refresh, gen) {
    if (ddLoading) return;
    ddLoading = true;
    setMeta(t('جارٍ القياس…'));
    const btn = document.getElementById('dd-refresh');
    if (btn) btn.disabled = true;
    loadWatch(gen);
    try {
        const data = await API.getDbDiagnostics(refresh);
        if (gen !== ddGen) return;
        ddData = data;
        ddSuggest = null;
        ddValues = {};
        render();
        if (data?.server?.running) {
            try {
                const s = await API.getDbSuggest();
                if (gen !== ddGen) return;
                ddSuggest = s;
                ddValues = {};
                renderFirstSetup();
                renderTune();
            } catch (e) {
                if (gen === ddGen) renderTuneError(e?.message || String(e));
            }
        }
    } catch (e) {
        if (gen !== ddGen) return;
        const msg = e?.message || String(e);
        setMeta(t('تعذّر التشخيص: ') + msg);
        const recs = document.getElementById('dd-recs');
        if (recs) recs.innerHTML = `<div class="dd-rec warning"><div class="dd-rec-detail">${escapeHtml(msg)}</div></div>`;
    } finally {
        if (gen === ddGen) {
            ddLoading = false;
            const b = document.getElementById('dd-refresh');
            if (b) b.disabled = false;
        }
    }
}

function setMeta(text) {
    const el = document.getElementById('dd-meta');
    if (el) el.textContent = text;
}

function render() {
    const d = ddData || {};
    const srv = d.server || {};
    const parts = [];
    if (d.generated_at) parts.push(new Date(d.generated_at).toLocaleString(RAAD_LOCALE));
    if (typeof d.duration_ms === 'number') parts.push(`${d.duration_ms} ms`);
    if (d.cached) parts.push(t('من الكاش ({0} ث)', d.cache_age_s));
    if (d.stats?.queries != null) parts.push(t('{0} استعلام', d.stats.queries));
    setMeta(parts.join(' · ') || '—');

    renderScore(d.score, srv);
    renderSummary(srv, d);
    renderBudget(d.budget || {});
    renderRecs(d.recommendations || []);
    renderStorage(d.storage || {});
    renderWp(d.wordpress || {});
    renderSample(d.wp_report || {});
    renderSlow(d.slowlog || {});
    renderNotes(d.notes || []);
}

function renderSummary(srv, d) {
    const el = document.getElementById('dd-summary');
    if (!el) return;
    const h = d.health || {};
    const bp = h.buffer_pool || {}, kb = h.key_buffer || {}, cn = h.connections || {},
          tt = h.temp_tables || {}, rt = h.rates || {};
    const conn = srv.connection || {};
    const box = (title, rows) => `<div class="dd-box"><div class="dd-box-title">${escapeHtml(title)}</div>${rows.join('')}</div>`;
    const kv = (k, v, cls = '') => `<div class="dd-kv"><span>${escapeHtml(k)}</span><span class="${cls}">${escapeHtml(v == null ? '—' : String(v))}</span></div>`;
    if (!srv.running) {
        el.innerHTML = box(t('الخادم'), [
            kv(t('الحالة'), t('غير متاح'), 'dd-bad'),
            kv(t('سبب'), conn.error || t('تعذّر الاتصال')),
        ]);
        return;
    }
    const hitCls = bp.hit_rate == null ? '' : (bp.hit_rate >= 99.9 ? 'dd-good' : (bp.hit_rate >= 99 ? 'dd-warn' : 'dd-bad'));
    const tmpCls = tt.disk_pct == null ? '' : (tt.disk_pct >= 25 ? 'dd-bad' : 'dd-good');
    el.innerHTML = [
        box(t('الخادم'), [
            kv(t('الإصدار'), `${srv.fork_label || ''} ${srv.version || ''}`.trim()),
            kv(t('مدة التشغيل'), rt.uptime_days != null ? t('{0} يوم', rt.uptime_days) : '—'),
            kv(t('الخدمة'), srv.service),
            kv(t('طريقة الاتصال'), conn.method),
        ]),
        box('InnoDB buffer pool', [
            kv(t('الحجم'), bp.size_h),
            kv(t('نسبة الإصابة'), bp.hit_rate == null ? '—' : `${bp.hit_rate}%`, hitCls),
            kv(t('المستخدم فعلاً'), bp.used_pct == null ? '—' : `${bp.used_pct}%`),
            kv(t('قراءات القرص'), bp.disk_reads == null ? '—' : bp.disk_reads.toLocaleString('en-US')),
        ]),
        box('key buffer (MyISAM)', [
            kv(t('الحجم'), kb.size_h),
            kv(t('كتل مستخدمة'), kb.blocks_used == null ? '—' : `${kb.blocks_used} / ${kb.blocks_total ?? '—'}`),
            kv(t('طلبات المفاتيح'), kb.read_requests),
            kv(t('طلبات/ساعة'), kb.requests_per_hour),
        ]),
        box(t('الاتصالات'), [
            kv('max_connections', cn.max_connections),
            kv(t('الذروة الفعلية'), cn.peak_used == null ? '—' : `${cn.peak_used} (${cn.peak_pct ?? '—'}%)`),
            kv(t('ذاكرة الاتصال'), cn.per_conn_mb == null ? '—' : `${cn.per_conn_mb} MB`),
            kv(t('أسوأ حالة'), cn.worst_case_mb == null ? '—' : `${cn.worst_case_mb} MB`),
        ]),
        box(t('الجداول المؤقتة والمعدّلات'), [
            kv(t('على القرص'), tt.disk_pct == null ? '—' : `${tt.disk_pct}%`, tmpCls),
            kv(t('استعلامات/ثانية'), rt.queries_per_s),
            kv(t('اتصالات/ثانية'), rt.connections_per_s),
            kv(t('استعلامات بطيئة'), rt.slow_queries),
        ]),
    ].join('');
}

function renderBudget(b) {
    const el = document.getElementById('dd-budget');
    if (!el) return;
    const total = Number(b.mem_total_mb) || 0;
    if (!total) { el.innerHTML = ''; return; }
    const web = (Number(b.apache_rss_mb) || 0) + (Number(b.nginx_rss_mb) || 0);
    const segs = [
        ['dd-seg-php', 'PHP', Number(b.php_worst_mb) || 0],
        ['dd-seg-mysql', 'MariaDB', Number(b.mysql_total_mb) || 0],
        ['dd-seg-web', 'Apache/nginx', web],
        ['dd-seg-other', t('خدمات أخرى'), Number(b.other_rss_mb) || 0],
        ['dd-seg-os', t('النظام'), Number(b.os_reserve_mb) || 0],
        ['dd-seg-free', t('متبقٍّ'), Math.max(0, Number(b.free_mb) || 0)],
    ];
    const sum = segs.reduce((a, s) => a + s[2], 0) || 1;
    const bar = segs.map(([cls, , mb]) =>
        `<div class="${cls}" style="width:${(mb / sum * 100).toFixed(2)}%" title="${mb} MB"></div>`).join('');
    const legend = segs.map(([cls, label, mb]) =>
        `<span><i class="${cls}"></i>${escapeHtml(label)}: ${Math.round(mb)} MB</span>`).join('');
    const over = (Number(b.free_mb) || 0) < 0;
    el.innerHTML = `
        <div class="dd-sec-title">${t('ميزانية الذاكرة عبر السيرفر كله — ما تبقّى فعلاً')}</div>
        <div class="dd-bar">${bar}</div>
        <div class="dd-bar-legend">${legend}
            <span class="${over ? 'dd-bad' : 'dd-muted'}">${t('الإجمالي {0} MB · ملتزَم {1} MB ({2}%)', Math.round(total), Math.round(Number(b.committed_mb) || 0), b.used_pct ?? '—')}</span>
        </div>
        <div class="dd-lead" style="margin:8px 0 0">${escapeHtml(b.note || '')}
            ${b.php_source ? t('· مصدر رقم PHP: {0}', escapeHtml(String(b.php_source))) : ''}</div>`;
}

let ddRecSuggest = {};
let ddRecsAll = [];

function scoreColor(n) {
    return n >= 90 ? 'var(--success)' : (n >= 60 ? 'var(--warning)' : 'var(--danger)');
}

function renderScore(sc, srv) {
    const el = document.getElementById('dd-score');
    if (!el) return;
    if (!sc || sc.score == null || !srv?.running) { el.hidden = true; el.innerHTML = ''; return; }
    el.hidden = false;
    const c = sc.counts || {};
    const cats = Object.entries(DD_CAT).map(([k, label]) => {
        const x = (sc.categories || {})[k] || { score: 100, issues: 0 };
        return `<div class="dd-cat-row">
            <div class="dd-kv"><span>${escapeHtml(label)}</span><span>${x.score}/100</span></div>
            <div class="dd-meter"><i style="width:${x.score}%;background:${scoreColor(x.score)}"></i></div>
        </div>`;
    }).join('');
    el.innerHTML = `
        <div class="dd-ring" style="--p:${sc.score};--c:${scoreColor(sc.score)}"><div><b>${sc.score}</b><small>${t('الدرجة {0}', escapeHtml(sc.grade || ''))}</small></div></div>
        <div class="dd-score-main">
            <div class="dd-score-title">${t('صحة قاعدة البيانات')}</div>
            <div class="dd-score-sub">${t('{0} حرج · {1} تحذير · {2} اقتراح · {3} سليم — كل إصلاح أدناه يرفع الدرجة', c.critical || 0, c.warning || 0, c.info || 0, c.ok || 0)}</div>
            <div class="dd-cats">${cats}</div>
        </div>`;
}

function itemsTable(items) {
    if (!Array.isArray(items) || !items.length) return '';
    const cols = [];
    items.forEach((it) => Object.keys(it).forEach((k) => {
        if (k !== 'action' && !DD_EVIDENCE_HIDE.has(k) && !cols.includes(k)) cols.push(k);
    }));
    const hasAct = items.some((it) => it.action);
    const head = cols.map((k) => `<th>${escapeHtml(DD_EVIDENCE[k] || k)}</th>`).join('') + (hasAct ? '<th></th>' : '');
    const body = items.map((it) => {
        const tds = cols.map((k) => k === 'line'
            ? `<td class="dd-wrap">${escapeHtml(fmt(it[k] ?? ''))}</td>`
            : `<td class="${DD_WRAP.has(k) ? 'dd-long' : ['database', 'table', 'user', 'column', 'type'].includes(k) ? 'dd-mono' : ''}">${escapeHtml(it[k] == null ? '—' : fmt(it[k]))}</td>`).join('');
        const a = it.action;
        const btn = a ? `<td><button type="button" class="btn btn-ghost btn-sm dd-fix" data-action="${escapeHtml(a.action)}"
                data-args="${escapeHtml(JSON.stringify(a))}">${escapeHtml(DD_FIX[a.action]?.btn || a.action)}</button></td>` : (hasAct ? '<td></td>' : '');
        return `<tr>${tds}${btn}</tr>`;
    }).join('');
    return `<div class="dd-items"><table class="dd-table"><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></div>`;
}

function renderRecs(recs) {
    ddRecsAll = recs;
    ddRecSuggest = {};
    recs.forEach((r) => {
        if (r.id && r.suggest && typeof r.suggest === 'object' && !Array.isArray(r.suggest)
            && Object.keys(r.suggest).length) {
            ddRecSuggest[r.id] = { title: r.title || r.id, settings: r.suggest };
        }
    });
    drawRecs();
}

function drawRecs() {
    const el = document.getElementById('dd-recs');
    if (!el) return;
    const recs = ddRecsAll;
    if (!recs.length) {
        el.innerHTML = `<div class="dd-muted" style="font-size:12.5px">${t('لا توصيات — لا قياس يبرّر أي تغيير.')}</div>`;
        return;
    }
    const n = (cat) => recs.filter((r) => (cat === 'all' || r.category === cat) && r.severity !== 'ok').length;
    const filter = `<div class="dd-filter">${[['all', t('الكل')], ...Object.entries(DD_CAT)].map(([k, label]) =>
        `<button type="button" class="dd-cat-btn ${ddCatFilter === k ? 'active' : ''}" data-cat="${k}">${escapeHtml(label)} (${n(k)})</button>`).join('')}</div>`;
    const shown = recs.filter((r) => ddCatFilter === 'all' || r.category === ddCatFilter);
    el.innerHTML = filter + shown.map((r) => {
        const sev = DD_SEV[r.severity] || DD_SEV.info;
        const ev = Object.entries(r.evidence || {})
            .filter(([k, v]) => !DD_EVIDENCE_HIDE.has(k) && v !== null && v !== undefined && v !== '')
            .map(([k, v]) => `<span>${escapeHtml(DD_EVIDENCE[k] || k)}: ${escapeHtml(fmt(v))}</span>`).join('');
        // زر تطبيق مباشر على التوصية نفسها: ما تقترحه القاعدة هو ما يُرسَل بالضبط، لا قيمة أخرى
        const sug = (r.suggest && typeof r.suggest === 'object' && !Array.isArray(r.suggest)) ? r.suggest : {};
        const keys = Object.keys(sug);
        const fixes = (r.actions || []).map((a) =>
            `<button type="button" class="btn btn-primary btn-sm dd-fix" data-action="${escapeHtml(a.action)}">${escapeHtml(a.label || a.action)}</button>`).join('');
        const act = keys.length || fixes
            ? `<div class="dd-rec-act">
                   ${keys.length ? `<button type="button" class="btn btn-primary btn-sm dd-rec-apply" data-rec="${escapeHtml(r.id || '')}">${t('تطبيق هذه التوصية')}</button>
                   <span class="dd-rec-act-hint">${escapeHtml(keys.map((k) => `${k} = ${fmt(sug[k])}`).join(' · '))}</span>` : ''}
                   ${fixes}
               </div>`
            : '';
        return `<div class="dd-rec ${sev.cls}">
            <div class="dd-rec-head">
                <span class="dd-sev ${sev.cls}">${escapeHtml(sev.label)}</span>
                <span class="dd-rec-title">${escapeHtml(r.title || '')}</span>
                ${r.category ? `<span class="dd-cat">${escapeHtml(DD_CAT[r.category] || r.category)}</span>` : ''}
                ${r.verdict === 'no_change' ? `<span class="dd-badge">${t('لا تغيير مطلوب')}</span>` : ''}
            </div>
            <div class="dd-rec-detail">${escapeHtml(r.detail || '')}</div>
            ${ev ? `<div class="dd-ev">${ev}</div>` : ''}
            ${itemsTable(r.items)}
            ${act}
        </div>`;
    }).join('');
}

/** إصلاح بضغطة: تأكيد صريح ثم مهمة خلفية بسجل حي، ثم إعادة الفحص. */
async function runFix(args, gen) {
    if (ddBusy) return;
    const f = DD_FIX[args.action];
    if (!f) return;
    const title = f.title(args.database, args.table, args);
    const ok = await showConfirm(title, f.body);
    if (!ok) return;
    ddBusy = true;
    try {
        const body = { ...args, async: true };
        await runLiveJob({ title, start: () => API.dbMaintain(body) });
        if (gen !== ddGen) return;
        showToast(t('اكتمل: {0}', title), 'success');
    } catch (e) {
        if (gen !== ddGen) return;
        showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        ddBusy = false;
        if (gen === ddGen) await load(true, gen);
    }
}

/** تطبيق توصية واحدة بالضبط كما اقترحها محرك القواعد. */
async function applyRec(id, gen) {
    if (ddBusy) return;
    const rec = ddRecSuggest[id];
    if (!rec) { showToast(t('لا إعداد قابل للتطبيق في هذه التوصية'), 'info'); return; }
    const lines = Object.entries(rec.settings).map(([k, v]) => `${k} = ${fmt(v)}`).join('\n');
    const restart = !!document.getElementById('dd-restart')?.checked;
    const ok = await showConfirm(t('تطبيق: {0}', rec.title),
        t('سيُكتب ما يلي في /etc/my.cnf.d/zz-raad-mysql.cnf:\n{0}\n\n', lines)
        + (restart ? t('وسيُعاد تشغيل MariaDB بعد التحقق من الإعداد.')
                   : t('ما يمكن تغييره أثناء التشغيل يُطبَّق فوراً؛ وما يحتاج إعادة تشغيل يُكتب ويُعلَن، ولن يُعاد تشغيل MariaDB.')));
    if (!ok) return;
    await postTune({ settings: rec.settings, restart }, gen);
}

function fmt(v) {
    if (typeof v === 'boolean') return v ? t('نعم') : t('لا');
    if (Array.isArray(v)) return v.map(fmt).join(t('، '));
    if (v && typeof v === 'object') return Object.entries(v).map(([k, x]) => `${k}=${fmt(x)}`).join(' ');
    if (typeof v === 'number' && Math.abs(v) >= 10000) return v.toLocaleString('en-US');
    return String(v);
}

// ══ نموذج الضبط ════════════════════════════════════════════════════════════
function renderTuneError(msg) {
    const el = document.getElementById('dd-tune');
    if (el) el.innerHTML = `<div class="dd-muted" style="font-size:12.5px">${t('تعذّر جلب القيم المقترحة: {0}', escapeHtml(msg))}</div>`;
}

// الإعداد الأول: يظهر ما دامت توجد قيم آمنة لم تُضبط بعد، ويختفي بعد تطبيقها
function renderFirstSetup() {
    const el = document.getElementById('dd-first');
    if (!el) return;
    const f = ddSuggest?.first_setup || {};
    if (f.status !== 'ready') { el.innerHTML = ''; return; }
    const rows = (f.items || []).map((i) => `<tr>
        <td class="dd-mono">${escapeHtml(i.key)}</td>
        <td data-h="${t('الحالي')}"><bdi class="dd-mono" dir="ltr">${escapeHtml(String(i.current_h ?? '—'))}</bdi></td>
        <td data-h="${t('الجديد')}"><bdi class="dd-mono dd-good" dir="ltr">${escapeHtml(String(i.value_h))}</bdi></td>
        <td class="dd-reason">${escapeHtml(i.reason || '')}${i.dynamic ? '' : ` <span class="dd-badge static">${t('يلزم إعادة تشغيل')}</span>`}</td>
    </tr>`).join('');
    const kept = (f.kept || []).map((k) => `<div><span class="dd-mono">${escapeHtml(k.key)}</span>: ${escapeHtml(k.reason)}</div>`).join('');
    el.innerHTML = `<div class="dd-first">
        <div class="dd-sec-title">${t('الإعداد الأول لقاعدة البيانات')}</div>
        <p>${t('قيم آمنة محسوبة من حجم بياناتك والذاكرة المتبقية بعد بقية الخدمات. لا تُمَس الإعدادات التي ضبطتها بنفسك، ولا يُعاد تشغيل قاعدة البيانات.')}</p>
        <div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('الإعداد')}</th><th>${t('الحالي')}</th><th>${t('الجديد')}</th><th>${t('لماذا')}</th></tr></thead>
            <tbody>${rows}</tbody>
        </table></div>
        ${kept ? `<div class="dd-first-kept">${t('تبقى كما هي:')}${kept}</div>` : ''}
        <div class="dd-actions"><button type="button" class="btn btn-primary btn-sm" id="dd-first-apply">${t('تطبيق هذه القيم')}</button></div>
    </div>`;
}

async function applyFirstSetup(gen) {
    if (ddBusy) return;
    const f = ddSuggest?.first_setup || {};
    if (f.status !== 'ready') return;
    const lines = (f.items || []).map((i) => `${i.key}: ${i.value_h}`).join('\n');
    const ok = await showConfirm(t('الإعداد الأول لقاعدة البيانات'),
        t('ستُطبَّق هذه القيم بلا إعادة تشغيل قاعدة البيانات، مع نسخة احتياطية للتراجع:\n{0}', lines));
    if (ok) await postTune({ settings: f.settings }, gen);
}

// المتابعة التلقائية: مستقلة عن التشخيص، فتظهر ولو كانت قاعدة البيانات متوقفة
async function loadWatch(gen) {
    try {
        const w = await API.getDbWatch();
        if (gen === ddGen) renderWatch(w);
    } catch (e) {
        const el = document.getElementById('dd-watch');
        if (gen === ddGen && el) el.innerHTML = `<div class="dd-muted" style="font-size:12.5px">${t('تعذّرت قراءة حالة المتابعة: {0}', escapeHtml(e?.message || String(e)))}</div>`;
    }
}

function renderWatch(w) {
    const el = document.getElementById('dd-watch');
    if (!el) return;
    ddWatch = w;
    const when = (s) => escapeHtml(new Date(s * 1000).toLocaleString(RAAD_LOCALE, { dateStyle: 'medium', timeStyle: 'short' }));
    const modes = [['off', t('متوقفة')], ['alert', t('تنبيه فقط')], ['safe', t('تطبيق الآمن')]];
    const state = {
        off:        t('لا يُفحص شيء.'),
        collecting: t('يجمع القياس. أول حكم يحتاج أياماً متتالية، فلا تنبيه من يوم واحد.'),
        watching:   t('آخر تغيير تحت المراقبة، ويعود وحده إن قلّت الذاكرة أو ساءت الأرقام.'),
        attention:  t('نتيجة تكررت عدة أيام وتحتاج نظرك.'),
        stale:      t('الفحص اليومي متوقف. راجع خدمة cron على السيرفر.'),
        ok:         t('لا شيء يحتاج تغييراً.'),
    }[w.status] || '';
    const bdi = (v) => `<bdi class="dd-mono" dir="ltr">${escapeHtml(String(v))}</bdi>`;
    const alerts = (w.alerts || []).map((a) => `<li><strong>${escapeHtml(a.title)}</strong>
        <span class="dd-badge">${t('{0} فحوص متتالية', escapeHtml(String(a.days)))}</span>
        ${a.suggested ? `<div>${t('{0}: من {1} إلى {2}', bdi(a.key), bdi(a.current), bdi(a.suggested))}</div>` : ''}
        ${a.held ? `<div class="dd-muted">${escapeHtml(a.held)}</div>` : ''}</li>`).join('');
    const c = w.change;
    const change = c && ['watching', 'confirmed'].includes(c.state) ? `<div class="dd-watch-change">
        <div>${t('آخر تغيير: {0} من {1} إلى {2}', bdi(c.key), bdi(c.old), bdi(c.new))}
            <span class="dd-badge">${c.state === 'watching' ? t('تحت المراقبة') : t('ثبت')}</span>
            <span class="dd-muted">${when(c.at)}</span></div>
        ${c.can_undo ? `<button type="button" class="btn btn-ghost btn-sm" id="dd-watch-undo">${t('تراجع')}</button>` : ''}</div>` : '';
    const events = (w.events || []).map((e) => `<li><span class="dd-muted">${when(e.at)}</span> ${escapeHtml(e.text)}</li>`).join('');
    el.innerHTML = `<div class="dd-first dd-watch">
        <div class="dd-sec-title">${t('المتابعة التلقائية')}</div>
        <p>${t('فحص يومي في أهدأ ساعة يقيس آخر يوم وحده. «تطبيق الآمن» يغيّر إعداداً واحداً كل مرة بعد 3 نتائج متتالية، ولا يعيد تشغيل قاعدة البيانات ولا يمس الجداول.')}</p>
        <div class="dd-actions" style="margin-top:0" role="group" aria-label="${t('وضع المتابعة')}">${modes.map(([m, label]) =>
            `<button type="button" class="btn btn-sm ${w.mode === m ? 'btn-primary' : 'btn-ghost'} dd-watch-mode" data-mode="${m}" aria-pressed="${w.mode === m}">${label}</button>`).join('')}</div>
        <div class="dd-watch-state">${state}${w.last && w.mode !== 'off' ? ` <span class="dd-muted">${t('آخر فحص: {0}', when(w.last.at))}</span>` : ''}</div>
        ${alerts ? `<ul class="dd-watch-list">${alerts}</ul>` : ''}${change}
        ${events ? `<details class="dd-watch-log"><summary>${t('السجل')}</summary><ul class="dd-watch-list">${events}</ul></details>` : ''}
    </div>`;
}

async function setWatchMode(mode, gen) {
    if (ddBusy || !ddWatch || mode === ddWatch.mode) return;
    if (mode === 'safe') {
        const ok = await showConfirm(t('تطبيق الآمن تلقائياً'),
            t('سيغيّر رعد وحده إعداداً واحداً كل مرة، بعد 3 نتائج متتالية وبذاكرة متاحة كافية، ويعيده إن ساءت الأرقام. كل تغيير يظهر هنا وفي سجل التغييرات مع زر تراجع. متابعة؟'));
        if (!ok) return;
    }
    await postWatch({ mode }, t('حُفظ وضع المتابعة'), gen);
}

async function undoWatch(gen) {
    const c = ddWatch?.change;
    if (ddBusy || !c?.can_undo) return;
    const ok = await showConfirm(t('التراجع عن آخر تغيير'),
        t('يعود {0} من {1} إلى {2} فوراً بلا إعادة تشغيل، ولا تعيد المتابعة تغييره قبل 30 يوماً. متابعة؟', c.key, c.new, c.old));
    if (ok && await postWatch({ undo: true }, t('أُعيدت القيمة السابقة'), gen)) load(true, gen);
}

async function postWatch(body, done, gen) {
    ddBusy = true;
    try {
        const r = await API.setDbWatch(body);
        if (gen !== ddGen) return false;
        if (r.watch) renderWatch(r.watch);
        showToast(r.success ? done : (r.output || t('فشلت العملية')), r.success ? 'success' : 'error');
        return !!r.success;
    } catch (e) {
        if (gen === ddGen) showToast(e?.message || t('فشلت العملية'), 'error');
        return false;
    } finally {
        ddBusy = false;
    }
}

function renderTune() {
    const el = document.getElementById('dd-tune');
    if (!el || !ddSuggest) return;
    const cur = ddSuggest.current || {};
    const sug = ddSuggest.suggested || {};
    const rows = Object.keys(sug).map((k) => {
        const c = cur[k] || {};
        const s = sug[k] || {};
        const src = DD_SRC[c.source] || DD_SRC.default;
        const val = ddValues[k] !== undefined ? ddValues[k] : (s.value == null ? '' : String(s.value));
        const changed = c.value == null || String(val) !== String(c.value);
        return `<tr>
            <td class="dd-mono">${escapeHtml(k)}
                <span class="dd-badge ${c.dynamic ? 'dyn' : 'static'}" title="${c.dynamic ? t('يُطبَّق فوراً بلا إعادة تشغيل') : t('يتطلب إعادة تشغيل MariaDB')}">${c.dynamic ? t('حيّ') : t('يلزم إعادة تشغيل')}</span></td>
            <td class="dd-mono">${escapeHtml(c.value == null ? '—' : String(c.value))}
                <span class="dd-badge ${src.cls}" title="${escapeHtml(src.title)}">${escapeHtml(src.label)}</span>
                ${c.pending ? `<span class="dd-badge pending" title="${t('قيمة الملف تختلف عن القيمة الحيّة — إعادة تشغيل معلّقة')}">${t('معلّق')}</span>` : ''}</td>
            <td><input type="text" class="dd-in ${changed ? 'changed' : ''}" data-key="${escapeHtml(k)}" value="${escapeHtml(val)}" dir="ltr"></td>
            <td class="dd-reason">${escapeHtml(s.reason || '')}</td>
        </tr>`;
    }).join('');
    const risk = ddSuggest.risk || {};
    el.innerHTML = `
        <div class="dd-section">
            <div class="dd-sec-title">${t('ضبط MariaDB — كل إعداد على حدة، مع سببه')}</div>
            <div class="dd-table-wrap"><table class="dd-table">
                <thead><tr><th>${t('الإعداد')}</th><th>${t('الحالي')}</th><th>${t('المقترح')}</th><th>${t('لماذا')}</th></tr></thead>
                <tbody>${rows}</tbody>
            </table></div>
            <div class="dd-actions">
                <button type="button" class="btn btn-primary btn-sm" id="dd-apply">${t('تطبيق المتغيّر فقط')}</button>
                <button type="button" class="btn btn-ghost btn-sm" id="dd-reset">${t('إزالة ضبط رعد')}</button>
                <label style="font-size:12px;display:flex;align-items:center;gap:6px">
                    <input type="checkbox" id="dd-restart"> ${t('إعادة تشغيل MariaDB بعد التطبيق (لسريان الإعدادات الثابتة)')}
                </label>
                <span class="dd-muted" id="dd-tune-state" style="font-size:11.5px"></span>
            </div>
            ${risk.messages?.length ? `<div class="dd-risk">${risk.messages.map((m) => escapeHtml(m)).join('<br>')}</div>` : ''}
        </div>`;
    renderTuneState();
}

function renderTuneState() {
    const el = document.getElementById('dd-tune-state');
    if (!el || !ddSuggest) return;
    const changes = collectChanges();
    const keys = Object.keys(changes);
    if (!keys.length) { el.textContent = t('لا تغييرات'); return; }
    const limits = ddSuggest.limits || {};
    const stat = keys.filter((k) => limits[k] && limits[k].dynamic === false);
    el.textContent = t('{0} تغيير', keys.length) + (stat.length ? t(' · {0} منها يتطلب إعادة تشغيل', stat.length) : t(' · كلها تُطبَّق بلا إعادة تشغيل'));
    document.querySelectorAll('.dd-in').forEach((i) => {
        const c = (ddSuggest.current || {})[i.dataset.key] || {};
        i.classList.toggle('changed', c.value == null || String(i.value) !== String(c.value));
    });
}

function collectChanges() {
    const out = {};
    const cur = (ddSuggest && ddSuggest.current) || {};
    document.querySelectorAll('.dd-in').forEach((i) => {
        const k = i.dataset.key;
        const v = i.value.trim();
        if (v === '') return;
        const c = cur[k] || {};
        if (c.value != null && String(v) === String(c.value)) return;
        out[k] = v;
    });
    return out;
}

// ══ التخزين / ووردبريس / سجل البطء ═════════════════════════════════════════
function renderStorage(s) {
    const el = document.getElementById('dd-storage');
    if (!el) return;
    if (s.skipped) {
        el.innerHTML = `<div class="dd-sec-title">${t('التخزين')}</div>
            <div class="dd-muted" style="font-size:12.5px">${t('عدد الجداول ({0}) تجاوز الحدّ — تُخطّى استعلامات الحجم.', escapeHtml(String(s.table_count ?? t('؟'))))}</div>`;
        return;
    }
    const eng = (s.engines || []).map((e) =>
        `<span class="dd-badge">${t('{0}: {1} جدول · {2} MB', escapeHtml(e.engine), escapeHtml(String(e.tables)), escapeHtml(String(e.mb)))}</span>`).join(' ');
    const rows = (s.top_tables || []).map((t) => `<tr>
        <td>${escapeHtml(t.database)}</td><td class="dd-mono">${escapeHtml(t.table)}</td>
        <td>${escapeHtml(t.engine)}</td><td>${escapeHtml(Number(t.rows).toLocaleString('en-US'))}</td>
        <td>${escapeHtml(String(t.mb))} MB</td></tr>`).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('التخزين — أكبر {0} جدولاً', escapeHtml(String((s.top_tables || []).length)))}</div>
        <div style="margin-bottom:8px">${eng}</div>
        <div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('القاعدة')}</th><th>${t('الجدول')}</th><th>${t('المحرّك')}</th><th>${t('الصفوف')}</th><th>${t('الحجم')}</th></tr></thead>
            <tbody>${rows || `<tr><td colspan="5" class="dd-muted">${t('لا جداول')}</td></tr>`}</tbody>
        </table></div>`;
}

function renderWp(w) {
    const el = document.getElementById('dd-wp');
    if (!el) return;
    const rows = (w.sites || []).map((s) => {
        const top = (s.top_options || []).slice(0, 3)
            .map((o) => `${o.option} (${o.kb} KB)`).join(t('، '));
        const heavy = s.autoload_bytes >= 204800 || s.autoload_rows >= 300;
        return `<tr>
            <td>${escapeHtml(s.database)}</td>
            <td class="dd-mono">${escapeHtml(s.table)}</td>
            <td class="dd-mono">${escapeHtml(s.prefix || '')}</td>
            <td>${escapeHtml(String(s.autoload_rows))}</td>
            <td class="${heavy ? 'dd-bad' : 'dd-good'}">${escapeHtml(String(s.autoload_kb))} KB</td>
            <td class="dd-reason">${escapeHtml(top)}</td></tr>`;
    }).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('ووردبريس — ما يُقرأ في كل طلب (autoload)')}</div>
        <div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('القاعدة')}</th><th>${t('جدول options')}</th><th>${t('البادئة')}</th><th>${t('صفوف autoload')}</th><th>${t('الحجم')}</th><th>${t('الأثقل')}</th></tr></thead>
            <tbody>${rows || `<tr><td colspan="6" class="dd-muted">${t('لا جداول options')}</td></tr>`}</tbody>
        </table></div>`;
}

/** الدومين إن عُرف من wp-config.php، وإلا اسم القاعدة. */
function siteOf(db) {
    const names = ddData?.wp_report?.domains?.[db];
    return names?.length ? `${names.join(t('، '))} (${db})` : db;
}

function renderSample(w) {
    const el = document.getElementById('dd-sample');
    if (!el) return;
    if (!w.available) { el.innerHTML = ''; return; }
    const s = w.sample;
    const pat = (p) => `<tr>
        <td>${escapeHtml(String(p.per_request))}</td><td>${escapeHtml(String(p.requests))}</td>
        <td>${escapeHtml(p.hint || '—')}</td><td class="dd-mono dd-reason">${escapeHtml(p.pattern || '')}</td></tr>`;
    const sites = (s?.databases || []).map((d) => {
        const rows = (d.repeated?.length ? d.repeated : d.top || []).slice(0, 5).map(pat).join('');
        return `<div style="margin-top:12px">
            <div><strong><bdi>${escapeHtml(siteOf(d.database))}</bdi></strong>
                <span class="dd-badge">${t('{0} طلب', escapeHtml(String(d.requests)))}</span>
                <span class="dd-badge ${d.median >= 100 ? 'dd-bad' : ''}">${t('الوسيط {0} استعلام في الطلب', escapeHtml(String(d.median)))}</span>
                <span class="dd-badge">${t('95% من الطلبات ≤ {0}', escapeHtml(String(d.p95)))}</span>
                <span class="dd-badge">${t('الأقصى {0}', escapeHtml(String(d.max)))}</span></div>
            <div class="dd-table-wrap" style="margin-top:6px"><table class="dd-table">
                <thead><tr><th>${t('مرات في الطلب')}</th><th>${t('الطلبات')}</th><th>${t('المصدر المحتمل')}</th><th>${t('النمط')}</th></tr></thead>
                <tbody>${rows}</tbody></table></div>
        </div>`;
    }).join('');
    const opts = [10, 20, 60].map((n) => `<option value="${n}" ${n === 20 ? 'selected' : ''}>${t('{0} ثانية', n)}</option>`).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('كم استعلاماً يحتاج كل طلب؟')}</div>
        <p class="dd-lead" style="margin-bottom:8px">${t('سجل البطء لا يرى صفحة تشغّل مئات الاستعلامات السريعة. عيّنة قصيرة تعدّها لكل طلب PHP وتُظهر ما يتكرر داخله. لا تعمل إلا حين تضغط.')}</p>
        <div class="dd-actions" style="margin-top:0">
            <select class="dd-sel" id="dd-sample-sec">${opts}</select>
            <button type="button" class="btn btn-primary btn-sm" id="dd-sample-run">${t('خذ عيّنة')}</button>
            ${s ? `<span class="dd-muted" style="font-size:12px">${t('آخر عيّنة: {0}، {1} استعلام في {2} ث', escapeHtml(new Date(s.at * 1000).toLocaleString(RAAD_LOCALE)), escapeHtml(fmt(s.queries)), escapeHtml(String(s.seconds)))}${s.cut ? ` · ${t('انتهت مبكراً لكبر الملف')}` : ''}</span>` : ''}
        </div>
        ${s && !sites ? `<div class="dd-muted" style="font-size:12.5px;margin-top:8px">${t('لم يبدأ طلب وينتهِ داخل العيّنة. جرّب مدة أطول أو وقتاً أنشط.')}</div>` : sites}`;
}

function renderSlow(sl) {
    const el = document.getElementById('dd-slow');
    if (!el) return;
    const p = sl.parsed;
    const rows = (p?.by_time || []).map((q) => `<tr>
        <td>${escapeHtml(String(q.count))}</td>
        <td>${t('{0} ث', escapeHtml(String(q.total_time_s)))}</td>
        <td>${t('{0} ث', escapeHtml(String(q.avg_time_s)))}</td>
        <td>${escapeHtml(String(q.avg_examined))} / ${escapeHtml(String(q.avg_sent))}</td>
        <td>${escapeHtml((q.databases || []).map(siteOf).join(t('، ')))}</td>
        <td>${escapeHtml(q.hint || '—')}</td>
        <td class="dd-mono dd-reason">${escapeHtml(q.pattern || '')}</td></tr>`).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('سجل الاستعلامات البطيئة')}</div>
        <div class="dd-actions" style="margin:0 0 10px">
            <span class="dd-badge ${sl.enabled ? 'raad' : 'def'}">${sl.enabled ? t('يعمل') : t('مطفأ')}</span>
            <span class="dd-muted" style="font-size:12px">${t('long_query_time = {0} ث {1} {2}', escapeHtml(String(sl.long_query_time ?? '—')), sl.file ? `· <span class="dd-mono">${escapeHtml(sl.file)}</span>` : '', sl.size_mb != null ? `· ${escapeHtml(String(sl.size_mb))} MB` : '')}</span>
            ${sl.enabled
                ? `<button type="button" class="btn btn-ghost btn-sm" id="dd-slow-off">${t('إيقاف سجل البطء')}</button>`
                : `<button type="button" class="btn btn-primary btn-sm" id="dd-slow-on">${t('تشغيل سجل البطء (2 ثانية)')}</button>`}
        </div>
        ${p ? `<div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('المرات')}</th><th>${t('الزمن الكلي')}</th><th>${t('المتوسط')}</th><th>${t('مفحوص/معاد')}</th><th>${t('الموقع')}</th><th>${t('المصدر المحتمل')}</th><th>${t('النمط')}</th></tr></thead>
            <tbody>${rows || `<tr><td colspan="7" class="dd-muted">${t('لا مدخلات في الذيل المقروء')}</td></tr>`}</tbody>
          </table></div>` : `<div class="dd-muted" style="font-size:12.5px">${t('لا ملف سجل مقروء.')}</div>`}`;
}

function renderNotes(notes) {
    const el = document.getElementById('dd-notes');
    if (!el) return;
    el.innerHTML = notes.map((n) => `<li>${escapeHtml(n)}</li>`).join('');
}

function showOutput(title, text) {
    const w = document.getElementById('dd-out-wrap');
    const titleEl = document.getElementById('dd-out-title');
    const o = document.getElementById('dd-out');
    if (!w || !titleEl || !o) return;
    w.hidden = false;
    titleEl.textContent = title;
    o.textContent = text || '';
}

// ══ الأحداث ════════════════════════════════════════════════════════════════
async function onDbClick(e) {
    const gen = ddGen;
    if (e.target.closest('#dd-refresh')) { load(true, gen); return; }
    if (e.target.closest('#dd-first-apply')) { await applyFirstSetup(gen); return; }
    if (e.target.closest('#dd-watch-undo')) { await undoWatch(gen); return; }
    const modeBtn = e.target.closest('.dd-watch-mode');
    if (modeBtn) { await setWatchMode(modeBtn.dataset.mode, gen); return; }
    if (e.target.closest('#dd-apply'))   { await applyTune(false, gen); return; }
    if (e.target.closest('#dd-reset'))   { await applyTune(true, gen); return; }
    if (e.target.closest('#dd-slow-on'))  { await setSlowlog('on', gen); return; }
    if (e.target.closest('#dd-slow-off')) { await setSlowlog('off', gen); return; }
    const catBtn = e.target.closest('.dd-cat-btn');
    if (catBtn) { ddCatFilter = catBtn.dataset.cat || 'all'; drawRecs(); return; }
    const fixBtn = e.target.closest('.dd-fix');
    if (fixBtn) {
        const args = fixBtn.dataset.args ? JSON.parse(fixBtn.dataset.args) : { action: fixBtn.dataset.action };
        await runFix(args, gen);
        return;
    }
    if (e.target.closest('#dd-sample-run')) {
        await runFix({ action: 'sample', seconds: Number(document.getElementById('dd-sample-sec')?.value || 20) }, gen);
        return;
    }
    const recBtn = e.target.closest('.dd-rec-apply');
    if (recBtn) { await applyRec(recBtn.dataset.rec, gen); return; }
}

async function applyTune(reset, gen) {
    if (ddBusy) return;
    const restart = !!document.getElementById('dd-restart')?.checked;
    let body;
    if (reset) {
        const ok = await showConfirm(t('إزالة ضبط رعد'),
            t('سيُحذف /etc/my.cnf.d/zz-raad-mysql.cnf وتعود الإعدادات إلى ما قبل رعد. ')
            + t('القيم الحيّة الحالية تبقى حتى إعادة تشغيل MariaDB. متابعة؟'));
        if (!ok) return;
        body = { reset: true, restart };
    } else {
        const settings = collectChanges();
        if (!Object.keys(settings).length) { showToast(t('لا تغييرات للتطبيق'), 'info'); return; }
        const lines = Object.entries(settings).map(([k, v]) => `${k} = ${v}`).join('\n');
        const ok = await showConfirm(t('تطبيق إعدادات قاعدة البيانات'),
            t('سيُكتب ما يلي في /etc/my.cnf.d/zz-raad-mysql.cnf:\n{0}\n\n', lines)
            + (restart ? t('وسيُعاد تشغيل MariaDB بعد التحقق من الإعداد.') : t('الإعدادات الحيّة تُطبَّق فوراً؛ الثابتة تنتظر إعادة تشغيل تختارها أنت.')));
        if (!ok) return;
        body = { settings, restart };
    }
    await postTune(body, gen);
}

async function postTune(body, gen) {
    ddBusy = true;
    showOutput(t('جارٍ التطبيق…'), '');
    try {
        const r = await API.applyDbTune(body);
        if (gen !== ddGen) return;
        showOutput(t('نتيجة الضبط'), r.output || '');
        showToast(t('طُبّق الإعداد'), 'success');
        await load(true, gen);
    } catch (e) {
        if (gen !== ddGen) return;
        const data = e?.data;
        if (data?.needs_confirm) {
            const ok = await showConfirm(t('تأكيد مطلوب — خطر على الذاكرة'),
                (data.risk?.messages || []).join('\n') + t('\n\nهل تريد المتابعة رغم ذلك؟'));
            if (ok) { ddBusy = false; await postTune({ ...body, confirm_risk: true }, gen); return; }
            showToast(t('أُلغيت العملية'), 'info');
        } else {
            showOutput(t('فشل الضبط'), e?.message || String(e));
            showToast(e?.message || t('فشل الضبط'), 'error');
        }
    } finally {
        ddBusy = false;
    }
}

async function setSlowlog(action, gen) {
    if (ddBusy) return;
    const ok = await showConfirm(action === 'on' ? t('تشغيل سجل الاستعلامات البطيئة') : t('إيقاف سجل الاستعلامات البطيئة'),
        action === 'on'
            ? t('سيُسجَّل كل استعلام يتجاوز ثانيتين. لا يُكتب شيء حين لا توجد استعلامات بطيئة. متابعة؟')
            : t('سيتوقف تسجيل الاستعلامات البطيئة. متابعة؟'));
    if (!ok) return;
    ddBusy = true;
    try {
        const r = await API.setDbSlowlog(action, action === 'on' ? 2 : undefined);
        if (gen !== ddGen) return;
        showOutput(t('سجل البطء'), r.output || '');
        showToast(action === 'on' ? t('شُغّل سجل البطء') : t('أُوقف سجل البطء'), 'success');
        await load(true, gen);
    } catch (e) {
        if (gen !== ddGen) return;
        showOutput(t('فشل سجل البطء'), e?.message || String(e));
        showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        ddBusy = false;
    }
}
        return initDb;
    })();


    // ── View Module: security.js ──
    const initSecurity = (function() {
/**
 * security.js — تبويب «🛡️ الحماية».
 *
 * خمسة أقسام، كلها من بيانات الخادم بلا أي رقم مُلفَّق في الواجهة:
 *   1) شريط الوضع — ما هو مُفعَّل على السيرفر الآن (disable_functions، تحصين Nginx، WAF…).
 *   2) النتائج مرتَّبة بالخطورة، كل واحدة بأرقام دليلها والموقع المتأثر وما يجب فعله.
 *   3) جدول لكل موقع: سلامة النواة · الملكية · غير المستخدم · المكشوف.
 *   4) فحص التمويه — بزر صريح «فحص التمويه الآن». لا يعمل تلقائياً أبداً.
 *   5) نموذج «الحماية الأساسية»: الحالي ← الجديد لكل بند وسببه، بنفس نمط تأكيد الخطر
 *      المستخدم في ضبط PHP وقواعد البيانات.
 *
 * لا تحديث دوري ولا طلب تمويه عند التحميل: فحص الأمان قراءة ملفات، وفحص التمويه طلبات
 * HTTP حيّة بأربع هويات لكل عنوان — ولا يبدأ إلا بزر.
 */

const SEC_SEV = {
    critical: { cls: 'critical', label: t('حرج'),    icon: '' },
    warning:  { cls: 'warning',  label: t('تحذير'),  icon: '' },
    info:     { cls: 'info',     label: t('للعلم'),  icon: '' },
    ok:       { cls: 'ok',       label: t('سليم'),   icon: '' },
};
const SEV_ORDER = ['critical', 'warning', 'info', 'ok'];
// نقطة لون الخطورة (بدل دوائر الإيموجي الملوّنة)
const sevDot = (meta) => `<span class="sec-dot ${meta.cls}"></span>`;

const STATE_LABEL = {
    ok:           { label: t('في مكانه أصلاً'), cls: 'status-ok' },
    needs_change: { label: t('يحتاج تغييراً'),   cls: 'status-warn' },
    skipped:      { label: t('غير منطبق'),      cls: 'status-info' },
    unknown:      { label: t('غير معروف'),      cls: 'status-info' },
    changed:      { label: t('تغيّر'),           cls: 'status-ok' },
    failed:       { label: t('فشل'),            cls: 'status-danger' },
};

let scanData = null;
let baseline = null;
let selectedItems = new Set();
let selectedLevel = 'wp-safe';

function initSecurity(container) {
    container.innerHTML = shell();
    bind(container);
    loadScan(false);
    loadBaseline();
}

function shell() {
    return `
    <h2 class="section-title">${t('الحماية')}
        <span class="section-sub">${t('فحص الاختراق والتمويه، والتحصين الأساسي القابل للتراجع')}</span>
    </h2>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header">
            <div class="card-title">${icon('shield')}${t('وضع الحماية على السيرفر')}</div>
            <div style="display:flex;gap:8px;align-items:center">
                <span id="sec-scan-age" class="status-badge status-info">${t('جارٍ التحميل…')}</span>
                <button class="btn btn-ghost btn-sm" id="sec-rescan-btn">${t('إعادة الفحص')}</button>
            </div>
        </div>
        <div id="sec-posture">—</div>
        <div id="sec-limits" style="margin-top:12px;font-size:11.5px;color:var(--text-muted);line-height:1.8"></div>
    </div>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header"><div class="card-title">${icon('alert')}${t('النتائج')}</div>
            <span id="sec-find-count" class="status-badge status-info">—</span></div>
        <div id="sec-findings">${t('جارٍ التحميل…')}</div>
    </div>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header"><div class="card-title">${icon('globe')}${t('المواقع')}</div></div>
        <div id="sec-sites" style="overflow-x:auto">${t('جارٍ التحميل…')}</div>
    </div>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header">
            <div class="card-title">${icon('search')}${t('فحص التمويه وتسميم الخريطة')}</div>
            <div style="display:flex;gap:8px;align-items:center">
                <span id="sec-cloak-mode" class="status-badge status-info">—</span>
                <button class="btn btn-primary btn-sm" id="sec-cloak-btn">${t('فحص التمويه الآن')}</button>
            </div>
        </div>
        <p style="font-size:12px;color:var(--text-secondary);line-height:1.9;margin:0 0 12px">
            ${t('يطلب رعد نفس العنوان بأربع هويات — Googlebot، متصفح سطح مكتب، متصفح جوال، وبلا User-Agent — ويقارن. هذا ما يهزم التمويه: البرمجية الخبيثة تخدم السبام لجوجل، وتحوّل زوّار الجوال وحدهم، وتُظهر لك موقعاً نظيفاً. لا إضافة ووردبريس تكشف ذلك لأنها تعمل داخل نفس الطلب الذي يخدعها.')}
            <strong>${t('الافتراضي تنبيه فقط ولا حظر تلقائي')}</strong>${t(': كاشف جديد له إنذارات كاذبة، وحجب صفحاتك أنت أسوأ من الإصابة.')}
        </p>
        <div id="sec-cloak">—</div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title">${icon('lock')}${t('الحماية الأساسية')}</div>
            <span id="sec-base-count" class="status-badge status-info">—</span>
        </div>
        <div id="sec-baseline">${t('جارٍ التحميل…')}</div>
    </div>

    <div class="grid-2" style="margin-top:18px">
        <div class="card">
            <div class="card-title sec-mb">${icon('shield')}ModSecurity (WAF)</div>
            <div id="modsec-status" class="status-badge status-info">${t('جارٍ التحميل...')}</div>
            <p style="font-size:12px;color:var(--text-muted);margin-top:10px">
                ${t('جدار حماية على مستوى التطبيق. يحجب أنماط هجوم معروفة (SQL Injection، XSS، RCE) ولا يكشف باباً خلفياً مزروعاً أصلاً.')}
            </p>
        </div>
        <div class="card">
            <div class="card-title sec-mb">${icon('lock')}Fail2ban</div>
            <div id="fail2ban-status" class="status-badge status-info">${t('جارٍ التحميل...')}</div>
            <p style="font-size:12px;color:var(--text-muted);margin-top:10px">
                ${t('يحجب عناوين IP التي تحاول تخمين كلمات المرور على SSH أو wp-login.')}
            </p>
        </div>
    </div>
    <style>
    .sec-mb { margin-bottom:12px; }
    .sec-dot { display:inline-block; width:8px; height:8px; border-radius:50%; margin-inline-end:8px; vertical-align:1px; background:var(--info); }
    .sec-dot.critical { background:var(--danger); box-shadow:0 0 0 3px var(--danger-soft); }
    .sec-dot.warning { background:var(--warning); box-shadow:0 0 0 3px var(--warning-soft); }
    .sec-dot.ok { background:var(--success); box-shadow:0 0 0 3px var(--success-soft); }
    .sec-note { display:flex; gap:6px; align-items:flex-start; }
    .sec-note .ico { margin-top:4px; color:var(--warning); }
    .sec-table { font-size:12.5px; }
    .sec-table td { white-space:nowrap; }
    #sec-posture .status-badge { margin:0 0 6px 6px; }
    </style>`;
}

function bind(container) {
    container.querySelector('#sec-rescan-btn')?.addEventListener('click', () => loadScan(true));
    container.querySelector('#sec-cloak-btn')?.addEventListener('click', runCloaking);
}

// ── 1) الوضع ─────────────────────────────────────────────────────────────────
function renderPosture(d) {
    const p = d?.server || {};
    const ws = p.webserver || {};
    const chips = [];
    // قراءة فاشلة تُعرَض «تعذّر التحقق» لا «مطفأ»: الحكم الخاطئ أسوأ من غيابه
    const unknownTxt = p.webserver_available === false ? t('تعذّر التحقق') : t('غير معروف');
    const chip = (label, state, title) => {
        const cls = state === true ? 'status-ok' : state === false ? 'status-warn' : 'status-info';
        const txt = state === true ? t('مُفعَّل') : state === false ? t('مطفأ') : unknownTxt;
        return `<span class="status-badge ${cls}" title="${escapeHtml(title || '')}"
            style="margin:0 0 6px 6px">${escapeHtml(label)}: ${txt}</span>`;
    };
    const lvl = p.disable_functions_level;
    chips.push(`<span class="status-badge ${lvl ? 'status-ok' : 'status-warn'}" style="margin:0 0 6px 6px">
        ${t('الدوال الخطيرة: {0} ({1} إصدار PHP)', lvl ? escapeHtml(lvl) : t('غير معطَّلة'), Number(p.php_versions || 0))}</span>`);
    chips.push(chip(t('تحصين ووردبريس في Nginx'), ws.wp_hardening ?? null,
        t('منع تنفيذ PHP في uploads وحجب الملفات الحساسة')));
    chips.push(chip(t('حظر xmlrpc'), ws.block_xmlrpc ?? null, t('يعطّل Jetpack وتطبيق الجوال')));
    chips.push(chip(t('منع تعداد المستخدمين'), ws.block_user_enumeration ?? null,
        t('يعطّل صفحات الكُتّاب ومسار المستخدمين في REST')));
    chips.push(chip(t('حد محاولات الدخول'), ws.login_rate_limit ?? null, t('على wp-login.php')));
    chips.push(chip(t('نمط Nginx أمام Apache'), p.nginx_active ?? null,
        t('بنود طبقة Nginx لا تسري إلا في هذا النمط')));

    const src = p.webserver_source ? `<div style="font-size:11.5px;color:var(--text-muted);margin-top:6px">
        ${t('مصدر قيم الويب سيرفر: {0}{1}', escapeHtml(p.webserver_source), 
            p.webserver_available === false && p.install_dir
                ? t(' · مجلد التثبيت: {0}', escapeHtml(p.install_dir)) : '')}</div>` : '';
    document.getElementById('sec-posture').innerHTML = chips.join('') + src;

    const cannot = (d?.summary?.cannot || []).map(c => `<div>• ${escapeHtml(c)}</div>`).join('');
    const notes = (d?.notes || []).map(n => `<div class="sec-note">${icon('alert', 'ico-xs')} ${escapeHtml(n)}</div>`).join('');
    document.getElementById('sec-limits').innerHTML =
        `<div style="font-weight:700;margin-bottom:4px">${t('ما لا يفعله هذا الفحص — بصراحة:')}</div>${cannot}${notes}`;
}

// ── 2) النتائج ───────────────────────────────────────────────────────────────
/**
 * نطاق النتيجة: الدومين المتأثر، أو «على مستوى السيرفر» صراحةً.
 * الحقل الفارغ كان يجعل المخرجات بلا قيمة على سيرفر فيه عدة مواقع.
 */
function scopeBadge(f) {
    if (f.scope === 'server' || !f.domain) {
        return `<span class="status-badge status-info" style="font-size:11px;white-space:nowrap">${t('على مستوى السيرفر')}</span>`;
    }
    return `<span class="status-badge status-info mono" style="font-size:11px">${escapeHtml(f.domain)}</span>`;
}

function evidenceHtml(ev) {
    const keys = Object.keys(ev || {});
    if (!keys.length) return '';
    return `<div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">` + keys.map(k =>
        `<span class="status-badge status-info" style="font-size:11px">${escapeHtml(k)}: ${escapeHtml(ev[k])}</span>`
    ).join('') + `</div>`;
}

function renderFindings(d) {
    const list = d?.findings || [];
    const el = document.getElementById('sec-findings');
    const bySev = d?.summary?.by_severity || {};
    document.getElementById('sec-find-count').textContent =
        t('حرج {0} · تحذير {1} · سليم {2}', Number(bySev.critical || 0), Number(bySev.warning || 0), Number(bySev.ok || 0));

    if (!list.length) {
        el.innerHTML = `<div style="color:var(--text-muted);font-size:13px">${t('لا نتائج — لم يُفحص أي موقع ووردبريس بعد.')}</div>`;
        return;
    }
    let html = '';
    for (const sev of SEV_ORDER) {
        const rows = list.filter(f => f.severity === sev);
        if (!rows.length) continue;
        const meta = SEC_SEV[sev];
        html += `<div style="margin:14px 0 6px;font-weight:700;font-size:13px">
            ${sevDot(meta)}${escapeHtml(meta.label)} <span style="color:var(--text-muted)">(${rows.length})</span></div>`;
        html += rows.map(f => `
            <div class="card" style="padding:12px;margin-bottom:8px;border-inline-start:3px solid var(--${meta.cls === 'ok' ? 'success' : meta.cls === 'critical' ? 'danger' : meta.cls === 'warning' ? 'warning' : 'info'}, var(--border))">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
                    <div style="font-weight:700;font-size:13.5px">${escapeHtml(f.title)}</div>
                    ${scopeBadge(f)}
                </div>
                ${f.detail ? `<div style="font-size:12px;color:var(--text-secondary);line-height:1.9;margin-top:4px">${escapeHtml(f.detail)}</div>` : ''}
                ${evidenceHtml(f.evidence)}
                ${f.advice ? `<div style="font-size:12px;margin-top:6px;color:var(--text-muted)">↪ ${escapeHtml(f.advice)}</div>` : ''}
            </div>`).join('');
    }
    el.innerHTML = html;
}

// ── 3) المواقع ───────────────────────────────────────────────────────────────
function renderSites(d) {
    const sites = d?.sites || [];
    const el = document.getElementById('sec-sites');
    if (!sites.length) {
        el.innerHTML = `<div style="color:var(--text-muted);font-size:13px">${t('لا مواقع ووردبريس مكتشفة على هذا السيرفر.')}</div>`;
        return;
    }
    // الحقل الغائب (نتيجة مخزَّنة من إصدار أقدم) = مفحوص؛ false الصريحة وحدها = لم يُفحص
    const dash = `<span class="status-badge status-info" title="${t('لم يُفحص هذا الموقع')}">—</span>`;
    const core = s => {
        const c = s.core || {};
        if (s.scanned === false) return dash;
        if (c.available !== true) return `<span class="status-badge status-info" title="${escapeHtml(c.reason || '')}">${t('لم يُفحص')}</span>`;
        const bad = Number(c.modified_count || 0) + Number(c.missing_count || 0);
        return bad === 0
            ? `<span class="status-badge status-ok">${t('سليمة ({0} ملف)', Number(c.checked || 0))}</span>`
            : `<span class="status-badge status-danger">${t('{0} ملف مختلف من {1}', bad, Number(c.checked || 0))}</span>`;
    };
    const own = s => {
        const o = s.ownership || {};
        if (s.scanned === false) return dash;
        if (o.available !== true) return `<span class="status-badge status-info" title="${escapeHtml(o.reason || '')}">${t('لم يُفحص')}</span>`;
        return Number(o.total || 0) === 0
            ? `<span class="status-badge status-ok">${t('سليمة')}</span>`
            : `<span class="status-badge status-warn">${t('{0} ملف بمالك آخر', Number(o.total))}</span>`;
    };
    const unused = s => {
        if (s.scanned === false) return dash;
        if (s.active_source === null || s.active_source === undefined) {
            return `<span class="status-badge status-info" title="${escapeHtml(s.active_reason || t('المفعَّل يُقرأ من قاعدة بيانات الموقع'))}">${t('غير محدَّد')}</span>`;
        }
        const n = [...(s.plugins || []), ...(s.themes || [])].filter(i => i.active === false).length;
        return n === 0 ? `<span class="status-badge status-ok">${t('لا شيء')}</span>`
                       : `<span class="status-badge status-warn">${t('{0} غير مستخدم', n)}</span>`;
    };
    const exposed = s => {
        const e = s.exposed || {};
        if (s.scanned === false) return dash;
        if (e.available !== true) return `<span class="status-badge status-info">${t('لم يُفحص')}</span>`;
        const n = (e.found || []).length;
        return n === 0 ? `<span class="status-badge status-ok">${t('لا شيء ({0} مسار)', Number(e.checked || 0))}</span>`
                       : `<span class="status-badge status-danger">${t('{0} مكشوف', n)}</span>`;
    };
    // PHP في uploads: حارس المجلد المعتاد (index.php فارغ) ليس باباً خلفياً — يُفصل عن الكود
    const uploads = s => {
        if (s.scanned === false) return dash;
        const all = s.uploads_php || [];
        const real = all.filter(f => f.benign !== true).length;
        const guards = all.length - real;
        if (real > 0) {
            return `<span class="status-badge status-danger">${t('{0} فيه كود', real)}</span>`
                + (guards ? ` <span class="status-badge status-info" style="font-size:10.5px">${t('+{0} حارس', guards)}</span>` : '');
        }
        return guards > 0
            ? `<span class="status-badge status-info" title="${t('index.php فارغ لمنع سرد المجلد')}">${t('{0} حارس معتاد', guards)}</span>`
            : `<span class="status-badge status-ok">${t('لا شيء')}</span>`;
    };
    const wp = s => {
        if (s.is_wordpress === true) {
            return `<span title="${escapeHtml(s.wp_detect || '')}">${escapeHtml(s.wp_version || t('نعم'))}</span>`;
        }
        return `<span class="status-badge status-info">${t('ليس ووردبريس')}</span>`;
    };
    el.innerHTML = `<table class="audit-table sec-table">
        <thead><tr>
            <th>${t('الموقع')}</th><th>${t('المستخدم')}</th><th>${t('ووردبريس')}</th><th>${t('سلامة النواة')}</th>
            <th>${t('الملكية')}</th><th>${t('غير المستخدم')}</th><th>${t('PHP في uploads')}</th><th>${t('ملفات مكشوفة')}</th>
        </tr></thead><tbody>${sites.map(s => `<tr${s.scanned === false ? ' style="opacity:.75"' : ''}>
            <td class="mono">${escapeHtml(s.domain)}${s.scanned !== false ? ''
                : `<div style="font-size:11px;color:var(--${s.skip_severity === 'info' ? 'text-muted' : 'warning'});line-height:1.7;white-space:normal;max-width:360px">
                    ${t('{0}لم يُفحص: {1}', s.skip_severity === 'info' ? '' : icon('alert', 'ico-xs') + ' ', escapeHtml(s.skip_reason || t('بلا سبب مسجَّل')))}</div>`}</td>
            <td class="mono">${escapeHtml(s.user)}</td>
            <td>${wp(s)}</td>
            <td>${core(s)}</td>
            <td>${own(s)}</td>
            <td>${unused(s)}</td>
            <td>${uploads(s)}</td>
            <td>${exposed(s)}</td>
        </tr>`).join('')}</tbody></table>
        <div style="font-size:11.5px;color:var(--text-muted);margin-top:8px;line-height:1.8">
            ${t('كل دومين على السيرفر مذكور أعلاه. الصف الذي يقول «لم يُفحص» ومعه سببه')}
            <strong>${t('ليس موقعاً سليماً')}</strong> ${t('— أصلِح السبب ثم أعد الفحص.')}
        </div>`;
}

// ── 4) التمويه ───────────────────────────────────────────────────────────────
function renderCloaking(c, mode) {
    const badge = document.getElementById('sec-cloak-mode');
    if (badge) {
        badge.className = 'status-badge ' + (mode === 'block' ? 'status-warn' : 'status-ok');
        badge.textContent = mode === 'block' ? t('الحظر التلقائي مُفعَّل') : t('تنبيه فقط (الافتراضي)');
    }
    const el = document.getElementById('sec-cloak');
    if (!c) {
        el.innerHTML = `<div style="color:var(--text-muted);font-size:13px">
            ${t('لم يُشغَّل فحص التمويه بعد. اضغط «فحص التمويه الآن» — يستغرق وقتاً لأنه يطلب كل عنوان أربع مرات، ولا يعمل تلقائياً إطلاقاً.')}</div>`;
        return;
    }
    const when = c.generated_at ? t('آخر فحص: {0}', escapeHtml(c.generated_at)) : '';
    const list = c.findings || [];
    const rows = list.length ? list.map(f => {
        const meta = SEC_SEV[f.severity] || SEC_SEV.info;
        return `<div class="card" style="padding:10px;margin-bottom:8px">
            <div style="display:flex;justify-content:space-between;gap:8px;align-items:flex-start">
                <div style="font-weight:700;font-size:13px">${sevDot(meta)}${escapeHtml(f.title)}</div>
                <span class="status-badge status-info mono" style="font-size:11px">${escapeHtml(f.domain || '')}${f.url ? ' ' + escapeHtml(f.url) : ''}</span>
            </div>
            ${evidenceHtml(f.evidence)}
            ${f.advice ? `<div style="font-size:12px;margin-top:6px;color:var(--text-muted)">↪ ${escapeHtml(f.advice)}</div>` : ''}
        </div>`;
    }).join('') : `<div style="color:var(--text-muted);font-size:13px">${t('لا فروق بين الهويات على العناوين المفحوصة.')}</div>`;

    const smap = (c.sites || []).map(s => {
        const m = s.sitemap || {};
        if (m.available !== true) {
            return `<div class="mono" style="font-size:11.5px;color:var(--text-muted)">${escapeHtml(s.domain)} — ${escapeHtml(m.reason || t('لا خريطة'))}</div>`;
        }
        return `<div class="mono" style="font-size:11.5px">${t('{0} — خريطة: {1} عنوان {2} {3}', escapeHtml(s.domain), Number(m.url_count || 0), m.first_run ? t('· بصمة مرجعية سُجِّلت') : m.changed ? t('· تغيّرت عن آخر فحص') : t('· لم تتغيّر'), (m.external_hosts || []).length ? `· <span style="color:var(--danger)">${t('مضيفون خارجيون: {0}', escapeHtml((m.external_hosts || []).map(h => h.host).join(', ')))}</span>` : '')}</div>`;
    }).join('');

    el.innerHTML = `<div style="font-size:11.5px;color:var(--text-muted);margin-bottom:8px">${when}
        ${c.cached ? t(' (نتيجة محفوظة — لم يُطلب أي عنوان الآن)') : ''}</div>
        ${rows}
        <div style="margin-top:10px">${smap}</div>
        ${c.disclaimer ? `<div style="font-size:11.5px;color:var(--text-muted);margin-top:10px;line-height:1.8">ℹ ${escapeHtml(c.disclaimer)}</div>` : ''}`;
}

async function runCloaking() {
    const btn = document.getElementById('sec-cloak-btn');
    const ok = await showConfirm(t('فحص التمويه الآن'),
        t('سيطلب رعد الصفحة الرئيسية وعيّنة من مقالات كل موقع أربع مرات لكل عنوان (Googlebot، ')
        + t('سطح مكتب، جوال، بلا User-Agent). قد يستغرق دقيقة أو أكثر. لا يُحجب شيء تلقائياً.'));
    if (!ok) return;
    btn.disabled = true;
    btn.textContent = t('جارٍ الفحص…');
    try {
        const d = await API.runCloakingScan(null);
        renderCloaking(d, d.mode);
        showToast(t('انتهى فحص التمويه'), 'success');
    } catch (err) {
        showToast(t('فشل فحص التمويه: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('فحص التمويه الآن');
    }
}

// ── 5) الحماية الأساسية ──────────────────────────────────────────────────────
function renderBaseline(b) {
    baseline = b;
    selectedLevel = b.level;
    selectedItems = new Set(b.selected || []);
    document.getElementById('sec-base-count').textContent =
        Number(b.changes || 0) === 0 ? t('لا شيء يحتاج تغييراً') : t('{0} بنداً يحتاج تغييراً', Number(b.changes));

    const levels = (b.levels || []).map(l => `
        <label class="security-level ${l.id === selectedLevel ? 'active' : ''}" data-level="${escapeHtml(l.id)}"
               style="display:flex;gap:10px;align-items:flex-start;cursor:pointer;padding:10px">
            <input type="radio" name="sec-level" value="${escapeHtml(l.id)}" ${l.id === selectedLevel ? 'checked' : ''}>
            <div style="flex:1">
                <div style="font-weight:700;font-size:13px">${escapeHtml(l.id)}${l.default ? t(' — الافتراضي') : ''}</div>
                <div class="mono" style="font-size:11px;color:var(--danger);margin:4px 0">${t('يحجب: {0}', escapeHtml((l.funcs || []).join(', ')))}</div>
                <div style="font-size:11.5px;color:var(--text-secondary);line-height:1.8">${escapeHtml(l.breaks)}</div>
            </div>
        </label>`).join('');

    const items = (b.items || []).map(it => {
        const st = STATE_LABEL[it.state] || STATE_LABEL.unknown;
        return `
        <tr>
            <td><label style="display:flex;gap:8px;align-items:center;cursor:pointer">
                <input type="checkbox" class="sec-item" value="${escapeHtml(it.key)}" ${it.selected ? 'checked' : ''}>
                <span style="font-weight:600">${escapeHtml(it.label)}</span>
                ${it.risky ? `<span class="status-badge status-warn" style="font-size:10.5px">${t('قد يغيّر سلوك موقع')}</span>` : ''}
            </label></td>
            <td class="mono" style="font-size:11.5px">${escapeHtml(it.current)}</td>
            <td class="mono" style="font-size:11.5px">${escapeHtml(it.new)}</td>
            <td><span class="status-badge ${st.cls}">${escapeHtml(st.label)}</span></td>
            <td style="font-size:11.5px;color:var(--text-secondary);line-height:1.8">
                ${escapeHtml(it.reason)}
                <div style="color:var(--text-muted);margin-top:4px">${t('قد يعطّل: {0}', escapeHtml(it.breaks))}</div>
                ${it.detail ? `<div style="color:var(--text-muted);margin-top:4px">${escapeHtml(it.detail)}</div>` : ''}
            </td>
        </tr>`;
    }).join('');

    const notProtected = (b.not_protected || []).map(x => `<div>• ${escapeHtml(x)}</div>`).join('');

    document.getElementById('sec-baseline').innerHTML = `
        <div style="font-size:12px;color:var(--text-secondary);line-height:1.9;margin-bottom:12px">
            ${escapeHtml(b.reversible)}<br>
            <strong>${escapeHtml(b.cache_warning)}</strong>
        </div>
        <div style="font-weight:700;font-size:13px;margin:10px 0 6px">${t('مستوى الدوال المعطَّلة')}</div>
        <div class="security-levels" id="sec-levels" style="display:grid;gap:8px;margin-bottom:14px">${levels}</div>
        <div style="font-weight:700;font-size:13px;margin:10px 0 6px">${t('البنود — الحالي ← الجديد')}</div>
        <div style="overflow-x:auto"><table class="data-table" style="width:100%;font-size:12.5px">
            <thead><tr><th>${t('البند')}</th><th>${t('الحالي')}</th><th>${t('الجديد')}</th><th>${t('الحالة')}</th><th>${t('السبب')}</th></tr></thead>
            <tbody>${items}</tbody></table></div>
        <div style="margin-top:14px;font-size:11.5px;color:var(--text-muted);line-height:1.8">
            <div style="font-weight:700;margin-bottom:4px">${t('ما لا يحميه هذا التحصين:')}</div>${notProtected}</div>
        <div style="display:flex;gap:8px;margin-top:14px">
            <button class="btn btn-ghost" id="sec-base-report">${t('تحديث التقرير')}</button>
            <button class="btn btn-danger" id="sec-base-apply">${t('تطبيق الحماية الأساسية')}</button>
        </div>
        <div id="sec-base-result" style="margin-top:12px"></div>`;

    document.getElementById('sec-levels')?.addEventListener('change', e => {
        if (e.target?.name === 'sec-level') {
            selectedLevel = e.target.value;
            loadBaseline();
        }
    });
    document.getElementById('sec-baseline')?.addEventListener('change', e => {
        if (e.target?.classList?.contains('sec-item')) {
            if (e.target.checked) selectedItems.add(e.target.value);
            else selectedItems.delete(e.target.value);
        }
    });
    document.getElementById('sec-base-report')?.addEventListener('click', () => loadBaseline());
    document.getElementById('sec-base-apply')?.addEventListener('click', applyBaseline);
}

async function loadBaseline() {
    try {
        const items = selectedItems.size ? [...selectedItems] : null;
        const b = await API.getSecurityBaseline(selectedLevel, items);
        renderBaseline(b);
    } catch (err) {
        document.getElementById('sec-baseline').innerHTML =
            `<div style="color:var(--danger);font-size:13px">${t('فشل تحميل التقرير: {0}', escapeHtml(err.message))}</div>`;
    }
}

async function applyBaseline() {
    const items = [...selectedItems];
    if (!items.length) { showToast(t('اختر بنداً واحداً على الأقل'), 'warn'); return; }
    const risky = (baseline?.items || []).filter(i => i.risky && selectedItems.has(i.key));
    let body = t('المستوى: {0} · البنود: {1}. كل ملف يُعدَّل تُؤخَذ له نسخة احتياطية.', selectedLevel, items.length);
    if (risky.length || selectedLevel === 'strict') {
        body += t('\n\nتنبيه: ') + (selectedLevel === 'strict' ? t('المستوى strict قد يعطّل إضافات شرعية. ') : '')
            + risky.map(r => `${r.label} — ${r.breaks}`).join(' | ');
    }
    if (!await showConfirm(t('تطبيق الحماية الأساسية'), body)) return;

    const btn = document.getElementById('sec-base-apply');
    btn.disabled = true;
    btn.textContent = t('جارٍ التطبيق…');
    const out = document.getElementById('sec-base-result');
    try {
        let res;
        try {
            res = await API.applySecurityBaseline({ level: selectedLevel, items });
        } catch (err) {
            // 422 ببوابة الخطر: نعيد الإرسال بتأكيد صريح بعد أن يرى المستخدم الأسباب
            if (err?.data?.needs_confirm) {
                const msgs = (err.data.risk?.messages || []).join('\n');
                if (!await showConfirm(t('تأكيد صريح مطلوب'), msgs || err.message)) throw err;
                res = await API.applySecurityBaseline({ level: selectedLevel, items, confirm_risk: true });
            } else {
                throw err;
            }
        }
        const resultHtml = (res.parsed || []).map(it => {
            const st = STATE_LABEL[it.state] || STATE_LABEL.unknown;
            return `<div style="font-size:12px;margin-bottom:4px">
                <span class="status-badge ${st.cls}">${escapeHtml(st.label)}</span>
                <span class="mono">${escapeHtml(it.key)}</span> — ${escapeHtml(it.detail)}</div>`;
        }).join('') + `<div style="font-size:12px;color:var(--warning);margin-top:8px">
            ${icon('alert', 'ico-xs')} ${escapeHtml(res.cache_warning || '')}</div>`;
        showToast(t('طُبِّقت الحماية الأساسية'), 'success');
        // التقرير يُعاد بناؤه أولاً (يمسح الحاوية)، ثم تُكتب النتيجة في الحاوية الجديدة —
        // وإلا اختفت نتيجة التطبيق من أمام المستخدم بعد لحظة بلا سبب ظاهر
        await loadBaseline();
        const fresh = document.getElementById('sec-base-result');
        if (fresh) { fresh.innerHTML = resultHtml; }
        loadScan(true);
        return;
    } catch (err) {
        out.innerHTML = `<div style="color:var(--danger);font-size:12.5px">${t('فشل: {0}', escapeHtml(err.message))}</div>`;
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تطبيق الحماية الأساسية');
    }
}

// ── التحميل ──────────────────────────────────────────────────────────────────
async function loadScan(refresh) {
    const age = document.getElementById('sec-scan-age');
    const btn = document.getElementById('sec-rescan-btn');
    if (btn) { btn.disabled = true; }
    if (age) { age.textContent = refresh ? t('جارٍ الفحص…') : t('جارٍ التحميل…'); }
    try {
        const d = await API.getSecurityScan(refresh);
        scanData = d;
        if (age) {
            age.className = 'status-badge ' + (d.cached ? 'status-info' : 'status-ok');
            age.textContent = d.cached
                ? t('نتيجة محفوظة (عمرها {0} ث)', Number(d.cache_age_s || 0))
                : t('فحص جديد — {0} ms', Number(d.duration_ms || 0));
        }
        renderPosture(d);
        renderFindings(d);
        const un = Number(d?.summary?.sites_unscanned || 0);
        const hdr = document.querySelector('#sec-sites')?.closest('.card')?.querySelector('.card-title');
        if (hdr) {
            hdr.textContent = t('المواقع — {0} مفحوص', Number(d?.summary?.sites_scanned || 0))
                + (un > 0 ? t(' · {0} لم يُفحص', un) : '');
        }
        renderSites(d);
        renderCloaking(d.cloaking_last, d.cloaking_mode);
        loadStatusCards();
    } catch (err) {
        if (age) { age.className = 'status-badge status-danger'; age.textContent = t('فشل الفحص'); }
        document.getElementById('sec-findings').innerHTML =
            `<div style="color:var(--danger);font-size:13px">${t('فشل فحص الأمان: {0}', escapeHtml(err.message))}</div>`;
    } finally {
        if (btn) { btn.disabled = false; }
    }
}

async function loadStatusCards() {
    try {
        const data = await API.getDisableFunctions();
        const msEl = document.getElementById('modsec-status');
        if (msEl) msEl.outerHTML = data?.modsecurity === 'on'
            ? `<span id="modsec-status" class="status-badge status-ok">${t('نشط (حجب)')}</span>`
            : data?.modsecurity === 'learning'
            ? `<span id="modsec-status" class="status-badge status-info">${t('وضع التعلّم (تسجيل فقط)')}</span>`
            : `<span id="modsec-status" class="status-badge status-warn">${t('غير نشط')}</span>`;
        const f2 = document.getElementById('fail2ban-status');
        if (f2) f2.outerHTML = data?.fail2ban === 'active'
            ? `<span id="fail2ban-status" class="status-badge status-ok">${t('نشط')}</span>`
            : `<span id="fail2ban-status" class="status-badge status-warn">${t('غير نشط')}</span>`;
    } catch { /* صامت: بطاقتا الحالة ثانويتان */ }
}
        return initSecurity;
    })();


    // ── View Module: software.js ──
    const initSoftware = (function() {
/**
 * software.js — «البرامج والتحديثات»: رعد نفسه، إضافات Apache وPHP الأساسية، ومكوّنات السيرفر
 */

const COMPONENTS = [
    { id: 'apache',    icon: 'server', name: 'Apache (httpd)',     desc: t('ويب سيرفر Apache مع mod_rewrite وmod_security') },
    { id: 'nginx',     icon: 'bolt', name: 'Nginx',              desc: t('Nginx كـ Reverse Proxy أو Edge Server') },
    { id: 'php83',     icon: 'code', name: 'PHP 8.3 (EA4)',      desc: t('PHP {0} مع الإضافات الأساسية عبر EasyApache 4', '8.3') },
    { id: 'php84',     icon: 'code', name: 'PHP 8.4 (EA4)',      desc: t('PHP {0} مع الإضافات الأساسية عبر EasyApache 4', '8.4') },
    { id: 'php85',     icon: 'code', name: 'PHP 8.5 (EA4)',      desc: t('PHP {0} مع الإضافات الأساسية عبر EasyApache 4', '8.5') },
    { id: 'mysql',     icon: 'db', name: 'MariaDB / MySQL',   desc: t('قاعدة بيانات MariaDB أو MySQL مع InnoDB') },
    { id: 'redis',     icon: 'mem', name: 'Redis',              desc: t('كاش Object Cache وSession Storage عالي الأداء') },
    { id: 'modsec',    icon: 'shield', name: 'ModSecurity',        desc: t('جدار الحماية WAF — يبدأ بوضع التعلّم (تسجيل فقط)') },
    { id: 'fail2ban',  icon: 'lock', name: 'Fail2ban',           desc: t('حظر تلقائي لمحاولات Brute Force') },
    // memcached / imagick / wpcli / composer أُزيلت: لا سكربتات لها في الـ backend (StackController يرفضها)
];

let eaProfile = 'wordpress';
let eaData = null;
let eaSeq = 0;              // تبديل سريع بين البروفايلات: نتجاهل الاستجابة المتأخرة
let eaPicked = new Set();   // اختيارات «مخصص»

function initSoftware(container) {
    container.innerHTML = buildHTML();
    eaProfile = 'wordpress';
    eaPicked = new Set();
    document.getElementById('install-stack-btn').addEventListener('click', installSelected);
    document.getElementById('sw-self').addEventListener('click', onSelfClick);
    const ea = document.getElementById('sw-ea');
    ea.addEventListener('click', onEaClick);
    ea.addEventListener('change', onEaChange);
    loadSelf(false);
    loadEssentials();
    loadStatus();
}

function buildHTML() {
    const cards = COMPONENTS.map(c => `
        <label class="card sw-card" for="comp-${c.id}">
            <span class="sw-ico">${icon(c.icon)}</span>
            <div class="sw-body">
                <div class="sw-name">${c.name}</div>
                <div class="sw-desc">${c.desc}</div>
                <span class="status-badge status-info sw-status" id="status-${c.id}">${t('جارٍ الفحص...')}</span>
            </div>
            <span class="toggle-switch">
                <input type="checkbox" class="comp-check" data-component="${c.id}" id="comp-${c.id}">
                <span class="toggle-slider"></span>
            </span>
        </label>
    `).join('');

    return `
    <h2 class="section-title">${t('البرامج والتحديثات')}
        <span class="section-sub">${t('إصدار رعد، وإضافات Apache وPHP، ومكوّنات السيرفر')}</span>
    </h2>

    <div class="card sw-gap" id="sw-self"><div class="sw-desc">${t('جارٍ التحميل…')}</div></div>
    <div class="card sw-gap" id="sw-ea"><div class="sw-desc">${t('جارٍ التحميل…')}</div></div>

    <div class="card sw-gap">
        <div class="sw-head">
            <div>
                <div class="card-title">${icon('box')}${t('مكوّنات السيرفر')}</div>
                <div class="sw-desc">${t('اختر ما تريد تثبيته أو ترقيته. إعادة تثبيت الموجود آمنة')}</div>
            </div>
            <button class="btn btn-primary" id="install-stack-btn">${icon('download', 'ico-sm')}${t('تثبيت المحدد')}</button>
        </div>
    </div>

    <div class="grid-2 sw-gap sw-grid">${cards}</div>

    <!-- Output -->
    <div class="card" id="install-output-card" style="display:none">
        <div class="card-title sw-out-title">${icon('file')}${t('مخرجات التثبيت')}</div>
        <pre id="install-output" class="mono sw-out"></pre>
    </div>

    <style>
    .sw-gap { margin-bottom:24px; }
    .sw-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
    .sw-actions { display:flex; flex-wrap:wrap; gap:8px; }
    .sw-grid > .card { margin-top:0; }
    .sw-card { display:flex; align-items:flex-start; gap:14px; cursor:pointer; transition:border-color .15s ease; }
    .sw-card:hover { border-color:var(--accent-border); }
    .sw-card:has(.comp-check:checked) { border-color:var(--accent); box-shadow:0 0 0 1px var(--accent); }
    .sw-ico { display:grid; place-items:center; width:40px; height:40px; flex:none; border-radius:var(--r-lg); background:var(--bg-sunken); color:var(--text-secondary); }
    .sw-body { flex:1; min-width:0; }
    .sw-name { font-weight:600; font-size:14px; }
    .sw-desc { font-size:12.5px; color:var(--text-muted); margin-top:2px; }
    .sw-status { margin-top:10px; }
    .sw-out-title { margin-bottom:12px; }
    .sw-out { margin:0; background:var(--code-bg); color:var(--code-text); padding:16px; border-radius:var(--r-md); font-size:12px; max-height:400px; overflow-y:auto; white-space:pre-wrap; direction:ltr; text-align:left; }
    .sw-self { display:flex; align-items:center; gap:14px; }
    .sw-self .sw-ico { background:var(--accent-soft, var(--bg-sunken)); color:var(--accent); }
    .sw-self .sw-name { font-size:15px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
    .sw-note { margin-top:14px; }
    .sw-profiles { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:12px; margin:16px 0; }
    .sw-profile { text-align:start; padding:12px 14px; border:1px solid var(--border); border-radius:var(--r-lg); background:var(--bg-card); color:var(--text-primary); cursor:pointer; font:inherit; }
    .sw-profile:hover { border-color:var(--accent-border); }
    .sw-profile[aria-pressed="true"] { border-color:var(--accent); box-shadow:0 0 0 1px var(--accent); }
    .sw-profile b { display:block; font-size:13.5px; }
    .sw-profile small { display:block; margin-top:2px; font-size:12px; color:var(--text-muted); }
    .sw-table-wrap { overflow-x:auto; border:1px solid var(--border); border-radius:var(--r-lg); }
    .sw-table { width:100%; border-collapse:collapse; font-size:13px; }
    .sw-table th, .sw-table td { padding:8px 12px; border-bottom:1px solid var(--border); text-align:start; }
    .sw-table tr:last-child td { border-bottom:0; }
    .sw-table th { font-size:12px; font-weight:600; color:var(--text-muted); background:var(--bg-subtle); }
    .sw-table .sw-c { text-align:center; white-space:nowrap; width:92px; }
    .sw-table label { display:flex; align-items:center; gap:8px; cursor:pointer; }
    .sw-ext { font-family:var(--font-mono, monospace); font-size:12.5px; white-space:nowrap; direction:ltr; unicode-bidi:isolate; }
    .sw-why { color:var(--text-secondary); }
    .sw-yes { color:var(--success); } .sw-add { color:var(--warning); font-weight:600; } .sw-na { color:var(--text-muted); }
    .sw-sub { font-weight:600; font-size:13px; margin:18px 0 8px; }
    .sw-foot { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-top:16px; }
    @media (max-width: 720px) { .sw-profiles { grid-template-columns:minmax(0, 1fr); } .sw-table th, .sw-table td { padding:8px 6px; } .sw-table .sw-c { width:58px; } }
    </style>`;
}

function ltr(text) {
    return `<span dir="ltr">${escapeHtml(text)}</span>`;
}

// ── رعد نفسه: الإصدار والتحديث وإعادة التثبيت والعودة ─────────────────────────
async function loadSelf(refresh) {
    let u;
    try { u = await API.getUpdateInfo(refresh); } catch (err) { u = { error: err.message }; }
    const box = document.getElementById('sw-self');
    if (!box) return;
    const badge = u.dev_build ? `<span class="status-badge status-warn">${t('نسخة تطوير')}</span>`
        : u.update_available ? `<span class="status-badge status-info">${t('متاح: {0}', ltr(`v${u.latest}`))}</span>`
        : u.latest ? `<span class="status-badge status-ok">${t('آخر إصدار')}</span>` : '';
    const sub = u.error ? escapeHtml(u.error)
        : t('التحديث وإعادة التثبيت يُبقيان إعداداتك، ويحفظ رعد نسخة من ملفاته قبلهما.');
    const canInstall = !u.dev_build && !!u.latest;
    const btns = [
        canInstall && u.update_available ? `<button type="button" class="btn btn-primary" data-self="update">${icon('download', 'ico-sm')}${t('تحديث الآن')}</button>` : '',
        canInstall && !u.update_available ? `<button type="button" class="btn btn-ghost" data-self="reinstall">${icon('refresh', 'ico-sm')}${t('إعادة التثبيت')}</button>` : '',
        u.can_rollback ? `<button type="button" class="btn btn-ghost" data-self="rollback">${t('العودة للنسخة السابقة')}</button>` : '',
        `<button type="button" class="btn btn-quiet" data-self="check">${t('فحص التحديثات')}</button>`,
    ].join('');
    const notes = [];
    if (u.dev_build) {
        notes.push(['warn', t('هذه نسخة تطوير فيها ما لم يُنشر بعد، وتحديثها من الموقع يمحوه.')]);
    }
    if (u.last && u.last.ok === false) {
        notes.push(['error', t('آخر محاولة تحديث فشلت، وأعاد رعد ملفاته كما كانت. السجل: {0}', ltr('/opt/raad/data/self-update/last.log'))]);
    }
    box.innerHTML = `
        <div class="sw-head">
            <div class="sw-self">
                <span class="sw-ico">${icon('bolt')}</span>
                <div>
                    <div class="sw-name">${t('رعد')} ${ltr(`v${u.current || '—'}`)} ${badge}</div>
                    <div class="sw-desc">${sub}</div>
                </div>
            </div>
            <div class="sw-actions">${btns}</div>
        </div>
        ${notes.map(([k, text]) => `<div class="callout ${k} sw-note">${icon(k === 'warn' ? 'info' : 'alert')}<div>${text}</div></div>`).join('')}`;
}

async function onSelfClick(e) {
    const btn = e.target.closest('[data-self]');
    if (!btn) return;
    const action = btn.dataset.self;
    if (action === 'check') {
        btn.disabled = true;
        await loadSelf(true);
        showToast(t('اكتمل الفحص'), 'success');
        return;
    }
    const [title, text] = {
        update:    [t('تحديث رعد'), t('يُنزَّل الإصدار الجديد وتُفحص بصمته، ثم يُستبدل رعد وتبقى إعداداتك. قد تنقطع اللوحة ثواني، والمواقع لا تتأثر.')],
        reinstall: [t('إعادة تثبيت رعد'), t('تُنزَّل ملفات رعد من جديد وتُستبدل الموجودة، وتبقى إعداداتك. يفيد إن تلف ملف أو عُدّل. قد تنقطع اللوحة ثواني.')],
        rollback:  [t('العودة للنسخة السابقة'), t('تعود ملفات رعد كما كانت قبل آخر تحديث، وتبقى إعداداتك.')],
    }[action];
    if (!await showConfirm(title, text, { safe: action !== 'rollback' })) return;
    btn.disabled = true;
    try {
        await runLiveJob({ title, maxPollErrors: 90 }, () => API.selfUpdate(action));
        showToast(t('اكتمل. تُعاد الصفحة الآن…'), 'success');
        setTimeout(() => window.location.reload(), 1800);
    } catch (err) {
        showToast(t('لم يكتمل: {0}', err.message), 'error');
        loadSelf(false);
    }
}

// ── الإضافات الأساسية ─────────────────────────────────────────────────────────
async function loadEssentials() {
    const seq = ++eaSeq;
    let d;
    try {
        // «مخصص»: نطلب حالة كل القائمة ثم يختار المستخدم منها
        const items = eaProfile === 'custom' && eaData?.catalog ? eaData.catalog.map(c => c.id) : [];
        d = await API.getEssentials(eaProfile, items);
    } catch (err) {
        d = { available: false, reason: err.message };
    }
    if (seq !== eaSeq || !document.getElementById('sw-ea')) return;
    eaData = { ...d, catalog: d.catalog || eaData?.catalog };
    renderEssentials();
}

function stateCell(state) {
    if (state === 'installed') return `<span class="sw-yes" title="${t('مثبّتة')}">${icon('check', 'ico-sm')}</span>`;
    if (state === 'missing') return `<span class="sw-add">${t('ناقصة')}</span>`;
    return `<span class="sw-na" title="${t('غير متاحة في مستودع cPanel لهذا الإصدار')}">—</span>`;
}

// الحزم التي سيثبّتها الزر الآن
function eaToInstall() {
    const d = eaData;
    const php = (d.php || []).flatMap(v => v.items)
        .filter(i => i.state === 'missing' && (eaProfile !== 'custom' || eaPicked.has(i.id)));
    return [...(d.apache || []).filter(i => i.state === 'missing'), ...php];
}

function renderEssentials() {
    const box = document.getElementById('sw-ea');
    const d = eaData;
    const head = `<div class="card-title">${icon('spark')}${t('الإضافات الأساسية لـ Apache وPHP')}</div>
        <div class="sw-desc">${t('لا تعرف ما المهم في EasyApache؟ اختر نوع مواقعك ويعرض رعد الناقص وسبب أهميته.')}</div>`;
    if (!d.available) {
        box.innerHTML = `${head}<div class="callout warn sw-note">${icon('info')}<div>${escapeHtml(d.reason || t('تعذّر الفحص'))}</div></div>`;
        return;
    }
    const custom = eaProfile === 'custom';
    const profiles = Object.entries(d.profiles).map(([id, p]) => `
        <button type="button" class="sw-profile" data-profile="${escapeHtml(id)}" aria-pressed="${id === eaProfile}">
            <b>${escapeHtml(p.name)}</b><small>${escapeHtml(p.desc)}</small></button>`).join('');
    const rows = (d.php[0]?.items || []).map((first, n) => {
        const name = `<span class="sw-ext">${escapeHtml(first.id)}</span>`;
        return `<tr>
            <td>${custom ? `<label><input type="checkbox" data-ext="${escapeHtml(first.id)}" ${eaPicked.has(first.id) ? 'checked' : ''}>${name}</label>` : name}</td>
            <td class="sw-why">${escapeHtml(first.why)}</td>
            ${d.php.map(v => `<td class="sw-c">${stateCell(v.items[n].state)}</td>`).join('')}</tr>`;
    }).join('');
    const apache = d.apache.map(i => `<tr><td><span class="sw-ext">${escapeHtml(i.id)}</span></td>
        <td class="sw-why">${escapeHtml(i.why)}</td><td class="sw-c">${stateCell(i.state)}</td></tr>`).join('');
    const apacheMissing = d.apache.some(i => i.state === 'missing');

    box.innerHTML = `${head}
        <div class="sw-profiles" role="group" aria-label="${t('نوع المواقع')}">${profiles}</div>
        ${d.php.length ? `<div class="sw-table-wrap"><table class="sw-table">
            <thead><tr><th>${t('الإضافة')}</th><th>${t('ما فائدتها')}</th>${d.php.map(v => `<th class="sw-c">PHP ${escapeHtml(v.version)}</th>`).join('')}</tr></thead>
            <tbody>${rows}</tbody></table></div>`
        : `<div class="callout info">${icon('info')}<div>${t('لا يوجد إصدار PHP مثبّت من EasyApache 4. ثبّت واحدًا من المكوّنات في الأسفل.')}</div></div>`}
        <details ${apacheMissing ? 'open' : ''}><summary class="sw-sub">${t('وحدات Apache')} (${d.apache.filter(i => i.state === 'installed').length}/${d.apache.length})</summary>
            <div class="sw-table-wrap"><table class="sw-table"><tbody>${apache}</tbody></table></div></details>
        <div class="sw-foot">
            <div class="sw-desc" id="sw-ea-sum"></div>
            <div class="sw-actions">
                ${d.last ? `<button type="button" class="btn btn-ghost" data-ea="undo">${t('إزالة ما أضافه رعد ({0})', d.last.added.length)}</button>` : ''}
                <button type="button" class="btn btn-primary" data-ea="apply"></button>
            </div>
        </div>`;
    updateEaButton();
}

function updateEaButton() {
    const n = eaToInstall().length;
    const btn = document.querySelector('#sw-ea [data-ea="apply"]');
    const sum = document.getElementById('sw-ea-sum');
    if (!btn || !sum) return;
    const nothingPicked = eaProfile === 'custom' && eaPicked.size === 0;
    btn.disabled = n === 0 || nothingPicked;
    btn.innerHTML = `${icon('download', 'ico-sm')}${n === 0 || nothingPicked ? t('تثبيت الناقص') : t('تثبيت الناقص ({0})', n)}`;
    sum.textContent = nothingPicked ? t('اختر إضافة واحدة على الأقل')
        : n === 0 ? t('كل الإضافات المختارة مثبّتة.')
        : t('إضافة فقط: لا يحذف رعد شيئًا، ولا يغيّر إصدار PHP لأي موقع.');
}

function onEaChange(e) {
    const ext = e.target.dataset?.ext;
    if (!ext) return;
    if (e.target.checked) eaPicked.add(ext); else eaPicked.delete(ext);
    updateEaButton();
}

async function onEaClick(e) {
    const p = e.target.closest('[data-profile]');
    if (p) {
        if (p.dataset.profile === eaProfile) return;
        eaProfile = p.dataset.profile;
        document.querySelectorAll('#sw-ea .sw-profile').forEach(b => b.setAttribute('aria-pressed', String(b === p)));
        document.querySelector('#sw-ea [data-ea="apply"]').disabled = true;
        await loadEssentials();
        return;
    }
    const btn = e.target.closest('[data-ea]');
    if (!btn) return;
    const undo = btn.dataset.ea === 'undo';
    const names = undo ? eaData.last.added : eaToInstall().map(i => i.pkg);
    const ok = await showConfirm(
        undo ? t('إزالة ما أضافه رعد') : t('تثبيت الإضافات الناقصة'),
        undo
            ? t('تُزال الحزم التي ثبّتها رعد من هذه البطاقة فقط، ويعيد cPanel تشغيل Apache مرة:\n{0}', names.join('\n'))
            : t('ستُثبَّت هذه الحزم من مستودع cPanel، ويعيد cPanel تشغيل Apache مرة:\n{0}', names.join('\n')),
        { safe: !undo }
    );
    if (!ok) return;
    btn.disabled = true;
    try {
        await runLiveJob({ title: undo ? t('إزالة ما أضافه رعد') : t('تثبيت الإضافات الناقصة') }, () => API.essentialsAction(
            undo ? { action: 'undo' } : { action: 'apply', profile: eaProfile, items: eaProfile === 'custom' ? [...eaPicked] : [] }));
        showToast(undo ? t('أُزيلت الإضافات') : t('ثُبّتت الإضافات الناقصة'), 'success');
    } catch (err) {
        showToast(t('لم يكتمل: {0}', err.message), 'error');
    }
    loadEssentials();
}

// ── المكوّنات ─────────────────────────────────────────────────────────────────
async function loadStatus() {
    let s = null;
    try { s = await API.getStackStatus(); } catch (_) { /* الشارة تقول «تعذّر الفحص» */ }
    COMPONENTS.forEach(c => {
        const el = document.getElementById(`status-${c.id}`);
        if (!el) return;
        const x = s?.available ? s.components?.[c.id] : null;
        el.className = `status-badge sw-status ${x?.installed ? 'status-ok' : 'status-neutral'}`;
        el.innerHTML = !x ? t('تعذّر الفحص') : x.installed ? t('مثبّت · {0}', ltr(x.version)) : t('غير مثبّت');
    });
}

async function installSelected() {
    const checked = [...document.querySelectorAll('.comp-check:checked')]
        .map(el => el.dataset.component);

    if (checked.length === 0) {
        showToast(t('اختر مكوناً واحداً على الأقل'), 'warn');
        return;
    }

    const confirmed = await showConfirm(
        t('تثبيت المكونات'),
        t('سيتم تثبيت/ترقية: {0}\nهذا قد يستغرق بضع دقائق.', checked.join(t('، '))),
        { safe: true }
    );
    if (!confirmed) return;

    const btn = document.getElementById('install-stack-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ التثبيت...');

    const outputCard = document.getElementById('install-output-card');
    const outputEl   = document.getElementById('install-output');
    outputCard.style.display = '';
    outputEl.textContent = t('تثبيت: {0}\n', checked.join(', '));

    try {
        const result = await runLiveJob({
            title: t('تثبيت المكونات: {0}', checked.join(t('، '))),
            outputEl,
            fallbackText: t('اكتمل التثبيت'),
        }, () => API.installStack(checked, { async: true }));
        outputEl.textContent = result?.output || t('اكتمل التثبيت');
        showToast(t('تم تثبيت المكونات بنجاح'), 'success');
        document.querySelectorAll('.comp-check').forEach(el => { el.checked = false; });
        loadStatus();
        loadEssentials();
    } catch (err) {
        outputEl.textContent += t('\n❌ خطأ: {0}', err.message);
        showToast(t('فشل التثبيت: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تثبيت المحدد');
    }
}
        return initSoftware;
    })();

    // ── View Module: maintenance.js ──
    const initMaintenance = (function() {
/**
 * maintenance.js — تبويب «الصيانة»: ما كان صاحب السيرفر يحتاج أدوات أخرى من أجله.
 *   SSL لكل دومين + AutoSSL بضغطة · تحليل سجلات الوصول · طابور البريد · تنظيف القرص ·
 *   ضبط النواة (sysctl) · محرر قواعد Nginx الخاصة مع اختبار قبل الحفظ.
 * كل إجراء يغيّر شيئاً يمر بتأكيد صريح، والطويل منها يعمل كمهمة بسجل حي.
 */

const MT_SSL = {
    expired:     { cls: 'bad',  label: t('منتهية') },
    critical:    { cls: 'bad',  label: t('تنتهي خلال أيام') },
    mismatch:    { cls: 'bad',  label: t('لا تغطي الدومين') },
    self_signed: { cls: 'warn', label: t('موقّعة ذاتياً') },
    warning:     { cls: 'warn', label: t('قريبة الانتهاء') },
    ok:          { cls: 'good', label: t('سليمة') },
};
const MT_BOTS = {
    human: t('زوار'), search: t('محركات بحث'), ai: t('زواحف ذكاء اصطناعي'), seo: t('أدوات SEO'),
    script: t('سكربتات وأدوات'), bot: t('بوتات أخرى'), empty: t('بلا User-Agent'),
};
const MT_DISK = {
    journal:        { label: t('سجلات systemd (journal)'), hint: t('يُبقي آخر 200 MB') },
    pkg_cache:      { label: t('كاش الحزم (dnf/yum)'),    hint: t('يُعاد تنزيله عند الحاجة') },
    rotated_logs:   { label: t('سجلات قديمة مدوّرة'),     hint: t('مضغوطة أو مؤرّخة، أقدم من 7 أيام') },
    tmp:            { label: t('ملفات مؤقتة'),            hint: t('/tmp و/var/tmp — لم تُستعمل منذ 10 أيام') },
    core_dumps:     { label: t('تفريغات الانهيار'),        hint: '/var/lib/systemd/coredump' },
    raad_snapshots: { label: t('نسخ رعد الاحتياطية القديمة'), hint: t('أقدم من 30 يوماً — لن يمكن التراجع عن تغييرات أقدم') },
};
const MT_NGINX = {
    custom_rules: { label: t('قواعد كل الدومينات (server)'), hint: t('تُدرج داخل كل server: location، return، if، add_header…') },
    custom_http:  { label: t('إعدادات عامة (http)'),        hint: t('على مستوى http: map، limit_req_zone، upstream، geo…') },
};

let mtGen = 0;
let mtBusy = false;
let mtMail = null;
let mtNginxFile = 'custom_rules';
let mtNginxOrig = '';

function initMaintenance(container) {
    const gen = ++mtGen;
    mtBusy = false;
    mtMail = null;
    mtNginxFile = 'custom_rules';
    container.innerHTML = buildHTML();
    const onClick = (e) => onMtClick(e, gen);
    container.addEventListener('click', onClick);
    container.addEventListener('viewleave', () => {
        mtGen++;
        container.removeEventListener('click', onClick);
    }, { once: true });
    loadSsl(gen);
    loadMail(gen);
    loadDisk(gen);
    loadSysctl(gen);
    loadLogSources(gen);
    loadNginx(gen);
}

function card(id, title, lead, actions = '') {
    return `<div class="card mt-card" id="mt-${id}">
        <div class="card-header mt-head"><div class="card-title">${title}</div><div class="mt-actions">${actions}</div></div>
        <p class="mt-lead">${lead}</p>
        <div class="mt-body" id="mt-${id}-body"><div class="mt-muted">${t('جارٍ الفحص…')}</div></div>
    </div>`;
}

function buildHTML() {
    return `
    ${card('ssl', t('شهادات SSL — متى تنتهي كل شهادة؟'),
        t('نقرأ الشهادة المثبّتة لكل دومين من cPanel. AutoSSL يجدّد قبل الانتهاء بنحو 30 يوماً، فشهادة تحت 20 يوماً تعني أن التجديد التلقائي يفشل.'),
        `<button type="button" class="btn btn-primary btn-sm" id="mt-autossl" disabled>${t('شغّل AutoSSL الآن')}</button>
         <button type="button" class="btn btn-ghost btn-sm" data-reload="ssl">${t('تحديث')}</button>`)}
    ${card('logs', t('تحليل سجلات الوصول'),
        t('من يضرب السيرفر، وأين، وبأي نتيجة: أكثر IPs والروابط، أخطاء 404 و5xx، البوتات وزواحف الذكاء الاصطناعي، ومحاولات تخمين wp-login ومسح الملفات الحساسة. يُقرأ آخر 32 MB من السجل.'),
        `<select id="mt-log-src" class="mt-select"></select>
         <button type="button" class="btn btn-primary btn-sm" id="mt-log-go" disabled>${t('حلّل')}</button>`)}
    ${card('mail', t('طابور البريد (Exim)'),
        t('طابور يكبر فجأة هو أوضح علامة على حساب مخترق يرسل سبام — والمرسل الأعلى هو أول خيط. الرسائل المجمّدة لن تُسلَّم أبداً.'),
        `<button type="button" class="btn btn-ghost btn-sm" data-reload="mail">${t('تحديث')}</button>`)}
    ${card('disk', t('مساحة القرص والتنظيف'),
        t('كل هدف أدناه آمن للحذف ولا يمسّ مواقع العملاء ولا /home ولا السجلات الحالية. الحجم المعروض هو بالضبط ما سيُحذف.'),
        `<button type="button" class="btn btn-ghost btn-sm" data-reload="disk">${t('تحديث')}</button>`)}
    ${card('sysctl', t('ضبط نواة لينكس (sysctl) لسيرفر ويب'),
        t('قيم الشبكة والذاكرة الافتراضية مصمّمة لجهاز مكتبي لا لسيرفر يستقبل آلاف الاتصالات. لا نخفض قيمة رفعتها أنت، والقيم السابقة تُحفظ للتراجع.'),
        `<button type="button" class="btn btn-primary btn-sm" id="mt-sysctl-apply" disabled>${t('طبّق المقترح')}</button>
         <button type="button" class="btn btn-ghost btn-sm" id="mt-sysctl-revert" disabled>${t('تراجع')}</button>`)}
    ${card('nginx', t('قواعد Nginx الخاصة'),
        t('رعد يعيد توليد إعداد Nginx كل دقيقة، فالتعديل اليدوي على nginx.conf يضيع. هذان الملفان لا يلمسهما المولّد أبداً. الحفظ يمر عبر nginx -t أولاً: أي خطأ يُرفض ويبقى الإعداد السابق يعمل.'),
        `<select id="mt-nginx-file" class="mt-select">${Object.entries(MT_NGINX).map(([k, v]) => `<option value="${k}">${escapeHtml(v.label)}</option>`).join('')}</select>`)}
    <style>
    .mt-card { margin-bottom:20px; }
    .mt-head { flex-wrap:wrap; gap:10px; }
    .mt-actions { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    .mt-lead { font-size:12.5px; color:var(--text-secondary); margin:0 0 12px; line-height:1.7; }
    .mt-muted { color:var(--text-muted); font-size:12.5px; }
    .mt-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .mt-select { background:var(--bg-input); border:1px solid var(--border); border-radius:8px; padding:5px 9px; color:var(--text-primary); font-size:12.5px; max-width:320px; }
    .mt-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(140px, 1fr)); gap:10px; margin-bottom:12px; }
    .mt-stat { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:9px 12px; }
    .mt-stat b { display:block; font-size:19px; font-family:var(--font-mono); }
    .mt-stat span { font-size:11.5px; color:var(--text-muted); }
    .mt-good { color:var(--success); } .mt-warn { color:var(--warning); } .mt-bad { color:var(--danger); }
    .mt-badge { font-size:10.5px; padding:1px 8px; border-radius:20px; border:1px solid currentColor; white-space:nowrap; }
    .mt-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:12px; }
    .mt-box { border:1px solid var(--border); border-radius:10px; overflow:hidden; min-width:0; }
    .mt-box-title { font-size:12px; font-weight:700; padding:8px 11px; background:var(--bg-input); border-bottom:1px solid var(--border); }
    .mt-scroll { max-height:340px; overflow:auto; }
    table.mt-table { width:100%; border-collapse:collapse; font-size:12px; }
    table.mt-table th, table.mt-table td { padding:6px 10px; border-bottom:1px solid var(--border); text-align:start; }
    table.mt-table th { color:var(--text-secondary); font-weight:600; font-size:11.5px; background:var(--bg-card); position:sticky; top:0; }
    table.mt-table td.mt-num { font-family:var(--font-mono); white-space:nowrap; }
    table.mt-table td.mt-path { font-family:var(--font-mono); direction:ltr; word-break:break-all; font-size:11.5px; }
    .mt-bar { height:8px; border-radius:5px; background:var(--border); overflow:hidden; min-width:80px; }
    .mt-bar i { display:block; height:100%; }
    .mt-row-actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; }
    .mt-note { font-size:11.5px; color:var(--text-muted); margin-top:8px; line-height:1.7; }
    .mt-editor { width:100%; min-height:300px; box-sizing:border-box; background:var(--code-bg, var(--bg-input)); color:var(--text-primary);
                 border:1px solid var(--border); border-radius:10px; padding:12px; font-family:var(--font-mono); font-size:12.5px;
                 line-height:1.6; direction:ltr; text-align:left; tab-size:4; resize:vertical; }
    .mt-out { background:var(--code-bg, var(--bg-input)); border:1px solid var(--border); border-radius:8px; padding:10px; font-size:11.5px;
              max-height:240px; overflow:auto; white-space:pre-wrap; direction:ltr; margin-top:10px; }
    .mt-out.bad { border-color:var(--danger); }
    </style>`;
}

// ── مساعدات ─────────────────────────────────────────────────────────────────
function el(id) { return document.getElementById(id); }
function bytes(n) {
    n = Number(n) || 0;
    if (n >= 1073741824) return `${(n / 1073741824).toFixed(1)} GB`;
    if (n >= 1048576) return `${(n / 1048576).toFixed(1)} MB`;
    if (n >= 1024) return `${Math.round(n / 1024)} KB`;
    return `${n} B`;
}
// أرقام بوحدات (71.6 MB، 32768 60999) تنقلب في سياق RTL بلا عزل اتجاه
function L(s) { return `<bdi dir="ltr">${s}</bdi>`; }
function num(n) { return n == null ? '—' : Number(n).toLocaleString('en-US'); }
function stat(value, label, cls = '') { return `<div class="mt-stat"><b class="${cls}">${L(escapeHtml(String(value)))}</b><span>${escapeHtml(label)}</span></div>`; }
function topTable(title, rows, opts = {}) {
    if (!rows?.length) return '';
    const max = Math.max(...rows.map(r => r.count), 1);
    const body = rows.map(r => `<tr>
        <td class="${opts.path ? 'mt-path' : (opts.plain ? '' : 'mt-mono')}">${escapeHtml(opts.label ? opts.label(r) : r.name)}</td>
        <td class="mt-num">${num(r.count)}</td>
        <td><div class="mt-bar"><i style="width:${(r.count / max * 100).toFixed(1)}%;background:var(--accent)"></i></div></td>
    </tr>`).join('');
    return `<div class="mt-box"><div class="mt-box-title">${escapeHtml(title)}</div><div class="mt-scroll"><table class="mt-table"><tbody>${body}</tbody></table></div></div>`;
}
function fail(id, e) {
    const b = el(`mt-${id}-body`);
    if (b) b.innerHTML = `<div class="mt-bad" style="font-size:12.5px">${escapeHtml(e?.message || String(e))}</div>`;
}

async function job(title, start, gen, after) {
    if (mtBusy) return;
    mtBusy = true;
    try {
        await runLiveJob({ title, start });
        if (gen === mtGen) showToast(t('اكتمل: {0}', title), 'success');
    } catch (e) {
        if (gen === mtGen) showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        mtBusy = false;
        if (gen === mtGen && after) after(gen);
    }
}

// ── SSL ─────────────────────────────────────────────────────────────────────
async function loadSsl(gen) {
    try {
        const d = await API.getMaintSsl();
        if (gen !== mtGen) return;
        const c = d.counts || {};
        const bad = (c.expired || 0) + (c.critical || 0) + (c.mismatch || 0);
        const rows = (d.certificates || []).map(x => {
            const s = MT_SSL[x.status] || MT_SSL.ok;
            return `<tr>
                <td class="mt-mono">${escapeHtml(x.domain)}</td>
                <td>${escapeHtml(x.issuer || '—')}</td>
                <td class="mt-num">${escapeHtml(x.not_after)}</td>
                <td class="mt-num mt-${s.cls}">${num(x.days_left)}</td>
                <td><span class="mt-badge mt-${s.cls}">${escapeHtml(s.label)}</span></td>
            </tr>`;
        }).join('');
        const unsec = (d.unsecured || []).map(u => `<tr><td class="mt-mono">${escapeHtml(u.domain)}</td><td>${escapeHtml(u.user)}</td><td>${escapeHtml(u.type)}</td></tr>`).join('');
        el('mt-ssl-body').innerHTML = `
            <div class="mt-stats">
                ${stat(c.total || 0, t('شهادة مثبّتة'))}
                ${stat(bad, t('منتهية أو تنتهي خلال 7 أيام أو لا تغطي الدومين'), bad ? 'mt-bad' : 'mt-good')}
                ${stat((c.warning || 0) + (c.self_signed || 0), t('قريبة الانتهاء أو موقّعة ذاتياً'), (c.warning || c.self_signed) ? 'mt-warn' : 'mt-good')}
                ${stat(c.unsecured || 0, t('دومين بلا SSL'), c.unsecured ? 'mt-warn' : 'mt-good')}
            </div>
            ${rows ? `<div class="mt-box"><div class="mt-scroll"><table class="mt-table">
                <thead><tr><th>${t('الدومين')}</th><th>${t('جهة الإصدار')}</th><th>${t('تنتهي في')}</th><th>${t('أيام')}</th><th>${t('الحالة')}</th></tr></thead>
                <tbody>${rows}</tbody></table></div></div>` : `<div class="mt-muted">${t('لا شهادات في /var/cpanel/ssl/apache_tls')}</div>`}
            ${unsec ? `<div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('دومينات بلا SSL — AutoSSL يصدر لها إن كان DNS يشير إلى هذا السيرفر')}</div>
                <div class="mt-scroll"><table class="mt-table"><tbody>${unsec}</tbody></table></div></div>` : ''}`;
        el('mt-autossl').disabled = !d.autossl;
    } catch (e) { if (gen === mtGen) fail('ssl', e); }
}

// ── سجلات الوصول ────────────────────────────────────────────────────────────
async function loadLogSources(gen) {
    try {
        const d = await API.getMaintLogSources();
        if (gen !== mtGen) return;
        const src = d.sources || [];
        el('mt-log-src').innerHTML = src.map(s => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.label)} — \u2066${bytes(s.size)}\u2069</option>`).join('');
        el('mt-log-go').disabled = !src.length;
        el('mt-logs-body').innerHTML = src.length
            ? `<div class="mt-muted">${t('اختر سجلاً واضغط «حلّل».')}</div>`
            : `<div class="mt-muted">${t('لا سجلات وصول: لا /var/log/nginx/access.log ولا domlogs.')}</div>`;
    } catch (e) { if (gen === mtGen) fail('logs', e); }
}

async function analyzeLog(gen) {
    const src = el('mt-log-src')?.value;
    if (!src) return;
    el('mt-log-go').disabled = true;
    el('mt-logs-body').innerHTML = `<div class="mt-muted">${t('جارٍ التحليل…')}</div>`;
    try {
        const r = await API.getMaintLogs(src);
        if (gen !== mtGen) return;
        const st = r.status || {};
        const bots = Object.entries(r.bots || {}).filter(([, v]) => v > 0)
            .map(([k, v]) => ({ name: MT_BOTS[k] || k, count: v })).sort((a, b) => b.count - a.count);
        const sus = (r.suspicious || []).map(s => `<tr>
            <td class="mt-mono">${escapeHtml(s.ip)}</td>
            <td class="mt-num">${num(s.wp_login)}</td><td class="mt-num">${num(s.xmlrpc)}</td><td class="mt-num">${num(s.probe)}</td>
            <td class="mt-mono" style="font-size:11px">csf -d ${escapeHtml(s.ip)}</td></tr>`).join('');
        const slow = (r.slowest || []).map(s => `<tr><td class="mt-path">${escapeHtml(s.name)}</td><td class="mt-num">${s.avg_s}s</td><td class="mt-num">${s.max_s}s</td><td class="mt-num">${num(s.count)}</td></tr>`).join('');
        el('mt-logs-body').innerHTML = `
            <div class="mt-stats">
                ${stat(num(r.requests), t('طلب في الجزء المقروء'))}
                ${stat(`${r.error_pct ?? 0}%`, t('أخطاء الخادم 5xx'), (r.error_pct || 0) >= 1 ? 'mt-bad' : 'mt-good')}
                ${stat(`${r.bot_pct ?? 0}%`, t('من البوتات والأدوات'), (r.bot_pct || 0) >= 50 ? 'mt-warn' : '')}
                ${stat(r.cache_hit_pct == null ? '—' : `${r.cache_hit_pct}%`, t('إصابة كاش Nginx'))}
                ${stat(num(r.peak_per_min), t('ذروة الطلبات في الدقيقة'))}
                ${stat(bytes(r.bytes), t('حجم الردود'))}
            </div>
            <div class="mt-note">${t('من {0} إلى {1}', L(escapeHtml(r.first || '—')), L(escapeHtml(r.last || '—')))}${r.partial ? ' · ' + t('آخر {0} من ملف حجمه {1}', L(bytes(r.read_bytes)), L(bytes(r.size_bytes))) : ''}
                · 2xx ${num(st['2xx'] || 0)} · 3xx ${num(st['3xx'] || 0)} · 4xx ${num(st['4xx'] || 0)} · 5xx ${num(st['5xx'] || 0)}</div>
            ${sus ? `<div class="mt-box" style="margin:12px 0"><div class="mt-box-title mt-bad">${t('IPs مشبوهة — تخمين كلمات سر أو مسح ملفات حساسة')}</div>
                <div class="mt-scroll"><table class="mt-table"><thead><tr><th>IP</th><th>wp-login POST</th><th>xmlrpc POST</th><th>${t('مسح')}</th><th>${t('للحظر')}</th></tr></thead><tbody>${sus}</tbody></table></div></div>` : ''}
            <div class="mt-grid" style="margin-top:12px">
                ${topTable(t('أكثر IPs'), r.top_ips)}
                ${topTable(t('أكثر الدومينات'), r.top_hosts)}
                ${topTable(t('أكثر الروابط'), r.top_paths, { path: true })}
                ${topTable(t('أكثر روابط 404'), r.top_404, { path: true })}
                ${topTable(t('روابط أخطاء 5xx'), r.top_5xx, { path: true })}
                ${topTable(t('أصناف الزوار'), bots, { plain: true })}
                ${topTable(t('أكثر البوتات'), r.top_bots)}
                ${slow ? `<div class="mt-box"><div class="mt-box-title">${t('أبطأ الروابط (متوسط زمن الرد)')}</div><div class="mt-scroll"><table class="mt-table">
                    <thead><tr><th>${t('الرابط')}</th><th>${t('متوسط')}</th><th>${t('أقصى')}</th><th>${t('طلبات')}</th></tr></thead><tbody>${slow}</tbody></table></div></div>` : ''}
            </div>`;
    } catch (e) {
        if (gen === mtGen) fail('logs', e);
    } finally {
        if (gen === mtGen) el('mt-log-go').disabled = false;
    }
}

// ── البريد ──────────────────────────────────────────────────────────────────
function age(s) {
    if (s >= 86400) return t('{0} يوم', Math.floor(s / 86400));
    if (s >= 3600) return t('{0} ساعة', Math.floor(s / 3600));
    return t('{0} دقيقة', Math.max(1, Math.floor(s / 60)));
}

async function loadMail(gen) {
    try {
        const d = await API.getMaintMail();
        if (gen !== mtGen) return;
        mtMail = d;
        if (!d.available) {
            el('mt-mail-body').innerHTML = `<div class="mt-muted">${escapeHtml(d.reason || t('Exim غير متاح'))}</div>`;
            return;
        }
        const senders = (d.top_senders || []).map(s => `<tr>
            <td class="mt-mono">${escapeHtml(s.name)}</td><td class="mt-num">${num(s.count)}</td>
            <td>${s.removable ? `<button type="button" class="btn btn-ghost btn-sm" data-mail-sender="${escapeHtml(s.name)}">${t('احذف رسائله')}</button>` : ''}</td></tr>`).join('');
        const oldest = (d.oldest || []).map(m => `<tr>
            <td class="mt-num">${escapeHtml(m.age)}</td><td class="mt-mono">${escapeHtml(m.sender)}</td>
            <td class="mt-path">${escapeHtml(m.rcpt)}</td><td>${m.frozen ? `<span class="mt-badge mt-warn">${t('مجمّدة')}</span>` : ''}</td></tr>`).join('');
        el('mt-mail-body').innerHTML = `
            <div class="mt-stats">
                ${stat(num(d.total), t('رسالة في الطابور'), d.total >= 500 ? 'mt-bad' : (d.total >= 50 ? 'mt-warn' : 'mt-good'))}
                ${stat(num(d.frozen), t('مجمّدة'), d.frozen ? 'mt-warn' : '')}
                ${stat(num(d.bounces), t('ارتدادات (المرسل <>)'))}
                ${stat(d.oldest_s ? age(d.oldest_s) : '—', t('عمر أقدم رسالة'))}
            </div>
            ${d.truncated ? `<div class="mt-note">${t('الطابور كبير — حُلّل أول {0} رسالة فقط.', num(d.parsed))}</div>` : ''}
            <div class="mt-row-actions">
                <button type="button" class="btn btn-primary btn-sm" data-mail="flush" ${d.total ? '' : 'disabled'}>${t('حاول التسليم الآن')}</button>
                <button type="button" class="btn btn-ghost btn-sm" data-mail="rm_frozen" ${d.frozen ? '' : 'disabled'}>${t('احذف المجمّدة')}</button>
                <button type="button" class="btn btn-ghost btn-sm" data-mail="rm_bounces" ${d.bounces ? '' : 'disabled'}>${t('احذف الارتدادات')}</button>
            </div>
            ${d.total ? `<div class="mt-grid" style="margin-top:12px">
                ${senders ? `<div class="mt-box"><div class="mt-box-title">${t('أكثر المرسلين')}</div><div class="mt-scroll"><table class="mt-table"><tbody>${senders}</tbody></table></div></div>` : ''}
                ${topTable(t('نطاقات المستلمين'), d.rcpt_domains)}
            </div>
            ${oldest ? `<div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('أقدم الرسائل')}</div><div class="mt-scroll"><table class="mt-table">
                <thead><tr><th>${t('العمر')}</th><th>${t('المرسل')}</th><th>${t('إلى')}</th><th></th></tr></thead><tbody>${oldest}</tbody></table></div></div>` : ''}` : ''}`;
    } catch (e) { if (gen === mtGen) fail('mail', e); }
}

async function mailAction(action, sender, gen) {
    const texts = {
        flush:      [t('تسليم الطابور الآن'), t('سيحاول Exim تسليم كل الرسائل فوراً. الرسائل التي ترفضها الوجهة تبقى في الطابور. متابعة؟')],
        rm_frozen:  [t('حذف الرسائل المجمّدة'), t('الرسائل المجمّدة فشل تسليمها نهائياً ولن تُسلَّم. ستُحذف من الطابور (قائمة معرّفاتها تُحفظ). متابعة؟')],
        rm_bounces: [t('حذف الارتدادات'), t('رسائل الارتداد (المرسل <>) العالقة غالباً ردود على سبام لم يرسله أحد من عملائك. ستُحذف. متابعة؟')],
        rm_sender:  [t('حذف رسائل {0}', sender), t('ستُحذف كل رسائل {0} من الطابور نهائياً. إن كان الحساب مخترقاً فغيّر كلمة سره أولاً، وإلا سيعود الطابور للامتلاء. متابعة؟', sender)],
    };
    const [title, body] = texts[action];
    if (!await showConfirm(title, body)) return;
    await job(title, () => API.maintMailAction({ action, sender, async: true }), gen, loadMail);
}

// ── القرص ───────────────────────────────────────────────────────────────────
async function loadDisk(gen) {
    try {
        const d = await API.getMaintDisk();
        if (gen !== mtGen) return;
        const mounts = (d.mounts || []).map(m => {
            const cls = m.used_pct >= 90 ? 'var(--danger)' : (m.used_pct >= 75 ? 'var(--warning)' : 'var(--success)');
            return `<tr><td class="mt-mono">${escapeHtml(m.mount)}</td><td class="mt-num">${L(`${bytes(m.used)} / ${bytes(m.size)}`)}</td>
                <td style="width:40%"><div class="mt-bar"><i style="width:${m.used_pct || 0}%;background:${cls}"></i></div></td><td class="mt-num">${L(`${m.used_pct ?? '—'}%`)}</td></tr>`;
        }).join('');
        const targets = Object.entries(d.targets || {}).map(([k, v]) => {
            const meta = MT_DISK[k] || { label: k, hint: '' };
            return `<tr><td><b>${escapeHtml(meta.label)}</b><div class="mt-note" style="margin:2px 0 0">${escapeHtml(meta.hint)}</div></td>
                <td class="mt-num">${v.available === false ? '—' : L(bytes(v.bytes))}</td>
                <td class="mt-num">${v.files ? t('{0} ملف', num(v.files)) : ''}</td>
                <td><button type="button" class="btn btn-ghost btn-sm" data-disk="${k}" ${v.bytes > 0 ? '' : 'disabled'}>${t('نظّف')}</button></td></tr>`;
        }).join('');
        const big = (d.big_logs || []).map(b => `<tr><td class="mt-path">${escapeHtml(b.path)}</td><td class="mt-num">${L(bytes(b.bytes))}</td></tr>`).join('');
        el('mt-disk-body').innerHTML = `
            ${mounts ? `<div class="mt-box"><table class="mt-table"><tbody>${mounts}</tbody></table></div>` : ''}
            <div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('قابل للاسترداد بأمان: {0}', L(bytes(d.reclaimable)))}</div>
                <table class="mt-table"><tbody>${targets}</tbody></table></div>
            ${big ? `<div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('أكبر ملفات السجل الحالية (أكثر من 50 MB) — لا تُحذف تلقائياً')}</div>
                <div class="mt-scroll"><table class="mt-table"><tbody>${big}</tbody></table></div></div>` : ''}`;
    } catch (e) { if (gen === mtGen) fail('disk', e); }
}

async function diskClean(target, gen) {
    const meta = MT_DISK[target] || { label: target, hint: '' };
    if (!await showConfirm(t('تنظيف: {0}', meta.label), t('{0}. الحذف نهائي. متابعة؟', meta.hint))) return;
    await job(t('تنظيف: {0}', meta.label), () => API.maintDiskClean({ target, async: true }), gen, loadDisk);
}

// ── sysctl ──────────────────────────────────────────────────────────────────
async function loadSysctl(gen) {
    try {
        const d = await API.getMaintSysctl();
        if (gen !== mtGen) return;
        const rows = (d.keys || []).map(k => `<tr>
            <td class="mt-mono">${escapeHtml(k.key)}</td>
            <td class="mt-num">${L(escapeHtml(k.current ?? '—'))}</td>
            <td class="mt-num ${k.change ? 'mt-good' : ''}">${k.available ? L(escapeHtml(k.recommended)) : '—'}</td>
            <td>${!k.available ? `<span class="mt-badge mt-warn">${t('غير متاح')}</span>` : (k.change ? `<span class="mt-badge mt-good">${t('سيتغيّر')}</span>` : `<span class="mt-badge">${t('مضبوط')}</span>`)}</td>
            <td style="font-size:11.5px;color:var(--text-secondary);min-width:240px">${escapeHtml(k.why)}</td></tr>`).join('');
        const n = Object.keys(d.changes || {}).length;
        el('mt-sysctl-body').innerHTML = `
            <div class="mt-note" style="margin:0 0 10px">${n ? t('{0} قيمة ستتغيّر.', n) : t('كل القيم مضبوطة.')}
                ${d.bbr ? '' : t('BBR غير متاح في هذه النواة، فلا نقترحه.')}
                ${d.writable === false ? '<span class="mt-warn">' + t('يبدو أن هذا VPS حاوية لا تسمح بتغيير النواة — بعض القيم قد تُرفض.') + '</span>' : ''}</div>
            <div class="mt-box"><div class="mt-scroll" style="max-height:none"><table class="mt-table">
                <thead><tr><th>${t('المفتاح')}</th><th>${t('الحالي')}</th><th>${t('المقترح')}</th><th></th><th>${t('لماذا')}</th></tr></thead>
                <tbody>${rows}</tbody></table></div></div>`;
        el('mt-sysctl-apply').disabled = n === 0;
        el('mt-sysctl-revert').disabled = !d.applied;
    } catch (e) { if (gen === mtGen) fail('sysctl', e); }
}

async function sysctlAction(action, gen) {
    if (mtBusy) return;
    const ok = await showConfirm(action === 'apply' ? t('تطبيق ضبط النواة') : t('التراجع عن ضبط النواة'),
        action === 'apply'
            ? t('ستُطبَّق القيم فوراً بلا إعادة تشغيل، وتُكتب في /etc/sysctl.d/90-raad.conf لتبقى بعد الإقلاع. القيم الحالية تُحفظ للتراجع. متابعة؟')
            : t('ستُعاد القيم الأصلية المحفوظة ويُحذف /etc/sysctl.d/90-raad.conf. متابعة؟'));
    if (!ok) return;
    mtBusy = true;
    try {
        const r = await API.maintSysctl({ action });
        if (gen !== mtGen) return;
        showToast(action === 'apply' ? t('طُبّق ضبط النواة') : t('أُعيدت القيم الأصلية'), r.success ? 'success' : 'error');
    } catch (e) {
        if (gen === mtGen) showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        mtBusy = false;
        if (gen === mtGen) loadSysctl(gen);
    }
}

// ── قواعد Nginx ─────────────────────────────────────────────────────────────
async function loadNginx(gen) {
    const file = mtNginxFile;
    try {
        const d = await API.getMaintNginx(file);
        if (gen !== mtGen || file !== mtNginxFile) return;
        mtNginxOrig = d.content || '';
        el('mt-nginx-body').innerHTML = `
            <div class="mt-note" style="margin:0 0 8px"><span class="mt-mono">${escapeHtml(d.path)}</span> — ${escapeHtml(MT_NGINX[file].hint)}
                ${d.exists ? '' : ' · ' + t('الملف غير موجود بعد — يُنشأ عند الحفظ.')}</div>
            <textarea class="mt-editor" id="mt-nginx-text" spellcheck="false" ${d.too_large ? 'readonly' : ''}>${escapeHtml(mtNginxOrig)}</textarea>
            <div class="mt-row-actions">
                <button type="button" class="btn btn-primary btn-sm" id="mt-nginx-save" ${d.nginx ? '' : 'disabled'}>${t('اختبر واحفظ')}</button>
                <button type="button" class="btn btn-ghost btn-sm" id="mt-nginx-undo">${t('تجاهل التعديلات')}</button>
                ${d.nginx ? '' : `<span class="mt-warn" style="font-size:12px">${t('Nginx غير مثبّت — لا يمكن اختبار القواعد.')}</span>`}
            </div>
            <pre class="mt-out" id="mt-nginx-out" hidden></pre>`;
    } catch (e) { if (gen === mtGen) fail('nginx', e); }
}

async function nginxSave(gen) {
    if (mtBusy) return;
    const content = el('mt-nginx-text')?.value ?? '';
    const out = el('mt-nginx-out');
    mtBusy = true;
    el('mt-nginx-save').disabled = true;
    out.hidden = false;
    out.className = 'mt-out';
    out.textContent = t('جارٍ الاختبار بـ nginx -t…');
    try {
        const r = await API.saveMaintNginx({ file: mtNginxFile, content });
        if (gen !== mtGen) return;
        out.textContent = r.output || t('حُفظ');
        mtNginxOrig = content;
        showToast(t('اجتاز nginx -t وحُفظ'), 'success');
    } catch (e) {
        if (gen !== mtGen) return;
        out.className = 'mt-out bad';
        out.textContent = `${e?.message || ''}\n\n${e?.data?.output || ''}`.trim();
        showToast(t('رُفضت القواعد — لم يتغيّر شيء'), 'error');
    } finally {
        mtBusy = false;
        const b = el('mt-nginx-save');
        if (b) b.disabled = false;
    }
}

// ── الأحداث ─────────────────────────────────────────────────────────────────
async function onMtClick(e, gen) {
    const r = e.target.closest('[data-reload]');
    if (r) {
        const k = r.dataset.reload;
        ({ ssl: loadSsl, mail: loadMail, disk: loadDisk })[k]?.(gen);
        return;
    }
    if (e.target.closest('#mt-autossl')) {
        if (await showConfirm(t('تشغيل AutoSSL الآن'), t('سيفحص cPanel كل المستخدمين ويجدّد الشهادات القريبة من الانتهاء ويصدر شهادات للدومينات بلا SSL إن أمكن التحقق منها. قد يستغرق دقائق. متابعة؟'))) {
            await job(t('تشغيل AutoSSL'), () => API.maintAutoSsl({ async: true }), gen, loadSsl);
        }
        return;
    }
    if (e.target.closest('#mt-log-go')) { analyzeLog(gen); return; }
    const m = e.target.closest('[data-mail]');
    if (m) { mailAction(m.dataset.mail, undefined, gen); return; }
    const ms = e.target.closest('[data-mail-sender]');
    if (ms) { mailAction('rm_sender', ms.dataset.mailSender, gen); return; }
    const dk = e.target.closest('[data-disk]');
    if (dk) { diskClean(dk.dataset.disk, gen); return; }
    if (e.target.closest('#mt-sysctl-apply')) { sysctlAction('apply', gen); return; }
    if (e.target.closest('#mt-sysctl-revert')) { sysctlAction('revert', gen); return; }
    if (e.target.closest('#mt-nginx-save')) { nginxSave(gen); return; }
    if (e.target.closest('#mt-nginx-undo')) { const ta = el('mt-nginx-text'); if (ta) ta.value = mtNginxOrig; return; }
}

document.addEventListener('change', (e) => {
    if (e.target?.id === 'mt-nginx-file') {
        const ta = el('mt-nginx-text');
        if (ta && ta.value !== mtNginxOrig) {
            showToast(t('لديك تعديلات غير محفوظة — احفظها أو تجاهلها أولاً'), 'info');
            e.target.value = mtNginxFile;
            return;
        }
        mtNginxFile = e.target.value in MT_NGINX ? e.target.value : 'custom_rules';
        el('mt-nginx-body').innerHTML = `<div class="mt-muted">${t('جارٍ التحميل…')}</div>`;
        loadNginx(mtGen);
    }
});
        return initMaintenance;
    })();

    // ── View Module: optimize.js ──
    const initOptimize = (function() {
/**
 * optimize.js — معالج «حسّن كل شيء»: فحص واحد ← خطة ← زر واحد.
 * كل خطوة مختارة تُنفَّذ كمهمة مستقلة بسجل حي وصفّ في سجل التغييرات، واحدة بعد أخرى:
 * فشل خطوة لا يوقف ما بعدها (إلا ما يعتمد عليها، مثل كاش الصفحات بلا Nginx).
 */

const OP_AREA_ICON = { sysctl: 'cpu', disk: 'disk', db: 'db', webserver: 'globe', cache: 'bolt', security: 'shield', ssl: 'lock' };
const OP_RISK = {
    safe:   { cls: 'good', label: t('آمن') },
    reload: { cls: 'info', label: t('يعيد تحميل خدمة') },
    ports:  { cls: 'warn', label: t('ينقل المنفذين 80/443') },
};
const OP_STATE = {
    queued:  { cls: '',     label: t('في الانتظار') },
    running: { cls: 'info', label: t('قيد التنفيذ') },
    done:    { cls: 'good', label: t('تم') },
    failed:  { cls: 'bad',  label: t('فشل') },
    skipped: { cls: 'warn', label: t('تُخطّي') },
};

let opGen = 0;
let opPlan = null;
let opBusy = false;
let opResult = null;   // نتائج آخر تنفيذ — تبقى ظاهرة بعد إعادة الفحص

function initOptimize(container) {
    const gen = ++opGen;
    opPlan = null;
    opBusy = false;
    container.innerHTML = buildHTML();
    const onClick = (e) => onOpClick(e, gen);
    const onChange = (e) => { if (e.target.closest('[data-op-pick]')) updateGo(); };
    container.addEventListener('click', onClick);
    container.addEventListener('change', onChange);
    container.addEventListener('viewleave', () => {
        opGen++;
        container.removeEventListener('click', onClick);
        container.removeEventListener('change', onChange);
    }, { once: true });
    loadPlan(gen, false);
}

function buildHTML() {
    return `
    <div class="card op-hero">
        <div class="op-hero-main">
            <div>
                <div class="op-title">${icon('play')}${t('حسّن كل شيء بضغطة')}</div>
                <p class="op-lead">${t('فحص واحد يمرّ على كل أدوات رعد: النواة، القرص، قاعدة البيانات، الويب سيرفر، الكاش، التحصين وشهادات SSL. تختار ما تريد، وزر واحد ينفّذه خطوة بعد خطوة، لكل خطوة سجل حي ونسخة احتياطية في سجل التغييرات.')}</p>
            </div>
            <div class="op-hero-actions">
                <button type="button" class="btn btn-primary op-go" id="op-go" disabled>${t('حسّن الآن')}</button>
                <button type="button" class="btn btn-ghost btn-sm" id="op-rescan">${icon('refresh', 'ico-sm')}${t('أعد الفحص')}</button>
            </div>
        </div>
        <div class="op-stats" id="op-stats"></div>
        <div id="op-result"></div>
    </div>
    <div id="op-body"><div class="card"><div class="op-muted">${t('جارٍ فحص السيرفر… (قراءة فقط، لا يتغيّر شيء)')}</div></div></div>
    <style>
    .op-hero { margin-bottom:20px; }
    .op-hero-main { display:flex; gap:16px; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; }
    .op-title { display:flex; gap:8px; align-items:center; font-size:18px; font-weight:800; }
    .op-lead { font-size:12.5px; color:var(--text-secondary); margin:6px 0 0; line-height:1.8; max-width:760px; }
    .op-hero-actions { display:flex; flex-direction:column; gap:8px; align-items:stretch; min-width:180px; }
    .op-go { font-size:15px; padding:11px 22px; }
    .op-stats { display:flex; gap:10px; flex-wrap:wrap; margin-top:14px; }
    .op-stat { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:8px 14px; font-size:12.5px; color:var(--text-secondary); }
    .op-stat b { font-size:18px; font-family:var(--font-mono); margin-inline-end:6px; color:var(--text-primary); }
    .op-muted { color:var(--text-muted); font-size:12.5px; }
    .op-sec { font-size:13px; font-weight:700; margin:22px 0 10px; color:var(--text-secondary); }
    .op-step { display:grid; grid-template-columns:auto 1fr auto; gap:12px; align-items:start; padding:14px 16px; margin-bottom:10px; }
    .op-step.off { opacity:.6; }
    .op-step input[type=checkbox] { width:18px; height:18px; margin-top:3px; accent-color:var(--accent); }
    .op-step-title { display:flex; gap:8px; align-items:center; font-weight:700; font-size:14px; flex-wrap:wrap; }
    .op-badge { font-size:10.5px; padding:1px 8px; border-radius:20px; border:1px solid currentColor; font-weight:600; white-space:nowrap; }
    .op-good { color:var(--success); } .op-warn { color:var(--warning); } .op-bad { color:var(--danger); } .op-info { color:var(--info); }
    .op-change { display:grid; grid-template-columns:auto 1fr; gap:3px 10px; font-size:12px; margin-top:8px; }
    .op-change span { color:var(--text-muted); }
    .op-change div { word-break:break-word; }
    .op-why { font-size:12px; color:var(--text-secondary); margin-top:8px; line-height:1.75; }
    .op-more { margin-top:6px; font-size:11.5px; }
    .op-more summary { cursor:pointer; color:var(--text-muted); }
    .op-more pre { background:var(--code-bg, var(--bg-input)); border:1px solid var(--border); border-radius:8px; padding:8px; margin:6px 0 0;
                   direction:ltr; text-align:left; white-space:pre-wrap; word-break:break-all; font-size:11px; }
    .op-state { font-size:11.5px; font-weight:700; white-space:nowrap; }
    .op-list { display:grid; gap:0; }
    .op-row { display:flex; gap:10px; align-items:center; padding:9px 4px; border-bottom:1px solid var(--border); font-size:12.5px; }
    .op-row:last-child { border-bottom:0; }
    .op-row .op-row-t { font-weight:600; min-width:200px; display:flex; gap:6px; align-items:center; }
    .op-row .op-row-d { color:var(--text-secondary); flex:1; line-height:1.7; }
    .op-summary { margin-top:14px; padding:10px 14px; border-radius:10px; border:1px solid var(--border); background:var(--bg-input); font-size:12.5px; line-height:1.9; }
    </style>`;
}

function el(id) { return document.getElementById(id); }

async function loadPlan(gen, refresh) {
    const btn = el('op-rescan');
    if (btn) btn.disabled = true;
    try {
        const p = await API.getOptimizePlan(refresh);
        if (gen !== opGen) return;
        opPlan = p;
        render();
    } catch (e) {
        if (gen !== opGen) return;
        el('op-body').innerHTML = `<div class="card"><div class="op-bad" style="font-size:12.5px">${escapeHtml(e?.message || String(e))}</div></div>`;
    } finally {
        if (gen === opGen && el('op-rescan')) el('op-rescan').disabled = opBusy;
    }
}

function render() {
    const p = opPlan;
    const steps = p.steps || [];
    const todo = steps.filter(s => s.status === 'todo');
    const okS = steps.filter(s => s.status === 'ok');
    const man = steps.filter(s => s.status === 'manual');
    const at = new Date((p.generated_at || 0) * 1000).toLocaleTimeString();
    el('op-stats').innerHTML = `
        <div class="op-stat"><b class="${todo.length ? 'op-warn' : 'op-good'}">${todo.length}</b>${t('تحسين متاح')}</div>
        <div class="op-stat"><b class="op-good">${okS.length}</b>${t('مضبوط أصلاً')}</div>
        <div class="op-stat"><b class="${man.length ? 'op-info' : ''}">${man.length}</b>${t('يحتاج قرارك')}</div>
        <div class="op-stat">${t('آخر فحص: {0}', `<bdi dir="ltr">${escapeHtml(at)}</bdi>`)}</div>`;

    const stepCard = (s) => {
        const r = OP_RISK[s.risk] || OP_RISK.safe;
        // نتيجة التنفيذ تظهر في الملخص أعلاه؛ بعد إعادة الفحص البطاقة تعرض الحالة الجديدة فقط
        return `<div class="card op-step${s.default ? '' : ' off'}" data-step="${escapeHtml(s.id)}">
            <input type="checkbox" data-op-pick="${escapeHtml(s.id)}" ${s.default ? 'checked' : ''} ${opBusy ? 'disabled' : ''} aria-label="${escapeHtml(s.title)}">
            <div>
                <div class="op-step-title">${icon(OP_AREA_ICON[s.area] || 'settings', 'ico-sm')}${escapeHtml(s.title)}
                    <span class="op-badge op-${r.cls}">${escapeHtml(r.label)}</span>
                    ${s.needs ? `<span class="op-badge op-info">${escapeHtml(t('يعتمد على خطوة Nginx'))}</span>` : ''}</div>
                <div class="op-change">
                    <span>${t('الآن')}</span><div>${escapeHtml(s.current || '—')}</div>
                    <span>${t('بعد')}</span><div class="op-good">${escapeHtml(s.proposed || '—')}</div>
                </div>
                <div class="op-why">${escapeHtml(s.why || '')}</div>
                <details class="op-more"><summary>${t('ما الذي سيُنفَّذ وكيف أتراجع؟')}</summary>
                    <pre>${escapeHtml((s.commands || []).join('\n'))}</pre>
                    <div class="op-why">${t('التراجع')}: ${escapeHtml(s.undo || '—')}</div>
                </details>
            </div>
            <div id="op-st-${escapeHtml(s.id)}"></div>
        </div>`;
    };
    const row = (s, extra = '') => `<div class="op-row">
        <div class="op-row-t">${icon(OP_AREA_ICON[s.area] || 'settings', 'ico-sm')}${escapeHtml(s.title)}</div>
        <div class="op-row-d">${escapeHtml(s.status === 'ok' ? (s.current || '') : (s.why || ''))}</div>${extra}</div>`;

    el('op-body').innerHTML = `
        ${todo.length ? `<div class="op-sec">${t('التحسينات المتاحة — اختر ما تريد')}</div>${todo.map(stepCard).join('')}`
            : `<div class="card"><div class="op-good" style="font-weight:700">${icon('checkc', 'ico-sm')} ${t('لا تحسين متاح — كل ما يضبطه المعالج مضبوط.')}</div></div>`}
        ${man.length ? `<div class="op-sec">${t('يحتاج قرارك — لا يتخذه المعالج عنك')}</div>
            <div class="card op-list">${man.map(s => row(s, s.link ? `<button type="button" class="btn btn-ghost btn-sm" data-op-open="${escapeHtml(s.link)}">${t('افتح')}</button>` : '')).join('')}</div>` : ''}
        ${okS.length ? `<div class="op-sec">${t('مضبوط أصلاً')}</div><div class="card op-list">${okS.map(s => row(s, `<span class="op-good">${icon('check', 'ico-sm')}</span>`)).join('')}</div>` : ''}
        <p class="op-muted" style="margin-top:14px;line-height:1.8">${t('ما لا يلمسه المعالج أبداً: حد عمليات PHP-FPM لكل موقع (يُضبط من تبويب PHP لأنه يعتمد على زيارات كل موقع)، إعادة تشغيل MariaDB، حذف بيانات من قواعد البيانات، والبنود الأمنية التي قد تكسر موقعاً.')}</p>`;
    updateGo();
    renderResult();
}

function picked() {
    return [...document.querySelectorAll('[data-op-pick]')].filter(c => c.checked).map(c => c.dataset.opPick);
}

function updateGo() {
    const n = picked().length;
    document.querySelectorAll('[data-op-pick]').forEach(c => c.closest('.op-step')?.classList.toggle('off', !c.checked));
    const go = el('op-go');
    if (!go) return;
    go.disabled = opBusy || n === 0;
    go.textContent = opBusy ? t('جارٍ التحسين…') : (n ? t('حسّن الآن ({0})', n) : t('حسّن الآن'));
}

function setState(id, st) {
    opResult.states[id] = st;
    const box = el(`op-st-${id}`);
    if (box) box.innerHTML = `<span class="op-state op-${OP_STATE[st].cls}">${escapeHtml(OP_STATE[st].label)}</span>`;
}

function renderResult() {
    const box = el('op-result');
    if (!box) return;
    if (!opResult?.finished) { box.innerHTML = ''; return; }
    const lines = opResult.order.map(id => {
        const st = OP_STATE[opResult.states[id]];
        const note = opResult.notes[id] ? ` — ${escapeHtml(opResult.notes[id])}` : '';
        return `<div><span class="op-${st.cls}" style="font-weight:700">${escapeHtml(st.label)}</span> · ${escapeHtml(opResult.titles[id])}${note}</div>`;
    }).join('');
    const c = Object.values(opResult.states);
    box.innerHTML = `<div class="op-summary">
        <div style="font-weight:700;margin-bottom:4px">${t('النتيجة: نجح {0}، فشل {1}، تُخطّي {2}', c.filter(x => x === 'done').length, c.filter(x => x === 'failed').length, c.filter(x => x === 'skipped').length)}</div>
        ${lines}
        <div class="op-muted" style="margin-top:6px">${t('كل خطوة لها صف في المراقبة ← سجل التغييرات، ومنه التراجع عن الملفات التي عدّلتها.')}</div></div>`;
}

async function runAll(gen) {
    if (opBusy || !opPlan) return;
    const ids = picked();
    const steps = (opPlan.steps || []).filter(s => s.status === 'todo' && ids.includes(s.id));
    if (!steps.length) return;
    const ports = steps.some(s => s.risk === 'ports');
    const ok = await showConfirm(t('تنفيذ {0} خطوة', steps.length),
        steps.map((s, i) => `${i + 1}. ${s.title}`).join('\n') + '\n\n'
        + (ports ? t('خطوة Nginx تنقل المنفذين 80/443 إلى Nginx وتفحص كل الدومينات، وتعيد Apache تلقائياً إن فشل أي منها. قد تنقطع الاتصالات لثوانٍ.') + '\n\n' : '')
        + t('الخطوات تُنفَّذ واحدة بعد أخرى، وفشل خطوة لا يلغي ما نجح قبلها. متابعة؟'));
    if (!ok || gen !== opGen) return;

    opBusy = true;
    opResult = { states: {}, notes: {}, titles: {}, order: steps.map(s => s.id), finished: false };
    steps.forEach(s => { opResult.titles[s.id] = s.title; });
    document.querySelectorAll('[data-op-pick]').forEach(c => { c.disabled = true; });
    el('op-rescan').disabled = true;
    steps.forEach(s => setState(s.id, 'queued'));
    updateGo();

    for (const s of steps) {
        if (gen !== opGen) return;
        if (s.needs && opResult.states[s.needs] !== 'done') {
            setState(s.id, 'skipped');
            opResult.notes[s.id] = t('يحتاج نجاح خطوة Nginx أولاً');
            continue;
        }
        setState(s.id, 'running');
        el(`op-st-${s.id}`)?.closest('.op-step')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        try {
            await runLiveJob({ title: s.title, start: () => API.optimizeStep({ id: s.id, async: true }) });
            setState(s.id, 'done');
        } catch (e) {
            setState(s.id, 'failed');
            opResult.notes[s.id] = (e?.message || '').slice(0, 220);
        }
    }
    if (gen !== opGen) return;
    opBusy = false;
    opResult.finished = true;
    const failed = Object.values(opResult.states).filter(x => x === 'failed').length;
    showToast(failed ? t('انتهى التحسين مع {0} خطوة فاشلة — راجع النتيجة', failed) : t('اكتمل التحسين'), failed ? 'error' : 'success');
    await loadPlan(gen, true);
}

async function onOpClick(e, gen) {
    if (e.target.closest('#op-go')) { runAll(gen); return; }
    if (e.target.closest('#op-rescan')) {
        if (opBusy) return;
        opResult = null;
        el('op-body').innerHTML = `<div class="card"><div class="op-muted">${t('جارٍ فحص السيرفر… (قراءة فقط، لا يتغيّر شيء)')}</div></div>`;
        loadPlan(gen, true);
        return;
    }
    const open = e.target.closest('[data-op-open]');
    if (open) {
        const v = open.dataset.opOpen;
        document.querySelector(`.raad-nav-btn[data-view="${CSS.escape(v)}"], .nav-item[data-view="${CSS.escape(v)}"]`)?.click();
    }
}
        return initOptimize;
    })();


    // ── View Module: monitoring.js ──
    const initMonitor = (function() {
/**
 * monitoring.js — Live charts + Audit Log with Rollback button.
 */

let liveInterval = null;
let liveChart = null;
const MAX_PTS = 60;

const hist = { labels: [], cpu: [], ram: [], fpm: [], cache: [] };

function initMonitor(container) {
    clearInterval(liveInterval);
    container.innerHTML = buildHTML();
    initChart();
    loadChangeLog();
    liveInterval = setInterval(() => updateChart(), 5000);
    updateChart();
    // الوضع الفاتح/الداكن: إعادة تلوين الرسم من الرموز بلا إعادة إنشائه
    document.addEventListener('raad:theme', paintChart);

    // إيقاف التحديث الدوري عند مغادرة العرض
    container.addEventListener('viewleave', () => {
        clearInterval(liveInterval);
        liveInterval = null;
        liveChart?.destroy();
        liveChart = null;
        document.removeEventListener('raad:theme', paintChart);
    }, { once: true });
}

function buildHTML() {
    return `
    <h2 class="section-title">${t('المراقبة')}
        <span class="section-sub">${t('بيانات حية + سجل التغييرات')}</span>
    </h2>

    <!-- Range Selector -->
    <div class="card" style="margin-bottom:24px">
        <div class="card-header">
            <div class="card-title">${icon('chart')}${t('الرسم البياني التاريخي')}</div>
            <div style="display:flex;gap:8px">
                ${['1h','6h','24h','7d'].map(r =>
                    `<button class="btn btn-ghost btn-sm range-btn" data-range="${r}">${r}</button>`
                ).join('')}
            </div>
        </div>
        <div class="chart-box chart-box-lg"><canvas id="live-chart"></canvas></div>
    </div>

    <!-- Audit Log -->
    <div class="card">
        <div class="card-header">
            <div class="card-title">${icon('file')}${t('سجل التغييرات (Audit Log)')}</div>
            <button class="btn btn-ghost btn-sm" id="refresh-log-btn">${icon('refresh', 'ico-sm')}${t('تحديث')}</button>
        </div>
        <div style="overflow-x:auto">
            <table class="audit-table" id="audit-table">
                <thead><tr>
                    <th>${t('الوقت')}</th>
                    <th>${t('الموديول')}</th>
                    <th>${t('الإجراء')}</th>
                    <th>${t('القيمة السابقة')}</th>
                    <th>${t('القيمة الجديدة')}</th>
                    <th>${t('المُطبَّق بواسطة')}</th>
                    <th>${t('الحالة')}</th>
                    <th>${t('إجراء')}</th>
                </tr></thead>
                <tbody id="audit-tbody">
                    <tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:24px">
                        ${t('جارٍ التحميل...')}
                    </td></tr>
                </tbody>
            </table>
        </div>
    </div>`;
}

function initChart() {
    const el = document.getElementById('live-chart');
    if (!el) return;

    liveChart = new Chart(el, {
        type: 'line',
        data: {
            labels: [],
            datasets: [
                { label: 'CPU Load', data: [], tension: 0.4, fill: true, pointRadius: 0, borderWidth: 2 },
                { label: 'RAM (100MB)', data: [], tension: 0.4, fill: false, pointRadius: 0, borderWidth: 2 },
                { label: 'FPM Workers', data: [], backgroundColor: 'transparent', tension: 0.4, fill: false, pointRadius: 0, borderWidth: 2 },
            ]
        },
        options: {
            animation: false,
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { labels: { boxWidth: 12, boxHeight: 2 } } },
            scales: {
                x: { display: false },
                y: { beginAtZero: true, grid: {}, ticks: {} }
            }
        }
    });
    paintChart();

    // Range buttons
    document.querySelectorAll('.range-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.range-btn').forEach(b => {
                b.classList.toggle('btn-primary', b === btn);
                b.classList.toggle('btn-ghost', b !== btn);
                b.setAttribute('aria-pressed', String(b === btn));
            });
            loadHistory(btn.dataset.range);
        });
    });

    document.getElementById('refresh-log-btn').addEventListener('click', loadChangeLog);
}

/** ألوان الرسم من رموز التصميم الحالية (تُستدعى عند الإنشاء وعند تبديل الوضع) */
function paintChart() {
    if (!liveChart) return;
    const c = chartColors();
    const [cpu, ram, fpm] = liveChart.data.datasets;
    cpu.borderColor = c.accent; cpu.backgroundColor = c.accent + '22';
    ram.borderColor = c.info;
    fpm.borderColor = c.ok;
    liveChart.options.plugins.legend.labels.color = c.text;
    liveChart.options.scales.y.grid.color = c.grid;
    liveChart.options.scales.y.ticks.color = c.text;
    liveChart.update('none');
}

async function updateChart() {
    try {
        const m = await API.getLiveMetrics();
        if (!m) return;

        const now = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });
        hist.labels.push(now);
        hist.cpu.push(m.cpu_load_1m ?? 0);
        hist.ram.push((m.ram_used_mb ?? 0) / 100);
        hist.fpm.push(m.php_fpm_active_workers ?? 0);

        if (hist.labels.length > MAX_PTS) {
            ['labels','cpu','ram','fpm'].forEach(k => hist[k].shift());
        }

        if (!liveChart) return;
        liveChart.data.labels = [...hist.labels];
        liveChart.data.datasets[0].data = [...hist.cpu];
        liveChart.data.datasets[1].data = [...hist.ram];
        liveChart.data.datasets[2].data = [...hist.fpm];
        liveChart.update('none');
    } catch { /* silent */ }
}

async function loadHistory(range) {
    try {
        const data = await API.getHistory(range);
        if (!liveChart || !data?.samples) return;

        const labels = data.samples.map(s => s.ts.slice(11, 16));
        liveChart.data.labels = labels;
        liveChart.data.datasets[0].data = data.samples.map(s => s.cpu_load_1m ?? 0);
        liveChart.data.datasets[1].data = data.samples.map(s => (s.ram_used_mb ?? 0) / 100);
        liveChart.data.datasets[2].data = data.samples.map(s => s.php_fpm_active_workers ?? 0);
        liveChart.update();
    } catch (err) {
        showToast(t('خطأ في تحميل التاريخ: {0}', err.message), 'error'); // showToast يستخدم textContent
    }
}

async function loadChangeLog() {
    const tbody = document.getElementById('audit-tbody');
    if (!tbody) return;

    try {
        const log = await API.getChangeLog();
        if (!log || log.length === 0) {
            tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:24px">${t('لا توجد سجلات بعد')}</td></tr>`;
            return;
        }

        tbody.innerHTML = log.map(entry => {
            const rolledBack = !!entry.rolled_back;
            const failed = entry.snapshot_reason === 'exec_failed';
            const isAuto = entry.applied_by === 'auto_tuner';
            // AUDIT FIX (Medium 3.4): كل حقل قادم من الـ API يُمرَّر عبر
            // escapeHtml() قبل حقنه في innerHTML — كان سابقاً بلا تهريب.
            const rollbackId = Number.isFinite(Number(entry.id)) ? Number(entry.id) : 0;
            return `
            <tr>
                <td class="mono" style="font-size:11px">${escapeHtml((entry.ts || '').slice(0, 16))}</td>
                <td><span class="badge" style="background:var(--accent-dim);color:var(--accent-light)">${escapeHtml(entry.module)}</span></td>
                <td>${escapeHtml(entry.action)}</td>
                <td class="mono" style="color:var(--text-muted)">${escapeHtml(entry.old_value || '—')}</td>
                <td class="mono" style="color:var(--text-primary)">${escapeHtml(entry.new_value || '—')}</td>
                <td><span class="status-badge ${isAuto ? 'status-info' : 'status-ok'}">${isAuto ? t('تلقائي') : t('مستخدم')}</span></td>
                <td>${failed
                    ? `<span class="status-badge status-error">${t('فشل')}</span>`
                    : rolledBack
                    ? `<span class="status-badge status-warn">${t('تم التراجع')}</span>`
                    : `<span class="status-badge status-ok">${t('مُطبَّق')}</span>`
                }</td>
                <td>${entry.can_rollback
                    ? `<button class="btn btn-ghost btn-sm" onclick="window._rollback(${rollbackId})">${t('تراجع')}</button>`
                    : `<span title="${escapeHtml(entry.rollback_note || '')}">—</span>`
                }</td>
            </tr>`;
        }).join('');
    } catch (err) {
        tbody.innerHTML = `<tr><td colspan="8" style="color:var(--danger);padding:16px">${t('خطأ: {0}', escapeHtml(err.message))}</td></tr>`;
    }
}

window._rollback = async (id) => {
    const confirmed = await showConfirm(t('تراجع عن التغيير'), t('ستُستعاد الملفات التي عدّلها هذا الإجراء وتُحذف التي أنشأها. إن فشل اختبار الإعداد لا يتغيّر شيء.'));
    if (!confirmed) return;

    try {
        const res = await API.rollback(id);
        const notes = res?.notes || [];
        // ما لم يُعَد يظهر للمدير بدل «نجح» مطلقة
        showToast([t('تم التراجع عن التغيير بنجاح'), ...notes].join(' · '), notes.length ? 'warn' : 'success');
        loadChangeLog();
    } catch (err) {
        showToast(t('فشل التراجع: {0}', err.message), 'error');
    }
};
        return initMonitor;
    })();


    // ── View Module: tuning.js ──
    const initTuning = (function() {
/**
 * tuning.js — AI Tuning Recommendations view.
 * Shows pending recommendations from tuning_recommender.py with apply/dismiss.
 */

// AUDIT FIX (Medium 3.4): تُخزَّن التوصيات هنا بدل تمرير نصوصها (خصوصاً
// r.title) مباشرة داخل سلسلة onclick="...('${r.title}')" — كان هذا يسمح
// بكسر سياق الـ JS attribute عبر علامة اقتباس واحدة ضمن أي حقل نصي قادم من
// محرك التوصيات (Python)، وهو ما يتجاوز إشكال innerHTML العادي ويصل لتنفيذ
// كود فعلي، وليس فقط XSS ذاتي بسيط.
let recsById = {};

function initTuning(container) {
    container.innerHTML = buildHTML();
    loadRecommendations();
    loadElasticFpmStatus();
    document.getElementById('refresh-recs-btn').addEventListener('click', loadRecommendations);
    document.getElementById('elastic-fpm-toggle').addEventListener('change', toggleElasticFpm);
}

function buildHTML() {
    return `
    <h2 class="section-title">${t('الضبط الذكي')}
        <span class="section-sub">${t('توصيات مبنية على بيانات أداء السيرفر الفعلية')}</span>
    </h2>

    <div class="card" style="margin-bottom:24px">
        <div style="display:flex;align-items:center;justify-content:space-between">
            <div>
                <div class="card-title">${icon('spark')}${t('التوصيات المعلّقة')}</div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px">
                    ${t('يُحلَّل الأداء كل ساعة. لا يُطبَّق أي تغيير تلقائياً بدون موافقتك.')}
                </div>
            </div>
            <button class="btn btn-ghost btn-sm" id="refresh-recs-btn">${icon('refresh', 'ico-sm')}${t('تحديث')}</button>
        </div>
    </div>

    <div id="recs-container">
        <div style="text-align:center;padding:48px;color:var(--text-muted)">
            <div class="loading-spinner tn-spin"></div>
            ${t('جارٍ تحليل بيانات السيرفر...')}
        </div>
    </div>

    <!-- AUDIT §5.2: واجهة toggle واضحة لـ Elastic FPM بدل الاعتماد فقط على
         استدعاء API مباشر أو تطبيق توصية AI بعد ظهورها -->
    <div class="card" style="margin-top:24px">
        <div style="display:flex;align-items:center;justify-content:space-between">
            <div>
                <div class="card-title" style="margin-bottom:4px">${icon('cpu')}Elastic FPM</div>
                <div style="font-size:12px;color:var(--text-muted)">
                    ${t('تكيّف pm.max_children تلقائياً حسب الحمل الفعلي بدل قيمة ثابتة. غير مفعّل افتراضياً — فعّله هنا مباشرة.')}
                </div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="elastic-fpm-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
    </div>

    <!-- Learning Status -->
    <div class="card" style="margin-top:24px">
        <div class="card-title" style="margin-bottom:12px">${icon('chart')}${t('حالة التعلم الآلي')}</div>
        <div class="grid-3">
            <div style="text-align:center">
                <div style="font-size:22px;font-weight:600;color:var(--accent-light)" id="learning-hours">—</div>
                <div style="font-size:12px;color:var(--text-muted)">${t('ساعة تحليل')}</div>
            </div>
            <div style="text-align:center">
                <div style="font-size:22px;font-weight:600;color:var(--success)" id="recs-applied">—</div>
                <div style="font-size:12px;color:var(--text-muted)">${t('توصية مُطبَّقة')}</div>
            </div>
            <div style="text-align:center">
                <div style="font-size:22px;font-weight:600;color:var(--info)" id="recs-pending">—</div>
                <div style="font-size:12px;color:var(--text-muted)">${t('في الانتظار')}</div>
            </div>
        </div>
    </div>
    <style>
    .tn-spin { margin:0 auto 14px; width:28px; height:28px; }
    .tn-ok { display:grid; place-items:center; width:48px; height:48px; margin:0 auto 12px; border-radius:50%; background:var(--success-soft); color:var(--success); }
    .tn-ok .ico { width:26px; height:26px; }
    </style>`;
}

async function loadRecommendations() {
    const container = document.getElementById('recs-container');
    container.innerHTML = `<div style="text-align:center;padding:48px;color:var(--text-muted)">${t('جارٍ التحليل...')}</div>`;

    try {
        const recs = await API.getRecommendations();

        const pending = document.getElementById('recs-pending');
        if (pending) pending.textContent = recs?.length || 0;

        if (!recs || recs.length === 0) {
            container.innerHTML = `
                <div class="card" style="text-align:center;padding:48px">
                    <div class="tn-ok">${icon('checkc')}</div>
                    <div style="font-weight:700;font-size:16px">${t('لا توصيات الآن')}</div>
                    <div style="color:var(--text-muted);margin-top:8px;font-size:13px">
                        ${t('لم يجد التحليل الدوري ما يقترحه. لفحص كل الأجزاء افتح «حسّن كل شيء».')}
                    </div>
                </div>`;
            return;
        }

        const impactColors = { high: 'danger', medium: 'warn', low: 'info' };
        recsById = {};

        container.innerHTML = recs.map(r => {
            // تخزين الكائن كاملاً بدل تمرير نصوصه داخل onclick
            recsById[r.id] = r;
            const impactLabel = r.impact === 'high' ? t('عالٍ') : r.impact === 'medium' ? t('متوسط') : t('منخفض');
            return `
            <div class="card" style="margin-bottom:16px" id="rec-${escapeHtml(r.id)}">
                <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap">
                    <div style="flex:1">
                        <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
                            <span class="status-badge status-${escapeHtml(impactColors[r.impact] || 'info')}">
                                ${t('تأثير {0}', impactLabel)}
                            </span>
                            <span class="status-badge status-info">${t('{0}% ثقة', escapeHtml(r.confidence ?? '—'))}</span>
                        </div>
                        <div style="font-weight:700;font-size:15px;margin-bottom:6px">${escapeHtml(r.title)}</div>
                        <div style="font-size:13px;color:var(--text-muted);margin-bottom:12px">${escapeHtml(r.reason)}</div>
                        <div style="display:flex;gap:24px;font-size:13px">
                            <div>
                                <span style="color:var(--text-muted)">${t('الحالي:')} </span>
                                <code style="color:var(--danger)">${escapeHtml(r.current_value)}</code>
                            </div>
                            <div>
                                <span style="color:var(--text-muted)">${t('المقترح:')} </span>
                                <code style="color:var(--success)">${escapeHtml(r.recommended_value)}</code>
                            </div>
                        </div>
                    </div>
                    <div style="display:flex;gap:8px;flex-direction:column">
                        <button class="btn btn-success btn-sm" onclick="window._applyRec('${escapeHtml(r.id)}')">
                            ${t('تطبيق')}
                        </button>
                        <button class="btn btn-ghost btn-sm" onclick="window._dismissRec('${escapeHtml(r.id)}')">
                            ${t('تجاهل')}
                        </button>
                    </div>
                </div>
            </div>
        `;
        }).join('');
    } catch (err) {
        container.innerHTML = `<div class="card" style="color:var(--danger)">${t('خطأ: {0}', escapeHtml(err.message))}</div>`;
    }
}

window._applyRec = async (id) => {
    // AUDIT FIX (Medium 3.4): العنوان يُقرأ من recsById المخزَّن بدل تمريره
    // كنص خام داخل onclick، ويُهرَّب أيضاً عبر textContent في showConfirm
    // (والذي يستخدم أصلاً textContent وليس innerHTML — آمن).
    const title = recsById[id]?.title ?? '';
    const confirmed = await showConfirm(t('تطبيق التوصية'), t('سيتم تطبيق: "{0}" الآن.', title));
    if (!confirmed) return;

    try {
        await API.applyRecommendation(id);
        showToast(t('تم تطبيق التوصية بنجاح'), 'success');
        document.getElementById(`rec-${id}`)?.remove();
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    }
};

// "تجاهل" = status='dismissed' — كان يستدعي rollback الذي يستعيد ملفات فعلية
window._dismissRec = async (id) => {
    try {
        await API.dismissRecommendation(id);
        document.getElementById(`rec-${id}`)?.remove();
    } catch (err) {
        showToast(t('فشل التجاهل: {0}', err.message), 'error');
    }
};

async function loadElasticFpmStatus() {
    try {
        const data = await API.getElasticFpmStatus();
        const toggle = document.getElementById('elastic-fpm-toggle');
        if (toggle) toggle.checked = !!data?.active;
    } catch { /* silent */ }
}

async function toggleElasticFpm(e) {
    const enabled = e.target.checked;
    try {
        await API.setElasticFpm(enabled);
        showToast(enabled ? t('Elastic FPM مُفعَّل') : t('Elastic FPM مُعطَّل'), 'success');
    } catch (err) {
        e.target.checked = !enabled; // تراجع عن الحالة المرئية عند الفشل
        showToast(t('فشل: {0}', err.message), 'error');
    }
}
        return initTuning;
    })();


    // ── View Module: bot-protection.js ──
    const initBotProtection = (function() {
/**
 * bot-protection.js — Bot & AI Crawler Protection view.
 * واجهة التحكم بحماية البوتات — تفعيل/تعطيل كل فئة.
 */


// درجة الخطر → شارة؛ أيقونة كل فئة من الـ sprite (أيقونة الـ API إيموجي قديم لا يُعرض)
const RISK_META = {
    critical: { badge: 'status-error', label: t('حرج') },
    high:     { badge: 'status-warn',  label: t('عالي') },
    medium:   { badge: 'status-info',  label: t('متوسط') },
};
const BOT_ICONS = {
    chinese: 'globe', ai_crawlers: 'bot', seo: 'chart', spam: 'mail', scanners: 'search',
    empty_ua: 'xc', content_scrapers: 'download', sensitive_files: 'lock',
};

function initBotProtection(container) {
    container.innerHTML = buildSkeletonHTML();
    loadCategories(container);
}

function buildSkeletonHTML() {
    return `
    <h2 class="section-title">${t('حماية البوتات و AI Crawlers')}
        <span class="section-sub">${t('تفعيل/تعطيل فئات الحظر')}</span>
    </h2>

    <!-- الحالة الفعلية: هل الحظر سارٍ في Nginx أصلاً؟ «مولَّد» ≠ «سارٍ» -->
    <div id="bp-effective" class="bp-gap"></div>

    <!-- Summary Bar -->
    <div class="grid-3 bp-gap" id="bp-summary">
        <div class="metric-card">
            <div class="metric-label">${t('فئات مفعّلة')}</div>
            <div class="metric-value"><span id="bp-active">—</span><span class="metric-unit"> / <span id="bp-total">—</span></span></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${t('مستوى الحماية')}</div>
            <div class="metric-value"><span id="bp-level">—</span></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${t('آخر تحديث')}</div>
            <div class="metric-value"><span id="bp-updated">—</span></div>
        </div>
    </div>

    <!-- Master Controls -->
    <div class="bp-actions bp-gap">
        <button class="btn btn-primary btn-sm" id="bp-enable-all">${icon('shield', 'ico-sm')}${t('تفعيل الكل')}</button>
        <button class="btn btn-ghost btn-sm" id="bp-disable-all">${icon('x', 'ico-sm')}${t('تعطيل الكل')}</button>
    </div>

    <!-- طمأنة دائمة: الاستثناء بنيوي لا إعداد — لا يمكن لأي فئة أن تكسر AutoSSL -->
    <div class="callout ok bp-gap" id="bp-acme-note">${icon('checkc')}
        <div>
        <div class="bp-note-title">${t('مسارات')} <code>/.well-known/</code> ${t('مستثناة دائماً')}</div>
        <div class="bp-note-body">
            ${t('أياً كانت الفئات المُفعّلة أدناه، لا يُحجب أبداً أي طلب على')}
            <code>/.well-known/</code> ${t('— ولا حتى لـ User-Agent محظور أو فارغ. لذلك لا يمكن لحماية البوتات أن توقف تجديد شهادات AutoSSL (')}<code>acme-challenge</code>${t(') ولا أن تحجب')} <code>security.txt</code>${t('. الاستثناء مبنيّ في الإعداد نفسه (خريطة')} <code>$raad_ua</code>${t(') وليس خياراً يُطفأ. الاستثناء للبادئة وحدها: مسار مثل')} <code>/foo/.well-known/x</code> ${t('يبقى محميّاً.')}
        </div>
        </div>
    </div>

    <!-- Categories Grid -->
    <div class="grid-2" id="bp-categories">
        <div class="bp-loading">${t('جاري التحميل...')}</div>
    </div>
    <style>
    .bp-gap { margin-bottom:24px; }
    .bp-actions { display:flex; gap:8px; flex-wrap:wrap; }
    .bp-note-title { font-weight:600; margin-bottom:4px; }
    .bp-note-body { color:var(--text-secondary); font-size:13px; line-height:1.9; }
    .bp-loading { grid-column:1/-1; text-align:center; padding:60px; color:var(--text-muted); }
    .bp-cat { display:flex; align-items:center; gap:14px; padding:16px 18px; transition:border-color .2s ease, background-color .2s ease; }
    .bp-cat.on { border-color:var(--success-border); }
    .bp-cat-ico { display:grid; place-items:center; width:40px; height:40px; flex:none; border-radius:var(--r-lg); background:var(--bg-sunken); color:var(--text-muted); }
    .bp-cat.on .bp-cat-ico { background:var(--success-soft); color:var(--success); }
    .bp-cat-body { flex:1; min-width:0; }
    .bp-cat-title { font-weight:600; font-size:14px; margin-bottom:2px; }
    .bp-cat-desc { font-size:12.5px; color:var(--text-muted); line-height:1.6; }
    .bp-cat-end { display:flex; align-items:center; gap:12px; flex:none; }
    .bp-eff-title { font-weight:600; font-size:14px; margin-bottom:4px; }
    .bp-eff-body { font-size:12.5px; color:var(--text-secondary); line-height:1.8; }
    </style>
    `;
}

async function loadCategories(container) {
    try {
        const data = await API.request('GET', '/api/security/bot-protection');
        if (!data || !data.categories) {
            showToast(t('فشل تحميل إعدادات حماية البوتات'), 'error');
            return;
        }

        renderCategories(container, data.categories);
        renderEffective(container, data.effective);
        updateSummary(data);
        bindMasterControls(container, data.categories);
    } catch (err) {
        showToast(t('خطأ في الاتصال: ') + (err.message || err), 'error');
    }
}

function renderCategories(container, categories) {
    const grid = container.querySelector('#bp-categories');
    grid.innerHTML = categories.map(cat => {
        const risk = RISK_META[cat.risk] || RISK_META.medium;
        return `
        <div class="card bp-cat${cat.enabled ? ' on' : ''}" id="bp-card-${escapeHtml(cat.slug)}">
            <span class="bp-cat-ico">${icon(BOT_ICONS[cat.slug] || 'shield')}</span>
            <div class="bp-cat-body">
                <div class="bp-cat-title">${escapeHtml(cat.title)}</div>
                <div class="bp-cat-desc">${escapeHtml(cat.description)}</div>
            </div>
            <div class="bp-cat-end">
                <span class="status-badge ${risk.badge}">${risk.label}</span>
                <label class="toggle-switch">
                    <input type="checkbox" ${cat.enabled ? 'checked' : ''}
                           data-slug="${escapeHtml(cat.slug)}"
                           onchange="window.__bpToggle(this)">
                    <span class="toggle-slider"></span>
                </label>
            </div>
        </div>`;
    }).join('');
}

/**
 * «مولَّد» ليس «سارٍ»: العطب الذي كان هنا هو أن هذه الصفحة كانت تقول «مُفعّل»
 * بينما Nginx لا يحتوي أي قاعدة حظر، لأن سطر include كان مرهوناً بمفتاح منفصل
 * في «إعدادات الويب سيرفر» افتراضه مطفأ. الآن نقول الحقيقة صراحةً: أيّ تبويب
 * كان المستخدم فيه، يجب أن يرى لماذا لا يُحظر شيء.
 */
function renderEffective(container, eff) {
    const box = container.querySelector('#bp-effective');
    if (!box) return;
    if (!eff) { box.innerHTML = ''; return; }

    // applied === true → أخضر · false → أحمر (مُضلِّل سابقاً) · null → رمادي (لا نعرف)
    const tone = eff.applied === true
        ? { cls: 'ok',    icon: 'checkc' }
        : eff.applied === false
            ? { cls: 'error', icon: 'xc' }
            : { cls: '',      icon: 'info' };

    const parts = [];
    if (eff.reason) parts.push(escapeHtml(eff.reason));
    if (eff.hint)   parts.push(escapeHtml(eff.hint));
    if (eff.conf_file) {
        parts.push(`${t('ملف الحظر:')} <code>` + escapeHtml(eff.conf_file) + '</code>'
            + (eff.conf_rules !== null && eff.conf_rules !== undefined ? ' (' + escapeHtml(String(eff.conf_rules)) + t(' سطر قاعدة)') : ''));
    }

    box.innerHTML = `
    <div class="callout ${tone.cls}" id="bp-eff-card" data-applied="${eff.applied === true ? '1' : eff.applied === false ? '0' : ''}">
        ${icon(tone.icon)}
        <div>
            <div class="bp-eff-title">
                ${t('الحالة الفعلية في Nginx:')} <span id="bp-eff-label">${escapeHtml(eff.label || '—')}</span>
            </div>
            <div class="bp-eff-body">${parts.join(' · ')}</div>
        </div>
    </div>`;
}

function updateSummary(data) {
    const el = (id) => document.getElementById(id);
    el('bp-active').textContent = data.active;
    el('bp-total').textContent  = data.total;
    el('bp-updated').textContent = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });

    const pct = (data.active / data.total) * 100;
    let level = t('منخفض');
    if (pct >= 90)      level = t('أقصى حماية');
    else if (pct >= 70) level = t('عالي');
    else if (pct >= 50) level = t('متوسط');

    // «أقصى حماية» لفئات لا يطبّقها Nginx مُضلِّلة
    el('bp-level').textContent = data.effective && data.effective.applied !== true ? t('غير مطبّقة') : level;
}

function bindMasterControls(container, categories) {
    container.querySelector('#bp-enable-all').addEventListener('click', async () => {
        const ok = await showConfirm(t('تفعيل الكل'), t('هل تريد تفعيل جميع فئات حماية البوتات؟'));
        if (!ok) return;
        await bulkUpdate(container, categories, true);
    });

    container.querySelector('#bp-disable-all').addEventListener('click', async () => {
        const ok = await showConfirm(t('تعطيل الكل'), t('هذا سيوقف كل حماية البوتات. متأكد؟'));
        if (!ok) return;
        await bulkUpdate(container, categories, false);
    });
}

async function bulkUpdate(container, categories, enabled) {
    const payload = {};
    categories.forEach(c => { payload[c.slug] = enabled; });

    try {
        showToast(t('جاري التحديث...'), 'info', 2000);
        await API.request('POST', '/api/security/bot-protection/bulk', { categories: payload });
        showToast(enabled ? t('تم تفعيل جميع الفئات') : t('تم تعطيل جميع الفئات'), enabled ? 'success' : 'warn');
        loadCategories(container);
    } catch (err) {
        showToast(t('فشل التحديث: ') + (err.message || err), 'error');
    }
}

// Global toggle handler (called from inline onclick)
window.__bpToggle = async function(checkbox) {
    const slug    = checkbox.dataset.slug;
    const enabled = checkbox.checked;
    const card    = document.getElementById(`bp-card-${slug}`);

    try {
        const result = await API.request('POST', '/api/security/bot-protection', {
            category: slug,
            enabled:  enabled,
        });

        if (result.applied) {
            showToast(`${result.title}: ${enabled ? t('مفعّل') : t('معطّل')}`, enabled ? 'success' : 'warn');
            if (card) card.classList.toggle('on', enabled);
            // Refresh summary + الحالة الفعلية (تفعيل أول فئة يُظهر سطر include، وإطفاء
            // آخر فئة يُخفيه — فاللافتة يجب أن تتغيّر مع كل تبديل لا مع تحميل الصفحة فقط)
            const data = await API.request('GET', '/api/security/bot-protection');
            if (data) {
                updateSummary(data);
                const root = card ? card.closest('.view') || document : document;
                renderEffective(root, data.effective);
            }
        } else {
            showToast(t('فشل تطبيق التغيير'), 'error');
            checkbox.checked = !enabled; // revert
        }
    } catch (err) {
        showToast(t('خطأ: ') + (err.message || err), 'error');
        checkbox.checked = !enabled; // revert
    }
};
        return initBotProtection;
    })();

    // ── App Core & Router ──
    const VIEW_INITS = {
        status:           typeof initStatus !== 'undefined' ? initStatus : null,
        webserver:        typeof initWebserver !== 'undefined' ? initWebserver : null,
        cache:            typeof initCache !== 'undefined' ? initCache : null,
        php:              typeof initPhp !== 'undefined' ? initPhp : null,
        db:               typeof initDb !== 'undefined' ? initDb : null,
        security:         typeof initSecurity !== 'undefined' ? initSecurity : null,
        'bot-protection': typeof initBotProtection !== 'undefined' ? initBotProtection : null,
        dashboard:        typeof initDashboard !== 'undefined' ? initDashboard : null,
        monitor:          typeof initMonitor !== 'undefined' ? initMonitor : null,
        tuning:           typeof initTuning !== 'undefined' ? initTuning : null,
        software:         typeof initSoftware !== 'undefined' ? initSoftware : null,
        maint:            typeof initMaintenance !== 'undefined' ? initMaintenance : null,
        optimize:         typeof initOptimize !== 'undefined' ? initOptimize : null,
    };

    let activeView = null;

    function navigateTo(viewName) {
        if (!viewName) return;

        // إطلاق viewleave على العرض السابق ليوقف مؤقّتاته (لم يكن يُطلَق أبداً)
        if (activeView) {
            document.getElementById(`view-${activeView}`)
                ?.dispatchEvent(new CustomEvent('viewleave'));
        }

        // Update nav buttons
        document.querySelectorAll('.raad-nav-btn').forEach(btn => {
            const on = btn.dataset.view === viewName;
            btn.classList.toggle('active', on);
            if (on) {
                btn.setAttribute('aria-current', 'page');
                document.getElementById('raad-crumb-group').textContent = btn.dataset.group || '';
                document.getElementById('raad-crumb-view').textContent = btn.textContent.trim();
            } else {
                btn.removeAttribute('aria-current');
            }
        });
        document.getElementById('raad-root')?.classList.remove('raad-nav-open');

        // Update view containers
        document.querySelectorAll('.views-wrapper .view').forEach(v => {
            v.classList.toggle('active', v.dataset.view === viewName);
        });

        activeView = viewName;

        const target = document.getElementById(`view-${viewName}`);
        if (target && VIEW_INITS[viewName]) {
            target.innerHTML = '';
            try {
                VIEW_INITS[viewName](target);
            } catch (err) {
                console.error("View render error:", err);
                target.innerHTML = `<div class="card"><p style="color:var(--error);padding:20px">${t('حدث خطأ في تحميل الصفحة: {0}', escapeHtml(err.message))}</p></div>`;
            }
        }
    }
    window.navigateTo = navigateTo;

    function startClock() {
        const el = document.getElementById('server-time');
        const tick = () => {
            if (el) el.textContent = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });
        };
        tick();
        setInterval(tick, 1000);
    }

    async function loadQuickInfo() {
        try {
            const status = await window.API.getSystemStatus();
            const badge = document.getElementById('global-status');
            if (badge && status) {
                badge.innerHTML = `<span class="dot"></span>${escapeHtml(status.healthy ? t('جاهز') : t('تنبيه'))}`;
                badge.className = `status-badge status-${status.healthy ? 'ok' : 'warn'}`;
            }
        } catch (_) {}
    }

    function init() {
        startClock();
        loadQuickInfo();

        // Bind nav buttons
        document.querySelectorAll('.raad-nav-btn').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                navigateTo(btn.dataset.view);
            });
        });

        // Delegate clicks on internal view navigation links (e.g. data-view="tuning")
        document.addEventListener('click', (e) => {
            const link = e.target.closest('[data-view]');
            // حاويات العروض نفسها (.view) تحمل data-view — استبعادها وإلا أي نقرة
            // داخل العرض تُعيد تهيئته (تفقد الاختيار الحالي وتُكرّر المؤقّتات)
            if (link && !link.classList.contains('raad-nav-btn') && !link.classList.contains('view')) {
                const targetView = link.getAttribute('data-view');
                if (targetView && VIEW_INITS[targetView]) {
                    e.preventDefault();
                    navigateTo(targetView);
                }
            }
        });

        // العرض الافتراضي: صفحة الحالة
        navigateTo('status');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

</script>

<?php
if (is_file('/usr/local/cpanel/php/WHM.php')) {
    \WHM::footer();
}
?>
