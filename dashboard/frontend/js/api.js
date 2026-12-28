import { t } from './i18n.js';
/**
 * api.js — Fetch wrapper for all REST API endpoints.
 * All calls go through here; handles auth, errors and unified response format.
 */

// ENGINTRON-STYLE FIX: لا يوجد منفذ/proxy منفصل بعد الآن — كل شيء يمرّ عبر
// نفس ملف index.php المضمّن داخل WHM (مثل إنجينترون تماماً: ملف واحد يخدم
// الواجهة و الـ API معاً). نمرّر مسار الـ API عبر ?raad_api= بدل الاعتماد
// على مسارات فعلية، لأن WHM/cpsrvd يسجّل رابط الإضافة كملف واحد فقط.
const API_BASE = 'index.php';

// ── Core Fetch ──────────────────────────────────────────────────────────────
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

// ── System ──────────────────────────────────────────────────────────────────
export const API = {
    // System
    getSystemProfile:   () => apiFetch('GET', '/api/system/profile'),
    getSystemStatus:    () => apiFetch('GET', '/api/system/status'),
    // جاهزية النشر العام: فحص التوافق، مفتاح الأنماط التجريبية، التحقق من التحديثات
    getCompat:          () => apiFetch('GET',  '/api/system/compat'),
    setExperimental:    (enabled) => apiFetch('POST', '/api/system/experimental', { enabled }),
    selfUpdate:         (action) => apiFetch('POST', '/api/system/update', { action, async: true }),
    getUpdateInfo:      (refresh = false) => apiFetch('GET', `/api/system/update${refresh ? '?refresh=1' : ''}`),

    // Status — صفحة الحالة والعمليات
    getStatusOverview: ()                  => apiFetch('GET',  '/api/status/overview'),
    serviceAction:     (service, action)   => apiFetch('POST', '/api/status/service', { service, action }),
    runStatusTool:     (tool)              => apiFetch('POST', '/api/status/tool', { tool }),

    // Stack
    getStackStatus:   () => apiFetch('GET', '/api/stack/status'),
    getEssentials:    (profile, items = []) => apiFetch('GET', `/api/stack/essentials?profile=${encodeURIComponent(profile)}${items.length ? `&items=${encodeURIComponent(items.join(','))}` : ''}`),
    essentialsAction: (body) => apiFetch('POST', '/api/stack/essentials', { ...body, async: true }),
    installStack: (components, opts = {}) => apiFetch('POST', '/api/stack/install', { components, ...opts }),

    // WebServer
    getWebserverPattern: () => apiFetch('GET',  '/api/webserver/pattern'),
    setWebserverPattern: (pattern, opts = {}) => apiFetch('POST', '/api/webserver/pattern', { pattern, ...opts }),
    getHttp3:            ()        => apiFetch('GET',  '/api/webserver/http3'),
    setHttp3:            (enabled) => apiFetch('POST', '/api/webserver/http3', { enabled }),
    // إعدادات Nginx أمام Apache (تُبنى من config/webserver.schema.json)
    getWebserverSettings:   ()       => apiFetch('GET',  '/api/webserver/settings'),
    saveWebserverSettings:  (values) => apiFetch('POST', '/api/webserver/settings', { values }),
    resetWebserverSettings: ()       => apiFetch('POST', '/api/webserver/settings/reset'),
    purgeNginxCache:        ()       => apiFetch('POST', '/api/webserver/purge-cache'),
    getWebserverStatus:     ()       => apiFetch('GET',  '/api/webserver/status'),

    // PHP
    applyPhpProfile: (profile, php_version) => apiFetch('POST', '/api/php/profile', { profile, php_version }),
    getPhpVersions:  () => apiFetch('GET', '/api/php/versions'),
    // تشخيص PHP: refresh=true يتجاوز كاش الـ 30 ثانية (يأخذ عيّنة معالج جديدة)
    getPhpDiagnostics: (refresh = false) => apiFetch('GET', `/api/php/diagnostics${refresh ? '?refresh=1' : ''}`),
    setPhpSlowlog:     (domain, action, seconds) => apiFetch('POST', '/api/php/slowlog',
        action === 'on' ? { domain, action, seconds } : { domain, action }),
    // ضبط PHP-FPM لدومين: القيم المقترحة + التطبيق ({domain, settings} | {domain, reset:true} [, confirm_risk])
    getPhpPoolSuggest: (domain) => apiFetch('GET', `/api/php/pool/suggest?domain=${encodeURIComponent(domain)}`),
    applyPhpPool:      (body) => apiFetch('POST', '/api/php/pool', body),
    // قياس OPcache الحقيقي لإصدار PHP (أو كل الإصدارات ذات الـ pools) — إجراء صريح من المستخدم
    measureOpcache:    (version) => apiFetch('POST', '/api/php/opcache/measure', version ? { version } : {}),

    // قواعد البيانات: تشخيص MariaDB/MySQL + ضبط كل إعداد على حدة
    getDbDiagnostics: (refresh = false) => apiFetch('GET', `/api/db/diagnostics${refresh ? '?refresh=1' : ''}`),
    getDbSuggest:     () => apiFetch('GET', '/api/db/suggest'),
    dbMaintain:       (body) => apiFetch('POST', '/api/db/maintain', body),
    getDbWatch:       () => apiFetch('GET', '/api/db/watch'),
    setDbWatch:       (body) => apiFetch('POST', '/api/db/watch', body),
    applyDbTune:      (body) => apiFetch('POST', '/api/db/tune', body),
    setDbSlowlog:     (action, seconds) => apiFetch('POST', '/api/db/slowlog',
        action === 'on' ? { action, seconds } : { action }),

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

    // Cache
    getCacheLevel: ()      => apiFetch('GET',  '/api/cache/level'),
    setCacheLevel: (level, opts = {}) => apiFetch('POST', '/api/cache/level', { level, ...opts }),
    flushCache:    (warm = false) => apiFetch('POST', '/api/cache/flush', { warm }),
    getCacheAdvanced: () => apiFetch('GET', '/api/cache/advanced'),
    setBrotli:        (enabled) => apiFetch('POST', '/api/cache/brotli', { enabled }),
    setApcu:          () => apiFetch('POST', '/api/cache/apcu'),
    // برق (Barq): كاش الصفحات بالوسوم — حالة المحرك + مفتاح لكل دومين + مفتاح الطوارئ
    getBarq:          () => apiFetch('GET',  '/api/cache/barq'),
    setBarqHost:      (domain, enabled) => apiFetch('POST', '/api/cache/barq/host', { domain, enabled }),
    installBarq:      (opts = {}) => apiFetch('POST', '/api/cache/barq/install', opts),
    setBarqKillSwitch:(enabled) => apiFetch('POST', '/api/cache/barq/kill-switch', { enabled }),
    barqAddon:        (action) => apiFetch('POST', '/api/cache/barq/addon', { action, async: true }),
    getJobs:          () => apiFetch('GET', '/api/jobs'),
    getJob:           (id, offset = 0) => apiFetch('GET', `/api/jobs/${encodeURIComponent(id)}?offset=${encodeURIComponent(offset)}`),

    // Security
    getDisableFunctions:     ()      => apiFetch('GET',  '/api/security/disable-functions'),
    applyDisableFunctions:   (level) => apiFetch('POST', '/api/security/disable-functions', { level }),
    getModsecStatus:         ()      => apiFetch('GET',  '/api/security/modsecurity'),
    // mode: 'on' | 'learning' | 'off'
    setModsecStatus:         (mode)  => apiFetch('POST', '/api/security/modsecurity', { mode }),
    // فحص الأمان: قراءة فقط (كاش 15 دقيقة). لا يُجري فحص التمويه أبداً — آخر نتيجة تمويه
    // تأتي من الكاش داخل نفس الرد (cloaking_last)، بلا أي طلب HTTP عند تحميل الصفحة.
    getSecurityScan:         (refresh = false) => apiFetch('GET', `/api/security/scan${refresh ? '?refresh=1' : ''}`),
    // فحص التمويه الحيّ — إجراء صريح من زر «فحص التمويه الآن» فقط
    runCloakingScan:         (domain) => apiFetch('POST', '/api/security/cloaking', domain ? { domain } : {}),
    // «الحماية الأساسية»: تقرير لا يكتب شيئاً، ثم تطبيق بنفس نمط تأكيد الخطر في ضبط PHP/قواعد البيانات
    getSecurityBaseline:     (level, items) => apiFetch('GET', '/api/security/baseline'
        + (level ? `?level=${encodeURIComponent(level)}` : '')
        + (items && items.length ? `${level ? '&' : '?'}items=${encodeURIComponent(items.join(','))}` : '')),
    applySecurityBaseline:   (body) => apiFetch('POST', '/api/security/baseline', body),

    // Monitor
    getLiveMetrics:  ()             => apiFetch('GET', '/api/monitor/live'),
    getHistory:      (range = '24h')=> apiFetch('GET', `/api/monitor/history?range=${range}`),
    getChangeLog:    ()             => apiFetch('GET', '/api/monitor/changelog'),

    // Tuning
    getRecommendations:  () => apiFetch('GET',  '/api/tuning/recommendations'),
    applyRecommendation: (id) => apiFetch('POST', `/api/tuning/apply/${id}`),
    dismissRecommendation: (id) => apiFetch('POST', `/api/tuning/dismiss/${id}`),
    rollback:            (id) => apiFetch('POST', `/api/rollback/${id}`),
    getElasticFpmStatus: () => apiFetch('GET', '/api/tuning/elastic-fpm'),
    setElasticFpm:       (enabled) => apiFetch('POST', '/api/tuning/elastic-fpm', { enabled }),

    // Bot Protection
    getBotProtection:      ()           => apiFetch('GET',  '/api/security/bot-protection'),
    toggleBotCategory:     (category, enabled) => apiFetch('POST', '/api/security/bot-protection', { category, enabled }),
    bulkBotProtection:     (categories) => apiFetch('POST', '/api/security/bot-protection/bulk', { categories }),

    // Generic request (for views that need flexibility)
    request: (method, endpoint, body) => apiFetch(method, endpoint, body),
};

// ── Live Console Drawer & Async Job Streamer ──────────────────────────────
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

/**
 * تشغيل عملية طويلة في الخلفية وبث مخرجاتها لحظيًا داخل نافذة السجل التفاعلية (+ outputEl الاختياري).
 * يدعم التراجع التلقائي للرد المتزامن إذا لم يُرجع الخادم {async: true, job: {id}}.
 */
export async function runLiveJob({ title, outputEl = null, fallbackText = t('تم التنفيذ بنجاح'), pollMs = 700, maxPollErrors = 12, start: optStart } = {}, startFn = null) {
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
