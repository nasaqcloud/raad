/**
 * db-manager.js — تبويب «قواعد البيانات»:
 *   «🗄️ تشخيص قواعد البيانات» — ما الذي يستهلكه MariaDB/MySQL فعلاً، وأي إعداد يستحق التغيير
 *   ولماذا (بالرقم المقيس). قراءة فقط عدا نموذج الضبط وزر سجل البطء. بلا تحديث دوري.
 *
 * الفكرة المركزية: لا رقم هنا مشتق من نسبة مئوية من حجم الذاكرة. القيم المقترحة تأتي من
 * محرك التوصيات في الخادم (DbRecommendations) ومعها القياس الذي بُنيت عليه — بما في ذلك
 * التوصية بعدم تغيير شيء حين يكون كل شيء على ما يرام.
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t, RAAD_LOCALE } from '../i18n.js';

const DD_SEV = {
    critical: { cls: 'critical', label: t('حرج') },
    warning:  { cls: 'warning',  label: t('تحذير') },
    info:     { cls: 'info',     label: t('اقتراح') },
    ok:       { cls: 'ok',       label: t('سليم') },
};
const DD_SRC = {
    default: { cls: 'def',  label: t('افتراضي'), title: t('قيمة الخادم الافتراضية — لا ملف يضبطها') },
    file:    { cls: 'file', label: 'my.cnf',  title: t('مضبوط في ملف إعداد خارج Raad') },
    raad:    { cls: 'raad', label: t('رعد'),     title: t('مضبوط في /etc/my.cnf.d/zz-raad-mysql.cnf') },
};
const DD_EVIDENCE = {
    hit_rate: t('نسبة الإصابة %'), read_requests: t('طلبات القراءة'), disk_reads: t('قراءات القرص'),
    reads_per_hour: t('قراءات/ساعة'), size: t('الحجم'), size_h: t('الحجم'), used_bytes: t('المستخدم'),
    used_h: t('المستخدم'), used_pct: t('المستخدم %'), full: t('ممتلئ'), budget_free_mb: t('المتبقي MB'),
    suggested: t('المقترح'), suggested_h: t('المقترح'), limited_by: t('المُقيِّد'), cap: t('السقف'),
    key_buffer_size: 'key_buffer_size', key_buffer_size_h: 'key_buffer_size',
    requests_per_hour: t('طلبات/ساعة'), blocks_used: t('كتل مستخدمة'), blocks_total: t('كل الكتل'),
    myisam_mb: t('بيانات MyISAM MB'), freed_mb: t('يُحرَّر MB'),
    slow_query_log: t('سجل البطء'), long_query_time: 'long_query_time', slow_queries: t('استعلامات بطيئة'),
    suggested_seconds: t('الثواني المقترحة'),
    max_connections: 'max_connections', peak_used: t('الذروة الفعلية'), peak_pct: t('الذروة %'),
    per_conn_mb: t('ذاكرة الاتصال MB'), worst_case_now_mb: t('أسوأ حالة الآن MB'), worst_case_new_mb: t('أسوأ حالة بعد MB'),
    created_tmp_tables: t('جداول مؤقتة'), created_tmp_disk_tables: t('منها على القرص'), disk_pct: t('نسبة القرص %'),
    tmp_table_size: 'tmp_table_size', tmp_table_size_h: 'tmp_table_size', max_heap_table_size: 'max_heap_table_size',
    effective: t('الفعّال'), may_not_help: t('قد لا يساعد'),
    database: t('القاعدة'), table: t('الجدول'), prefix: t('البادئة'), autoload_rows: t('صفوف autoload'),
    autoload_bytes: t('بايت autoload'), autoload_kb: t('حجم autoload KB'), threshold_kb: t('الحد KB'), threshold_rows: t('الحد صفوف'),
    query_cache_type: 'query_cache_type', query_cache_size: 'query_cache_size', query_cache_size_h: 'query_cache_size',
    fork: t('الخادم'), version: t('الإصدار'),
    current: t('الحالي'), alternative: t('البديل'), writes_per_s: t('كتابات/ثانية'), writes: t('كل الكتابات'), risk: t('الخطر'),
    innodb_log_file_size: 'innodb_log_file_size', innodb_log_file_size_h: 'innodb_log_file_size',
    written_per_hour: t('كتابة/ساعة'), written_per_hour_h: t('كتابة/ساعة'), recycles_per_hour: t('دورات/ساعة'),
    table_open_cache: 'table_open_cache', misses: t('إخفاقات'), hits: t('إصابات'), miss_pct: t('نسبة الإخفاق %'),
    misses_per_hour: t('إخفاقات/ساعة'), opened_tables: t('جداول فُتحت'), open_files_limit: 'open_files_limit',
};
Object.assign(DD_EVIDENCE, {
    eol: t('نهاية الدعم'), cycle: t('الإصدار'), days_left: t('أيام متبقية'), count: t('العدد'), listed: t('المعروض'),
    users: t('الحسابات'), aborted: t('اتصالات فاشلة'), aborted_pct: t('فاشلة %'), total: t('الإجمالي'),
    threads_created: t('خيوط أُنشئت'), connections: t('الاتصالات'), cache_hit_pct: t('إعادة الاستعمال %'),
    thread_cache_size: 'thread_cache_size', select_full_join: t('ربط بلا فهرس'), per_hour: t('في الساعة'),
    sort_merge_passes: t('مرور دمج'), sort_merge_pct: t('نسبة الفرز على القرص %'), sorts: t('عمليات الفرز'),
    table_locks_waited: t('انتظار أقفال'), waited_pct: t('انتظار %'), immediate: t('أقفال فورية'),
    log_bin: 'log_bin', expire_logs_days: 'expire_logs_days', binlog_expire_logs_seconds: 'binlog_expire_logs_seconds',
    suggested_line: t('السطر المقترح'), innodb_file_per_table: 'innodb_file_per_table', tables: t('الجداول'),
    reclaimable_bytes: t('قابل للاسترداد'), reclaimable_h: t('قابل للاسترداد'), truncated: t('القائمة مقتطعة'),
    max_pct: t('الأعلى %'), recent_errors: t('أخطاء حديثة'), recent_warnings: t('تحذيرات حديثة'), file: t('الملف'),
    user: t('الحساب'), line: t('السطر'), rows: t('الصفوف'), mb: 'MB', free_mb: t('فارغ MB'), free_pct: t('فارغ %'),
    engine: t('المحرك'), column: t('العمود'), type: t('النوع'), next: t('القيمة التالية'), max: t('الحد الأقصى'), pct: t('المستهلك %'),
});
const DD_EVIDENCE_HIDE = new Set(['top_options', 'reclaimable_bytes', 'bytes', 'free_bytes']);
const DD_CAT = {
    performance: t('الأداء'),
    security:    t('الأمان'),
    resilience:  t('المتانة'),
};
const DD_FIX = {
    optimize: {
        title(db, tb) { return t('OPTIMIZE للجدول {0}', `${db}.${tb}`); },
        body:  t('سيُعاد بناء الجدول لاسترداد المساحة الفارغة داخله. يحتاج مساحة حرة بحجم الجدول، وعلى الجداول الكبيرة قد يبطئ الموقع دقائق — الأفضل خارج وقت الذروة. لا تتغير أي بيانات. متابعة؟'),
        btn:   t('OPTIMIZE'),
    },
    convert: {
        title(db, tb) { return t('تحويل {0} إلى InnoDB', `${db}.${tb}`); },
        body:  t('سنأخذ أولاً نسخة SQL كاملة من الجدول (mysqldump) إلى /opt/raad/snapshots/db، ثم ALTER TABLE … ENGINE=InnoDB، ثم نتحقق أن عدد الصفوف لم يتغير. الكتابة على الجدول متوقفة أثناء التحويل. أمر الاستعادة يُطبع في السجل. متابعة؟'),
        btn:   t('حوّل إلى InnoDB'),
    },
    remove_anonymous: {
        title() { return t('حذف مستخدمي MySQL المجهولين'); },
        body:  t('سيُحذف كل حساب باسم فارغ. تعريفاتها وصلاحياتها تُحفظ أولاً في /opt/raad/snapshots/db لإعادتها إن احتجت. لا يستعملها cPanel ولا ووردبريس. متابعة؟'),
    },
    drop_test_db: {
        title() { return t('حذف قاعدة test الفارغة'); },
        body:  t('ستُحذف قاعدة test (فارغة — لا جداول فيها) وصلاحيات test% الافتراضية التي تسمح لأي مستخدم بإنشاء قواعد test_*. متابعة؟'),
    },
};
let ddCatFilter = 'all';

let ddData = null;
let ddSuggest = null;
let ddValues = {};      // المفتاح → القيمة في النموذج
let ddLoading = false;
let ddBusy = false;
let ddGen = 0;

export function initDb(container) {
    ddData = null;
    ddSuggest = null;
    ddValues = {};
    ddLoading = false;
    ddBusy = false;
    ddCatFilter = 'all';
    const gen = ++ddGen;

    container.innerHTML = buildHTML();

    const onClick = (e) => onDbClick(e);
    const onChange = (e) => {
        if (e.target.matches('.dd-in')) {
            ddValues[e.target.dataset.key] = e.target.value;
            renderTuneState();
        }
    };
    container.addEventListener('click', onClick);
    container.addEventListener('change', onChange);
    container.addEventListener('viewleave', () => {
        ddGen++;
        container.removeEventListener('click', onClick);
        container.removeEventListener('change', onChange);
    }, { once: true });

    load(false, gen);
}

function buildHTML() {
    return `
    <div class="card dd-card" id="dd-card">
        <div class="card-header dd-header">
            <div class="card-title">${t('تشخيص قواعد البيانات — ما الذي يستهلكه MariaDB فعلاً؟')}</div>
            <div class="dd-head-right">
                <span class="dd-meta" id="dd-meta">${t('جارٍ القياس…')}</span>
                <button type="button" class="btn btn-ghost btn-sm" id="dd-refresh" disabled>${t('تحديث')}</button>
            </div>
        </div>
        <p class="dd-lead">${t('لا قيمة هنا محسوبة كنسبة من حجم الذاكرة. نقيس أولاً: نسبة إصابة الـ buffer pool، وكم منه مستخدم فعلاً، وكم من key_buffer مهدور، وذروة الاتصالات الحقيقية — ثم نقترح. أحياناً تكون التوصية الصحيحة «لا تغيّر شيئاً»، وهي مذكورة هنا صراحةً.')}</p>
        <div id="dd-score" class="dd-score"></div>
        <div id="dd-summary" class="dd-summary"></div>
        <div id="dd-budget" class="dd-budget"></div>
        <div id="dd-recs" class="dd-recs"></div>
        <div id="dd-tune" class="dd-tune"></div>
        <div id="dd-storage" class="dd-section"></div>
        <div id="dd-wp" class="dd-section"></div>
        <div id="dd-slow" class="dd-section"></div>
        <div class="dd-out-wrap" id="dd-out-wrap" hidden>
            <div class="dd-out-title" id="dd-out-title"></div>
            <pre class="dd-out" id="dd-out" dir="ltr"></pre>
        </div>
        <ul class="dd-notes" id="dd-notes"></ul>
    </div>
    <style>
    .dd-card { margin-bottom:24px; }
    .dd-header { flex-wrap:wrap; gap:10px; }
    .dd-head-right { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
    .dd-meta { font-size:12px; color:var(--text-muted); }
    .dd-lead { font-size:12.5px; color:var(--text-secondary); margin:0 0 14px; line-height:1.7; }
    .dd-muted { color:var(--text-muted); }
    .dd-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .dd-summary { display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; margin-bottom:14px; }
    .dd-box { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:12px 14px; min-width:0; }
    .dd-box-title { font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:8px; }
    .dd-kv { display:flex; justify-content:space-between; gap:10px; font-size:12px; padding:2px 0; }
    .dd-kv span:last-child { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .dd-good { color:var(--success); }
    .dd-warn { color:var(--warning); }
    .dd-bad  { color:var(--danger); }
    .dd-budget { margin-bottom:16px; }
    .dd-bar { display:flex; height:26px; border-radius:8px; overflow:hidden; border:1px solid var(--border); }
    .dd-bar > div { display:flex; align-items:center; justify-content:center; font-size:11px; color:#fff; min-width:0; overflow:hidden; white-space:nowrap; }
    .dd-seg-php { background:#6366f1; } .dd-seg-mysql { background:#0ea5e9; }
    .dd-seg-web { background:#a855f7; } .dd-seg-os { background:#64748b; } .dd-seg-free { background:#16a34a; }
    .dd-bar-legend { display:flex; flex-wrap:wrap; gap:12px; margin-top:8px; font-size:11.5px; color:var(--text-secondary); }
    .dd-bar-legend i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-inline-end:5px; }
    .dd-recs { display:flex; flex-direction:column; gap:10px; margin-bottom:18px; }
    .dd-rec { border:1px solid var(--border); border-inline-start-width:4px; border-radius:10px; padding:11px 13px; background:var(--bg-input); }
    .dd-rec.critical { border-inline-start-color:var(--danger); } .dd-rec.warning { border-inline-start-color:var(--warning); }
    .dd-rec.info { border-inline-start-color:var(--accent); }     .dd-rec.ok { border-inline-start-color:var(--success); }
    .dd-rec-head { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:5px; }
    .dd-rec-title { font-weight:700; font-size:13px; }
    .dd-sev { font-size:10.5px; padding:1px 7px; border-radius:20px; border:1px solid var(--border); }
    .dd-sev.critical { color:var(--danger); } .dd-sev.warning { color:var(--warning); }
    .dd-sev.info { color:var(--accent); }     .dd-sev.ok { color:var(--success); }
    .dd-rec-detail { font-size:12.5px; color:var(--text-secondary); line-height:1.8; }
    .dd-rec-act { display:flex; align-items:center; gap:9px; flex-wrap:wrap; margin-top:9px; }
    .dd-rec-act-hint { font-family:ui-monospace,monospace; font-size:11.5px; color:var(--text-secondary); }
    .dd-ev { display:flex; flex-wrap:wrap; gap:6px; margin-top:7px; }
    .dd-ev span { font-size:11px; background:var(--bg-card); border:1px solid var(--border); border-radius:6px; padding:1px 7px; }
    .dd-score { display:flex; gap:18px; align-items:center; flex-wrap:wrap; background:var(--bg-input); border:1px solid var(--border);
                border-radius:12px; padding:14px 16px; margin-bottom:14px; }
    .dd-ring { --p:0; --c:var(--success); width:96px; height:96px; border-radius:50%; flex:none; display:grid; place-items:center;
               background:conic-gradient(var(--c) calc(var(--p) * 1%), var(--border) 0); }
    .dd-ring > div { width:76px; height:76px; border-radius:50%; background:var(--bg-card); display:flex; flex-direction:column;
                     align-items:center; justify-content:center; }
    .dd-ring b { font-size:26px; line-height:1; font-family:var(--font-mono); }
    .dd-ring small { font-size:11px; color:var(--text-muted); margin-top:3px; }
    .dd-score-main { flex:1; min-width:220px; }
    .dd-score-title { font-weight:700; font-size:14px; margin-bottom:4px; }
    .dd-score-sub { font-size:12px; color:var(--text-secondary); margin-bottom:10px; }
    .dd-cats { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:8px 14px; }
    .dd-cat-row { font-size:12px; }
    .dd-cat-row .dd-kv { padding:0 0 3px; }
    .dd-meter { height:6px; border-radius:4px; background:var(--border); overflow:hidden; }
    .dd-meter > i { display:block; height:100%; }
    .dd-filter { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px; }
    .dd-filter button { font-size:11.5px; padding:3px 11px; border-radius:20px; border:1px solid var(--border); background:var(--bg-input);
                        color:var(--text-secondary); cursor:pointer; }
    .dd-filter button.active { border-color:var(--accent); color:var(--accent); font-weight:700; }
    .dd-cat { font-size:10.5px; padding:1px 7px; border-radius:20px; background:var(--bg-card); border:1px solid var(--border); color:var(--text-muted); }
    .dd-items { margin-top:8px; max-height:300px; overflow:auto; border:1px solid var(--border); border-radius:8px; background:var(--bg-card); }
    .dd-items table.dd-table td.dd-wrap { white-space:normal; font-family:var(--font-mono); direction:ltr; font-size:11px; min-width:320px; }
    .dd-section { margin-top:18px; }
    .dd-sec-title { font-size:13px; font-weight:700; margin-bottom:8px; }
    .dd-table-wrap { overflow-x:auto; }
    table.dd-table { width:100%; border-collapse:collapse; font-size:12px; }
    table.dd-table th, table.dd-table td { padding:6px 9px; border-bottom:1px solid var(--border); text-align:start; white-space:nowrap; }
    table.dd-table th { color:var(--text-secondary); font-weight:600; font-size:11.5px; }
    .dd-badge { font-size:10px; padding:1px 6px; border-radius:20px; border:1px solid var(--border); margin-inline-start:5px; }
    .dd-badge.def { color:var(--text-muted); } .dd-badge.file { color:var(--accent); } .dd-badge.raad { color:var(--success); }
    .dd-badge.pending { color:var(--warning); }
    .dd-badge.dyn { color:var(--success); } .dd-badge.static { color:var(--warning); }
    .dd-in { width:130px; background:var(--bg-input); border:1px solid var(--border); border-radius:6px;
             padding:4px 7px; color:var(--text-primary); font-family:var(--font-mono); direction:ltr; font-size:12px; }
    .dd-in.changed { border-color:var(--success); }
    .dd-reason { font-size:11.5px; color:var(--text-muted); white-space:normal; max-width:420px; }
    .dd-actions { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-top:12px; }
    .dd-risk { font-size:12px; color:var(--warning); line-height:1.7; margin-top:8px; }
    .dd-out-wrap { margin-top:14px; }
    .dd-out { background:var(--code-bg); border:1px solid var(--border); border-radius:8px; padding:10px; font-size:11.5px;
              max-height:280px; overflow:auto; white-space:pre-wrap; }
    .dd-notes { margin-top:14px; padding-inline-start:18px; font-size:11.5px; color:var(--text-muted); line-height:1.8; }
    </style>`;
}

// ══ التحميل ════════════════════════════════════════════════════════════════
async function load(refresh, gen) {
    if (ddLoading) return;
    ddLoading = true;
    setMeta(t('جارٍ القياس…'));
    const btn = document.getElementById('dd-refresh');
    if (btn) btn.disabled = true;
    try {
        const data = await API.getDbDiagnostics(refresh);
        if (gen !== ddGen) return;
        ddData = data;
        ddSuggest = null;
        ddValues = {};
        render();
        if (data?.server?.running) {
            try {
                const s = await API.getDbSuggest();
                if (gen !== ddGen) return;
                ddSuggest = s;
                ddValues = {};
                renderTune();
            } catch (e) {
                if (gen === ddGen) renderTuneError(e?.message || String(e));
            }
        }
    } catch (e) {
        if (gen !== ddGen) return;
        const msg = e?.message || String(e);
        setMeta(t('تعذّر التشخيص: ') + msg);
        const recs = document.getElementById('dd-recs');
        if (recs) recs.innerHTML = `<div class="dd-rec warning"><div class="dd-rec-detail">${escapeHtml(msg)}</div></div>`;
    } finally {
        if (gen === ddGen) {
            ddLoading = false;
            const b = document.getElementById('dd-refresh');
            if (b) b.disabled = false;
        }
    }
}

function setMeta(text) {
    const el = document.getElementById('dd-meta');
    if (el) el.textContent = text;
}

function render() {
    const d = ddData || {};
    const srv = d.server || {};
    const parts = [];
    if (d.generated_at) parts.push(new Date(d.generated_at).toLocaleString(RAAD_LOCALE));
    if (typeof d.duration_ms === 'number') parts.push(`${d.duration_ms} ms`);
    if (d.cached) parts.push(t('من الكاش ({0} ث)', d.cache_age_s));
    if (d.stats?.queries != null) parts.push(t('{0} استعلام', d.stats.queries));
    setMeta(parts.join(' · ') || '—');

    renderScore(d.score, srv);
    renderSummary(srv, d);
    renderBudget(d.budget || {});
    renderRecs(d.recommendations || []);
    renderStorage(d.storage || {});
    renderWp(d.wordpress || {});
    renderSlow(d.slowlog || {});
    renderNotes(d.notes || []);
}

function renderSummary(srv, d) {
    const el = document.getElementById('dd-summary');
    if (!el) return;
    const h = d.health || {};
    const bp = h.buffer_pool || {}, kb = h.key_buffer || {}, cn = h.connections || {},
          tt = h.temp_tables || {}, rt = h.rates || {};
    const conn = srv.connection || {};
    const box = (title, rows) => `<div class="dd-box"><div class="dd-box-title">${escapeHtml(title)}</div>${rows.join('')}</div>`;
    const kv = (k, v, cls = '') => `<div class="dd-kv"><span>${escapeHtml(k)}</span><span class="${cls}">${escapeHtml(v == null ? '—' : String(v))}</span></div>`;
    if (!srv.running) {
        el.innerHTML = box(t('الخادم'), [
            kv(t('الحالة'), t('غير متاح'), 'dd-bad'),
            kv(t('سبب'), conn.error || t('تعذّر الاتصال')),
        ]);
        return;
    }
    const hitCls = bp.hit_rate == null ? '' : (bp.hit_rate >= 99.9 ? 'dd-good' : (bp.hit_rate >= 99 ? 'dd-warn' : 'dd-bad'));
    const tmpCls = tt.disk_pct == null ? '' : (tt.disk_pct >= 25 ? 'dd-bad' : 'dd-good');
    el.innerHTML = [
        box(t('الخادم'), [
            kv(t('الإصدار'), `${srv.fork_label || ''} ${srv.version || ''}`.trim()),
            kv(t('مدة التشغيل'), rt.uptime_days != null ? t('{0} يوم', rt.uptime_days) : '—'),
            kv(t('الخدمة'), srv.service),
            kv(t('طريقة الاتصال'), conn.method),
        ]),
        box('InnoDB buffer pool', [
            kv(t('الحجم'), bp.size_h),
            kv(t('نسبة الإصابة'), bp.hit_rate == null ? '—' : `${bp.hit_rate}%`, hitCls),
            kv(t('المستخدم فعلاً'), bp.used_pct == null ? '—' : `${bp.used_pct}%`),
            kv(t('قراءات القرص'), bp.disk_reads == null ? '—' : bp.disk_reads.toLocaleString('en-US')),
        ]),
        box('key buffer (MyISAM)', [
            kv(t('الحجم'), kb.size_h),
            kv(t('كتل مستخدمة'), kb.blocks_used == null ? '—' : `${kb.blocks_used} / ${kb.blocks_total ?? '—'}`),
            kv(t('طلبات المفاتيح'), kb.read_requests),
            kv(t('طلبات/ساعة'), kb.requests_per_hour),
        ]),
        box(t('الاتصالات'), [
            kv('max_connections', cn.max_connections),
            kv(t('الذروة الفعلية'), cn.peak_used == null ? '—' : `${cn.peak_used} (${cn.peak_pct ?? '—'}%)`),
            kv(t('ذاكرة الاتصال'), cn.per_conn_mb == null ? '—' : `${cn.per_conn_mb} MB`),
            kv(t('أسوأ حالة'), cn.worst_case_mb == null ? '—' : `${cn.worst_case_mb} MB`),
        ]),
        box(t('الجداول المؤقتة والمعدّلات'), [
            kv(t('على القرص'), tt.disk_pct == null ? '—' : `${tt.disk_pct}%`, tmpCls),
            kv(t('استعلامات/ثانية'), rt.queries_per_s),
            kv(t('اتصالات/ثانية'), rt.connections_per_s),
            kv(t('استعلامات بطيئة'), rt.slow_queries),
        ]),
    ].join('');
}

function renderBudget(b) {
    const el = document.getElementById('dd-budget');
    if (!el) return;
    const total = Number(b.mem_total_mb) || 0;
    if (!total) { el.innerHTML = ''; return; }
    const web = (Number(b.apache_rss_mb) || 0) + (Number(b.nginx_rss_mb) || 0);
    const segs = [
        ['dd-seg-php', 'PHP-FPM', Number(b.php_worst_mb) || 0],
        ['dd-seg-mysql', 'MariaDB', Number(b.mysql_total_mb) || 0],
        ['dd-seg-web', 'Apache/nginx', web],
        ['dd-seg-os', t('النظام'), Number(b.os_reserve_mb) || 0],
        ['dd-seg-free', t('متبقٍّ'), Math.max(0, Number(b.free_mb) || 0)],
    ];
    const sum = segs.reduce((a, s) => a + s[2], 0) || 1;
    const bar = segs.map(([cls, , mb]) =>
        `<div class="${cls}" style="width:${(mb / sum * 100).toFixed(2)}%" title="${mb} MB"></div>`).join('');
    const legend = segs.map(([cls, label, mb]) =>
        `<span><i class="${cls}"></i>${escapeHtml(label)}: ${Math.round(mb)} MB</span>`).join('');
    const over = (Number(b.free_mb) || 0) < 0;
    el.innerHTML = `
        <div class="dd-sec-title">${t('ميزانية الذاكرة عبر السيرفر كله — ما تبقّى فعلاً')}</div>
        <div class="dd-bar">${bar}</div>
        <div class="dd-bar-legend">${legend}
            <span class="${over ? 'dd-bad' : 'dd-muted'}">${t('الإجمالي {0} MB · ملتزَم {1} MB ({2}%)', Math.round(total), Math.round(Number(b.committed_mb) || 0), b.used_pct ?? '—')}</span>
        </div>
        <div class="dd-lead" style="margin:8px 0 0">${escapeHtml(b.note || '')}
            ${b.php_source ? t('· مصدر رقم PHP: {0}', escapeHtml(String(b.php_source))) : ''}</div>`;
}

let ddRecSuggest = {};
let ddRecsAll = [];

function scoreColor(n) {
    return n >= 90 ? 'var(--success)' : (n >= 60 ? 'var(--warning)' : 'var(--danger)');
}

function renderScore(sc, srv) {
    const el = document.getElementById('dd-score');
    if (!el) return;
    if (!sc || sc.score == null || !srv?.running) { el.hidden = true; el.innerHTML = ''; return; }
    el.hidden = false;
    const c = sc.counts || {};
    const cats = Object.entries(DD_CAT).map(([k, label]) => {
        const x = (sc.categories || {})[k] || { score: 100, issues: 0 };
        return `<div class="dd-cat-row">
            <div class="dd-kv"><span>${escapeHtml(label)}</span><span>${x.score}/100</span></div>
            <div class="dd-meter"><i style="width:${x.score}%;background:${scoreColor(x.score)}"></i></div>
        </div>`;
    }).join('');
    el.innerHTML = `
        <div class="dd-ring" style="--p:${sc.score};--c:${scoreColor(sc.score)}"><div><b>${sc.score}</b><small>${t('الدرجة {0}', escapeHtml(sc.grade || ''))}</small></div></div>
        <div class="dd-score-main">
            <div class="dd-score-title">${t('صحة قاعدة البيانات')}</div>
            <div class="dd-score-sub">${t('{0} حرج · {1} تحذير · {2} اقتراح · {3} سليم — كل إصلاح أدناه يرفع الدرجة', c.critical || 0, c.warning || 0, c.info || 0, c.ok || 0)}</div>
            <div class="dd-cats">${cats}</div>
        </div>`;
}

function itemsTable(items) {
    if (!Array.isArray(items) || !items.length) return '';
    const cols = [];
    items.forEach((it) => Object.keys(it).forEach((k) => {
        if (k !== 'action' && !DD_EVIDENCE_HIDE.has(k) && !cols.includes(k)) cols.push(k);
    }));
    const hasAct = items.some((it) => it.action);
    const head = cols.map((k) => `<th>${escapeHtml(DD_EVIDENCE[k] || k)}</th>`).join('') + (hasAct ? '<th></th>' : '');
    const body = items.map((it) => {
        const tds = cols.map((k) => k === 'line'
            ? `<td class="dd-wrap">${escapeHtml(fmt(it[k] ?? ''))}</td>`
            : `<td class="${['database', 'table', 'user', 'column', 'type'].includes(k) ? 'dd-mono' : ''}">${escapeHtml(it[k] == null ? '—' : fmt(it[k]))}</td>`).join('');
        const a = it.action;
        const btn = a ? `<td><button type="button" class="btn btn-ghost btn-sm dd-fix" data-action="${escapeHtml(a.action)}"
                data-db="${escapeHtml(a.database || '')}" data-table="${escapeHtml(a.table || '')}">${escapeHtml(DD_FIX[a.action]?.btn || a.action)}</button></td>` : (hasAct ? '<td></td>' : '');
        return `<tr>${tds}${btn}</tr>`;
    }).join('');
    return `<div class="dd-items"><table class="dd-table"><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></div>`;
}

function renderRecs(recs) {
    ddRecsAll = recs;
    ddRecSuggest = {};
    recs.forEach((r) => {
        if (r.id && r.suggest && typeof r.suggest === 'object' && !Array.isArray(r.suggest)
            && Object.keys(r.suggest).length) {
            ddRecSuggest[r.id] = { title: r.title || r.id, settings: r.suggest };
        }
    });
    drawRecs();
}

function drawRecs() {
    const el = document.getElementById('dd-recs');
    if (!el) return;
    const recs = ddRecsAll;
    if (!recs.length) {
        el.innerHTML = `<div class="dd-muted" style="font-size:12.5px">${t('لا توصيات — لا قياس يبرّر أي تغيير.')}</div>`;
        return;
    }
    const n = (cat) => recs.filter((r) => (cat === 'all' || r.category === cat) && r.severity !== 'ok').length;
    const filter = `<div class="dd-filter">${[['all', t('الكل')], ...Object.entries(DD_CAT)].map(([k, label]) =>
        `<button type="button" class="dd-cat-btn ${ddCatFilter === k ? 'active' : ''}" data-cat="${k}">${escapeHtml(label)} (${n(k)})</button>`).join('')}</div>`;
    const shown = recs.filter((r) => ddCatFilter === 'all' || r.category === ddCatFilter);
    el.innerHTML = filter + shown.map((r) => {
        const sev = DD_SEV[r.severity] || DD_SEV.info;
        const ev = Object.entries(r.evidence || {})
            .filter(([k, v]) => !DD_EVIDENCE_HIDE.has(k) && v !== null && v !== undefined && v !== '')
            .map(([k, v]) => `<span>${escapeHtml(DD_EVIDENCE[k] || k)}: ${escapeHtml(fmt(v))}</span>`).join('');
        // زر تطبيق مباشر على التوصية نفسها: ما تقترحه القاعدة هو ما يُرسَل بالضبط، لا قيمة أخرى
        const sug = (r.suggest && typeof r.suggest === 'object' && !Array.isArray(r.suggest)) ? r.suggest : {};
        const keys = Object.keys(sug);
        const fixes = (r.actions || []).map((a) =>
            `<button type="button" class="btn btn-primary btn-sm dd-fix" data-action="${escapeHtml(a.action)}">${escapeHtml(a.label || a.action)}</button>`).join('');
        const act = keys.length || fixes
            ? `<div class="dd-rec-act">
                   ${keys.length ? `<button type="button" class="btn btn-primary btn-sm dd-rec-apply" data-rec="${escapeHtml(r.id || '')}">${t('تطبيق هذه التوصية')}</button>
                   <span class="dd-rec-act-hint">${escapeHtml(keys.map((k) => `${k} = ${fmt(sug[k])}`).join(' · '))}</span>` : ''}
                   ${fixes}
               </div>`
            : '';
        return `<div class="dd-rec ${sev.cls}">
            <div class="dd-rec-head">
                <span class="dd-sev ${sev.cls}">${escapeHtml(sev.label)}</span>
                <span class="dd-rec-title">${escapeHtml(r.title || '')}</span>
                ${r.category ? `<span class="dd-cat">${escapeHtml(DD_CAT[r.category] || r.category)}</span>` : ''}
                ${r.verdict === 'no_change' ? `<span class="dd-badge">${t('لا تغيير مطلوب')}</span>` : ''}
            </div>
            <div class="dd-rec-detail">${escapeHtml(r.detail || '')}</div>
            ${ev ? `<div class="dd-ev">${ev}</div>` : ''}
            ${itemsTable(r.items)}
            ${act}
        </div>`;
    }).join('');
}

/** إصلاح بضغطة: تأكيد صريح ثم مهمة خلفية بسجل حي، ثم إعادة الفحص. */
async function runFix(action, db, table, gen) {
    if (ddBusy) return;
    const f = DD_FIX[action];
    if (!f) return;
    const title = f.title(db, table);
    const ok = await showConfirm(title, f.body);
    if (!ok) return;
    ddBusy = true;
    try {
        const body = { action, async: true };
        if (db) { body.database = db; body.table = table; }
        await runLiveJob({ title, start: () => API.dbMaintain(body) });
        if (gen !== ddGen) return;
        showToast(t('اكتمل: {0}', title), 'success');
    } catch (e) {
        if (gen !== ddGen) return;
        showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        ddBusy = false;
        if (gen === ddGen) await load(true, gen);
    }
}

/** تطبيق توصية واحدة بالضبط كما اقترحها محرك القواعد. */
async function applyRec(id, gen) {
    if (ddBusy) return;
    const rec = ddRecSuggest[id];
    if (!rec) { showToast(t('لا إعداد قابل للتطبيق في هذه التوصية'), 'info'); return; }
    const lines = Object.entries(rec.settings).map(([k, v]) => `${k} = ${fmt(v)}`).join('\n');
    const restart = !!document.getElementById('dd-restart')?.checked;
    const ok = await showConfirm(t('تطبيق: {0}', rec.title),
        t('سيُكتب ما يلي في /etc/my.cnf.d/zz-raad-mysql.cnf:\n{0}\n\n', lines)
        + (restart ? t('وسيُعاد تشغيل MariaDB بعد التحقق من الإعداد.')
                   : t('ما يمكن تغييره أثناء التشغيل يُطبَّق فوراً؛ وما يحتاج إعادة تشغيل يُكتب ويُعلَن، ولن يُعاد تشغيل MariaDB.')));
    if (!ok) return;
    await postTune({ settings: rec.settings, restart }, gen);
}

function fmt(v) {
    if (typeof v === 'boolean') return v ? t('نعم') : t('لا');
    if (Array.isArray(v)) return v.map(fmt).join(t('، '));
    if (v && typeof v === 'object') return Object.entries(v).map(([k, x]) => `${k}=${fmt(x)}`).join(' ');
    if (typeof v === 'number' && Math.abs(v) >= 10000) return v.toLocaleString('en-US');
    return String(v);
}

// ══ نموذج الضبط ════════════════════════════════════════════════════════════
function renderTuneError(msg) {
    const el = document.getElementById('dd-tune');
    if (el) el.innerHTML = `<div class="dd-muted" style="font-size:12.5px">${t('تعذّر جلب القيم المقترحة: {0}', escapeHtml(msg))}</div>`;
}

function renderTune() {
    const el = document.getElementById('dd-tune');
    if (!el || !ddSuggest) return;
    const cur = ddSuggest.current || {};
    const sug = ddSuggest.suggested || {};
    const rows = Object.keys(sug).map((k) => {
        const c = cur[k] || {};
        const s = sug[k] || {};
        const src = DD_SRC[c.source] || DD_SRC.default;
        const val = ddValues[k] !== undefined ? ddValues[k] : (s.value == null ? '' : String(s.value));
        const changed = c.value == null || String(val) !== String(c.value);
        return `<tr>
            <td class="dd-mono">${escapeHtml(k)}
                <span class="dd-badge ${c.dynamic ? 'dyn' : 'static'}" title="${c.dynamic ? t('يُطبَّق فوراً بلا إعادة تشغيل') : t('يتطلب إعادة تشغيل MariaDB')}">${c.dynamic ? t('حيّ') : t('يلزم إعادة تشغيل')}</span></td>
            <td class="dd-mono">${escapeHtml(c.value == null ? '—' : String(c.value))}
                <span class="dd-badge ${src.cls}" title="${escapeHtml(src.title)}">${escapeHtml(src.label)}</span>
                ${c.pending ? `<span class="dd-badge pending" title="${t('قيمة الملف تختلف عن القيمة الحيّة — إعادة تشغيل معلّقة')}">${t('معلّق')}</span>` : ''}</td>
            <td><input type="text" class="dd-in ${changed ? 'changed' : ''}" data-key="${escapeHtml(k)}" value="${escapeHtml(val)}" dir="ltr"></td>
            <td class="dd-reason">${escapeHtml(s.reason || '')}</td>
        </tr>`;
    }).join('');
    const risk = ddSuggest.risk || {};
    el.innerHTML = `
        <div class="dd-section">
            <div class="dd-sec-title">${t('ضبط MariaDB — كل إعداد على حدة، مع سببه')}</div>
            <div class="dd-table-wrap"><table class="dd-table">
                <thead><tr><th>${t('الإعداد')}</th><th>${t('الحالي')}</th><th>${t('المقترح')}</th><th>${t('لماذا')}</th></tr></thead>
                <tbody>${rows}</tbody>
            </table></div>
            <div class="dd-actions">
                <button type="button" class="btn btn-primary btn-sm" id="dd-apply">${t('تطبيق المتغيّر فقط')}</button>
                <button type="button" class="btn btn-ghost btn-sm" id="dd-reset">${t('إزالة ضبط رعد')}</button>
                <label style="font-size:12px;display:flex;align-items:center;gap:6px">
                    <input type="checkbox" id="dd-restart"> ${t('إعادة تشغيل MariaDB بعد التطبيق (لسريان الإعدادات الثابتة)')}
                </label>
                <span class="dd-muted" id="dd-tune-state" style="font-size:11.5px"></span>
            </div>
            ${risk.messages?.length ? `<div class="dd-risk">${risk.messages.map((m) => escapeHtml(m)).join('<br>')}</div>` : ''}
        </div>`;
    renderTuneState();
}

function renderTuneState() {
    const el = document.getElementById('dd-tune-state');
    if (!el || !ddSuggest) return;
    const changes = collectChanges();
    const keys = Object.keys(changes);
    if (!keys.length) { el.textContent = t('لا تغييرات'); return; }
    const limits = ddSuggest.limits || {};
    const stat = keys.filter((k) => limits[k] && limits[k].dynamic === false);
    el.textContent = t('{0} تغيير', keys.length) + (stat.length ? t(' · {0} منها يتطلب إعادة تشغيل', stat.length) : t(' · كلها تُطبَّق بلا إعادة تشغيل'));
    document.querySelectorAll('.dd-in').forEach((i) => {
        const c = (ddSuggest.current || {})[i.dataset.key] || {};
        i.classList.toggle('changed', c.value == null || String(i.value) !== String(c.value));
    });
}

function collectChanges() {
    const out = {};
    const cur = (ddSuggest && ddSuggest.current) || {};
    document.querySelectorAll('.dd-in').forEach((i) => {
        const k = i.dataset.key;
        const v = i.value.trim();
        if (v === '') return;
        const c = cur[k] || {};
        if (c.value != null && String(v) === String(c.value)) return;
        out[k] = v;
    });
    return out;
}

// ══ التخزين / ووردبريس / سجل البطء ═════════════════════════════════════════
function renderStorage(s) {
    const el = document.getElementById('dd-storage');
    if (!el) return;
    if (s.skipped) {
        el.innerHTML = `<div class="dd-sec-title">${t('التخزين')}</div>
            <div class="dd-muted" style="font-size:12.5px">${t('عدد الجداول ({0}) تجاوز الحدّ — تُخطّى استعلامات الحجم.', escapeHtml(String(s.table_count ?? t('؟'))))}</div>`;
        return;
    }
    const eng = (s.engines || []).map((e) =>
        `<span class="dd-badge">${t('{0}: {1} جدول · {2} MB', escapeHtml(e.engine), escapeHtml(String(e.tables)), escapeHtml(String(e.mb)))}</span>`).join(' ');
    const rows = (s.top_tables || []).map((t) => `<tr>
        <td>${escapeHtml(t.database)}</td><td class="dd-mono">${escapeHtml(t.table)}</td>
        <td>${escapeHtml(t.engine)}</td><td>${escapeHtml(Number(t.rows).toLocaleString('en-US'))}</td>
        <td>${escapeHtml(String(t.mb))} MB</td></tr>`).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('التخزين — أكبر {0} جدولاً', escapeHtml(String((s.top_tables || []).length)))}</div>
        <div style="margin-bottom:8px">${eng}</div>
        <div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('القاعدة')}</th><th>${t('الجدول')}</th><th>${t('المحرّك')}</th><th>${t('الصفوف')}</th><th>${t('الحجم')}</th></tr></thead>
            <tbody>${rows || `<tr><td colspan="5" class="dd-muted">${t('لا جداول')}</td></tr>`}</tbody>
        </table></div>`;
}

function renderWp(w) {
    const el = document.getElementById('dd-wp');
    if (!el) return;
    const rows = (w.sites || []).map((s) => {
        const top = (s.top_options || []).slice(0, 3)
            .map((o) => `${o.option} (${o.kb} KB)`).join(t('، '));
        const heavy = s.autoload_bytes >= 204800 || s.autoload_rows >= 300;
        return `<tr>
            <td>${escapeHtml(s.database)}</td>
            <td class="dd-mono">${escapeHtml(s.table)}</td>
            <td class="dd-mono">${escapeHtml(s.prefix || '')}</td>
            <td>${escapeHtml(String(s.autoload_rows))}</td>
            <td class="${heavy ? 'dd-bad' : 'dd-good'}">${escapeHtml(String(s.autoload_kb))} KB</td>
            <td class="dd-reason">${escapeHtml(top)}</td></tr>`;
    }).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('ووردبريس — ما يُقرأ في كل طلب (autoload)')}</div>
        <div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('القاعدة')}</th><th>${t('جدول options')}</th><th>${t('البادئة')}</th><th>${t('صفوف autoload')}</th><th>${t('الحجم')}</th><th>${t('الأثقل')}</th></tr></thead>
            <tbody>${rows || `<tr><td colspan="6" class="dd-muted">${t('لا جداول options')}</td></tr>`}</tbody>
        </table></div>`;
}

function renderSlow(sl) {
    const el = document.getElementById('dd-slow');
    if (!el) return;
    const p = sl.parsed;
    const rows = (p?.by_time || []).map((q) => `<tr>
        <td>${escapeHtml(String(q.count))}</td>
        <td>${t('{0} ث', escapeHtml(String(q.total_time_s)))}</td>
        <td>${t('{0} ث', escapeHtml(String(q.avg_time_s)))}</td>
        <td>${escapeHtml(String(q.avg_examined))} / ${escapeHtml(String(q.avg_sent))}</td>
        <td>${escapeHtml((q.databases || []).join(t('، ')))}</td>
        <td class="dd-mono dd-reason">${escapeHtml(q.pattern || '')}</td></tr>`).join('');
    el.innerHTML = `<div class="dd-sec-title">${t('سجل الاستعلامات البطيئة')}</div>
        <div class="dd-actions" style="margin:0 0 10px">
            <span class="dd-badge ${sl.enabled ? 'raad' : 'def'}">${sl.enabled ? t('يعمل') : t('مطفأ')}</span>
            <span class="dd-muted" style="font-size:12px">${t('long_query_time = {0} ث {1} {2}', escapeHtml(String(sl.long_query_time ?? '—')), sl.file ? `· <span class="dd-mono">${escapeHtml(sl.file)}</span>` : '', sl.size_mb != null ? `· ${escapeHtml(String(sl.size_mb))} MB` : '')}</span>
            ${sl.enabled
                ? `<button type="button" class="btn btn-ghost btn-sm" id="dd-slow-off">${t('إيقاف سجل البطء')}</button>`
                : `<button type="button" class="btn btn-primary btn-sm" id="dd-slow-on">${t('تشغيل سجل البطء (2 ثانية)')}</button>`}
        </div>
        ${p ? `<div class="dd-table-wrap"><table class="dd-table">
            <thead><tr><th>${t('المرات')}</th><th>${t('الزمن الكلي')}</th><th>${t('المتوسط')}</th><th>${t('مفحوص/معاد')}</th><th>${t('القاعدة')}</th><th>${t('النمط')}</th></tr></thead>
            <tbody>${rows || `<tr><td colspan="6" class="dd-muted">${t('لا مدخلات في الذيل المقروء')}</td></tr>`}</tbody>
          </table></div>` : `<div class="dd-muted" style="font-size:12.5px">${t('لا ملف سجل مقروء.')}</div>`}`;
}

function renderNotes(notes) {
    const el = document.getElementById('dd-notes');
    if (!el) return;
    el.innerHTML = notes.map((n) => `<li>${escapeHtml(n)}</li>`).join('');
}

function showOutput(title, text) {
    const w = document.getElementById('dd-out-wrap');
    const titleEl = document.getElementById('dd-out-title');
    const o = document.getElementById('dd-out');
    if (!w || !titleEl || !o) return;
    w.hidden = false;
    titleEl.textContent = title;
    o.textContent = text || '';
}

// ══ الأحداث ════════════════════════════════════════════════════════════════
async function onDbClick(e) {
    const gen = ddGen;
    if (e.target.closest('#dd-refresh')) { load(true, gen); return; }
    if (e.target.closest('#dd-apply'))   { await applyTune(false, gen); return; }
    if (e.target.closest('#dd-reset'))   { await applyTune(true, gen); return; }
    if (e.target.closest('#dd-slow-on'))  { await setSlowlog('on', gen); return; }
    if (e.target.closest('#dd-slow-off')) { await setSlowlog('off', gen); return; }
    const catBtn = e.target.closest('.dd-cat-btn');
    if (catBtn) { ddCatFilter = catBtn.dataset.cat || 'all'; drawRecs(); return; }
    const fixBtn = e.target.closest('.dd-fix');
    if (fixBtn) { await runFix(fixBtn.dataset.action, fixBtn.dataset.db || '', fixBtn.dataset.table || '', gen); return; }
    const recBtn = e.target.closest('.dd-rec-apply');
    if (recBtn) { await applyRec(recBtn.dataset.rec, gen); return; }
}

async function applyTune(reset, gen) {
    if (ddBusy) return;
    const restart = !!document.getElementById('dd-restart')?.checked;
    let body;
    if (reset) {
        const ok = await showConfirm(t('إزالة ضبط رعد'),
            t('سيُحذف /etc/my.cnf.d/zz-raad-mysql.cnf وتعود الإعدادات إلى ما قبل رعد. ')
            + t('القيم الحيّة الحالية تبقى حتى إعادة تشغيل MariaDB. متابعة؟'));
        if (!ok) return;
        body = { reset: true, restart };
    } else {
        const settings = collectChanges();
        if (!Object.keys(settings).length) { showToast(t('لا تغييرات للتطبيق'), 'info'); return; }
        const lines = Object.entries(settings).map(([k, v]) => `${k} = ${v}`).join('\n');
        const ok = await showConfirm(t('تطبيق إعدادات قاعدة البيانات'),
            t('سيُكتب ما يلي في /etc/my.cnf.d/zz-raad-mysql.cnf:\n{0}\n\n', lines)
            + (restart ? t('وسيُعاد تشغيل MariaDB بعد التحقق من الإعداد.') : t('الإعدادات الحيّة تُطبَّق فوراً؛ الثابتة تنتظر إعادة تشغيل تختارها أنت.')));
        if (!ok) return;
        body = { settings, restart };
    }
    await postTune(body, gen);
}

async function postTune(body, gen) {
    ddBusy = true;
    showOutput(t('جارٍ التطبيق…'), '');
    try {
        const r = await API.applyDbTune(body);
        if (gen !== ddGen) return;
        showOutput(t('نتيجة الضبط'), r.output || '');
        showToast(t('طُبّق الإعداد'), 'success');
        await load(true, gen);
    } catch (e) {
        if (gen !== ddGen) return;
        const data = e?.data;
        if (data?.needs_confirm) {
            const ok = await showConfirm(t('تأكيد مطلوب — خطر على الذاكرة'),
                (data.risk?.messages || []).join('\n') + t('\n\nهل تريد المتابعة رغم ذلك؟'));
            if (ok) { ddBusy = false; await postTune({ ...body, confirm_risk: true }, gen); return; }
            showToast(t('أُلغيت العملية'), 'info');
        } else {
            showOutput(t('فشل الضبط'), e?.message || String(e));
            showToast(e?.message || t('فشل الضبط'), 'error');
        }
    } finally {
        ddBusy = false;
    }
}

async function setSlowlog(action, gen) {
    if (ddBusy) return;
    const ok = await showConfirm(action === 'on' ? t('تشغيل سجل الاستعلامات البطيئة') : t('إيقاف سجل الاستعلامات البطيئة'),
        action === 'on'
            ? t('سيُسجَّل كل استعلام يتجاوز ثانيتين. لا يُكتب شيء حين لا توجد استعلامات بطيئة. متابعة؟')
            : t('سيتوقف تسجيل الاستعلامات البطيئة. متابعة؟'));
    if (!ok) return;
    ddBusy = true;
    try {
        const r = await API.setDbSlowlog(action, action === 'on' ? 2 : undefined);
        if (gen !== ddGen) return;
        showOutput(t('سجل البطء'), r.output || '');
        showToast(action === 'on' ? t('شُغّل سجل البطء') : t('أُوقف سجل البطء'), 'success');
        await load(true, gen);
    } catch (e) {
        if (gen !== ddGen) return;
        showOutput(t('فشل سجل البطء'), e?.message || String(e));
        showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        ddBusy = false;
    }
}
