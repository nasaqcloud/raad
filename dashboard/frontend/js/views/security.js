/**
 * security.js — تبويب «🛡️ الحماية».
 *
 * خمسة أقسام، كلها من بيانات الخادم بلا أي رقم مُلفَّق في الواجهة:
 *   1) شريط الوضع — ما هو مُفعَّل على السيرفر الآن (disable_functions، تحصين Nginx، WAF…).
 *   2) النتائج مرتَّبة بالخطورة، كل واحدة بأرقام دليلها والموقع المتأثر وما يجب فعله.
 *   3) جدول لكل موقع: سلامة النواة · الملكية · غير المستخدم · المكشوف.
 *   4) فحص التمويه — بزر صريح «فحص التمويه الآن». لا يعمل تلقائياً أبداً.
 *   5) نموذج «الحماية الأساسية»: الحالي ← الجديد لكل بند وسببه، بنفس نمط تأكيد الخطر
 *      المستخدم في ضبط PHP وقواعد البيانات.
 *
 * لا تحديث دوري ولا طلب تمويه عند التحميل: فحص الأمان قراءة ملفات، وفحص التمويه طلبات
 * HTTP حيّة بأربع هويات لكل عنوان — ولا يبدأ إلا بزر.
 */
import { API } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t } from '../i18n.js';
import { icon } from '../icons.js';

const SEC_SEV = {
    critical: { cls: 'critical', label: t('حرج'),    icon: '' },
    warning:  { cls: 'warning',  label: t('تحذير'),  icon: '' },
    info:     { cls: 'info',     label: t('للعلم'),  icon: '' },
    ok:       { cls: 'ok',       label: t('سليم'),   icon: '' },
};
const SEV_ORDER = ['critical', 'warning', 'info', 'ok'];
// نقطة لون الخطورة (بدل دوائر الإيموجي الملوّنة)
const sevDot = (meta) => `<span class="sec-dot ${meta.cls}"></span>`;

const STATE_LABEL = {
    ok:           { label: t('في مكانه أصلاً'), cls: 'status-ok' },
    needs_change: { label: t('يحتاج تغييراً'),   cls: 'status-warn' },
    skipped:      { label: t('غير منطبق'),      cls: 'status-info' },
    unknown:      { label: t('غير معروف'),      cls: 'status-info' },
    changed:      { label: t('تغيّر'),           cls: 'status-ok' },
    failed:       { label: t('فشل'),            cls: 'status-danger' },
};

let scanData = null;
let baseline = null;
let selectedItems = new Set();
let selectedLevel = 'wp-safe';

export function initSecurity(container) {
    container.innerHTML = shell();
    bind(container);
    loadScan(false);
    loadBaseline();
}

function shell() {
    return `
    <h2 class="section-title">${t('الحماية')}
        <span class="section-sub">${t('فحص الاختراق والتمويه، والتحصين الأساسي القابل للتراجع')}</span>
    </h2>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header">
            <div class="card-title">${icon('shield')}${t('وضع الحماية على السيرفر')}</div>
            <div style="display:flex;gap:8px;align-items:center">
                <span id="sec-scan-age" class="status-badge status-info">${t('جارٍ التحميل…')}</span>
                <button class="btn btn-ghost btn-sm" id="sec-rescan-btn">${t('إعادة الفحص')}</button>
            </div>
        </div>
        <div id="sec-posture">—</div>
        <div id="sec-limits" style="margin-top:12px;font-size:11.5px;color:var(--text-muted);line-height:1.8"></div>
    </div>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header"><div class="card-title">${icon('alert')}${t('النتائج')}</div>
            <span id="sec-find-count" class="status-badge status-info">—</span></div>
        <div id="sec-findings">${t('جارٍ التحميل…')}</div>
    </div>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header"><div class="card-title">${icon('globe')}${t('المواقع')}</div></div>
        <div id="sec-sites" style="overflow-x:auto">${t('جارٍ التحميل…')}</div>
    </div>

    <div class="card" style="margin-bottom:18px">
        <div class="card-header">
            <div class="card-title">${icon('search')}${t('فحص التمويه وتسميم الخريطة')}</div>
            <div style="display:flex;gap:8px;align-items:center">
                <span id="sec-cloak-mode" class="status-badge status-info">—</span>
                <button class="btn btn-primary btn-sm" id="sec-cloak-btn">${t('فحص التمويه الآن')}</button>
            </div>
        </div>
        <p style="font-size:12px;color:var(--text-secondary);line-height:1.9;margin:0 0 12px">
            ${t('يطلب رعد نفس العنوان بأربع هويات — Googlebot، متصفح سطح مكتب، متصفح جوال، وبلا User-Agent — ويقارن. هذا ما يهزم التمويه: البرمجية الخبيثة تخدم السبام لجوجل، وتحوّل زوّار الجوال وحدهم، وتُظهر لك موقعاً نظيفاً. لا إضافة ووردبريس تكشف ذلك لأنها تعمل داخل نفس الطلب الذي يخدعها.')}
            <strong>${t('الافتراضي تنبيه فقط ولا حظر تلقائي')}</strong>${t(': كاشف جديد له إنذارات كاذبة، وحجب صفحاتك أنت أسوأ من الإصابة.')}
        </p>
        <div id="sec-cloak">—</div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title">${icon('lock')}${t('الحماية الأساسية')}</div>
            <span id="sec-base-count" class="status-badge status-info">—</span>
        </div>
        <div id="sec-baseline">${t('جارٍ التحميل…')}</div>
    </div>

    <div class="grid-2" style="margin-top:18px">
        <div class="card">
            <div class="card-title sec-mb">${icon('shield')}ModSecurity (WAF)</div>
            <div id="modsec-status" class="status-badge status-info">${t('جارٍ التحميل...')}</div>
            <p style="font-size:12px;color:var(--text-muted);margin-top:10px">
                ${t('جدار حماية على مستوى التطبيق. يحجب أنماط هجوم معروفة (SQL Injection، XSS، RCE) ولا يكشف باباً خلفياً مزروعاً أصلاً.')}
            </p>
        </div>
        <div class="card">
            <div class="card-title sec-mb">${icon('lock')}Fail2ban</div>
            <div id="fail2ban-status" class="status-badge status-info">${t('جارٍ التحميل...')}</div>
            <p style="font-size:12px;color:var(--text-muted);margin-top:10px">
                ${t('يحجب عناوين IP التي تحاول تخمين كلمات المرور على SSH أو wp-login.')}
            </p>
        </div>
    </div>
    <style>
    .sec-mb { margin-bottom:12px; }
    .sec-dot { display:inline-block; width:8px; height:8px; border-radius:50%; margin-inline-end:8px; vertical-align:1px; background:var(--info); }
    .sec-dot.critical { background:var(--danger); box-shadow:0 0 0 3px var(--danger-soft); }
    .sec-dot.warning { background:var(--warning); box-shadow:0 0 0 3px var(--warning-soft); }
    .sec-dot.ok { background:var(--success); box-shadow:0 0 0 3px var(--success-soft); }
    .sec-note { display:flex; gap:6px; align-items:flex-start; }
    .sec-note .ico { margin-top:4px; color:var(--warning); }
    .sec-table { font-size:12.5px; }
    .sec-table td { white-space:nowrap; }
    #sec-posture .status-badge { margin:0 0 6px 6px; }
    </style>`;
}

function bind(container) {
    container.querySelector('#sec-rescan-btn')?.addEventListener('click', () => loadScan(true));
    container.querySelector('#sec-cloak-btn')?.addEventListener('click', runCloaking);
}

// ── 1) الوضع ─────────────────────────────────────────────────────────────────
function renderPosture(d) {
    const p = d?.server || {};
    const ws = p.webserver || {};
    const chips = [];
    // قراءة فاشلة تُعرَض «تعذّر التحقق» لا «مطفأ»: الحكم الخاطئ أسوأ من غيابه
    const unknownTxt = p.webserver_available === false ? t('تعذّر التحقق') : t('غير معروف');
    const chip = (label, state, title) => {
        const cls = state === true ? 'status-ok' : state === false ? 'status-warn' : 'status-info';
        const txt = state === true ? t('مُفعَّل') : state === false ? t('مطفأ') : unknownTxt;
        return `<span class="status-badge ${cls}" title="${escapeHtml(title || '')}"
            style="margin:0 0 6px 6px">${escapeHtml(label)}: ${txt}</span>`;
    };
    const lvl = p.disable_functions_level;
    chips.push(`<span class="status-badge ${lvl ? 'status-ok' : 'status-warn'}" style="margin:0 0 6px 6px">
        ${t('الدوال الخطيرة: {0} ({1} إصدار PHP)', lvl ? escapeHtml(lvl) : t('غير معطَّلة'), Number(p.php_versions || 0))}</span>`);
    chips.push(chip(t('تحصين ووردبريس في Nginx'), ws.wp_hardening ?? null,
        t('منع تنفيذ PHP في uploads وحجب الملفات الحساسة')));
    chips.push(chip(t('حظر xmlrpc'), ws.block_xmlrpc ?? null, t('يعطّل Jetpack وتطبيق الجوال')));
    chips.push(chip(t('منع تعداد المستخدمين'), ws.block_user_enumeration ?? null,
        t('يعطّل صفحات الكُتّاب ومسار المستخدمين في REST')));
    chips.push(chip(t('حد محاولات الدخول'), ws.login_rate_limit ?? null, t('على wp-login.php')));
    chips.push(chip(t('نمط Nginx أمام Apache'), p.nginx_active ?? null,
        t('بنود طبقة Nginx لا تسري إلا في هذا النمط')));

    const src = p.webserver_source ? `<div style="font-size:11.5px;color:var(--text-muted);margin-top:6px">
        ${t('مصدر قيم الويب سيرفر: {0}{1}', escapeHtml(p.webserver_source), 
            p.webserver_available === false && p.install_dir
                ? t(' · مجلد التثبيت: {0}', escapeHtml(p.install_dir)) : '')}</div>` : '';
    document.getElementById('sec-posture').innerHTML = chips.join('') + src;

    const cannot = (d?.summary?.cannot || []).map(c => `<div>• ${escapeHtml(c)}</div>`).join('');
    const notes = (d?.notes || []).map(n => `<div class="sec-note">${icon('alert', 'ico-xs')} ${escapeHtml(n)}</div>`).join('');
    document.getElementById('sec-limits').innerHTML =
        `<div style="font-weight:700;margin-bottom:4px">${t('ما لا يفعله هذا الفحص — بصراحة:')}</div>${cannot}${notes}`;
}

// ── 2) النتائج ───────────────────────────────────────────────────────────────
/**
 * نطاق النتيجة: الدومين المتأثر، أو «على مستوى السيرفر» صراحةً.
 * الحقل الفارغ كان يجعل المخرجات بلا قيمة على سيرفر فيه عدة مواقع.
 */
function scopeBadge(f) {
    if (f.scope === 'server' || !f.domain) {
        return `<span class="status-badge status-info" style="font-size:11px;white-space:nowrap">${t('على مستوى السيرفر')}</span>`;
    }
    return `<span class="status-badge status-info mono" style="font-size:11px">${escapeHtml(f.domain)}</span>`;
}

function evidenceHtml(ev) {
    const keys = Object.keys(ev || {});
    if (!keys.length) return '';
    return `<div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">` + keys.map(k =>
        `<span class="status-badge status-info" style="font-size:11px">${escapeHtml(k)}: ${escapeHtml(ev[k])}</span>`
    ).join('') + `</div>`;
}

function renderFindings(d) {
    const list = d?.findings || [];
    const el = document.getElementById('sec-findings');
    const bySev = d?.summary?.by_severity || {};
    document.getElementById('sec-find-count').textContent =
        t('حرج {0} · تحذير {1} · سليم {2}', Number(bySev.critical || 0), Number(bySev.warning || 0), Number(bySev.ok || 0));

    if (!list.length) {
        el.innerHTML = `<div style="color:var(--text-muted);font-size:13px">${t('لا نتائج — لم يُفحص أي موقع ووردبريس بعد.')}</div>`;
        return;
    }
    let html = '';
    for (const sev of SEV_ORDER) {
        const rows = list.filter(f => f.severity === sev);
        if (!rows.length) continue;
        const meta = SEC_SEV[sev];
        html += `<div style="margin:14px 0 6px;font-weight:700;font-size:13px">
            ${sevDot(meta)}${escapeHtml(meta.label)} <span style="color:var(--text-muted)">(${rows.length})</span></div>`;
        html += rows.map(f => `
            <div class="card" style="padding:12px;margin-bottom:8px;border-inline-start:3px solid var(--${meta.cls === 'ok' ? 'success' : meta.cls === 'critical' ? 'danger' : meta.cls === 'warning' ? 'warning' : 'info'}, var(--border))">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
                    <div style="font-weight:700;font-size:13.5px">${escapeHtml(f.title)}</div>
                    ${scopeBadge(f)}
                </div>
                ${f.detail ? `<div style="font-size:12px;color:var(--text-secondary);line-height:1.9;margin-top:4px">${escapeHtml(f.detail)}</div>` : ''}
                ${evidenceHtml(f.evidence)}
                ${f.advice ? `<div style="font-size:12px;margin-top:6px;color:var(--text-muted)">↪ ${escapeHtml(f.advice)}</div>` : ''}
            </div>`).join('');
    }
    el.innerHTML = html;
}

// ── 3) المواقع ───────────────────────────────────────────────────────────────
function renderSites(d) {
    const sites = d?.sites || [];
    const el = document.getElementById('sec-sites');
    if (!sites.length) {
        el.innerHTML = `<div style="color:var(--text-muted);font-size:13px">${t('لا مواقع ووردبريس مكتشفة على هذا السيرفر.')}</div>`;
        return;
    }
    // الحقل الغائب (نتيجة مخزَّنة من إصدار أقدم) = مفحوص؛ false الصريحة وحدها = لم يُفحص
    const dash = `<span class="status-badge status-info" title="${t('لم يُفحص هذا الموقع')}">—</span>`;
    const core = s => {
        const c = s.core || {};
        if (s.scanned === false) return dash;
        if (c.available !== true) return `<span class="status-badge status-info" title="${escapeHtml(c.reason || '')}">${t('لم يُفحص')}</span>`;
        const bad = Number(c.modified_count || 0) + Number(c.missing_count || 0);
        return bad === 0
            ? `<span class="status-badge status-ok">${t('سليمة ({0} ملف)', Number(c.checked || 0))}</span>`
            : `<span class="status-badge status-danger">${t('{0} ملف مختلف من {1}', bad, Number(c.checked || 0))}</span>`;
    };
    const own = s => {
        const o = s.ownership || {};
        if (s.scanned === false) return dash;
        if (o.available !== true) return `<span class="status-badge status-info" title="${escapeHtml(o.reason || '')}">${t('لم يُفحص')}</span>`;
        return Number(o.total || 0) === 0
            ? `<span class="status-badge status-ok">${t('سليمة')}</span>`
            : `<span class="status-badge status-warn">${t('{0} ملف بمالك آخر', Number(o.total))}</span>`;
    };
    const unused = s => {
        if (s.scanned === false) return dash;
        if (s.active_source === null || s.active_source === undefined) {
            return `<span class="status-badge status-info" title="${escapeHtml(s.active_reason || t('المفعَّل يُقرأ من قاعدة بيانات الموقع'))}">${t('غير محدَّد')}</span>`;
        }
        const n = [...(s.plugins || []), ...(s.themes || [])].filter(i => i.active === false).length;
        return n === 0 ? `<span class="status-badge status-ok">${t('لا شيء')}</span>`
                       : `<span class="status-badge status-warn">${t('{0} غير مستخدم', n)}</span>`;
    };
    const exposed = s => {
        const e = s.exposed || {};
        if (s.scanned === false) return dash;
        if (e.available !== true) return `<span class="status-badge status-info">${t('لم يُفحص')}</span>`;
        const n = (e.found || []).length;
        return n === 0 ? `<span class="status-badge status-ok">${t('لا شيء ({0} مسار)', Number(e.checked || 0))}</span>`
                       : `<span class="status-badge status-danger">${t('{0} مكشوف', n)}</span>`;
    };
    // PHP في uploads: حارس المجلد المعتاد (index.php فارغ) ليس باباً خلفياً — يُفصل عن الكود
    const uploads = s => {
        if (s.scanned === false) return dash;
        const all = s.uploads_php || [];
        const real = all.filter(f => f.benign !== true).length;
        const guards = all.length - real;
        if (real > 0) {
            return `<span class="status-badge status-danger">${t('{0} فيه كود', real)}</span>`
                + (guards ? ` <span class="status-badge status-info" style="font-size:10.5px">${t('+{0} حارس', guards)}</span>` : '');
        }
        return guards > 0
            ? `<span class="status-badge status-info" title="${t('index.php فارغ لمنع سرد المجلد')}">${t('{0} حارس معتاد', guards)}</span>`
            : `<span class="status-badge status-ok">${t('لا شيء')}</span>`;
    };
    const wp = s => {
        if (s.is_wordpress === true) {
            return `<span title="${escapeHtml(s.wp_detect || '')}">${escapeHtml(s.wp_version || t('نعم'))}</span>`;
        }
        return `<span class="status-badge status-info">${t('ليس ووردبريس')}</span>`;
    };
    el.innerHTML = `<table class="audit-table sec-table">
        <thead><tr>
            <th>${t('الموقع')}</th><th>${t('المستخدم')}</th><th>${t('ووردبريس')}</th><th>${t('سلامة النواة')}</th>
            <th>${t('الملكية')}</th><th>${t('غير المستخدم')}</th><th>${t('PHP في uploads')}</th><th>${t('ملفات مكشوفة')}</th>
        </tr></thead><tbody>${sites.map(s => `<tr${s.scanned === false ? ' style="opacity:.75"' : ''}>
            <td class="mono">${escapeHtml(s.domain)}${s.scanned !== false ? ''
                : `<div style="font-size:11px;color:var(--${s.skip_severity === 'info' ? 'text-muted' : 'warning'});line-height:1.7;white-space:normal;max-width:360px">
                    ${t('{0}لم يُفحص: {1}', s.skip_severity === 'info' ? '' : icon('alert', 'ico-xs') + ' ', escapeHtml(s.skip_reason || t('بلا سبب مسجَّل')))}</div>`}</td>
            <td class="mono">${escapeHtml(s.user)}</td>
            <td>${wp(s)}</td>
            <td>${core(s)}</td>
            <td>${own(s)}</td>
            <td>${unused(s)}</td>
            <td>${uploads(s)}</td>
            <td>${exposed(s)}</td>
        </tr>`).join('')}</tbody></table>
        <div style="font-size:11.5px;color:var(--text-muted);margin-top:8px;line-height:1.8">
            ${t('كل دومين على السيرفر مذكور أعلاه. الصف الذي يقول «لم يُفحص» ومعه سببه')}
            <strong>${t('ليس موقعاً سليماً')}</strong> ${t('— أصلِح السبب ثم أعد الفحص.')}
        </div>`;
}

// ── 4) التمويه ───────────────────────────────────────────────────────────────
function renderCloaking(c, mode) {
    const badge = document.getElementById('sec-cloak-mode');
    if (badge) {
        badge.className = 'status-badge ' + (mode === 'block' ? 'status-warn' : 'status-ok');
        badge.textContent = mode === 'block' ? t('الحظر التلقائي مُفعَّل') : t('تنبيه فقط (الافتراضي)');
    }
    const el = document.getElementById('sec-cloak');
    if (!c) {
        el.innerHTML = `<div style="color:var(--text-muted);font-size:13px">
            ${t('لم يُشغَّل فحص التمويه بعد. اضغط «فحص التمويه الآن» — يستغرق وقتاً لأنه يطلب كل عنوان أربع مرات، ولا يعمل تلقائياً إطلاقاً.')}</div>`;
        return;
    }
    const when = c.generated_at ? t('آخر فحص: {0}', escapeHtml(c.generated_at)) : '';
    const list = c.findings || [];
    const rows = list.length ? list.map(f => {
        const meta = SEC_SEV[f.severity] || SEC_SEV.info;
        return `<div class="card" style="padding:10px;margin-bottom:8px">
            <div style="display:flex;justify-content:space-between;gap:8px;align-items:flex-start">
                <div style="font-weight:700;font-size:13px">${sevDot(meta)}${escapeHtml(f.title)}</div>
                <span class="status-badge status-info mono" style="font-size:11px">${escapeHtml(f.domain || '')}${f.url ? ' ' + escapeHtml(f.url) : ''}</span>
            </div>
            ${evidenceHtml(f.evidence)}
            ${f.advice ? `<div style="font-size:12px;margin-top:6px;color:var(--text-muted)">↪ ${escapeHtml(f.advice)}</div>` : ''}
        </div>`;
    }).join('') : `<div style="color:var(--text-muted);font-size:13px">${t('لا فروق بين الهويات على العناوين المفحوصة.')}</div>`;

    const smap = (c.sites || []).map(s => {
        const m = s.sitemap || {};
        if (m.available !== true) {
            return `<div class="mono" style="font-size:11.5px;color:var(--text-muted)">${escapeHtml(s.domain)} — ${escapeHtml(m.reason || t('لا خريطة'))}</div>`;
        }
        return `<div class="mono" style="font-size:11.5px">${t('{0} — خريطة: {1} عنوان {2} {3}', escapeHtml(s.domain), Number(m.url_count || 0), m.first_run ? t('· بصمة مرجعية سُجِّلت') : m.changed ? t('· تغيّرت عن آخر فحص') : t('· لم تتغيّر'), (m.external_hosts || []).length ? `· <span style="color:var(--danger)">${t('مضيفون خارجيون: {0}', escapeHtml((m.external_hosts || []).map(h => h.host).join(', ')))}</span>` : '')}</div>`;
    }).join('');

    el.innerHTML = `<div style="font-size:11.5px;color:var(--text-muted);margin-bottom:8px">${when}
        ${c.cached ? t(' (نتيجة محفوظة — لم يُطلب أي عنوان الآن)') : ''}</div>
        ${rows}
        <div style="margin-top:10px">${smap}</div>
        ${c.disclaimer ? `<div style="font-size:11.5px;color:var(--text-muted);margin-top:10px;line-height:1.8">ℹ ${escapeHtml(c.disclaimer)}</div>` : ''}`;
}

async function runCloaking() {
    const btn = document.getElementById('sec-cloak-btn');
    const ok = await showConfirm(t('فحص التمويه الآن'),
        t('سيطلب رعد الصفحة الرئيسية وعيّنة من مقالات كل موقع أربع مرات لكل عنوان (Googlebot، ')
        + t('سطح مكتب، جوال، بلا User-Agent). قد يستغرق دقيقة أو أكثر. لا يُحجب شيء تلقائياً.'));
    if (!ok) return;
    btn.disabled = true;
    btn.textContent = t('جارٍ الفحص…');
    try {
        const d = await API.runCloakingScan(null);
        renderCloaking(d, d.mode);
        showToast(t('انتهى فحص التمويه'), 'success');
    } catch (err) {
        showToast(t('فشل فحص التمويه: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('فحص التمويه الآن');
    }
}

// ── 5) الحماية الأساسية ──────────────────────────────────────────────────────
function renderBaseline(b) {
    baseline = b;
    selectedLevel = b.level;
    selectedItems = new Set(b.selected || []);
    document.getElementById('sec-base-count').textContent =
        Number(b.changes || 0) === 0 ? t('لا شيء يحتاج تغييراً') : t('{0} بنداً يحتاج تغييراً', Number(b.changes));

    const levels = (b.levels || []).map(l => `
        <label class="security-level ${l.id === selectedLevel ? 'active' : ''}" data-level="${escapeHtml(l.id)}"
               style="display:flex;gap:10px;align-items:flex-start;cursor:pointer;padding:10px">
            <input type="radio" name="sec-level" value="${escapeHtml(l.id)}" ${l.id === selectedLevel ? 'checked' : ''}>
            <div style="flex:1">
                <div style="font-weight:700;font-size:13px">${escapeHtml(l.id)}${l.default ? t(' — الافتراضي') : ''}</div>
                <div class="mono" style="font-size:11px;color:var(--danger);margin:4px 0">${t('يحجب: {0}', escapeHtml((l.funcs || []).join(', ')))}</div>
                <div style="font-size:11.5px;color:var(--text-secondary);line-height:1.8">${escapeHtml(l.breaks)}</div>
            </div>
        </label>`).join('');

    const items = (b.items || []).map(it => {
        const st = STATE_LABEL[it.state] || STATE_LABEL.unknown;
        return `
        <tr>
            <td><label style="display:flex;gap:8px;align-items:center;cursor:pointer">
                <input type="checkbox" class="sec-item" value="${escapeHtml(it.key)}" ${it.selected ? 'checked' : ''}>
                <span style="font-weight:600">${escapeHtml(it.label)}</span>
                ${it.risky ? `<span class="status-badge status-warn" style="font-size:10.5px">${t('قد يغيّر سلوك موقع')}</span>` : ''}
            </label></td>
            <td class="mono" style="font-size:11.5px">${escapeHtml(it.current)}</td>
            <td class="mono" style="font-size:11.5px">${escapeHtml(it.new)}</td>
            <td><span class="status-badge ${st.cls}">${escapeHtml(st.label)}</span></td>
            <td style="font-size:11.5px;color:var(--text-secondary);line-height:1.8">
                ${escapeHtml(it.reason)}
                <div style="color:var(--text-muted);margin-top:4px">${t('قد يعطّل: {0}', escapeHtml(it.breaks))}</div>
                ${it.detail ? `<div style="color:var(--text-muted);margin-top:4px">${escapeHtml(it.detail)}</div>` : ''}
            </td>
        </tr>`;
    }).join('');

    const notProtected = (b.not_protected || []).map(x => `<div>• ${escapeHtml(x)}</div>`).join('');

    document.getElementById('sec-baseline').innerHTML = `
        <div style="font-size:12px;color:var(--text-secondary);line-height:1.9;margin-bottom:12px">
            ${escapeHtml(b.reversible)}<br>
            <strong>${escapeHtml(b.cache_warning)}</strong>
        </div>
        <div style="font-weight:700;font-size:13px;margin:10px 0 6px">${t('مستوى الدوال المعطَّلة')}</div>
        <div class="security-levels" id="sec-levels" style="display:grid;gap:8px;margin-bottom:14px">${levels}</div>
        <div style="font-weight:700;font-size:13px;margin:10px 0 6px">${t('البنود — الحالي ← الجديد')}</div>
        <div style="overflow-x:auto"><table class="data-table" style="width:100%;font-size:12.5px">
            <thead><tr><th>${t('البند')}</th><th>${t('الحالي')}</th><th>${t('الجديد')}</th><th>${t('الحالة')}</th><th>${t('السبب')}</th></tr></thead>
            <tbody>${items}</tbody></table></div>
        <div style="margin-top:14px;font-size:11.5px;color:var(--text-muted);line-height:1.8">
            <div style="font-weight:700;margin-bottom:4px">${t('ما لا يحميه هذا التحصين:')}</div>${notProtected}</div>
        <div style="display:flex;gap:8px;margin-top:14px">
            <button class="btn btn-ghost" id="sec-base-report">${t('تحديث التقرير')}</button>
            <button class="btn btn-danger" id="sec-base-apply">${t('تطبيق الحماية الأساسية')}</button>
        </div>
        <div id="sec-base-result" style="margin-top:12px"></div>`;

    document.getElementById('sec-levels')?.addEventListener('change', e => {
        if (e.target?.name === 'sec-level') {
            selectedLevel = e.target.value;
            loadBaseline();
        }
    });
    document.getElementById('sec-baseline')?.addEventListener('change', e => {
        if (e.target?.classList?.contains('sec-item')) {
            if (e.target.checked) selectedItems.add(e.target.value);
            else selectedItems.delete(e.target.value);
        }
    });
    document.getElementById('sec-base-report')?.addEventListener('click', () => loadBaseline());
    document.getElementById('sec-base-apply')?.addEventListener('click', applyBaseline);
}

async function loadBaseline() {
    try {
        const items = selectedItems.size ? [...selectedItems] : null;
        const b = await API.getSecurityBaseline(selectedLevel, items);
        renderBaseline(b);
    } catch (err) {
        document.getElementById('sec-baseline').innerHTML =
            `<div style="color:var(--danger);font-size:13px">${t('فشل تحميل التقرير: {0}', escapeHtml(err.message))}</div>`;
    }
}

async function applyBaseline() {
    const items = [...selectedItems];
    if (!items.length) { showToast(t('اختر بنداً واحداً على الأقل'), 'warn'); return; }
    const risky = (baseline?.items || []).filter(i => i.risky && selectedItems.has(i.key));
    let body = t('المستوى: {0} · البنود: {1}. كل ملف يُعدَّل تُؤخَذ له نسخة احتياطية.', selectedLevel, items.length);
    if (risky.length || selectedLevel === 'strict') {
        body += t('\n\nتنبيه: ') + (selectedLevel === 'strict' ? t('المستوى strict قد يعطّل إضافات شرعية. ') : '')
            + risky.map(r => `${r.label} — ${r.breaks}`).join(' | ');
    }
    if (!await showConfirm(t('تطبيق الحماية الأساسية'), body)) return;

    const btn = document.getElementById('sec-base-apply');
    btn.disabled = true;
    btn.textContent = t('جارٍ التطبيق…');
    const out = document.getElementById('sec-base-result');
    try {
        let res;
        try {
            res = await API.applySecurityBaseline({ level: selectedLevel, items });
        } catch (err) {
            // 422 ببوابة الخطر: نعيد الإرسال بتأكيد صريح بعد أن يرى المستخدم الأسباب
            if (err?.data?.needs_confirm) {
                const msgs = (err.data.risk?.messages || []).join('\n');
                if (!await showConfirm(t('تأكيد صريح مطلوب'), msgs || err.message)) throw err;
                res = await API.applySecurityBaseline({ level: selectedLevel, items, confirm_risk: true });
            } else {
                throw err;
            }
        }
        const resultHtml = (res.parsed || []).map(it => {
            const st = STATE_LABEL[it.state] || STATE_LABEL.unknown;
            return `<div style="font-size:12px;margin-bottom:4px">
                <span class="status-badge ${st.cls}">${escapeHtml(st.label)}</span>
                <span class="mono">${escapeHtml(it.key)}</span> — ${escapeHtml(it.detail)}</div>`;
        }).join('') + `<div style="font-size:12px;color:var(--warning);margin-top:8px">
            ${icon('alert', 'ico-xs')} ${escapeHtml(res.cache_warning || '')}</div>`;
        showToast(t('طُبِّقت الحماية الأساسية'), 'success');
        // التقرير يُعاد بناؤه أولاً (يمسح الحاوية)، ثم تُكتب النتيجة في الحاوية الجديدة —
        // وإلا اختفت نتيجة التطبيق من أمام المستخدم بعد لحظة بلا سبب ظاهر
        await loadBaseline();
        const fresh = document.getElementById('sec-base-result');
        if (fresh) { fresh.innerHTML = resultHtml; }
        loadScan(true);
        return;
    } catch (err) {
        out.innerHTML = `<div style="color:var(--danger);font-size:12.5px">${t('فشل: {0}', escapeHtml(err.message))}</div>`;
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تطبيق الحماية الأساسية');
    }
}

// ── التحميل ──────────────────────────────────────────────────────────────────
async function loadScan(refresh) {
    const age = document.getElementById('sec-scan-age');
    const btn = document.getElementById('sec-rescan-btn');
    if (btn) { btn.disabled = true; }
    if (age) { age.textContent = refresh ? t('جارٍ الفحص…') : t('جارٍ التحميل…'); }
    try {
        const d = await API.getSecurityScan(refresh);
        scanData = d;
        if (age) {
            age.className = 'status-badge ' + (d.cached ? 'status-info' : 'status-ok');
            age.textContent = d.cached
                ? t('نتيجة محفوظة (عمرها {0} ث)', Number(d.cache_age_s || 0))
                : t('فحص جديد — {0} ms', Number(d.duration_ms || 0));
        }
        renderPosture(d);
        renderFindings(d);
        const un = Number(d?.summary?.sites_unscanned || 0);
        const hdr = document.querySelector('#sec-sites')?.closest('.card')?.querySelector('.card-title');
        if (hdr) {
            hdr.textContent = t('المواقع — {0} مفحوص', Number(d?.summary?.sites_scanned || 0))
                + (un > 0 ? t(' · {0} لم يُفحص', un) : '');
        }
        renderSites(d);
        renderCloaking(d.cloaking_last, d.cloaking_mode);
        loadStatusCards();
    } catch (err) {
        if (age) { age.className = 'status-badge status-danger'; age.textContent = t('فشل الفحص'); }
        document.getElementById('sec-findings').innerHTML =
            `<div style="color:var(--danger);font-size:13px">${t('فشل فحص الأمان: {0}', escapeHtml(err.message))}</div>`;
    } finally {
        if (btn) { btn.disabled = false; }
    }
}

async function loadStatusCards() {
    try {
        const data = await API.getDisableFunctions();
        const msEl = document.getElementById('modsec-status');
        if (msEl) msEl.outerHTML = data?.modsecurity === 'on'
            ? `<span id="modsec-status" class="status-badge status-ok">${t('نشط (حجب)')}</span>`
            : data?.modsecurity === 'learning'
            ? `<span id="modsec-status" class="status-badge status-info">${t('وضع التعلّم (تسجيل فقط)')}</span>`
            : `<span id="modsec-status" class="status-badge status-warn">${t('غير نشط')}</span>`;
        const f2 = document.getElementById('fail2ban-status');
        if (f2) f2.outerHTML = data?.fail2ban === 'active'
            ? `<span id="fail2ban-status" class="status-badge status-ok">${t('نشط')}</span>`
            : `<span id="fail2ban-status" class="status-badge status-warn">${t('غير نشط')}</span>`;
    } catch { /* صامت: بطاقتا الحالة ثانويتان */ }
}
