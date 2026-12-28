#!/usr/bin/env bash
# يعمل داخل الحاوية (يشغّله run.sh): inside.sh tune | setup | wp | sample | watch
# shellcheck disable=SC2034  # المتغيرات تُقرأ داخل eval في ok
set -uo pipefail
ok() { if eval "$2"; then echo "PASS $1"; else echo "FAIL $1"; [[ -n "${3:-}" ]] && sed 's/^/     /' "$3" | tail -10; fi; }
export HOME=/root RAAD_LOG=/tmp/raad.log RAAD_BACKUP_DIR=/tmp/raad-bak
unset MARIADB_VERSION MYSQL_VERSION
D=$(command -v mysqld || command -v mariadbd); C=$(command -v mysql || command -v mariadb)
SOCK=/run/mysqld/mysqld.sock; mkdir -p /run/mysqld /var/lib/t /etc/my.cnf.d /tmp/raad-bak; chown -R mysql /run/mysqld /var/lib/t
cat > /etc/my.cnf <<CNF
[client-server]
!includedir /etc/my.cnf.d

[client]
socket=$SOCK
user=root
[mysqld]
socket=$SOCK
datadir=/var/lib/t
user=mysql
skip-networking
innodb_buffer_pool_size=134217728
max-connections=151
CNF
cp /etc/my.cnf /tmp/my.cnf.orig
rm -rf /var/lib/t/*
if "$D" --version | grep -qi mariadb; then
    F=mariadb; $(command -v mariadb-install-db || command -v mysql_install_db) --defaults-file=/etc/my.cnf --auth-root-authentication-method=normal >/tmp/init.log 2>&1
else
    F=mysql; "$D" --defaults-file=/etc/my.cnf --initialize-insecure >/tmp/init.log 2>&1
fi
printf '#!/bin/bash\nexec %s --defaults-file=/etc/my.cnf "$@"\n' "$C" > /usr/local/bin/raad-mysql
# systemctl بديل: إعادة تشغيل حقيقية للخادم
cat > /usr/local/bin/systemctl <<SC
#!/bin/bash
up() { [[ -f /tmp/pid ]] && kill -0 "\$(cat /tmp/pid)" 2>/dev/null; }
case "\$1" in
  is-active) [[ "\${*: -1}" == mysqld ]] && up ;;
  reset-failed) : ;;
  start|restart)
    echo x >> /tmp/restarts
    if up; then kill "\$(cat /tmp/pid)"; for i in {1..300}; do up || break; sleep 0.1; done; fi
    nohup $D --defaults-file=/etc/my.cnf >/tmp/server.log 2>&1 < /dev/null & echo \$! > /tmp/pid
    for i in {1..300}; do raad-mysql -e 'select 1' >/dev/null 2>&1 && exit 0; up || exit 1; sleep 0.1; done; exit 1 ;;
esac
SC
chmod +x /usr/local/bin/{systemctl,raad-mysql}
export RAAD_MYSQL_BIN=raad-mysql
systemctl start x || { echo "FAIL الخادم أقلع"; tail -n 6 /tmp/init.log; tail -n 8 /tmp/server.log; exit 1; }
v() { raad-mysql -Ne "select @@global.$1" 2>/dev/null; }
R() { cat /tmp/restarts | wc -l; }
# الخادم يكتب سطر السجل بعد أن يرد على العميل: ننتظره حتى 5 ثوانٍ
in_log() { for _ in {1..50}; do grep -qF "$1" "$SL" && return 0; sleep 0.1; done; return 1; }
T=/opt/raad/modules/db_tuner/db_tune.sh
echo "الخادم: $("$D" --version)"
PART="${1:-tune}"

if [[ "$PART" == tune ]]; then

bash $T innodb_buffer_pool_size=256M max_connections=90 slow_query_log=ON long_query_time=2 > /tmp/o1 2>&1; rc=$?
ok "التطبيق ينجح" '[[ $rc -eq 0 ]]' /tmp/o1
ok "الـ pool يتغيّر حيّاً بلا إعادة تشغيل" '[[ $(v innodb_buffer_pool_size) -eq 268435456 && $(R) -eq 1 ]]' /tmp/o1
ok "الـ pool يُعلَن مطبَّقاً فوراً" 'grep -q "طُبّق فوراً.*innodb_buffer_pool_size=268435456" /tmp/o1' /tmp/o1
ok "سطر واحد أُضيف إلى آخر my.cnf" '[[ $(grep -c "^!include /etc" /etc/my.cnf) -eq 1 && "$(tail -1 /etc/my.cnf)" == "!include /etc/my.cnf.d/zz-raad-mysql.cnf" ]]' /etc/my.cnf
ok "قيم cPanel في my.cnf لم تُمس" 'grep -qx "innodb_buffer_pool_size=134217728" /etc/my.cnf && grep -qx "max-connections=151" /etc/my.cnf'
systemctl restart x
ok "القيم باقية بعد إعادة التشغيل" '[[ $(v innodb_buffer_pool_size) -eq 268435456 && $(v max_connections) -eq 90 && $(v slow_query_log) -eq 1 ]]' /tmp/server.log
bash $T thread_cache_size=33 > /tmp/o2 2>&1
ok "تطبيق ثانٍ لا يكرر السطر ويحفظ القيم السابقة" '[[ $(grep -c "^!include /etc" /etc/my.cnf) -eq 1 ]] && grep -q "^innodb_buffer_pool_size = 268435456" /etc/my.cnf.d/zz-raad-mysql.cnf' /tmp/o2
printf '\n[mysqld]\nmax_connections=123\n' >> /etc/my.cnf
bash $T max_connections=95 > /tmp/o3 2>&1
ok "قيمة أُضيفت بعد سطرنا (WHM): السطر يُنقل إلى النهاية" '[[ "$(tail -1 /etc/my.cnf)" == "!include /etc/my.cnf.d/zz-raad-mysql.cnf" && $(grep -c "^!include /etc" /etc/my.cnf) -eq 1 ]]' /tmp/o3
n=$(R); bash $T innodb_log_file_size=64M --restart > /tmp/o4 2>&1; rc=$?
ok "--restart: إعادة تشغيل واحدة والقيم سارية ومتحقَّق منها" '[[ $rc -eq 0 && $(R) -eq $((n+1)) && $(v innodb_log_file_size) -eq 67108864 && $(v max_connections) -eq 95 ]] && grep -q "كل القيم المطلوبة سارية" /tmp/o4' /tmp/o4
n=$(R); bash $T innodb_log_file_size=96M > /tmp/o5 2>&1
case "$F $("$D" --version | grep -oE '(Ver |)1[01]\.[0-9]+' | head -1 | tr -d 'Ver ')" in
  "mariadb 10.11"|"mariadb 11."*) ok "سجل InnoDB يتغيّر حيّاً" 'grep -q "طُبّق فوراً.*innodb_log_file_size=100663296" /tmp/o5 && [[ $(v innodb_log_file_size) -eq 100663296 ]]' /tmp/o5 ;;
  *) ok "سجل InnoDB يُعلَن محتاجاً إعادة تشغيل لا فاشلاً" 'grep -q "يتطلب إعادة تشغيل.*innodb_log_file_size" /tmp/o5 && ! grep -q "تعذّر تطبيقه" /tmp/o5' /tmp/o5 ;;
esac
ok "لا إعادة تشغيل بلا طلب" '[[ $(R) -eq $n ]]'
cp /etc/my.cnf /tmp/before; cp /etc/my.cnf.d/zz-raad-mysql.cnf /tmp/before.zz
printf '#!/bin/bash\n[[ "$*" == *--print-defaults* ]] && { echo "x would have been started with the following arguments:"; echo "--max_connections=5 "; exit 0; }\nexec %s "$@"\n' "$D" > /usr/local/bin/fake-mysqld; chmod +x /usr/local/bin/fake-mysqld
RAAD_MYSQLD_BIN=fake-mysqld bash $T max_connections=70 > /tmp/o6 2>&1; rc=$?
ok "قيمة تسود رغم كل شيء: فشل صريح واستعادة الملفين بلا لمس الخادم" '[[ $rc -eq 1 && $(v max_connections) -eq 95 ]] && [[ "$(</etc/my.cnf)" == "$(</tmp/before)" && "$(</etc/my.cnf.d/zz-raad-mysql.cnf)" == "$(</tmp/before.zz)" ]]' /tmp/o6
bash $T --reset > /tmp/o7 2>&1; rc=$?
ok "--reset: الملف والسطر يُزالان" '[[ $rc -eq 0 && ! -e /etc/my.cnf.d/zz-raad-mysql.cnf ]] && ! grep -qE "^!include |Raad" /etc/my.cnf' /tmp/o7
systemctl restart x
ok "بعد --reset يعود الخادم إلى قيم cPanel" '[[ $(v innodb_buffer_pool_size) -eq 134217728 ]]' /tmp/server.log
fi

if [[ "$PART" == setup ]]; then
# ── الإعداد الأول وتدوير السجل ──
Z=/etc/my.cnf.d/zz-raad-mysql.cnf; LR=/etc/logrotate.d/raad-mysql-slow; FS=/opt/raad/modules/db_tuner/db_first_setup.sh
export RAAD_MYSQL_BIN=/usr/local/bin/raad-mysql RAAD_INSTALL_DIR=/tmp/raad-home; mkdir -p $RAAD_INSTALL_DIR/{data,config,lang}
# واجهة بالإنجليزية: مخرجات سطر الأوامر تبقى عربية كلها
echo '{"lang":"en"}' > $RAAD_INSTALL_DIR/config/ui.json; cp /opt/raad/lang/en.json $RAAD_INSTALL_DIR/lang/
if ! command -v php >/dev/null || ! command -v logrotate >/dev/null; then
    echo "SKIP الإعداد الأول وتدوير السجل: لا PHP أو logrotate في الصورة"
else
# 250MB بيانات للاختبار: بلا binlog ولا fsync لكل عملية (تُعاد القيمة بعدها) كي لا يُثقل القرص
FL=$(v innodb_flush_log_at_trx_commit)
raad-mysql -e "set global innodb_flush_log_at_trx_commit=0; set sql_log_bin=0; create database d; create table d.t (id int auto_increment primary key, a longtext) engine=innodb; insert into d.t (a) values (repeat('x',1000000)); $(printf 'insert into d.t (a) select a from d.t;%.0s' {1..8}) set global innodb_flush_log_at_trx_commit=$FL"
raad-mysql -e "analyze table d.t" >/dev/null
cp /etc/my.cnf /tmp/f0; n=$(R); S0=$(v slow_query_log)
bash $FS plan > /tmp/f1 2>&1; rc=$?
ok "plan يعرض القيم ولا يغيّر شيئاً" '[[ $rc -eq 0 && ! -e $Z && ! -e $LR && $(v slow_query_log) -eq $S0 ]] && [[ "$(</etc/my.cnf)" == "$(</tmp/f0)" ]] && grep -q "innodb_buffer_pool_size: 128 MB ← 256 MB" /tmp/f1' /tmp/f1
bash $FS installer < /dev/null > /tmp/f2 2>&1; rc=$?
ok "واجهة بالإنجليزية: أسباب سطر الأوامر تبقى عربية" 'grep -q "بيانات InnoDB" /tmp/f1 && ! grep -q "InnoDB data" /tmp/f1' /tmp/f1
ok "تثبيت بلا طرفية: عرض فقط بلا تغيير" '[[ $rc -eq 0 && ! -e $Z && ! -e $LR ]] && grep -q "raad db setup --yes" /tmp/f2' /tmp/f2
echo n > /tmp/no; RAAD_TTY=/tmp/no bash $FS installer > /tmp/f3 2>&1
ok "إجابة «لا»: لا تغيير" '[[ ! -e $Z ]] && grep -q "تطبيق هذه القيم الآن" /tmp/f3' /tmp/f3
RAAD_TTY=/tmp/no bash $FS installer > /tmp/f4 2>&1
ok "بعد الرفض لا يعيد التحديث السؤال" '[[ ! -s /tmp/f4 ]]' /tmp/f4
rm -f $RAAD_INSTALL_DIR/data/*; echo y > /tmp/yes; RAAD_TTY=/tmp/yes bash $FS installer > /tmp/f5 2>&1; rc=$?
ok "إجابة «نعم»: القيم حيّة بلا إعادة تشغيل" '[[ $rc -eq 0 && $(v innodb_buffer_pool_size) -eq 268435456 && $(v slow_query_log) -eq 1 && $(v key_buffer_size) -eq 8388608 && $(R) -eq $n ]]' /tmp/f5
ok "لا تحذيرات grep في المخرجات" '! grep -q "grep: warning" /tmp/f5' /tmp/f5
ok "علامات الواجهة لا تظهر في الطرفية" '! grep -q "@@RAAD_" /tmp/f5' /tmp/f5
ok "max_connections وفلاش السجل لم يُمسا" '! grep -qE "max_connections|query_cache|flush_log" $Z' $Z
systemctl restart x
ok "القيم باقية بعد إعادة التشغيل" '[[ $(v innodb_buffer_pool_size) -eq 268435456 && $(v slow_query_log) -eq 1 ]]' /tmp/server.log
bash $FS apply > /tmp/f6 2>&1; rc=$?
ok "تشغيل ثانٍ: لا شيء يتغيّر" '[[ $rc -eq 0 ]] && grep -q "لا شيء يحتاج تغييراً" /tmp/f6' /tmp/f6
raad-mysql -e "select sleep(2.2)" >/dev/null
SL=$(v slow_query_log_file); [[ "$SL" == /* ]] || SL="$(v datadir)$SL"
ok "ملف التدوير يشير إلى السجل الفعلي" 'grep -qF "$SL {" $LR && in_log "sleep(2.2)"' $LR
cat > /tmp/lr.conf <<LRC
include $LR
LRC
logrotate -s /tmp/lr.state -f /tmp/lr.conf > /tmp/f7 2>&1; rc=$?
ok "logrotate يدوّر السجل فعلاً" '[[ $rc -eq 0 && -f "$SL.1" && ! -s "$SL" ]] && grep -q "sleep(2.2)" "$SL.1"' /tmp/f7
raad-mysql -e "select sleep(2.3)" >/dev/null
ok "الخادم يكمل الكتابة في الملف نفسه بعد التدوير" 'in_log "sleep(2.3)" && [[ $(head -c 1 "$SL" | od -An -tx1 | tr -d " ") != 00 ]]' "$SL"
printf '"%s/"*.log {\n  monthly\n}\n' "$(dirname "$SL")" > /etc/logrotate.d/other
bash $T slow_query_log=ON > /tmp/f8 2>&1
ok "تدوير موجود من قبل: لا ملف مكرر" '[[ ! -e $LR ]] && grep -q "موجود من قبل في /etc/logrotate.d/other" /tmp/f8' /tmp/f8
rm -f /etc/logrotate.d/other; bash $T slow_query_log=ON > /tmp/f9 2>&1; [[ -f $LR ]] || echo "FAIL عودة ملف التدوير"
bash $T --reset > /tmp/f10 2>&1; rc=$?
ok "--reset: التدوير يُحذف والسجل يُطفأ حيّاً" '[[ $rc -eq 0 && ! -e $LR && ! -e $Z && $(v slow_query_log) -eq 0 ]]' /tmp/f10
printf '\n[mysqld]\nslow_query_log=1\nkey_buffer_size=64M\n' >> /etc/my.cnf; sed -i 's/^innodb_buffer_pool_size=.*/innodb_buffer_pool_size=192M/' /etc/my.cnf; systemctl restart x
bash $FS plan > /tmp/f11 2>&1
ok "ما ضبطه صاحب السيرفر لا يُقترح تغييره" 'grep -q "لا شيء يحتاج تغييراً" /tmp/f11 && grep -q "key_buffer_size: يبقى" /tmp/f11 && grep -q "innodb_buffer_pool_size: يبقى" /tmp/f11' /tmp/f11
bash $T slow_query_log=ON > /tmp/f12 2>&1; bash $T --reset >> /tmp/f12 2>&1
ok "--reset لا يطفئ سجلاً شغّله صاحب السيرفر" '[[ $(v slow_query_log) -eq 1 && ! -e $LR ]]' /tmp/f12
fi
fi

if [[ "$PART" == wp || "$PART" == sample ]]; then
command -v php >/dev/null || { echo "SKIP تقرير ووردبريس: لا PHP في هذه الصورة"; kill "$(cat /tmp/pid)"; echo DONE; exit 0; }
M=/opt/raad/modules/db_tuner/db_maintain.sh
export RAAD_SNAPSHOTS_DIR=/tmp/snap RAAD_DB_UNDO_FILE=/tmp/state/db_undo.tsv RAAD_DB_SAMPLE_FILE=/tmp/state/db_sample.json RAAD_MYSQLDUMP_BIN=/usr/local/bin/raad-dump
mkdir -p /tmp/state
DUMP=$(command -v mariadb-dump || command -v mysqldump)
printf '#!/bin/bash\nexec %s --defaults-file=/etc/my.cnf "$@"\n' "$DUMP" > /usr/local/bin/raad-dump; chmod +x /usr/local/bin/raad-dump
Q() { raad-mysql -N -B -e "$1"; }
now=$(date +%s)
# ترتيب محارف الجدول غير ترتيب القاعدة عمداً: خلطهما يُسقط استعلام الحذف
mk_wp() { raad-mysql <<SQL
CREATE DATABASE $1 CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; USE $1;
CREATE TABLE wp_options (option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL DEFAULT '', option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name), KEY autoload (autoload)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_posts (ID bigint unsigned NOT NULL AUTO_INCREMENT, post_author bigint unsigned NOT NULL DEFAULT 0, post_date datetime NOT NULL DEFAULT '2020-01-01', post_content longtext NOT NULL, post_status varchar(20) NOT NULL DEFAULT 'publish', post_name varchar(200) NOT NULL DEFAULT '', post_parent bigint unsigned NOT NULL DEFAULT 0, post_type varchar(20) NOT NULL DEFAULT 'post', PRIMARY KEY (ID), KEY post_name (post_name(191)), KEY type_status_date (post_type,post_status,post_date,ID), KEY post_parent (post_parent), KEY post_author (post_author)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_postmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT, post_id bigint unsigned NOT NULL DEFAULT 0, meta_key varchar(255) DEFAULT NULL, meta_value longtext, PRIMARY KEY (meta_id), KEY post_id (post_id), KEY meta_key (meta_key(191)), KEY plug_pair (post_id, meta_key(20))) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_stats (id int PRIMARY KEY AUTO_INCREMENT, a int, b int, c varchar(50), KEY k_a (a), KEY k_ab (a,b), KEY twin_b (b), KEY twin_a (b), UNIQUE KEY u_c (c), KEY k_c (c) COMMENT 'x', KEY k_c10 (c(10)), KEY only_ba (c,a));
CREATE TABLE wp_parent (id int PRIMARY KEY); CREATE TABLE wp_child (id int PRIMARY KEY, p int, z int, KEY k_p (p), KEY k_pz (p,z), CONSTRAINT fk1 FOREIGN KEY (p) REFERENCES wp_parent(id));
INSERT INTO wp_options (option_name,option_value,autoload) VALUES ('home','https://shop.example.com','yes'),('siteurl','https://shop.example.com','yes'),
 ('un_recently_seen_posts',REPEAT('x',90000),'yes'),('rewrite_rules',REPEAT('r',90000),'yes'),('elementor_big',REPEAT('e',60000),'yes');
INSERT INTO wp_posts (post_content,post_type) SELECT CONCAT('secret-embed ',seq.n), 'oembed_cache' FROM (SELECT a.n*100+b.n*10+c.n n FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c) seq;
INSERT INTO wp_postmeta (post_id,meta_key,meta_value) SELECT ID,'_oembed_x','1' FROM wp_posts;
INSERT INTO wp_posts (post_content,post_type) VALUES ('hello','post'),('page','page'); INSERT INTO wp_postmeta (post_id,meta_key,meta_value) SELECT ID,'keep','1' FROM wp_posts WHERE post_type='post';
INSERT INTO wp_options (option_name,option_value,autoload) SELECT CONCAT('_transient_timeout_t',ID), $((now-200000)), 'no' FROM wp_posts WHERE post_type='oembed_cache';
INSERT INTO wp_options (option_name,option_value,autoload) SELECT CONCAT('_transient_t',ID), 'v', 'no' FROM wp_posts WHERE post_type='oembed_cache';
INSERT INTO wp_options (option_name,option_value,autoload) VALUES ('_transient_timeout_live','$((now+9999))','no'),('_transient_live','v','no'),('_transient_forever','v','no'),
 ('_site_transient_timeout_s','$((now-5))','no'),('_site_transient_s','v','no'),('_transient_timeout_odd','abc','no'),('_transient_odd','v','no'),('xtransientxtimeoutx','1','no');
SQL
}
mk_wp shop_wp; mk_wp old_shop_wp
raad-mysql -e "CREATE DATABASE app; CREATE TABLE app.poll_options (id int primary key, option_name varchar(50), option_value text, autoload varchar(9)); INSERT INTO app.poll_options VALUES (1,'_transient_timeout_z','1','yes');"
cat > /tmp/rep.php <<'P'
<?php
spl_autoload_register(static function (string $c): void { $f = '/opt/raad/dashboard/backend/src/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php'; if (is_file($f)) { require $f; } });
$d = (new Raad\Services\DbDiagnostics(['mysql_bin' => '/usr/local/bin/raad-mysql', 'state_dir' => '/tmp/state', 'php_cache_file' => null]))->collect();
$r = $d['wp_report']; foreach ($d['notes'] as $n) { echo "NOTE $n\n"; }
foreach ($r['sites'] ?? [] as $s) { echo "SITE {$s['database']} exp={$s['expired_transients']} oembed={$s['oembed']['count']} old=" . (int) $s['old_copy'] . "\n"; foreach ($s['big_options'] as $o) { echo "OPT {$s['database']} {$o['option']} " . (int) $o['can_disable'] . "\n"; } }
foreach ($r['old_copies'] ?? [] as $c) { echo "COPY {$c['database']} of {$c['copy_of']}\n"; }
foreach ($d['recommendations'] as $x) { echo "REC {$x['id']}\n"; foreach ($x['items'] ?? [] as $i) { if (isset($i['action'])) { echo 'ACT ' . implode(' ', $i['action']) . "\n"; } } }
$c = new ReflectionClassConstant(Raad\Services\DbWpReport::class, 'DUP_MIN_BYTES'); echo "SMALL {$r['dup_indexes']['small']}\n";
P
if [[ "$PART" == wp ]]; then
php /tmp/rep.php > /tmp/r1 2>&1
ok "التقرير يُبنى بلا أخطاء" '! grep -qE "NOTE|Warning|Fatal|Notice" /tmp/r1' /tmp/r1
ok "يعدّ المنتهي وoembed، وpoll_options لتطبيق آخر ليس ووردبريس" 'grep -q "^SITE shop_wp exp=1001 oembed=1000 old=0" /tmp/r1 && ! grep -q "SITE app" /tmp/r1' /tmp/r1
ok "القاعدة القديمة تُعرف ولا يُعرض تنظيفها" 'grep -qx "COPY old_shop_wp of shop_wp" /tmp/r1 && ! grep -q "ACT.*old_shop_wp" /tmp/r1' /tmp/r1
ok "خيار القالب يُعرض وخيار النواة لا" 'grep -q "ACT autoload_off shop_wp wp_options un_recently_seen_posts" /tmp/r1 && ! grep -q "ACT.*rewrite_rules" /tmp/r1' /tmp/r1
# الفهارس الصغيرة لا تُعرض: k_a وtwin_b وk_c وk_c10 لا يغني عنه شيء (بادئة) وplug_pair ليس مكرراً
ok "أربعة فهارس مكررة صغيرة تُعدّ ولا تُعرض" 'grep -qx "SMALL 3" /tmp/r1 || grep -qx "SMALL 4" /tmp/r1' /tmp/r1

D() { bash $M "$@" > /tmp/o 2>&1; }
has() { [[ -n "$(Q "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='shop_wp' AND TABLE_NAME='$1' AND INDEX_NAME='$2' LIMIT 1")" ]]; }
for bad in "wp_postmeta post_id:فهرس ووردبريس الأصلي" "wp_stats u_c:UNIQUE" "wp_stats k_ab:لا يغني عنه شيء" "wp_stats k_c10:بادئة أقصر لا يغني عنها الفهرس الكامل" "wp_child k_p:مفتاح أجنبي" "wp_stats nope:غير موجود"; do
    args=${bad%%:*}
    ok "drop_index يرفض: ${bad#*:}" "! D drop_index shop_wp $args && { [[ '$args' == *nope ]] || has $args; } && [[ ! -s /tmp/state/db_undo.tsv ]]" /tmp/o
done
D drop_index shop_wp wp_stats k_a; ok "drop_index يحذف بداية الفهرس الأطول ويحفظ أمر إعادته" '! has wp_stats k_a && has wp_stats k_ab && grep -q "k_a.*KEY .k_a. (.a.)" /tmp/state/db_undo.tsv' /tmp/o
D drop_index shop_wp wp_stats twin_b; ok "drop_index: أحد التوأمين يُحذف" '! has wp_stats twin_b && has wp_stats twin_a' /tmp/o
ok "والثاني يُرفض بعد حذف توأمه" '! D drop_index shop_wp wp_stats twin_a && has wp_stats twin_a' /tmp/o
D drop_index shop_wp wp_stats k_c; ok "فهرس يغني عنه UNIQUE يُحذف" '! has wp_stats k_c' /tmp/o
php /tmp/rep.php > /tmp/r2 2>&1; cmd=$(cut -f6 /tmp/state/db_undo.tsv | sed -n 3p)
Q "ALTER TABLE shop_wp.wp_stats ADD $cmd"; ok "أمر الإعادة المحفوظ يعيد الفهرس بتعليقه" 'has wp_stats k_c && [[ "$(Q "SHOW CREATE TABLE shop_wp.wp_stats")" == *"KEY \`k_c\` (\`c\`) COMMENT"* ]] && grep -q "REC dropped_indexes" /tmp/r2' /tmp/r2

O() { Q "SELECT COUNT(*) FROM shop_wp.wp_options WHERE $1"; }
D clean_transients shop_wp wp_options; rc=$?
ok "clean_transients: كل المنتهي مع قيمته، على دفعات" "[[ $rc -eq 0 && \$(O \"option_name REGEXP '^_(site_)?transient_(timeout_)?(t[0-9]+|s)\$'\") == 0 ]]" /tmp/o
ok "وما لم ينتهِ، وبلا مهلة، وبمهلة غير رقمية، واسم يشبهه: باقٍ" "[[ \$(O \"option_name IN ('_transient_timeout_live','_transient_live','_transient_forever','_transient_timeout_odd','_transient_odd','xtransientxtimeoutx','home')\") == 7 ]]" /tmp/o
ok "clean_transients يرفض جدول تطبيق آخر" '! D clean_transients app poll_options && [[ $(Q "SELECT COUNT(*) FROM app.poll_options") == 1 ]]' /tmp/o

sum() { Q "SELECT (SELECT CONCAT(COUNT(*),':',SUM(CRC32(CONCAT(ID,post_content,post_type)))) FROM shop_wp.wp_posts), (SELECT CONCAT(COUNT(*),':',SUM(CRC32(CONCAT(meta_id,post_id,meta_key)))) FROM shop_wp.wp_postmeta)"; }
before=$(sum)
printf '#!/bin/bash\nexit 3\n' > /tmp/baddump; chmod +x /tmp/baddump
RAAD_MYSQLDUMP_BIN=/tmp/baddump D clean_oembed shop_wp wp_posts; rc=$?
ok "clean_oembed: فشل النسخة ⇒ لا حذف" '[[ $rc -eq 1 && "$(sum)" == "$before" ]]' /tmp/o
D clean_oembed shop_wp wp_posts; rc=$?
ok "clean_oembed: يحذف صفوفه وبياناتها ويبقي المقالات" '[[ $rc -eq 0 && $(Q "SELECT COUNT(*) FROM shop_wp.wp_posts") == 2 && $(Q "SELECT COUNT(*) FROM shop_wp.wp_postmeta") == 1 ]]' /tmp/o
f=$(ls /tmp/snap/db/shop_wp.wp_posts.oembed.*.sql.gz)
gunzip -c "$f" | raad-mysql shop_wp; ok "النسخة 0600 وتعيد الصفوف كما كانت حرفياً" '[[ $(stat -c %a "$f") == 600 && "$(sum)" == "$before" ]]' /tmp/o

A() { Q "SELECT autoload FROM shop_wp.wp_options WHERE option_name='$1'"; }
ok "autoload_on لخيار لم يوقفه رعد: رفض" '! { Q "UPDATE shop_wp.wp_options SET autoload=\"no\" WHERE option_name=\"elementor_big\""; D autoload_on shop_wp wp_options elementor_big; } && [[ $(A elementor_big) == no ]]' /tmp/o
ok "autoload_off يرفض خيارات النواة" '! D autoload_off shop_wp wp_options rewrite_rules && [[ $(A rewrite_rules) == yes ]]' /tmp/o
Q "UPDATE shop_wp.wp_options SET autoload='auto-on' WHERE option_name='un_recently_seen_posts'"
D autoload_off shop_wp wp_options un_recently_seen_posts; php /tmp/rep.php > /tmp/r3 2>&1
ok "autoload_off يوقف ولا يمس القيمة، وزر الإعادة يظهر" '[[ $(A un_recently_seen_posts) == no && $(Q "SELECT LENGTH(option_value) FROM shop_wp.wp_options WHERE option_name=\"un_recently_seen_posts\"") == 90000 ]] && grep -q "ACT autoload_on shop_wp wp_options un_recently_seen_posts" /tmp/r3' /tmp/r3
D autoload_on shop_wp wp_options un_recently_seen_posts
ok "autoload_on يعيد القيمة السابقة نفسها" '[[ $(A un_recently_seen_posts) == auto-on ]]' /tmp/o

else
# ── عيّنة الاستعلامات ──
S=/opt/raad/modules/db_tuner/db_sample.sh
traffic() {
    local n=0 sql=""
    for i in {1..30}; do sql+="SELECT meta_value FROM wp_postmeta WHERE post_id=$i AND meta_key='visitor@example.com';"; done
    while [[ ! -f /tmp/stop ]]; do
        raad-mysql shop_wp -e "SELECT option_value FROM wp_options WHERE autoload='yes' LIMIT 1; ${sql} UPDATE wp_options SET option_value='10.20.30.40
second-line-secret' WHERE option_name='un_recently_seen_posts'" >/dev/null
        raad-mysql -e "USE app; SELECT 1 FROM poll_options" >/dev/null; sleep 0.1
    done
}
files() { ls /var/lib/t/raad-sample.* 2>/dev/null | wc -l; }
gl="$(v general_log) $(v general_log_file)"
traffic & TP=$!
bash $S 10 > /tmp/s1 2>&1; rc=$?
ok "العيّنة تنجح، وgeneral_log وملفه يعودان كما كانا، والملف المؤقت محذوف" '[[ $rc -eq 0 && "$(v general_log) $(v general_log_file)" == "$gl" && $(files) == 0 ]]' /tmp/s1
ok "كل طلب 32 استعلاماً، و30 منها النمط نفسه" 'php -r "\$d=json_decode(file_get_contents(\"/tmp/state/db_sample.json\"),true); foreach(\$d[\"databases\"] as \$x) if(\$x[\"database\"]===\"shop_wp\") exit(\$x[\"requests\"]>=5 && \$x[\"median\"]>=32 && \$x[\"median\"]<=34 && \$x[\"repeated\"][0][\"per_request\"]==30 && (\$x[\"option_writes\"][\"un_recently_seen_posts\"]??0)===\$x[\"requests\"] ? 0 : 1); exit(1);"' /tmp/state/db_sample.json
ok "قاعدة اختيرت بـ USE داخل الاتصال تُحسب" 'grep -q "\"database\":\"app\"" /tmp/state/db_sample.json' /tmp/state/db_sample.json
ok "لا قيمة واحدة في الملخص، وهو 0600" '! grep -qE "visitor|10\.20|second-line" /tmp/state/db_sample.json /tmp/s1 && [[ $(stat -c %a /tmp/state/db_sample.json) == 600 ]]' /tmp/s1
php /tmp/rep.php > /tmp/r4 2>&1
ok "التوصيات: خيار يُكتب مع الزيارات، واستعلام متكرر" 'grep -q "REC wp_option_writes" /tmp/r4 && grep -q "REC repeated_queries" /tmp/r4' /tmp/r4
bash $S 10 > /tmp/s2 2>&1 & SP=$!; sleep 4; kill -TERM $SP; wait $SP
ok "قطع السكربت في المنتصف: السجل يتوقف والملف يُحذف" '[[ "$(v general_log) $(v general_log_file)" == "$gl" && $(files) == 0 ]]' /tmp/s2
sed 's/SECS + 30/3/' $S > /tmp/db_sample_fast.sh; sed -i 's#$(dirname "$0")/../lib#/opt/raad/modules/lib#' /tmp/db_sample_fast.sh
bash /tmp/db_sample_fast.sh 10 > /tmp/s3 2>&1 & SP=$!; sleep 2; on=$(v general_log); kill -KILL $SP; wait $SP 2>/dev/null; sleep 4
ok "قُتل بـ SIGKILL: المراقب يوقف السجل ويحذف الملف" '[[ $on == 1 && "$(v general_log) $(v general_log_file)" == "$gl" && $(files) == 0 ]]' /tmp/s3
raad-mysql -e "SET GLOBAL general_log=ON"; bash $S 10 > /tmp/s4 2>&1; rc=$?
ok "general_log يعمل من قبل: رفض بلا لمسه" '[[ $rc -eq 1 && $(v general_log) == 1 ]]' /tmp/s4
raad-mysql -e "SET GLOBAL general_log=OFF"; touch /tmp/stop; wait $TP
fi
fi
if [[ "$PART" == watch ]]; then
# ── المتابعة التلقائية: أيام متتالية بساعة وعدّادات محاكاة، والضبط والتراجع على الخادم فعلاً ──
if ! php -m 2>/dev/null | grep -q pdo_sqlite; then
    echo "SKIP المتابعة التلقائية: لا PHP أو SQLite في الصورة"
else
H=/tmp/raad-home; W=/opt/raad/modules/db_tuner/db_watch.sh; Z=/etc/my.cnf.d/zz-raad-mysql.cnf
mkdir -p $H/{data,config,engine}; ln -s /opt/raad/modules $H/modules; cp /opt/raad/data/schema.sql $H/data/; : > $H/engine/alert_sender.py; : > /tmp/notes
printf '#!/bin/bash\nshift 2; printf "%%s\\n" "$*" | tr "\\n" "|" >> /tmp/notes; echo >> /tmp/notes\n' > /usr/local/bin/python3
# عميل يضيف إلى Uptime وعدّادات القراءة ما «حدث» في الأيام المحاكاة
cat > /usr/local/bin/clock-mysql <<'CM'
#!/bin/bash
[[ -e /tmp/deny && "${*^^}" == *"SET GLOBAL"* ]] && { echo "ERROR 1227 denied" >&2; exit 1; }
[[ "$*" == *"SHOW GLOBAL STATUS"* ]] || exec raad-mysql "$@"
raad-mysql "$@" | awk -F'\t' -v OFS='\t' 'NR==FNR{o[$1]=$2;next} $1 in o{$2=($1=="Innodb_buffer_pool_pages_free")?o[$1]:sprintf("%d",$2+o[$1])} {print}' /tmp/ov -
CM
chmod +x /usr/local/bin/{python3,clock-mysql}
export RAAD_INSTALL_DIR=$H RAAD_MYSQL_BIN=/usr/local/bin/clock-mysql RAAD_WATCH_PAUSE_MS=50
grep -E '^(MemTotal|SwapTotal|SwapFree)' /proc/meminfo > /tmp/mem.ok; cp /tmp/mem.ok /tmp/mem.low
echo "MemAvailable: 4000000 kB" >> /tmp/mem.ok; echo "MemAvailable: 100000 kB" >> /tmp/mem.low
printf '\n[mysqld]\nkey_buffer_size=8M\n' >> /etc/my.cnf; systemctl restart x
FL=$(v innodb_flush_log_at_trx_commit)
raad-mysql -e "set global innodb_flush_log_at_trx_commit=0; set sql_log_bin=0; create database d; create table d.t (id int auto_increment primary key, a longtext) engine=innodb; insert into d.t (a) values (repeat('x',1000000)); $(printf 'insert into d.t (a) select a from d.t;%.0s' {1..8}) set global innodb_flush_log_at_trx_commit=$FL"
raad-mysql -e "analyze table d.t" >/dev/null
P0=134217728; P1=268435456; n=$(R)
B=$(( $(date +%s) / 86400 * 86400 + 3*3600 + 1380 )); DAYN=0; UPT=864000; RD=0; QS=0
# day <قراءات القرص> [ملف الذاكرة]: يمر يوم ثم يعمل cron
clock() { printf 'Uptime\t%s\nInnodb_buffer_pool_reads\t%s\nInnodb_buffer_pool_read_requests\t%s\nQuestions\t%s\nInnodb_buffer_pool_pages_free\t0\n' $((UPT)) $RD $((QS*100)) $QS > /tmp/ov; }
day() { DAYN=$((DAYN+1)); UPT=$((UPT+86400)); RD=$((RD+$1)); QS=$((QS+10000000)); clock; RAAD_MEMINFO=${2:-/tmp/mem.ok} RAAD_WATCH_NOW=$((B+DAYN*86400)) bash $W tick > /tmp/w 2>&1; }
hour() { RAAD_MEMINFO=$2 RAAD_WATCH_NOW=$((B+DAYN*86400+$1*3600)) bash $W tick > /tmp/w 2>&1; }
S() { php -r '$s = json_decode(file_get_contents("/tmp/raad-home/data/db_watch.json"), true); foreach (explode(".", $argv[1]) as $k) { $s = $s[$k] ?? null; } echo is_scalar($s) ? $s : json_encode($s);' "$1"; }
L() { php -r '$d = new PDO("sqlite:/tmp/raad-home/data/metrics.db"); echo implode("|", $d->query($argv[1])->fetch(PDO::FETCH_NUM) ?: []);' "$1"; }
forget() { php -r '$f = "/tmp/raad-home/data/db_watch.json"; $s = json_decode(file_get_contents($f), true); $s["cool"] = []; file_put_contents($f, json_encode($s));'; }
pool() { v innodb_buffer_pool_size; }

clock; RAAD_MEMINFO=/tmp/mem.ok RAAD_WATCH_NOW=$B bash $W tick > /tmp/w 2>&1; rc=$?
ok "أول تشغيل: قياس فقط، والوضع تنبيه" '[[ $rc -eq 0 && "$(S mode)" == alert && "$(S last.ready)" != 1 && ! -s /tmp/notes ]]' /tmp/w
day 2400000; day 2400000; a=$(wc -l < /tmp/notes); day 2400000
ok "تنبيه واحد بعد 3 فحوص متتالية، بلا أي تغيير" '[[ $a -eq 0 && $(wc -l < /tmp/notes) -eq 1 && $(pool) -eq $P0 && ! -e $Z ]] && grep -q "ذاكرة قاعدة البيانات" /tmp/notes' /tmp/w
s0=$(S samples); hour 1 /tmp/mem.ok
ok "cron بعد ساعة: لا فحص ثانٍ في اليوم نفسه" '[[ "$(S samples)" == "$s0" && ! -s /tmp/w ]]' /tmp/w
bash $W safe > /tmp/w1 2>&1; day 2400000
ok "«تطبيق الآمن»: الـ pool يتضاعف حيّاً بلا إعادة تشغيل" '[[ $(pool) -eq $P1 && $(R) -eq $n && "$(S change.state)" == watching ]] && grep -q "^innodb_buffer_pool_size = 268435456" $Z' /tmp/w
ID=$(S change.log_id)
ok "سجل التغييرات: تلقائي ومطبَّق وله نسخة، وليس توصية معلّقة" '[[ "$(L "select applied_by, status, rolled_back, snapshot_path is not null from change_log where id=$ID")" == "auto_tuner|applied|0|1" ]]' /tmp/w
ok "رسالة بالتغيير وطريقة التراجع" 'tail -1 /tmp/notes | grep -q "raad db watch undo"' /tmp/notes
hour 1 /tmp/mem.ok; a=$(pool)
c=$(wc -l < /tmp/notes); touch /tmp/deny; hour 2 /tmp/mem.low; hour 3 /tmp/mem.low; rm -f /tmp/deny
ok "فشل التراجع: يبقى تحت المراقبة، ورسالة واحدة لا كل ساعة" '[[ $(pool) -eq $P1 && "$(S change.state)" == watching && $(S change.fails) -eq 2 && $(wc -l < /tmp/notes) -eq $((c+1)) ]]' /tmp/w
hour 4 /tmp/mem.low
ok "الذاكرة قلّت: القيمة السابقة تعود وحدها خلال ساعة" '[[ $a -eq $P1 && $(pool) -eq $P0 && $(R) -eq $n && "$(S change.state)" == rolled_back && "$(L "select rolled_back from change_log where id=$ID")" == 1 ]]' /tmp/w
day 2400000; day 2400000; day 2400000; day 2400000
ok "لا يُعاد التغيير نفسه بعد التراجع" '[[ $(pool) -eq $P0 && "$(S held.buffer_pool)" == cooldown ]]' /tmp/w
forget; day 2400000; a=$(pool); day 4000000
ok "ساءت الأرقام في اليوم التالي: تراجع وحده" '[[ $a -eq $P1 && $(pool) -eq $P0 && "$(S change.state)" == rolled_back ]] && tail -1 /tmp/notes | grep -q "ساءت الأرقام"' /tmp/w
forget; day 2400000; day 2400000; day 2400000; a=$(pool); day 90000; day 90000; b=$(S change.state); day 90000
ok "أرقام أفضل: يبقى تحت المراقبة 3 أيام ثم يثبت" '[[ $a -eq $P1 && $b == watching && "$(S change.state)" == confirmed && $(pool) -eq $P1 ]]' /tmp/w
bash $W status > /tmp/w2 2>&1
ok "status يعرض الوضع والسجل" 'grep -q "تطبيق الآمن" /tmp/w2 && grep -q "ثبت innodb_buffer_pool_size" /tmp/w2 && grep -q "raad db watch undo" /tmp/w2' /tmp/w2
systemctl restart x; UPT=$((UPT+60)); a=$(pool); RAAD_WATCH_NOW=$((B+DAYN*86400+7200)) bash $W undo > /tmp/w3 2>&1; rc=$?
ok "undo: القيمة السابقة حيّة وفي الملف، بلا إعادة تشغيل" '[[ $a -eq $P1 && $rc -eq 0 && $(pool) -eq $P0 && $(R) -eq $((n+1)) ]] && ! grep -q Warning /tmp/w3 && grep -q "^innodb_buffer_pool_size = 134217728" $Z' /tmp/w3
bash $W undo > /tmp/w4 2>&1; rc=$?
ok "undo ثانٍ: لا شيء يُتراجع عنه" '[[ $rc -eq 1 && $(pool) -eq $P0 ]]' /tmp/w4
# أول يوم بعد إعادة التشغيل قياس فقط (العدّادات صُفّرت)
forget; day 2400000; z=$(S last.ready); day 2400000; day 2400000; day 2400000; a=$(pool); bash $T innodb_buffer_pool_size=384M > /tmp/w5 2>&1; m=$(pool); day 9000000
ok "صاحب السيرفر غيّر القيمة بعد رعد: لا تراجع فوق اختياره" '[[ $z != 1 && $a -eq $P1 && $m -eq 402653184 && $(pool) -eq $m && "$(S change.state)" == replaced ]]' /tmp/w
UPT=0; clock; day 2400000
ok "إعادة تشغيل الخادم: العدّ يبدأ من جديد" '[[ "$(S streak)" == "[]" && "$(S last.ready)" != 1 ]]' /tmp/w
bash $W off > /tmp/w6 2>&1; s0=$(S samples); day 2400000
ok "off: لا يُفحص شيء" '[[ "$(S mode)" == off && "$(S samples)" == "$s0" && ! -s /tmp/w ]]' /tmp/w
kill "$(cat /tmp/pid)"; for _ in {1..100}; do kill -0 "$(cat /tmp/pid)" 2>/dev/null || break; sleep 0.1; done
bash $W alert > /tmp/w7 2>&1; day 2400000; rc=$?
ok "قاعدة البيانات متوقفة: الحالة لا تضيع ولا تنبيه كاذب" '[[ "$(S mode)" == alert && "$(S samples)" == "$s0" ]] && grep -q "لا تستجيب" /tmp/w' /tmp/w
fi
fi
kill "$(cat /tmp/pid)" 2>/dev/null
echo DONE
