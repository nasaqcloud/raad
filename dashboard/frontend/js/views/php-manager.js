/**
 * php-manager.js — تبويب PHP:
 *   1) «🔬 تشخيص PHP» في الأعلى: أين تذهب موارد السيرفر لكل دومين (قراءة فقط، بلا تحديث دوري —
 *      كل تحميل يأخذ عيّنة معالج مدتها ثانية) + توصيات + تفعيل/إيقاف سجل البطء لدومين.
 *   2) بروفايلات PHP (light / medium / high) كما كانت.
 */
import { API } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t, RAAD_LOCALE } from '../i18n.js';
import { icon } from '../icons.js';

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

export function initPhp(container) {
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
