<?php

declare(strict_types=1);

/**
 * Raad — Backend API Entry Point
 * Served at: /opt/raad/dashboard/backend/public/index.php
 */

// ── PSR-4 Autoloader (no Composer needed on production) ───────────────────
spl_autoload_register(function (string $class): void {
    $prefix   = 'Raad\\';
    $baseDir  = __DIR__ . '/../src/';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file     = $baseDir . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

// ── Global error handler ───────────────────────────────────────────────────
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

// ── CORS headers — M2 FIX: ديناميكي من plugin.conf بدل قيمة ثابتة ───────
$pluginConf  = @parse_ini_file('/opt/raad/config/plugin.conf', true);
$dashPort    = $pluginConf['dashboard']['port'] ?? '2091';
$allowedOrigins = [
    "https://localhost:{$dashPort}",
    "https://127.0.0.1:{$dashPort}",
];
// السماح أيضاً بالوصول عبر اسم الهوست الحقيقي إن كان متوفراً في الطلب
$requestHost = $_SERVER['HTTP_HOST'] ?? '';
$requestHost = explode(':', $requestHost)[0]; // إزالة المنفذ
if ($requestHost && $requestHost !== 'localhost' && $requestHost !== '127.0.0.1') {
    $allowedOrigins[] = "https://{$requestHost}:{$dashPort}";
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Dispatch ───────────────────────────────────────────────────────────────
$router = new \Raad\Router();
$router->dispatch();
