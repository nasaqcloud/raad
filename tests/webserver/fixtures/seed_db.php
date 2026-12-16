<?php
// fixtures/seed_db.php — يزرع قاعدة قياسات «Server Forge» قديمة داخل حاوية الاختبار.
// صفّان في change_log بمسارات نسخ تشير إلى /opt/serverforge: أحدهما بالصيغة
// القديمة (مسار واحد) والآخر بصيغة JSON لعدة ملفات — migrate_legacy.sh يجب أن
// يعيد كتابة كلتيهما وإلا رفض زر «تراجع» النسخ بعد الترحيل.
declare(strict_types=1);
$db = new PDO('sqlite:/opt/serverforge/data/metrics.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec(file_get_contents('/opt/raad-new/data/schema.sql'));
$st = $db->prepare('INSERT INTO change_log (module,action,applied_by,snapshot_path,original_path)
                    VALUES (?,?,?,?,?)');
$st->execute(['nginx_sync', 'execute', 'user',
    '/opt/serverforge/snapshots/httpd.conf.111.bak',
    '/opt/serverforge/etc/httpd.conf']);
$st->execute(['set_cache_level', 'execute', 'user',
    json_encode([['backup' => '/opt/serverforge/snapshots/a.bak',
                  'target' => '/etc/nginx/serverforge/http.conf']], JSON_UNESCAPED_SLASHES),
    '/opt/serverforge/snapshots/a.bak']);
echo "seeded\n";
