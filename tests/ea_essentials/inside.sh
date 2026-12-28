#!/usr/bin/env bash
# يعمل داخل الحاوية (run.sh): inside.sh ea | update. لا يُشغَّل على سيرفر حقيقي.
# shellcheck disable=SC2034,SC2016  # المتغيّرات تُقرأ داخل شروط check() عبر eval
set -uo pipefail
export LC_ALL=C.UTF-8
PASS=0; FAIL=0; OUT=""
check() { if eval "$2"; then PASS=$((PASS+1)); echo "  ✔ $1"; else FAIL=$((FAIL+1)); echo "  ✘ $1"; tail -n 15 <<< "$OUT" | sed 's/^/      /'; fi; }
have()  { rpm -q "$@" >/dev/null 2>&1; }
PHP=/usr/local/cpanel/3rdparty/bin/php
R=/opt/raad; EA=$R/modules/php_manager/ea_essentials.sh

# ── cPanel وهمي: ملفات التسجيل فقط ──
mkdir -p /usr/local/cpanel/bin /usr/local/cpanel/whostmgr/docroot/cgi /var/cpanel/apps /etc/cpanel/ea4/profiles
printf '#!/bin/bash\n[[ -e /tmp/break-install ]] && exit 1\nexit 0\n' > /usr/local/cpanel/bin/register_appconfig
printf '#!/bin/bash\n:\n' > /usr/local/cpanel/bin/unregister_appconfig
printf '#!/bin/bash\necho 1\n' > /usr/local/cpanel/bin/is_registered_with_appconfig
chmod +x /usr/local/cpanel/bin/*

echo "▸ التثبيت الأول"
rpm -qa 'ea-*' | sort > /tmp/start
OUT=$(bash /src/install.sh </dev/null 2>&1); rc=$?
check "install.sh يكتمل بلا طرفية" '[[ $rc -eq 0 ]]'
check "وبلا موافقة لا يثبّت أي حزمة" 'diff -q /tmp/start <(rpm -qa "ea-*" | sort) >/dev/null && grep -q "raad php essentials --yes" <<< "$OUT"'

if [[ "${1:-}" == ea ]]; then
echo "▸ الإضافات الأساسية"
OUT=$(raad php essentials 2>&1); rc=$?
check "العرض يشرح الناقص ولا يغيّر شيئًا" '[[ $rc -eq 0 ]] && grep -q "+ opcache" <<< "$OUT" && diff -q /tmp/start <(rpm -qa "ea-*" | sort) >/dev/null'
OUT=$(bash $EA apply 'custom' 'opcache;id' 2>&1); rc=$?
check "إضافة خارج القائمة مرفوضة بالرمز 2" '[[ $rc -eq 2 ]]'
OUT=$(dnf -y -q install ea-php84-php-gd 2>&1)      # ثبّتها صاحب السيرفر بنفسه
check "تجهيز: gd مثبّتة قبل رعد" "have ea-php84-php-gd"
rpm -qa 'ea-*' | sort > /tmp/before
MPM=$(rpm -qa 'ea-apache24-mod_mpm*')
OUT=$(raad php essentials --yes 2>&1); rc=$?
check "التثبيت ينجح" '[[ $rc -eq 0 ]]'
check "opcache وintl وexif وfileinfo وsodium على 8.3 و8.4" 'have ea-php8{3,4}-php-{opcache,intl,exif,fileinfo,sodium}'
check "وتُحمَّل فعلًا في PHP" '[[ $(/opt/cpanel/ea-php84/root/usr/bin/php -m | grep -cixE "zend opcache|intl|exif|fileinfo|sodium") -ge 5 ]]'
check "وحدات Apache أُضيفت وإعداده سليم" 'have ea-apache24-mod_{headers,expires,deflate,remoteip} && httpd -t 2>/dev/null'
check "MPM لم يتغيّر" '[[ "$(rpm -qa "ea-apache24-mod_mpm*")" == "$MPM" ]]'
check "PHP-FPM لم يُشغَّل" '! systemctl is-active --quiet ea-php84-php-fpm'
check "بروفايل WHM صالح ويحمل كل المثبَّت" '[[ $($PHP -r "echo count(json_decode(file_get_contents(\"/etc/cpanel/ea4/profiles/custom/raad-essentials.json\"),true)[\"pkgs\"]);") -eq $(rpm -qa --qf "%{NAME}\n" "ea-*" | grep -v ea-profiles-cpanel | sort -u | wc -l) ]]'
OUT=$(raad php essentials --yes 2>&1); rc=$?
check "التكرار لا يفعل شيئًا" '[[ $rc -eq 0 ]] && grep -q "كل الإضافات الأساسية مثبّتة" <<< "$OUT"'
OUT=$(raad php essentials custom bcmath --yes 2>&1)
check "مخصص: bcmath وحدها" 'have ea-php8{3,4}-php-bcmath && ! have ea-php84-php-soap'

echo "▸ التراجع"
OUT=$(raad php essentials --undo 2>&1); rc=$?
check "التراجع ينجح وتبقى gd التي ثبّتها صاحب السيرفر" '[[ $rc -eq 0 ]] && have ea-php84-php-gd'
OUT=$(diff /tmp/before <(rpm -qa 'ea-*' | sort))
check "والحزم كما كانت قبل رعد تمامًا: لا زيادة ولا نقص" '[[ -z "$OUT" ]]'
OUT=$(raad php essentials --undo 2>&1)
check "تراجع ثانٍ لا يجد شيئًا" 'grep -q "لا إضافات" <<< "$OUT"'

echo "▸ زر تثبيت PHP"
OUT=$(bash $R/modules/stack_installer/install_php.sh 8.4 2>&1); rc=$?
check "PHP 8.4 يُثبَّت رغم حزم غير موجودة في المستودع" '[[ $rc -eq 0 ]] && have ea-php84-php-{opcache,intl,soap}'
OUT=$(bash $R/modules/stack_installer/install_php.sh 8.5 2>&1); rc=$?
check "إصدار جديد (8.5) بلا pools لا يُعد فشلًا" '[[ $rc -eq 0 ]] && have ea-php85-php-common'

fi
if [[ "${1:-}" == update ]]; then
echo "▸ تحديث رعد"
# مصدر محلي: الحزمة نفسها بإصدار أعلى وCHANGELOG مطابق
export RAAD_DOWNLOAD_URL=http://127.0.0.1:8088
CUR=$(cat $R/VERSION); mkdir -p /srv/dl
publish() { # <version>
    rm -rf /tmp/pub; mkdir -p /tmp/pub; cp -r /src /tmp/pub/raad; rm -rf /tmp/pub/raad/.git /tmp/pub/raad/dist
    echo "$1" > /tmp/pub/raad/VERSION; sed -i "0,/^## \[[0-9.]*\]/s//## [$1]/" /tmp/pub/raad/CHANGELOG.md
    # ملف أطول: يكشف قراءة bash من ملف استُبدل أثناء تشغيله
    { cat /src/bin/raad; for i in $(seq 1 400); do echo "touch /tmp/garbage-executed # $i"; done; } > /tmp/pub/raad/bin/raad
    ( cd /srv/dl && tar czf raad-latest.tar.gz -C /tmp/pub raad && sha256sum raad-latest.tar.gz > raad-latest.tar.gz.sha256; echo "$1" > VERSION; cp /src/raad.sh . )
}
publish 9.0.0
( cd /srv/dl && exec $PHP -S 127.0.0.1:8088 >/dev/null 2>&1 ) & sleep 1
echo 9.9.9 > $R/data/dev_build      # كما يكتبها install.sh حين يسبق CHANGELOG رقم VERSION
OUT=$(raad update 2>&1); rc=$?
check "نسخة تطوير: التحديث مرفوض ولا يتغيّر شيء" '[[ $rc -ne 0 && "$(cat $R/VERSION)" == "$CUR" ]]'
rm -f $R/data/dev_build
echo '{"lang":"en"}' > $R/config/ui.json; echo '{"a.test":0}' > $R/config/cache_hosts.json
OUT=$(raad update --check 2>&1); check "--check يعرض المنشور" 'grep -q "9.0.0" <<< "$OUT" && [[ "$(cat $R/VERSION)" == "$CUR" ]]'
OUT=$(raad update 2>&1); rc=$?
check "التحديث إلى 9.0.0" '[[ $rc -eq 0 && "$(cat $R/VERSION)" == 9.0.0 ]]'
check "سطر الأوامر لا ينفّذ بقية الملف الجديد" '[[ ! -e /tmp/garbage-executed ]]'
rm -f /tmp/garbage-executed
check "الإعدادات باقية" 'grep -q "\"en\"" $R/config/ui.json && grep -q a.test $R/config/cache_hosts.json'
check "نسخة احتياطية بصلاحية root وحده" '[[ $(ls $R/backups/self | wc -l) -eq 1 && "$(stat -c %a $R/backups/self/*)" == 600 ]]'
cp /src/bin/raad $R/bin/raad
OUT=$(raad update 2>&1); rc=$?
check "على آخر إصدار: لا يعيد التثبيت" '[[ $rc -eq 0 ]] && grep -q "raad reinstall" <<< "$OUT" && [[ $(ls $R/backups/self | wc -l) -eq 1 ]]'
echo broken > $R/dashboard/backend/src/Router.php
OUT=$(raad reinstall 2>&1); rc=$?
check "إعادة التثبيت تصلح ملفًا تالفًا" '[[ $rc -eq 0 ]] && $PHP -l $R/dashboard/backend/src/Router.php >/dev/null'
cp /src/bin/raad $R/bin/raad

echo "▸ الفشل والعودة"
publish 9.1.0; touch /tmp/break-install
OUT=$(raad update 2>&1); rc=$?
check "مثبّت يفشل في منتصفه: يعود الإصدار السابق وحده" '[[ $rc -ne 0 && "$(cat $R/VERSION)" == 9.0.0 ]] && grep -q "\"ok\":false" $R/data/self_update.json && grep -q "ورعد كما كان" <<< "$OUT"'
rm -f /tmp/break-install; cp /src/bin/raad $R/bin/raad
echo 0000 > /srv/dl/raad-latest.tar.gz.sha256
OUT=$(raad update 2>&1); rc=$?
check "بصمة لا تطابق: لا تغيير" '[[ $rc -ne 0 && "$(cat $R/VERSION)" == 9.0.0 ]]'
publish 1.0.0
OUT=$(raad reinstall 2>&1); rc=$?
check "منشور أقدم من المثبَّت: مرفوض" '[[ $rc -ne 0 && "$(cat $R/VERSION)" == 9.0.0 ]]'
echo '{"lang":"ar"}' > $R/config/ui.json
OUT=$(raad update --rollback 2>&1; cp /src/bin/raad $R/bin/raad; raad update --rollback 2>&1); rc=$?
check "العودة مرتين إلى أول إصدار، وما ضبطته بعد التحديث باقٍ" '[[ $rc -eq 0 && "$(cat $R/VERSION)" == "$CUR" ]] && grep -q "\"ar\"" $R/config/ui.json'
OUT=$(raad update --rollback 2>&1); rc=$?
check "بلا نسخة سابقة: رسالة واضحة" '[[ $rc -ne 0 ]] && grep -q "لا توجد نسخة سابقة" <<< "$OUT"'

echo "▸ من اللوحة (وحدة systemd مستقلة)"
publish 9.2.0; cp /src/bin/raad $R/bin/raad; rm -f $R/data/dev_build
# الأب يُقتل في منتصف التحديث كما قد يحدث حين يُعاد تشغيل cpsrvd
setsid bash $R/modules/maintenance/self_update.sh update --no-db-setup --no-ea-setup > /tmp/ui.log 2>&1 & P=$!
for _ in $(seq 1 100); do grep -q "نسخة من الملفات" /tmp/ui.log && break; sleep 0.1; done
check "العملية ما زالت تعمل حين قُتلت" 'kill -9 "$P"'
for _ in $(seq 1 40); do grep -q '"to":"9.2.0","ok":true' $R/data/self_update.json 2>/dev/null && break; sleep 1; done
OUT=$(cat /tmp/ui.log $R/data/self_update.json); check "التحديث يكتمل ولو قُتلت العملية التي بدأته" '[[ "$(cat $R/VERSION)" == 9.2.0 ]] && grep -q "\"ok\":true" $R/data/self_update.json'
OUT=$(bash $R/modules/maintenance/self_update.sh reinstall --no-db-setup --no-ea-setup 2>&1 | cat); check "السجل الحي يصل كاملًا إلى اللوحة" 'grep -q "أُعيد تثبيت رعد 9.2.0" <<< "$OUT" && grep -q "البصمة مطابقة" <<< "$OUT"'

fi
echo; echo "نجح: $PASS · فشل: $FAIL"
[[ $FAIL -eq 0 ]]
