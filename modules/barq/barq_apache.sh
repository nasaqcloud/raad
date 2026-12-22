#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/barq/barq_apache.sh — الجانب الثاني من برق: ملف Apache لكل دومين مفعَّل
#
#  check <staging>   صفر = ما في /etc/apache2 مطابق تمامًا لما ولّده المولّد
#  apply <staging>   نسخة احتياطية ← تثبيت ← (rebuild إن لزم) ← configtest ← reload
#                    وعند فشل configtest: تراجع كامل وإعادة تحميل
#  clean             حذف كل ملفات برق من مجلد userdata ثم إعادة تحميل (تعطيل النمط)
#
#  لماذا سكربت منفصل عن حلقة MANAGED_FILES في nginx_sync.sh: مساره خارج /etc/nginx.
#  ولماذا المولّد هو من يُصدر محتواه ولا يُكتب هنا: درس v2.7.2 — ملف لا تراه المقارنة
#  البايتية لا يُطلِق reload، فالتغيير لا يسري وهو يبدو ناجحًا. وهنا العطب أخبث:
#  الموقع يعمل، والكاش يعمل، والذي يصمت بلا أثر هو الإبطال بالوسوم وحده.
#
#  الإشارتان BARQ_EDGE/BARQ_INTERNAL متغيّرا بيئة لا هيدرا HTTP، وهذا الملف هو
#  الموضع الوحيد الذي يترجم فيه Apache السرّ المشترك إلى متغيّر بيئة — لهذا الدومين
#  وحده. اللاتماثل مقصود: الكشف يفشل مفتوحًا، والامتياز يفشل مغلقًا.
#
#  ⚠ /etc/apache2/conf/httpd.conf المكتوب باليد يدهسه cPanel. آلية conf.d/userdata/
#    هي المسار المدعوم الوحيد (وهي نفسها التي يستعملها WHM ← Include Editor).
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

MODE="${1:-check}"
STAGING="${2:-}"
UD="${RAAD_APACHE_USERDATA:-/etc/apache2/conf.d/userdata}"
HTTPD_CONF="${RAAD_HTTPD_CONF:-/etc/apache2/conf/httpd.conf}"
# أدوات cPanel — قابلة للتجاوز في الاختبارات بمسارات وهمية (لا mount ولا chroot)
# ملاحظة: على cPanel EA4 الاسم الفعلي للسكربت هو /scripts/rebuildhttpdconf (لا ea-rebuildhttpdconf).
EA_REBUILD="${RAAD_EA_REBUILD:-/scripts/rebuildhttpdconf}"
APACHECTL="${RAAD_APACHECTL:-/usr/sbin/apachectl}"
# ملاحظة: في cPanel سكربت restartsrv_httpd يتجاهل --reload؛ --graceful يعيد التحميل فعليًا دون قطع الاتصالات.
HTTPD_RELOAD="${RAAD_HTTPD_RELOAD:-/scripts/restartsrv_httpd --graceful}"

# ملفات بقي سطر Include لها غائبًا حتى بعد rebuildhttpdconf: لا تُعدّ تغييرًا مرة أخرى، وإلا
# أعادت كل دورة مزامنة (15 ثانية) بناء httpd.conf وتحميل Nginx وApache بلا نهاية.
UNINCLUDED="${RAAD_BARQ_UNINCLUDED:-${RAAD_INSTALL_DIR}/data/barq_unincluded}"

# قائمة ملفات برق الموجودة فعلًا الآن (مسارات نسبية لـ $UD)
live_list() {
    local f rel
    for f in "$UD"/std/2_4/*/*/barq.conf "$UD"/ssl/2_4/*/*/barq.conf; do
        [[ -f "$f" ]] || continue
        rel="${f#"$UD"/}"
        echo "$rel"
    done | sort
}

want_list() {
    local m="$1/barq-apache/manifest.txt"
    [[ -f "$m" ]] && sort "$m" || true
}

# التحقق هل سطر Include للمجلد مفعَّل في httpd.conf (غير معلَّق بـ #)
is_dir_included_in_httpd() {
    local rel="$1" dir
    [[ -r "$HTTPD_CONF" ]] || return 0
    dir="$(dirname "$rel")"
    grep -qE "^[[:space:]]*Include[[:space:]]+\"?${UD}/${dir}/\\*\\.conf\"?[[:space:]]*$" "$HTTPD_CONF" 2>/dev/null
}

do_check() {
    local m="$STAGING/barq-apache/manifest.txt" rel
    # لا بيان = لم يولّد المولّد شيئًا لبرق في هذه الدورة: لا نقرّر شيئًا
    [[ -f "$m" ]] || return 0
    [[ "$(live_list)" == "$(want_list "$STAGING")" ]] || return 1
    while IFS= read -r rel; do
        [[ -n "$rel" ]] || continue
        cmp -s "$STAGING/barq-apache/$rel" "$UD/$rel" || return 1
        is_dir_included_in_httpd "$rel" || grep -qxF "$rel" "$UNINCLUDED" 2>/dev/null || return 1
    done < "$m"
    return 0
}

# التحقق أن Apache يحمل الوحدتين اللازمتين — ناقصة = تعطيل صامت للإبطال بالوسوم
modules_ok() {
    local out
    out=$("$APACHECTL" -M 2>/dev/null || httpd -M 2>/dev/null || true)
    [[ -z "$out" ]] && return 0   # تعذّر السؤال: لا نمنع، نحذّر فقط
    grep -q setenvif_module <<< "$out" && grep -q headers_module <<< "$out"
}

do_apply() {
    local m="$STAGING/barq-apache/manifest.txt" rel dir new_dir=0 bak
    [[ -f "$m" ]] || { log_info "برق: لا بيان ملفات Apache — لا شيء يُطبَّق"; return 0; }

    bak="$(mktemp -d "${TMPDIR:-/tmp}/raad-barq-apache.XXXXXX")"
    # نسخة من الحالة الحالية (ملفات برق وحدها) للتراجع الذرّي عند فشل configtest
    while IFS= read -r rel; do
        [[ -n "$rel" && -f "$UD/$rel" ]] || continue
        mkdir -p "$bak/present/$(dirname "$rel")"
        cp -a "$UD/$rel" "$bak/present/$rel"
    done < <(live_list)

    # 1) تثبيت ما يريده المولّد
    while IFS= read -r rel; do
        [[ -n "$rel" ]] || continue
        dir="$UD/$(dirname "$rel")"
        [[ -d "$dir" ]] || { mkdir -p "$dir" && chmod 0755 "$dir" && new_dir=1; }
        # 0600 root:root — يحمل السرّ، وApache يقرأ إعداده بصلاحية root
        install -o root -g root -m 0600 "$STAGING/barq-apache/$rel" "$UD/$rel" 2>/dev/null \
            || install -m 0600 "$STAGING/barq-apache/$rel" "$UD/$rel"
    done < "$m"

    # 2) حذف ما لم يعد مطلوبًا (= تعطيل دومين). سطر Include يتجاهل المجلد
    #    الفارغ (أو يُعاد بناؤه لاحقًا)، فلا حاجة إلى rebuildhttpdconf عند الحذف وحده.
    local removed=0
    while IFS= read -r rel; do
        [[ -n "$rel" ]] || continue
        grep -qxF "$rel" "$m" && continue
        rm -f "$UD/$rel" && removed=1
    done < <(live_list)

    # 3) سطر الـ Include لمجلد جديد (أو مجلد ما زال سطره معلَّقًا بـ # في httpd.conf)
    #    لا يُفعَّل إلا بـ rebuildhttpdconf؛ reload وحده لا يكفي حينها.
    local need_rebuild=$new_dir
    if [[ $need_rebuild -eq 0 ]]; then
        while IFS= read -r rel; do
            [[ -n "$rel" ]] || continue
            if ! is_dir_included_in_httpd "$rel"; then
                need_rebuild=1
                break
            fi
        done < "$m"
    fi
    if [[ $need_rebuild -eq 1 ]]; then
        if [[ -x "$EA_REBUILD" ]]; then
            "$EA_REBUILD" >/dev/null 2>&1 || log_warn "برق: rebuildhttpdconf رجع بخطأ"
        else
            log_warn "برق: $EA_REBUILD غير موجود — قد تبقى قواعد Apache غير مُضمَّنة"
        fi
    fi
    local missing=""
    while IFS= read -r rel; do
        [[ -n "$rel" ]] || continue
        is_dir_included_in_httpd "$rel" || missing+="${rel}"$'\n'
    done < "$m"
    if [[ -n "$missing" ]]; then
        printf '%s' "$missing" > "$UNINCLUDED" 2>/dev/null || true
        log_warn "برق: Apache لا يُضمّن هذه الملفات حتى بعد rebuildhttpdconf، فلا إبطال بالوسوم لها: $(tr '\n' ' ' <<< "$missing")"
    else
        rm -f "$UNINCLUDED"
    fi

    # 4) configtest ثم reload — وتراجع كامل عند الفشل.
    #    بلا أي أداة فحص لا نتراجع: غياب الأداة ليس رفضًا للإعداد (بيئة اختبار).
    local out="" tested=0 bad=0
    if [[ -x "$APACHECTL" ]]; then
        tested=1
        out=$("$APACHECTL" configtest 2>&1) || bad=1
    elif command -v httpd >/dev/null 2>&1; then
        tested=1
        out=$(httpd -t 2>&1) || bad=1
    else
        log_warn "برق: لا apachectl ولا httpd — لم يُفحص إعداد Apache"
    fi
    if [[ $tested -eq 1 && $bad -eq 1 ]]; then
        log_error "برق: Apache رفض الإعداد — تراجع كامل: $out"
        while IFS= read -r rel; do
            [[ -n "$rel" ]] || continue
            rm -f "$UD/$rel"
        done < <(live_list)
        if [[ -d "$bak/present" ]]; then
            (cd "$bak/present" && find . -type f -name barq.conf -printf '%P\n') | while IFS= read -r rel; do
                mkdir -p "$UD/$(dirname "$rel")"
                install -m 0600 "$bak/present/$rel" "$UD/$rel"
            done
        fi
        reload_httpd
        rm -rf "$bak"
        return 1
    fi
    rm -rf "$bak"

    reload_httpd
    modules_ok || log_warn "برق: mod_setenvif أو mod_headers غير محمَّل في Apache — الكاش يعمل بالـ TTL وحده ولا يعمل الإبطال بالوسوم (ثبّت ea-apache24-mod_setenvif و ea-apache24-mod_headers)"
    local n
    n=$(grep -c . "$m" 2>/dev/null || echo 0)
    log_info "✔ برق: $n ملف Apache مُزامَن (حُذف: $removed، مجلد جديد: $new_dir)"
}

reload_httpd() {
    # shellcheck disable=SC2086
    if [[ -x "${HTTPD_RELOAD%% *}" ]]; then
        $HTTPD_RELOAD >/dev/null 2>&1 && return 0
    fi
    systemctl reload httpd >/dev/null 2>&1 9>&- && return 0
    "$APACHECTL" -k graceful >/dev/null 2>&1 && return 0
    log_warn "برق: تعذّرت إعادة تحميل Apache"
}

do_clean() {
    local rel removed=0
    while IFS= read -r rel; do
        [[ -n "$rel" ]] || continue
        rm -f "$UD/$rel" && removed=$((removed + 1))
    done < <(live_list)
    [[ $removed -gt 0 ]] && reload_httpd
    log_info "✔ برق: حُذف $removed ملف Apache"
}

case "$MODE" in
    check) do_check ;;
    apply) require_root; [[ -n "$STAGING" ]] || { log_error "apply يحتاج مجلد التجهيز"; exit 2; }; do_apply ;;
    clean) require_root; do_clean ;;
    *) log_error "الاستخدام: $0 check <staging> | apply <staging> | clean"; exit 2 ;;
esac
