/**
 * status.js — صفحة «الحالة والعمليات» (الافتراضية): معلومات النظام، حالة الخدمات مع
 * إعادة التشغيل/التحميل، إجراءات سريعة، وقائمة أدوات تشخيص للقراءة فقط مع لوحة مخرجات
 * داكنة مثل الطرفية (على نمط صفحة Engintron في WHM).
 */
import { API } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t, RAAD_LANG, RAAD_LOCALE } from '../i18n.js';
import { icon } from '../icons.js';

const POLL_MS = 15000;

let pollTimer = null;
let inflight  = false;
let queued    = false;    // طلب تحديث وصل أثناء طلب جارٍ (مثلًا بعد إعادة تشغيل خدمة)
let busyKey   = null;     // "service:action" أثناء تنفيذ عملية — زر واحد في كل مرة
let lastData  = null;

const PATTERN_LABELS = {
    nginx_apache:    'Nginx + Apache',
    apache_only:     t('Apache فقط'),
    nginx_only:      t('Nginx فقط'),
    nginx_litespeed: 'Nginx + LiteSpeed',
    full_hybrid:     t('هجين كامل'),
    adaptive_mesh:   t('شبكة تكيفية'),
};

const ACTION_LABELS = {
    'reload':        t('إعادة تحميل'),
    'restart':       t('إعادة تشغيل'),
    'force-restart': t('إعادة تشغيل إجبارية'),
};

const QUICK_ACTIONS = {
    web: { label: t('إعادة تشغيل Apache و Nginx'), icon: 'refresh',
           confirm: t('سيُعاد تشغيل PHP-FPM وApache ثم Nginx (إن كان يعمل). قد تنقطع الطلبات الجارية لثوانٍ.') },
    all: { label: t('إعادة تشغيل الخدمات الأساسية'), icon: 'server',
           confirm: t('سيُعاد تشغيل Cron وLFD وقاعدة البيانات وPHP-FPM وApache وNginx بالتتابع. قد تنقطع المواقع لثوانٍ.') },
};

// أدوات التشخيص (قراءة فقط) — المفاتيح تطابق StatusController::TOOLS
const TOOL_GROUPS = [
    { title: t('النظام'), tools: [
        { id: 'system_info', label: t('معلومات النظام'), icon: 'info' },
        { id: 'disk',        label: t('المساحة والكاش'), icon: 'disk' },
    ] },
    { title: 'Nginx', tools: [
        { id: 'nginx_test',      label: t('فحص الإعداد (nginx -t)'), icon: 'checkc' },
        { id: 'nginx_status',    label: t('الحالة (stub_status)'),   icon: 'pulse' },
        { id: 'nginx_errorlog',  label: t('سجل الأخطاء'),            icon: 'alert' },
        { id: 'nginx_accesslog', label: t('سجل الوصول'),             icon: 'file' },
    ] },
    { title: 'Apache', tools: [
        { id: 'apache_test', label: t('فحص الإعداد (httpd -t)'), icon: 'checkc' },
    ] },
    { title: t('الشبكة'), tools: [
        { id: 'connections', label: t('الاتصالات على 80/443 لكل IP'), icon: 'globe' },
    ] },
    { title: t('العمليات'), tools: [
        { id: 'top_processes', label: t('أعلى العمليات استهلاكًا'), icon: 'cpu' },
        { id: 'top_php',       label: t('عمليات PHP لكل مستخدم'),  icon: 'code' },
        { id: 'php_raw',       label: t('عينات PHP الخام (للمعايرة)'), icon: 'search' },
    ] },
];

// ── Init ───────────────────────────────────────────────────────────────────
export function initStatus(container) {
    clearInterval(pollTimer);
    pollTimer = null;
    inflight  = false;
    queued    = false;
    busyKey   = null;
    lastData  = null;

    container.innerHTML = buildHTML();
    container.addEventListener('click', onClick);

    refresh();
    pollTimer = setInterval(refresh, POLL_MS);
    loadUpdate();

    // navigateTo() يُطلق viewleave قبل تبديل العرض — إيقاف التحديث الدوري
    container.addEventListener('viewleave', () => {
        clearInterval(pollTimer);
        pollTimer = null;
        queued = false;
        container.removeEventListener('click', onClick);
    }, { once: true });
}

function buildHTML() {
    const groups = TOOL_GROUPS.map(g => `
        <div class="st-op-group">
            <div class="st-op-group-title">${escapeHtml(g.title)}</div>
            ${g.tools.map(tool => `
                <button type="button" class="st-op" data-tool="${tool.id}">
                    ${icon(tool.icon, 'ico-sm')}<span>${escapeHtml(tool.label)}</span>
                </button>`).join('')}
        </div>`).join('');

    const quick = Object.entries(QUICK_ACTIONS).map(([id, q]) => `
        <button type="button" class="btn btn-sm st-quick" data-quick="${id}">${icon(q.icon, 'ico-sm')}${escapeHtml(q.label)}</button>
    `).join('');

    return `
    <h2 class="section-title">${t('حالة السيرفر')}
        <span class="section-sub" id="st-updated">${t('جارٍ التحميل…')}</span>
    </h2>

    <div class="st-sys" id="st-sys">
        ${tile(t('السيرفر'), '—', '', null, 'server')}
    </div>
    <div id="st-update"></div>

    <div class="card st-card">
        <div class="card-header">
            <div class="card-title">${icon('server')}${t('الخدمات')}</div>
            <div class="st-quick-row">${quick}</div>
        </div>
        <div class="st-table-wrap">
            <table class="st-table">
                <thead><tr>
                    <th class="st-th-dot"></th>
                    <th>${t('الخدمة')}</th>
                    <th>${t('الإصدار')}</th>
                    <th>${t('يعمل منذ')}</th>
                    <th class="st-th-end">${t('الإجراءات')}</th>
                </tr></thead>
                <tbody id="st-services"><tr><td colspan="5" class="st-muted">${t('جارٍ التحميل…')}</td></tr></tbody>
            </table>
        </div>
    </div>

    <div class="card st-card">
        <div class="card-header">
            <div class="card-title">${icon('search')}${t('العمليات والتشخيص')}</div>
            <span class="st-hint">${icon('lock', 'ico-xs')}${t('أدوات للقراءة فقط — لا تغيّر شيئًا على السيرفر')}</span>
        </div>
        <div class="st-ops">
            <nav class="st-op-list" id="st-op-list">${groups}</nav>
            <div class="st-console">
                <div class="st-console-bar">
                    <div class="st-console-title">
                        <span id="st-out-title">${t('المخرجات')}</span>
                        <span class="st-console-meta" id="st-out-meta"></span>
                    </div>
                    <div class="st-console-btns">
                        <button type="button" class="st-console-btn" id="st-copy">${t('نسخ')}</button>
                        <button type="button" class="st-console-btn" id="st-clear">${t('مسح')}</button>
                    </div>
                </div>
                <pre class="st-output" id="st-output" dir="ltr">${t('اختر عملية من القائمة لعرض نتيجتها هنا.')}</pre>
            </div>
        </div>
    </div>

    <style>
    .st-sys { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:16px; margin-bottom:24px; }
    .st-update { margin:-8px 0 24px; }
    .st-update-cmd { margin:8px 0 0; padding:8px 12px; border-radius:var(--r-md); background:var(--code-bg); color:var(--code-text); font-size:12px; direction:ltr; text-align:left; white-space:pre-wrap; user-select:all; }
    .st-tile { background:var(--bg-card); border:1px solid var(--border); border-radius:var(--r-lg); padding:16px 18px; min-width:0; box-shadow:var(--shadow-xs); }
    .st-k { display:flex; align-items:center; gap:7px; font-size:13px; font-weight:500; color:var(--text-secondary); margin-bottom:8px; }
    .st-k .ico { color:var(--text-muted); }
    .st-v { font-size:18px; font-weight:600; letter-spacing:-.01em; line-height:1.3; color:var(--text-primary); overflow-wrap:anywhere; }
    .st-v .st-mono { font-size:14px; font-weight:500; letter-spacing:0; }
    .st-v small, .st-sub { display:block; font-size:12.5px; font-weight:400; letter-spacing:0; color:var(--text-muted); margin-top:4px; }
    .st-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .st-num { font-variant-numeric:tabular-nums; direction:ltr; unicode-bidi:isolate; }
    .st-bar { height:6px; background:var(--bg-sunken); border-radius:999px; overflow:hidden; margin-top:12px; }
    .st-bar > div { height:100%; background:var(--accent); border-radius:inherit; transition:width .4s ease; }
    .st-bar > div.warn { background:var(--warning); }
    .st-bar > div.danger { background:var(--danger); }
    .st-card { margin-bottom:24px; padding:0; overflow:hidden; }
    .st-card > .card-header { padding:16px 20px; margin:0; border-bottom:1px solid var(--border); }
    .st-hint { display:inline-flex; align-items:center; gap:6px; font-size:12.5px; color:var(--text-muted); }
    .st-quick-row { display:flex; gap:8px; flex-wrap:wrap; }
    .st-table-wrap { overflow-x:auto; }
    .st-table { width:100%; min-width:680px; border-collapse:collapse; font-size:13.5px; color:var(--text-primary); }
    .st-table th { text-align:start; font-size:12px; color:var(--text-muted); font-weight:500; padding:10px 16px; background:var(--bg-subtle); border-bottom:1px solid var(--border); white-space:nowrap; }
    .st-table th.st-th-dot { width:44px; }
    .st-table th.st-th-end { text-align:end; }
    .st-table td { padding:12px 16px; border-bottom:1px solid var(--border); vertical-align:middle; }
    .st-table tbody tr:last-child td { border-bottom:0; }
    .st-table tbody tr:hover td { background:var(--hover-tint); }
    .st-table tr.st-off .st-svc-name, .st-table tr.st-off .st-unit { color:var(--text-muted); }
    .st-sm { font-size:12.5px; color:var(--text-secondary); }
    .st-dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:var(--text-muted); }
    .st-dot.on { background:var(--success); box-shadow:0 0 0 3px var(--success-soft); }
    .st-dot.off { background:var(--danger); box-shadow:0 0 0 3px var(--danger-soft); }
    .st-dot.partial { background:var(--warning); box-shadow:0 0 0 3px var(--warning-soft); }
    .st-dot.none { background:var(--border-strong); }
    .st-svc-name { font-weight:600; color:var(--text-primary); }
    .st-unit { font-size:12px; color:var(--text-muted); margin-top:1px; }
    .st-unit.st-bad { color:var(--danger); }
    .st-units { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
    .st-chip { display:inline-flex; align-items:center; gap:6px; font-size:11.5px; padding:2px 8px; border-radius:999px; background:var(--bg-subtle); border:1px solid var(--border); color:var(--text-secondary); }
    .st-chip .st-dot { width:6px; height:6px; box-shadow:none; }
    .st-actions { display:flex; gap:6px; justify-content:flex-end; flex-wrap:wrap; }
    .st-muted { color:var(--text-muted); }
    .st-spin { display:inline-block; width:12px; height:12px; border:2px solid currentColor; border-top-color:transparent; border-radius:50%; animation:st-spin .8s linear infinite; vertical-align:-2px; }
    @keyframes st-spin { to { transform:rotate(360deg); } }
    .st-ops { display:grid; grid-template-columns:260px minmax(0, 1fr); gap:0; }
    .st-op-list { display:flex; flex-direction:column; gap:16px; padding:16px 12px; border-inline-end:1px solid var(--border); background:var(--bg-subtle); }
    .st-op-group-title { font-size:12px; font-weight:600; color:var(--text-muted); margin:0 8px 6px; }
    .st-op { display:flex; align-items:center; gap:9px; width:100%; text-align:start; background:transparent; border:0; color:var(--text-secondary); padding:7px 8px; border-radius:var(--r-md); cursor:pointer; font:inherit; font-size:13px; font-weight:500; }
    .st-op .ico { color:var(--text-muted); }
    .st-op:hover { background:var(--hover-tint); color:var(--text-primary); }
    .st-op.active { background:var(--accent-dim); color:var(--accent-light); }
    .st-op.active .ico { color:var(--accent-light); }
    .st-op:disabled { opacity:.5; cursor:wait; }
    /* output pane stays dark in both themes (terminal output) */
    .st-console { display:flex; flex-direction:column; min-width:0; background:var(--code-bg); }
    .st-console-bar { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:9px 14px; background:#141a28; border-bottom:1px solid #232b3c; flex-wrap:wrap; }
    .st-console-title { font-size:13px; font-weight:600; color:#f2f4f7; display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
    .st-console-meta { font-weight:400; font-size:12px; color:#9aa3b5; }
    .st-console-meta .ok { color:#47cd89; } .st-console-meta .bad { color:#f97066; }
    .st-console-btns { display:flex; gap:6px; }
    .st-console-btn { background:rgba(255,255,255,.06); color:#d6dbe4; border:1px solid rgba(255,255,255,.14); border-radius:var(--r-sm); padding:3px 10px; font:inherit; font-size:12px; cursor:pointer; }
    .st-console-btn:hover { background:rgba(255,255,255,.12); }
    .st-output { margin:0; padding:14px 16px; min-height:340px; max-height:560px; overflow:auto; color:var(--code-text); background:var(--code-bg); font-family:var(--font-mono); font-size:12.5px; line-height:1.65; white-space:pre; text-align:left; tab-size:4; unicode-bidi:plaintext; }
    @media (max-width: 1100px) { .st-sys { grid-template-columns:repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 900px) { .st-ops { grid-template-columns:1fr; } .st-op-list { border-inline-end:0; border-bottom:1px solid var(--border); } }
    @media (max-width: 520px) { .st-sys { grid-template-columns:1fr; } }
    </style>`;
}

// ── Data ───────────────────────────────────────────────────────────────────
async function refresh() {
    if (inflight) { queued = true; return; }
    inflight = true;
    try {
        const data = await API.getStatusOverview();
        if (!document.getElementById('st-sys')) return;   // غادر المستخدم العرض
        lastData = data;
        renderSystem(data.system || {}, data.raad || {});
        renderServices(Array.isArray(data.services) ? data.services : []);
        const upd = document.getElementById('st-updated');
        if (upd) upd.textContent = t('تحديث كل 15 ثانية · آخر تحديث {0}', new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false }));
    } catch (err) {
        const upd = document.getElementById('st-updated');
        if (upd) upd.textContent = t('تعذّر التحديث: ') + (err.message || err);
    } finally {
        inflight = false;
        if (queued && pollTimer) { queued = false; refresh(); }
    }
}

function renderSystem(s, raad) {
    const el = document.getElementById('st-sys');
    if (!el) return;
    const mem   = s.mem || {};
    const swap  = s.swap || {};
    const disk  = s.disk || null;
    const load  = Array.isArray(s.load) ? s.load : [];
    const cpus  = Number(s.cpus) || 1;
    const memPct  = mem.total_mb ? (mem.used_mb / mem.total_mb) * 100 : 0;
    const swapPct = swap.total_mb ? (swap.used_mb / swap.total_mb) * 100 : 0;
    const loadPct = load.length ? (Number(load[0]) / cpus) * 100 : 0;

    const tiles = [
        tile(t('السيرفر'), `<span class="st-mono">${escapeHtml(s.hostname || '—')}</span>`, escapeHtml(s.os || ''), null, 'server'),
        tile(t('النواة / cPanel'), `<span class="st-mono">${escapeHtml(s.kernel || '—')}</span>`,
             s.cpanel_version ? `cPanel <span class="st-mono">${escapeHtml(s.cpanel_version)}</span>` : t('cPanel غير مثبت'), null, 'box'),
        tile(t('مدة التشغيل'), escapeHtml(fmtDuration(s.uptime_seconds)), '', null, 'clock'),
        tile(t('الحمل (1 / 5 / 15 د)'),
             `<span class="st-mono">${load.map(v => Number(v).toFixed(2)).join(' / ') || '—'}</span>`,
             `${escapeHtml(cpus)} ${cpus === 1 ? t('معالج') : t('معالجات')}`, loadPct, 'cpu'),
        tile(t('الذاكرة'), ltr(`${fmtMb(mem.used_mb)} / ${fmtMb(mem.total_mb)}`),
             t('متاح {0}', ltr(fmtMb(mem.available_mb))), memPct, 'mem'),
        tile('Swap', swap.total_mb ? ltr(`${fmtMb(swap.used_mb)} / ${fmtMb(swap.total_mb)}`) : t('غير مفعّل'),
             '', swap.total_mb ? swapPct : null, 'layers'),
        tile(t('القرص /'), disk ? ltr(`${disk.used_gb} / ${disk.total_gb} GB`) : '—',
             disk ? ltr(`${disk.pct}%`) : '', disk ? Number(disk.pct) : null, 'disk'),
        tile(t('رعد'), ltr(`v${raad.version || '—'}`),
             t('النمط: {0}', escapeHtml(PATTERN_LABELS[raad.pattern] || (raad.pattern && raad.pattern !== 'unknown' ? raad.pattern : t('غير محدد')))), null, 'bolt'),
    ];
    el.innerHTML = tiles.join('');
}

// إصدار أحدث من رعد؟ مرة واحدة لكل فتح للصفحة (الخادم يحفظ النتيجة 12 ساعة)، وصمت عند فشل الشبكة
async function loadUpdate() {
    let u;
    try { u = await API.getUpdateInfo(); } catch (_) { return; }
    const box = document.getElementById('st-update');
    if (!box || !u || !u.update_available) return;
    box.innerHTML = `<div class="callout info st-update">${icon('download')}<div>
        ${t('إصدار جديد من رعد متاح: {0} (المثبّت {1}).', ltr(`v${u.latest}`), ltr(`v${u.current}`))}
        <a href="#" class="btn btn-primary btn-sm" data-view="software">${t('فتح صفحة التحديث')}</a>
        <div class="st-muted">${t('أو من SSH:')}</div>
        <pre class="st-update-cmd">${escapeHtml(u.command)}</pre></div></div>`;
}

// قيمة لاتينية/رقمية معزولة الاتجاه داخل النص العربي (تمنع انقلاب «312 MB / 4.0 GB»)
function ltr(text) {
    return `<span class="st-num">${escapeHtml(text)}</span>`;
}

function tile(label, value, sub, pct = null, ico = '') {
    const bar = (pct === null || pct === undefined || Number.isNaN(pct)) ? '' : (() => {
        const p = Math.max(0, Math.min(100, pct));
        const cls = p > 90 ? 'danger' : p > 75 ? 'warn' : '';
        return `<div class="st-bar"><div class="${cls}" style="width:${p.toFixed(1)}%"></div></div>`;
    })();
    return `<div class="st-tile"><div class="st-k">${ico ? icon(ico, 'ico-sm') : ''}${escapeHtml(label)}</div>
        <div class="st-v">${value}${sub ? `<small>${sub}</small>` : ''}</div>${bar}</div>`;
}

function renderServices(services) {
    const tbody = document.getElementById('st-services');
    if (!tbody) return;
    if (services.length === 0) {
        tbody.innerHTML = `<tr><td colspan="5" class="st-muted">${t('لا توجد بيانات')}</td></tr>`;
        return;
    }
    // المثبتة أولًا بترتيبها، ثم غير المثبتة
    const sorted = [...services.filter(s => s.installed), ...services.filter(s => !s.installed)];
    tbody.innerHTML = sorted.map(svcRow).join('');
    syncBusy();
}

function svcRow(s) {
    const dot = !s.installed ? 'none' : s.state === 'partial' ? 'partial' : s.active ? 'on' : 'off';
    const dotTitle = !s.installed ? t('غير مثبت') : s.state === 'partial' ? t('يعمل جزئيًا') : s.active ? t('يعمل') : t('متوقف');
    const stateTxt = !s.installed ? t('غير مثبت') : s.active ? '' : t('متوقف ({0})', s.state);
    const units = Array.isArray(s.units) && s.units.length ? `<div class="st-units">${s.units.map(u => `
        <span class="st-chip" title="${escapeHtml(u.unit)} — ${escapeHtml(u.state)}">
            <span class="st-dot ${u.active ? 'on' : 'off'}"></span>PHP ${escapeHtml(u.version)}
        </span>`).join('')}</div>` : '';
    const actions = (Array.isArray(s.actions) ? s.actions : []).map(a => {
        const cls = a === 'force-restart' ? 'btn-danger' : a === 'reload' ? 'btn-ghost' : 'btn-primary';
        return `<button type="button" class="btn btn-sm ${cls} st-act" data-svc="${escapeHtml(s.id)}" data-act="${escapeHtml(a)}">${escapeHtml(ACTION_LABELS[a] || a)}</button>`;
    }).join('');

    return `<tr class="${s.installed ? '' : 'st-off'}" data-service="${escapeHtml(s.id)}">
        <td><span class="st-dot ${dot}" title="${dotTitle}"></span></td>
        <td>
            <div class="st-svc-name">${escapeHtml(s.label)}</div>
            <div class="st-unit st-mono">${escapeHtml(s.unit || '')}</div>
            ${stateTxt ? `<div class="st-unit${s.installed ? ' st-bad' : ''}">${escapeHtml(stateTxt)}</div>` : ''}
            ${units}
        </td>
        <td class="st-mono st-sm">${escapeHtml(s.version || '—')}</td>
        <td class="st-sm">${s.since ? `<span title="${escapeHtml(s.since)}">${escapeHtml(fmtSince(s.since))}</span>` : '<span class="st-muted">—</span>'}</td>
        <td><div class="st-actions">${actions || '<span class="st-muted">—</span>'}</div></td>
    </tr>`;
}

// ── Actions ────────────────────────────────────────────────────────────────
function onClick(e) {
    const act = e.target.closest('.st-act');
    if (act) { runService(act.dataset.svc, act.dataset.act); return; }
    const quick = e.target.closest('.st-quick');
    if (quick) { runService(quick.dataset.quick, 'restart'); return; }
    const op = e.target.closest('.st-op');
    if (op) { runTool(op.dataset.tool); return; }
    if (e.target.closest('#st-copy')) { copyOutput(); return; }
    if (e.target.closest('#st-clear')) { setOutput(t('المخرجات'), '', ''); }
}

function serviceLabel(id) {
    if (QUICK_ACTIONS[id]) return QUICK_ACTIONS[id].label;
    const s = (lastData?.services || []).find(x => x.id === id);
    return s ? s.label : id;
}

async function runService(service, action) {
    if (busyKey) {
        showToast(t('هناك عملية جارية — انتظر انتهاءها'), 'info');
        return;
    }
    const name  = serviceLabel(service);
    const title = QUICK_ACTIONS[service] ? name : `${ACTION_LABELS[action] || action}: ${name}`;
    if (action !== 'reload') {
        const msg = QUICK_ACTIONS[service]?.confirm
            || (action === 'force-restart'
                ? t('سيُوقَف {0} وتُنهى كل عملياته العالقة ثم يُشغَّل من جديد. قد تنقطع المواقع لثوانٍ.', name)
                : t('سيُعاد تشغيل {0}. قد تنقطع الطلبات الجارية لثوانٍ.', name));
        const ok = await showConfirm(title + t('؟'), msg);
        if (!ok) return;
    }

    busyKey = `${service}:${action}`;
    syncBusy();
    setOutput(title, t('جارٍ التنفيذ…'), '', true);
    try {
        const res = await API.serviceAction(service, action);
        setOutput(title, res?.output || t('(لا مخرجات)'), metaHtml(true, res?.exit_code));
        showToast(t('تم: {0}', title), 'success');
    } catch (err) {
        const out = err?.data?.output || err.message || String(err);
        setOutput(title, out, metaHtml(false, err?.data?.exit_code));
        showToast(t('فشل: {0}', title), 'error');
    } finally {
        busyKey = null;
        syncBusy();
        refresh();
    }
}

async function runTool(tool) {
    if (!tool) return;
    const def = TOOL_GROUPS.flatMap(g => g.tools).find(t => t.id === tool);
    const title = def ? def.label : tool;
    document.querySelectorAll('.st-op').forEach(b => b.classList.toggle('active', b.dataset.tool === tool));
    setOutput(title, t('جارٍ التنفيذ…'), '', true);
    const btn = document.querySelector(`.st-op[data-tool="${tool}"]`);
    if (btn) btn.disabled = true;
    try {
        const res = await API.runStatusTool(tool);
        setOutput(res?.title || title, res?.output || t('(لا مخرجات)'), metaHtml(!!res?.ok, res?.exit_code, res?.duration_ms));
    } catch (err) {
        setOutput(title, err.message || String(err), metaHtml(false));
    } finally {
        if (btn) btn.disabled = false;
    }
}

// أزرار الخدمات: الزر الجاري يعرض spinner، والبقية معطّلة حتى تنتهي العملية
function syncBusy() {
    document.querySelectorAll('.st-act, .st-quick').forEach(b => {
        const key = b.classList.contains('st-quick') ? `${b.dataset.quick}:restart` : `${b.dataset.svc}:${b.dataset.act}`;
        // المحتوى الأصلي (أيقونة + نص) يُحفظ مرة ليُستعاد بعد انتهاء العملية
        if (!b.dataset.html) b.dataset.html = b.innerHTML;
        b.disabled = !!busyKey;
        if (busyKey && key === busyKey) {
            b.innerHTML = `<span class="st-spin"></span>${escapeHtml(b.textContent.trim())}`;
        } else if (b.querySelector('.st-spin')) {
            b.innerHTML = b.dataset.html;
        }
    });
}

// ── Output pane ────────────────────────────────────────────────────────────
function metaHtml(ok, exitCode, durationMs) {
    const parts = [ok
        ? `<span class="ok">${icon('check', 'ico-xs')} ${t('نجح')}</span>`
        : `<span class="bad">${icon('x', 'ico-xs')} ${exitCode !== undefined && exitCode !== null ? t('رمز الخروج ') + escapeHtml(exitCode) : t('فشل')}</span>`];
    if (durationMs !== undefined && durationMs !== null) parts.push(`${escapeHtml(durationMs)} ms`);
    return parts.join(' · ');
}

function setOutput(title, text, meta, running = false) {
    const titleEl = document.getElementById('st-out-title');
    const m = document.getElementById('st-out-meta');
    const o = document.getElementById('st-output');
    if (!o) return;
    if (titleEl) titleEl.textContent = title;
    const stamp = text ? new Date().toLocaleString(RAAD_LOCALE, { hour12: false }) : '';
    // meta مبني من قيم مُهرَّبة فقط (metaHtml)؛ المخرجات نفسها نص خام → textContent دائمًا
    if (m) m.innerHTML = [running ? '<span class="st-spin"></span>' : '', escapeHtml(stamp), meta].filter(Boolean).join(' · ');
    o.textContent = text;
    o.scrollTop = 0;
}

async function copyOutput() {
    const text = document.getElementById('st-output')?.textContent || '';
    if (!text) return;
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
        }
        showToast(t('نُسخت المخرجات'), 'success', 2000);
    } catch {
        showToast(t('تعذّر النسخ — حدّد النص يدويًا'), 'error');
    }
}

// ── Formatting ─────────────────────────────────────────────────────────────
// صيغ الجمع العربية: 1 مفرد، 2 مثنى، 3–10 جمع، 11+ تمييز مفرد
function arCount(n, one, two, few, many) {
    // الإنجليزية: 1 minute / 52 minutes (few = صيغة الجمع: دقائق → minutes)
    if (RAAD_LANG !== 'ar') return `${n} ${(n === 1 ? one : few).toLowerCase()}`;
    if (n === 1) return one;
    if (n === 2) return two;
    if (n >= 3 && n <= 10) return `${n} ${few}`;
    return `${n} ${many}`;
}

// gen: صيغة المجرور بعد «منذ» (ساعتين بدل ساعتان)
function fmtDuration(seconds, gen = false) {
    const s = Math.max(0, Math.floor(Number(seconds) || 0));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    const days  = arCount(d, t('يوم'), gen ? t('يومين') : t('يومان'), t('أيام'), t('يومًا'));
    const hours = arCount(h, t('ساعة'), gen ? t('ساعتين') : t('ساعتان'), t('ساعات'), t('ساعة'));
    const mins  = arCount(m, t('دقيقة'), gen ? t('دقيقتين') : t('دقيقتان'), t('دقائق'), t('دقيقة'));
    if (d > 0) return h > 0 ? t('{0} و{1}', days, hours) : days;
    if (h > 0) return m > 0 ? t('{0} و{1}', hours, mins) : hours;
    if (m > 0) return mins;
    return arCount(s, t('ثانية'), gen ? t('ثانيتين') : t('ثانيتان'), t('ثوانٍ'), t('ثانية'));
}

function fmtSince(iso) {
    const ms = Date.parse(iso);
    if (Number.isNaN(ms)) return '—';
    return t('منذ ') + fmtDuration((Date.now() - ms) / 1000, true);
}

function fmtMb(mb) {
    const n = Number(mb);
    if (!Number.isFinite(n)) return '—';
    return n >= 1024 ? `${(n / 1024).toFixed(1)} GB` : `${Math.round(n)} MB`;
}
