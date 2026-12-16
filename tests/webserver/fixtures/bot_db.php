<?php
// fixtures/bot_db.php — يدير صفوف bot_* في current_config داخل حاوية الاختبار.
// المولّد (bot_decision ← bot_categories) يقرأ هذه الصفوف ليقرّر نمط auto.
//
// الاستخدام (داخل الحاوية):
//   php /bot_db.php init                 إنشاء القاعدة من schema.sql
//   php /bot_db.php enable <slug>        صف bot_<slug> = 1
//   php /bot_db.php disable <slug>       صف bot_<slug> = 0  (محفوظ لكن مطفأ)
//   php /bot_db.php clear                حذف كل صفوف bot_*
//   php /bot_db.php dump                 طباعة الصفوف
declare(strict_types=1);

$db  = getenv('RAAD_METRICS_DB') ?: '/opt/raad/data/metrics.db';
$cmd = $argv[1] ?? '';
$arg = $argv[2] ?? '';

if ($cmd === 'init') {
    @mkdir(dirname($db), 0700, true);
    $pdo = new PDO('sqlite:' . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string) file_get_contents('/opt/raad/data/schema.sql'));
    echo "init $db\n";
    exit(0);
}

$pdo = new PDO('sqlite:' . $db);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

switch ($cmd) {
    case 'enable':
    case 'disable':
        $pdo->prepare('INSERT INTO current_config (key, value) VALUES (?, ?)
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute(['bot_' . $arg, $cmd === 'enable' ? '1' : '0']);
        echo "$cmd bot_$arg\n";
        break;
    case 'clear':
        $pdo->exec("DELETE FROM current_config WHERE key LIKE 'bot\\_%' ESCAPE '\\'");
        echo "cleared\n";
        break;
    case 'dump':
        foreach ($pdo->query("SELECT key, value FROM current_config WHERE key LIKE 'bot\\_%' ESCAPE '\\'") as $r) {
            echo $r['key'], '=', $r['value'], "\n";
        }
        break;
    default:
        fwrite(STDERR, "usage: bot_db.php init|enable <slug>|disable <slug>|clear|dump\n");
        exit(2);
}
