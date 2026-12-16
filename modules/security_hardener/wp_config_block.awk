# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/wp_config_block.awk — يضع كتلة رعد داخل wp-config.php
#
#  الاستخدام: awk -v b="<BEGIN marker>" -v e="<END marker>" -f wp_config_block.awk <block_file> <wp-config.php>
#
#  1) يحذف كتلة رعد السابقة (بين العلامتين) إن وُجدت.
#  2) يُدرج الكتلة الجديدة **داخل وضع PHP** قبل:
#       أ) سطر «That's all, stop editing» إن وُجد، وإلا
#       ب) أول سطر فيه require/include لـ wp-settings.php، وإلا
#       ج) آخر الملف بعد حذف وسم الإغلاق «?>» الأخير (وما بعده من أسطر فارغة).
#  الإلحاق الأعمى بنهاية ملف ينتهي بـ «?>» كان يطبع الكتلة نصًا في كل صفحة
#  (ويكسر الهيدرات: headers already sent) ولا يعرّف الثابت أصلًا — وphp -l لا يكشفه.
# ══════════════════════════════════════════════════════════════════════════════
FNR == NR { blk = blk $0 "\n"; next }
index($0, b) { skip = 1 }
!skip { n++; line[n] = $0 }
index($0, e) { skip = 0 }
END {
    at = 0
    for (i = 1; i <= n; i++) if (line[i] ~ /That'?s all, stop editing/) { at = i; break }
    if (!at) for (i = 1; i <= n; i++) if (line[i] ~ /^[^#\/]*(require|include)(_once)?[^;]*wp-settings\.php/) { at = i; break }
    if (at) {
        for (i = 1; i < at; i++) print line[i]
        printf "%s\n", blk
        for (i = at; i <= n; i++) print line[i]
        exit
    }
    # لا موضع معروف: الإلحاق في آخر الملف — بعد إزالة «?>» الختامي كي تبقى الكتلة PHP
    last = n
    while (last > 0 && line[last] ~ /^[ \t\r]*$/) last--
    if (last > 0 && line[last] ~ /\?>[ \t\r]*$/) {
        sub(/\?>[ \t\r]*$/, "", line[last])
        if (line[last] ~ /^[ \t\r]*$/) last--
    }
    for (i = 1; i <= last; i++) print line[i]
    printf "\n%s", blk
}
