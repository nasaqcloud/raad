# مزامنة whm-plugin/index.php مع dashboard/frontend:
#   وحدات php-manager.js و status.js و db-manager.js + نقاط API + التبويب والحاوية.
# السكربت idempotent: تشغيله مرتين لا يكرّر شيئاً (الإصدار السابق كان يكرّر نقاط API
# في كل تشغيل لأن حارس الوجود كان يبحث عن نص لا يظهر في المُدخَل الفعلي).
import os
import re

# جذر المستودع من مكان هذا الملف (tools/) — لا مسار مطلق يتكسّر عند نقل المجلد
repo = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
p = repo + '/whm-plugin/index.php'
s = open(p, encoding='utf-8').read()


def inline(module, fn):
    src = open(f'{repo}/dashboard/frontend/js/views/{module}', encoding='utf-8').read()
    body = '\n'.join(l for l in src.split('\n') if not l.startswith('import '))
    body = body.replace(f'export function {fn}', f'function {fn}')
    return body.rstrip('\n') + '\n'


def replace_block(s, module, fn):
    start = f'    // ── View Module: {module} ──\n    const {fn} = (function() {{\n'
    end = f'        return {fn};\n    }})();'
    a = s.index(start) + len(start)
    b = s.index(end, a)
    return s[:a] + inline(module, fn) + s[b:]


# ── 1) وحدة db-manager.js: أنشئ الكتلة إن لم تكن موجودة (بعد كتلة php-manager) ──
if '// ── View Module: db-manager.js ──' not in s:
    anchor = '        return initPhp;\n    })();\n'
    assert anchor in s, 'php-manager block not found'
    block = ('\n    // ── View Module: db-manager.js ──\n'
             '    const initDb = (function() {\n'
             '        return initDb;\n    })();\n')
    s = s.replace(anchor, anchor + block, 1)

# تبويب «الصيانة» (المرحلة 3): أنشئ الكتلة إن لم تكن موجودة (بعد كتلة software)
if '// ── View Module: maintenance.js ──' not in s:
    anchor = '        return initSoftware;\n    })();\n'
    assert anchor in s, 'software block not found'
    block = ('\n    // ── View Module: maintenance.js ──\n'
             '    const initMaintenance = (function() {\n'
             '        return initMaintenance;\n    })();\n')
    s = s.replace(anchor, anchor + block, 1)

# معالج «حسّن كل شيء» (المرحلة 4): بعد كتلة maintenance
if '// ── View Module: optimize.js ──' not in s:
    anchor = '        return initMaintenance;\n    })();\n'
    assert anchor in s, 'maintenance block not found'
    block = ('\n    // ── View Module: optimize.js ──\n'
             '    const initOptimize = (function() {\n'
             '        return initOptimize;\n    })();\n')
    s = s.replace(anchor, anchor + block, 1)

s = replace_block(s, 'php-manager.js', 'initPhp')
s = replace_block(s, 'status.js', 'initStatus')
s = replace_block(s, 'db-manager.js', 'initDb')
# حماية البوتات وإعدادات الويب سيرفر: كانتا منسوختين يدوياً في index.php فتنحرفان عن
# المصدر بلا أن يلاحظ أحد (لافتة «الحالة الفعلية» لحظر البوتات يجب أن تظهر في WHM أيضاً)
s = replace_block(s, 'bot-protection.js', 'initBotProtection')
s = replace_block(s, 'webserver-composer.js', 'initWebserver')
# تبويب «الحماية»: أُعيد بناؤه حول فحص الاختراق والتمويه والحماية الأساسية — نسخة
# يدوية في index.php تعني أن WHM يعرض التبويب القديم بلا أي من ذلك
s = replace_block(s, 'security.js', 'initSecurity')
# تبويب «الكاش»: صار يحمل بطاقة برق (Barq) — نسخة يدوية في index.php تعني أن WHM
# يعرض تبويب الكاش بلا برق إطلاقاً، وهو بالضبط نوع الانحراف الذي تمنعه المزامنة
s = replace_block(s, 'cache-manager.js', 'initCache')
s = replace_block(s, 'software.js', 'initSoftware')
s = replace_block(s, 'maintenance.js', 'initMaintenance')
s = replace_block(s, 'optimize.js', 'initOptimize')
# الأداء والمراقبة والضبط الذكي: كانت نسخاً يدوية لا تمسّها المزامنة فتنحرف عن المصدر
# (tuning كان يستدعي API.toggleElasticFpm بينما المصدر وapi.js يسمّيانها setElasticFpm)
s = replace_block(s, 'dashboard.js', 'initDashboard')
s = replace_block(s, 'monitoring.js', 'initMonitor')
s = replace_block(s, 'tuning.js', 'initTuning')

# ── 2) نقاط API: نزيل أي تكرار قديم ثم نكتب الكتلة مرة واحدة ──────────────
php_diag = (
    "        // تشخيص PHP: refresh=true يتجاوز كاش الـ 30 ثانية (يأخذ عيّنة معالج جديدة)\n"
    "        getPhpDiagnostics:  (refresh = false) => apiFetch('GET', `/api/php/diagnostics${refresh ? '?refresh=1' : ''}`),\n"
    "        setPhpSlowlog:      (domain, action, seconds) => apiFetch('POST', '/api/php/slowlog',\n"
    "            action === 'on' ? { domain, action, seconds } : { domain, action }),\n"
)
php_pool = (
    "        // ضبط PHP-FPM لدومين: القيم المقترحة + التطبيق ({domain, settings} | {domain, reset:true} [, confirm_risk])\n"
    "        getPhpPoolSuggest:  (domain) => apiFetch('GET', `/api/php/pool/suggest?domain=${encodeURIComponent(domain)}`),\n"
    "        applyPhpPool:       (body) => apiFetch('POST', '/api/php/pool', body),\n"
)
opc_api = (
    "        // قياس OPcache الحقيقي لإصدار PHP (أو كل الإصدارات ذات الـ pools) — إجراء صريح من المستخدم\n"
    "        measureOpcache:     (version) => apiFetch('POST', '/api/php/opcache/measure', version ? { version } : {}),\n"
)
sec_api = (
    "        // فحص الأمان: قراءة فقط (كاش 15 دقيقة) — لا يُجري فحص التمويه أبداً\n"
    "        getSecurityScan:    (refresh = false) => apiFetch('GET', `/api/security/scan${refresh ? '?refresh=1' : ''}`),\n"
    "        // فحص التمويه الحيّ — إجراء صريح من زر «فحص التمويه الآن» فقط\n"
    "        runCloakingScan:    (domain) => apiFetch('POST', '/api/security/cloaking', domain ? { domain } : {}),\n"
    "        // «الحماية الأساسية»: تقرير لا يكتب شيئاً ثم تطبيق ببوابة خطر\n"
    "        getSecurityBaseline: (level, items) => apiFetch('GET', '/api/security/baseline'\n"
    "            + (level ? `?level=${encodeURIComponent(level)}` : '')\n"
    "            + (items && items.length ? `${level ? '&' : '?'}items=${encodeURIComponent(items.join(','))}` : '')),\n"
    "        applySecurityBaseline: (body) => apiFetch('POST', '/api/security/baseline', body),\n"
)
barq_api = (
    "        // برق (Barq): كاش الصفحات بالوسوم — حالة المحرك + مفتاح لكل دومين + مفتاح الطوارئ\n"
    "        getBarq:            () => apiFetch('GET',  '/api/cache/barq'),\n"
    "        setBarqHost:        (domain, enabled) => apiFetch('POST', '/api/cache/barq/host', { domain, enabled }),\n"
    "        installBarq:        (opts = {}) => apiFetch('POST', '/api/cache/barq/install', opts),\n"
    "        setBarqKillSwitch:  (enabled) => apiFetch('POST', '/api/cache/barq/kill-switch', { enabled }),\n"
)
db_api = (
    "        // قواعد البيانات: تشخيص MariaDB/MySQL + ضبط كل إعداد على حدة\n"
    "        getDbDiagnostics:   (refresh = false) => apiFetch('GET', `/api/db/diagnostics${refresh ? '?refresh=1' : ''}`),\n"
    "        getDbSuggest:       () => apiFetch('GET', '/api/db/suggest'),\n"
    "        dbMaintain:         (body) => apiFetch('POST', '/api/db/maintain', body),\n"
    "        getDbWatch:         () => apiFetch('GET', '/api/db/watch'),\n"
    "        setDbWatch:         (body) => apiFetch('POST', '/api/db/watch', body),\n"
    "        applyDbTune:        (body) => apiFetch('POST', '/api/db/tune', body),\n"
    "        setDbSlowlog:       (action, seconds) => apiFetch('POST', '/api/db/slowlog',\n"
    "            action === 'on' ? { action, seconds } : { action }),\n"
)
sys_api = (
    "        // جاهزية النشر العام: فحص التوافق، مفتاح الأنماط التجريبية، التحقق من التحديثات\n"
    "        getCompat:          () => apiFetch('GET',  '/api/system/compat'),\n"
    "        setExperimental:    (enabled) => apiFetch('POST', '/api/system/experimental', { enabled }),\n"
    "        selfUpdate:         (action) => apiFetch('POST', '/api/system/update', { action, async: true }),\n"
    "        // البرامج: المثبَّت وإصداره + إضافات Apache وPHP الأساسية\n"
    "        getStackStatus:     () => apiFetch('GET', '/api/stack/status'),\n"
    "        getEssentials:      (profile, items = []) => apiFetch('GET', `/api/stack/essentials?profile=${encodeURIComponent(profile)}${items.length ? `&items=${encodeURIComponent(items.join(','))}` : ''}`),\n"
    "        essentialsAction:   (body) => apiFetch('POST', '/api/stack/essentials', { ...body, async: true }),\n"
    "        getUpdateInfo:      (refresh = false) => apiFetch('GET', `/api/system/update${refresh ? '?refresh=1' : ''}`),\n"
)
maint_api = (
    "        // الصيانة: SSL، تحليل سجلات الوصول، طابور البريد، القرص، sysctl، قواعد Nginx الخاصة\n"
    "        getMaintLogSources: () => apiFetch('GET', '/api/maint/logs/sources'),\n"
    "        getMaintLogs:       (source) => apiFetch('GET', `/api/maint/logs?source=${encodeURIComponent(source)}`),\n"
    "        getMaintSsl:        () => apiFetch('GET',  '/api/maint/ssl'),\n"
    "        maintAutoSsl:       (body = {}) => apiFetch('POST', '/api/maint/ssl/autossl', body),\n"
    "        getMaintMail:       () => apiFetch('GET',  '/api/maint/mail'),\n"
    "        maintMailAction:    (body) => apiFetch('POST', '/api/maint/mail', body),\n"
    "        getMaintDisk:       () => apiFetch('GET',  '/api/maint/disk'),\n"
    "        maintDiskClean:     (body) => apiFetch('POST', '/api/maint/disk', body),\n"
    "        getMaintSysctl:     () => apiFetch('GET',  '/api/maint/sysctl'),\n"
    "        maintSysctl:        (body) => apiFetch('POST', '/api/maint/sysctl', body),\n"
    "        getMaintNginx:      (file) => apiFetch('GET', `/api/maint/nginx-custom?file=${encodeURIComponent(file)}`),\n"
    "        saveMaintNginx:     (body) => apiFetch('POST', '/api/maint/nginx-custom', body),\n"
)
opt_api = (
    "        // معالج «حسّن كل شيء»: فحص (قراءة فقط) ثم تنفيذ خطوة بمعرّفها\n"
    "        getOptimizePlan:    (refresh = false) => apiFetch('GET', `/api/optimize/plan${refresh ? '?refresh=1' : ''}`),\n"
    "        optimizeStep:       (body) => apiFetch('POST', '/api/optimize/step', body),\n"
)
dc_api = (
    "        // الكاش لكل دومين، المسح لدومين أو رابط، إضافة ووردبريس، والانتقال من Engintron/ea-nginx\n"
    "        getDomainCache:     () => apiFetch('GET',  '/api/cache/domains'),\n"
    "        setDomainCache:     (body) => apiFetch('POST', '/api/cache/domains', body),\n"
    "        purgeCache:         (body) => apiFetch('POST', '/api/cache/purge', body),\n"
    "        wpHelper:           (body) => apiFetch('POST', '/api/cache/wp-helper', body),\n"
    "        getMigratePlan:     () => apiFetch('GET',  '/api/migrate/plan'),\n"
    "        runMigrate:         (body) => apiFetch('POST', '/api/migrate/run', body),\n"
)
# احذف كل نسخة سابقة من الكتل (أياً كان عددها)
for block in (php_diag, php_pool, opc_api, db_api, sec_api, barq_api, sys_api, maint_api, opt_api, dc_api):
    while block in s:
        s = s.replace(block, '', 1)
anchor = "        getPhpVersions:     () => apiFetch('GET', '/api/php/versions'),\n"
assert anchor in s
s = s.replace(anchor, anchor + php_diag + php_pool + opc_api + db_api + sec_api + barq_api + sys_api + maint_api + opt_api + dc_api, 1)

# ── 3) زر التبويب + حاوية العرض بعد PHP ────────────────────────────────────
if 'data-view="db"' not in s:
    nav = '            <button class="raad-nav-btn" data-view="php">🐘 PHP</button>\n'
    assert nav in s
    s = s.replace(nav, nav + '            <button class="raad-nav-btn" data-view="db">🗄️ قواعد البيانات</button>\n', 1)
    view = '        <div class="view" id="view-php" data-view="php"></div>\n'
    assert view in s
    s = s.replace(view, view + '        <div class="view" id="view-db" data-view="db"></div>\n', 1)

# ── 4) سجل العروض ─────────────────────────────────────────────────────────
if "        maint:            typeof initMaintenance" not in s:
    reg = "        software:         typeof initSoftware !== 'undefined' ? initSoftware : null,\n"
    assert reg in s
    s = s.replace(reg, reg + "        maint:            typeof initMaintenance !== 'undefined' ? initMaintenance : null,\n", 1)
if "        optimize:         typeof initOptimize" not in s:
    reg = "        maint:            typeof initMaintenance !== 'undefined' ? initMaintenance : null,\n"
    assert reg in s
    s = s.replace(reg, reg + "        optimize:         typeof initOptimize !== 'undefined' ? initOptimize : null,\n", 1)
if "        db:               typeof initDb" not in s:
    reg = "        php:              typeof initPhp !== 'undefined' ? initPhp : null,\n"
    assert reg in s
    s = s.replace(reg, reg + "        db:               typeof initDb !== 'undefined' ? initDb : null,\n", 1)

open(p, 'w', encoding='utf-8').write(s)
print('synced')
