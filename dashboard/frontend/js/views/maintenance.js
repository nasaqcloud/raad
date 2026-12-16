/**
 * maintenance.js — تبويب «الصيانة»: ما كان صاحب السيرفر يحتاج أدوات أخرى من أجله.
 *   SSL لكل دومين + AutoSSL بضغطة · تحليل سجلات الوصول · طابور البريد · تنظيف القرص ·
 *   ضبط النواة (sysctl) · محرر قواعد Nginx الخاصة مع اختبار قبل الحفظ.
 * كل إجراء يغيّر شيئاً يمر بتأكيد صريح، والطويل منها يعمل كمهمة بسجل حي.
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t } from '../i18n.js';

const MT_SSL = {
    expired:     { cls: 'bad',  label: t('منتهية') },
    critical:    { cls: 'bad',  label: t('تنتهي خلال أيام') },
    mismatch:    { cls: 'bad',  label: t('لا تغطي الدومين') },
    self_signed: { cls: 'warn', label: t('موقّعة ذاتياً') },
    warning:     { cls: 'warn', label: t('قريبة الانتهاء') },
    ok:          { cls: 'good', label: t('سليمة') },
};
const MT_BOTS = {
    human: t('زوار'), search: t('محركات بحث'), ai: t('زواحف ذكاء اصطناعي'), seo: t('أدوات SEO'),
    script: t('سكربتات وأدوات'), bot: t('بوتات أخرى'), empty: t('بلا User-Agent'),
};
const MT_DISK = {
    journal:        { label: t('سجلات systemd (journal)'), hint: t('يُبقي آخر 200 MB') },
    pkg_cache:      { label: t('كاش الحزم (dnf/yum)'),    hint: t('يُعاد تنزيله عند الحاجة') },
    rotated_logs:   { label: t('سجلات قديمة مدوّرة'),     hint: t('مضغوطة أو مؤرّخة، أقدم من 7 أيام') },
    tmp:            { label: t('ملفات مؤقتة'),            hint: t('/tmp و/var/tmp — لم تُستعمل منذ 10 أيام') },
    core_dumps:     { label: t('تفريغات الانهيار'),        hint: '/var/lib/systemd/coredump' },
    raad_snapshots: { label: t('نسخ رعد الاحتياطية القديمة'), hint: t('أقدم من 30 يوماً — لن يمكن التراجع عن تغييرات أقدم') },
};
const MT_NGINX = {
    custom_rules: { label: t('قواعد كل الدومينات (server)'), hint: t('تُدرج داخل كل server: location، return، if، add_header…') },
    custom_http:  { label: t('إعدادات عامة (http)'),        hint: t('على مستوى http: map، limit_req_zone، upstream، geo…') },
};

let mtGen = 0;
let mtBusy = false;
let mtMail = null;
let mtNginxFile = 'custom_rules';
let mtNginxOrig = '';

export function initMaintenance(container) {
    const gen = ++mtGen;
    mtBusy = false;
    mtMail = null;
    mtNginxFile = 'custom_rules';
    container.innerHTML = buildHTML();
    const onClick = (e) => onMtClick(e, gen);
    container.addEventListener('click', onClick);
    container.addEventListener('viewleave', () => {
        mtGen++;
        container.removeEventListener('click', onClick);
    }, { once: true });
    loadSsl(gen);
    loadMail(gen);
    loadDisk(gen);
    loadSysctl(gen);
    loadLogSources(gen);
    loadNginx(gen);
}

function card(id, title, lead, actions = '') {
    return `<div class="card mt-card" id="mt-${id}">
        <div class="card-header mt-head"><div class="card-title">${title}</div><div class="mt-actions">${actions}</div></div>
        <p class="mt-lead">${lead}</p>
        <div class="mt-body" id="mt-${id}-body"><div class="mt-muted">${t('جارٍ الفحص…')}</div></div>
    </div>`;
}

function buildHTML() {
    return `
    ${card('ssl', t('شهادات SSL — متى تنتهي كل شهادة؟'),
        t('نقرأ الشهادة المثبّتة لكل دومين من cPanel. AutoSSL يجدّد قبل الانتهاء بنحو 30 يوماً، فشهادة تحت 20 يوماً تعني أن التجديد التلقائي يفشل.'),
        `<button type="button" class="btn btn-primary btn-sm" id="mt-autossl" disabled>${t('شغّل AutoSSL الآن')}</button>
         <button type="button" class="btn btn-ghost btn-sm" data-reload="ssl">${t('تحديث')}</button>`)}
    ${card('logs', t('تحليل سجلات الوصول'),
        t('من يضرب السيرفر، وأين، وبأي نتيجة: أكثر IPs والروابط، أخطاء 404 و5xx، البوتات وزواحف الذكاء الاصطناعي، ومحاولات تخمين wp-login ومسح الملفات الحساسة. يُقرأ آخر 32 MB من السجل.'),
        `<select id="mt-log-src" class="mt-select"></select>
         <button type="button" class="btn btn-primary btn-sm" id="mt-log-go" disabled>${t('حلّل')}</button>`)}
    ${card('mail', t('طابور البريد (Exim)'),
        t('طابور يكبر فجأة هو أوضح علامة على حساب مخترق يرسل سبام — والمرسل الأعلى هو أول خيط. الرسائل المجمّدة لن تُسلَّم أبداً.'),
        `<button type="button" class="btn btn-ghost btn-sm" data-reload="mail">${t('تحديث')}</button>`)}
    ${card('disk', t('مساحة القرص والتنظيف'),
        t('كل هدف أدناه آمن للحذف ولا يمسّ مواقع العملاء ولا /home ولا السجلات الحالية. الحجم المعروض هو بالضبط ما سيُحذف.'),
        `<button type="button" class="btn btn-ghost btn-sm" data-reload="disk">${t('تحديث')}</button>`)}
    ${card('sysctl', t('ضبط نواة لينكس (sysctl) لسيرفر ويب'),
        t('قيم الشبكة والذاكرة الافتراضية مصمّمة لجهاز مكتبي لا لسيرفر يستقبل آلاف الاتصالات. لا نخفض قيمة رفعتها أنت، والقيم السابقة تُحفظ للتراجع.'),
        `<button type="button" class="btn btn-primary btn-sm" id="mt-sysctl-apply" disabled>${t('طبّق المقترح')}</button>
         <button type="button" class="btn btn-ghost btn-sm" id="mt-sysctl-revert" disabled>${t('تراجع')}</button>`)}
    ${card('nginx', t('قواعد Nginx الخاصة'),
        t('رعد يعيد توليد إعداد Nginx كل دقيقة، فالتعديل اليدوي على nginx.conf يضيع. هذان الملفان لا يلمسهما المولّد أبداً. الحفظ يمر عبر nginx -t أولاً: أي خطأ يُرفض ويبقى الإعداد السابق يعمل.'),
        `<select id="mt-nginx-file" class="mt-select">${Object.entries(MT_NGINX).map(([k, v]) => `<option value="${k}">${escapeHtml(v.label)}</option>`).join('')}</select>`)}
    <style>
    .mt-card { margin-bottom:20px; }
    .mt-head { flex-wrap:wrap; gap:10px; }
    .mt-actions { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    .mt-lead { font-size:12.5px; color:var(--text-secondary); margin:0 0 12px; line-height:1.7; }
    .mt-muted { color:var(--text-muted); font-size:12.5px; }
    .mt-mono { font-family:var(--font-mono); direction:ltr; unicode-bidi:isolate; }
    .mt-select { background:var(--bg-input); border:1px solid var(--border); border-radius:8px; padding:5px 9px; color:var(--text-primary); font-size:12.5px; max-width:320px; }
    .mt-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(140px, 1fr)); gap:10px; margin-bottom:12px; }
    .mt-stat { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:9px 12px; }
    .mt-stat b { display:block; font-size:19px; font-family:var(--font-mono); }
    .mt-stat span { font-size:11.5px; color:var(--text-muted); }
    .mt-good { color:var(--success); } .mt-warn { color:var(--warning); } .mt-bad { color:var(--danger); }
    .mt-badge { font-size:10.5px; padding:1px 8px; border-radius:20px; border:1px solid currentColor; white-space:nowrap; }
    .mt-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:12px; }
    .mt-box { border:1px solid var(--border); border-radius:10px; overflow:hidden; min-width:0; }
    .mt-box-title { font-size:12px; font-weight:700; padding:8px 11px; background:var(--bg-input); border-bottom:1px solid var(--border); }
    .mt-scroll { max-height:340px; overflow:auto; }
    table.mt-table { width:100%; border-collapse:collapse; font-size:12px; }
    table.mt-table th, table.mt-table td { padding:6px 10px; border-bottom:1px solid var(--border); text-align:start; }
    table.mt-table th { color:var(--text-secondary); font-weight:600; font-size:11.5px; background:var(--bg-card); position:sticky; top:0; }
    table.mt-table td.mt-num { font-family:var(--font-mono); white-space:nowrap; }
    table.mt-table td.mt-path { font-family:var(--font-mono); direction:ltr; word-break:break-all; font-size:11.5px; }
    .mt-bar { height:8px; border-radius:5px; background:var(--border); overflow:hidden; min-width:80px; }
    .mt-bar i { display:block; height:100%; }
    .mt-row-actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; }
    .mt-note { font-size:11.5px; color:var(--text-muted); margin-top:8px; line-height:1.7; }
    .mt-editor { width:100%; min-height:300px; box-sizing:border-box; background:var(--code-bg, var(--bg-input)); color:var(--text-primary);
                 border:1px solid var(--border); border-radius:10px; padding:12px; font-family:var(--font-mono); font-size:12.5px;
                 line-height:1.6; direction:ltr; text-align:left; tab-size:4; resize:vertical; }
    .mt-out { background:var(--code-bg, var(--bg-input)); border:1px solid var(--border); border-radius:8px; padding:10px; font-size:11.5px;
              max-height:240px; overflow:auto; white-space:pre-wrap; direction:ltr; margin-top:10px; }
    .mt-out.bad { border-color:var(--danger); }
    </style>`;
}

// ── مساعدات ─────────────────────────────────────────────────────────────────
function el(id) { return document.getElementById(id); }
function bytes(n) {
    n = Number(n) || 0;
    if (n >= 1073741824) return `${(n / 1073741824).toFixed(1)} GB`;
    if (n >= 1048576) return `${(n / 1048576).toFixed(1)} MB`;
    if (n >= 1024) return `${Math.round(n / 1024)} KB`;
    return `${n} B`;
}
// أرقام بوحدات (71.6 MB، 32768 60999) تنقلب في سياق RTL بلا عزل اتجاه
function L(s) { return `<bdi dir="ltr">${s}</bdi>`; }
function num(n) { return n == null ? '—' : Number(n).toLocaleString('en-US'); }
function stat(value, label, cls = '') { return `<div class="mt-stat"><b class="${cls}">${L(escapeHtml(String(value)))}</b><span>${escapeHtml(label)}</span></div>`; }
function topTable(title, rows, opts = {}) {
    if (!rows?.length) return '';
    const max = Math.max(...rows.map(r => r.count), 1);
    const body = rows.map(r => `<tr>
        <td class="${opts.path ? 'mt-path' : (opts.plain ? '' : 'mt-mono')}">${escapeHtml(opts.label ? opts.label(r) : r.name)}</td>
        <td class="mt-num">${num(r.count)}</td>
        <td><div class="mt-bar"><i style="width:${(r.count / max * 100).toFixed(1)}%;background:var(--accent)"></i></div></td>
    </tr>`).join('');
    return `<div class="mt-box"><div class="mt-box-title">${escapeHtml(title)}</div><div class="mt-scroll"><table class="mt-table"><tbody>${body}</tbody></table></div></div>`;
}
function fail(id, e) {
    const b = el(`mt-${id}-body`);
    if (b) b.innerHTML = `<div class="mt-bad" style="font-size:12.5px">${escapeHtml(e?.message || String(e))}</div>`;
}

async function job(title, start, gen, after) {
    if (mtBusy) return;
    mtBusy = true;
    try {
        await runLiveJob({ title, start });
        if (gen === mtGen) showToast(t('اكتمل: {0}', title), 'success');
    } catch (e) {
        if (gen === mtGen) showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        mtBusy = false;
        if (gen === mtGen && after) after(gen);
    }
}

// ── SSL ─────────────────────────────────────────────────────────────────────
async function loadSsl(gen) {
    try {
        const d = await API.getMaintSsl();
        if (gen !== mtGen) return;
        const c = d.counts || {};
        const bad = (c.expired || 0) + (c.critical || 0) + (c.mismatch || 0);
        const rows = (d.certificates || []).map(x => {
            const s = MT_SSL[x.status] || MT_SSL.ok;
            return `<tr>
                <td class="mt-mono">${escapeHtml(x.domain)}</td>
                <td>${escapeHtml(x.issuer || '—')}</td>
                <td class="mt-num">${escapeHtml(x.not_after)}</td>
                <td class="mt-num mt-${s.cls}">${num(x.days_left)}</td>
                <td><span class="mt-badge mt-${s.cls}">${escapeHtml(s.label)}</span></td>
            </tr>`;
        }).join('');
        const unsec = (d.unsecured || []).map(u => `<tr><td class="mt-mono">${escapeHtml(u.domain)}</td><td>${escapeHtml(u.user)}</td><td>${escapeHtml(u.type)}</td></tr>`).join('');
        el('mt-ssl-body').innerHTML = `
            <div class="mt-stats">
                ${stat(c.total || 0, t('شهادة مثبّتة'))}
                ${stat(bad, t('منتهية أو تنتهي خلال 7 أيام أو لا تغطي الدومين'), bad ? 'mt-bad' : 'mt-good')}
                ${stat((c.warning || 0) + (c.self_signed || 0), t('قريبة الانتهاء أو موقّعة ذاتياً'), (c.warning || c.self_signed) ? 'mt-warn' : 'mt-good')}
                ${stat(c.unsecured || 0, t('دومين بلا SSL'), c.unsecured ? 'mt-warn' : 'mt-good')}
            </div>
            ${rows ? `<div class="mt-box"><div class="mt-scroll"><table class="mt-table">
                <thead><tr><th>${t('الدومين')}</th><th>${t('جهة الإصدار')}</th><th>${t('تنتهي في')}</th><th>${t('أيام')}</th><th>${t('الحالة')}</th></tr></thead>
                <tbody>${rows}</tbody></table></div></div>` : `<div class="mt-muted">${t('لا شهادات في /var/cpanel/ssl/apache_tls')}</div>`}
            ${unsec ? `<div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('دومينات بلا SSL — AutoSSL يصدر لها إن كان DNS يشير إلى هذا السيرفر')}</div>
                <div class="mt-scroll"><table class="mt-table"><tbody>${unsec}</tbody></table></div></div>` : ''}`;
        el('mt-autossl').disabled = !d.autossl;
    } catch (e) { if (gen === mtGen) fail('ssl', e); }
}

// ── سجلات الوصول ────────────────────────────────────────────────────────────
async function loadLogSources(gen) {
    try {
        const d = await API.getMaintLogSources();
        if (gen !== mtGen) return;
        const src = d.sources || [];
        el('mt-log-src').innerHTML = src.map(s => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.label)} — \u2066${bytes(s.size)}\u2069</option>`).join('');
        el('mt-log-go').disabled = !src.length;
        el('mt-logs-body').innerHTML = src.length
            ? `<div class="mt-muted">${t('اختر سجلاً واضغط «حلّل».')}</div>`
            : `<div class="mt-muted">${t('لا سجلات وصول: لا /var/log/nginx/access.log ولا domlogs.')}</div>`;
    } catch (e) { if (gen === mtGen) fail('logs', e); }
}

async function analyzeLog(gen) {
    const src = el('mt-log-src')?.value;
    if (!src) return;
    el('mt-log-go').disabled = true;
    el('mt-logs-body').innerHTML = `<div class="mt-muted">${t('جارٍ التحليل…')}</div>`;
    try {
        const r = await API.getMaintLogs(src);
        if (gen !== mtGen) return;
        const st = r.status || {};
        const bots = Object.entries(r.bots || {}).filter(([, v]) => v > 0)
            .map(([k, v]) => ({ name: MT_BOTS[k] || k, count: v })).sort((a, b) => b.count - a.count);
        const sus = (r.suspicious || []).map(s => `<tr>
            <td class="mt-mono">${escapeHtml(s.ip)}</td>
            <td class="mt-num">${num(s.wp_login)}</td><td class="mt-num">${num(s.xmlrpc)}</td><td class="mt-num">${num(s.probe)}</td>
            <td class="mt-mono" style="font-size:11px">csf -d ${escapeHtml(s.ip)}</td></tr>`).join('');
        const slow = (r.slowest || []).map(s => `<tr><td class="mt-path">${escapeHtml(s.name)}</td><td class="mt-num">${s.avg_s}s</td><td class="mt-num">${s.max_s}s</td><td class="mt-num">${num(s.count)}</td></tr>`).join('');
        el('mt-logs-body').innerHTML = `
            <div class="mt-stats">
                ${stat(num(r.requests), t('طلب في الجزء المقروء'))}
                ${stat(`${r.error_pct ?? 0}%`, t('أخطاء الخادم 5xx'), (r.error_pct || 0) >= 1 ? 'mt-bad' : 'mt-good')}
                ${stat(`${r.bot_pct ?? 0}%`, t('من البوتات والأدوات'), (r.bot_pct || 0) >= 50 ? 'mt-warn' : '')}
                ${stat(r.cache_hit_pct == null ? '—' : `${r.cache_hit_pct}%`, t('إصابة كاش Nginx'))}
                ${stat(num(r.peak_per_min), t('ذروة الطلبات في الدقيقة'))}
                ${stat(bytes(r.bytes), t('حجم الردود'))}
            </div>
            <div class="mt-note">${t('من {0} إلى {1}', L(escapeHtml(r.first || '—')), L(escapeHtml(r.last || '—')))}${r.partial ? ' · ' + t('آخر {0} من ملف حجمه {1}', L(bytes(r.read_bytes)), L(bytes(r.size_bytes))) : ''}
                · 2xx ${num(st['2xx'] || 0)} · 3xx ${num(st['3xx'] || 0)} · 4xx ${num(st['4xx'] || 0)} · 5xx ${num(st['5xx'] || 0)}</div>
            ${sus ? `<div class="mt-box" style="margin:12px 0"><div class="mt-box-title mt-bad">${t('IPs مشبوهة — تخمين كلمات سر أو مسح ملفات حساسة')}</div>
                <div class="mt-scroll"><table class="mt-table"><thead><tr><th>IP</th><th>wp-login POST</th><th>xmlrpc POST</th><th>${t('مسح')}</th><th>${t('للحظر')}</th></tr></thead><tbody>${sus}</tbody></table></div></div>` : ''}
            <div class="mt-grid" style="margin-top:12px">
                ${topTable(t('أكثر IPs'), r.top_ips)}
                ${topTable(t('أكثر الدومينات'), r.top_hosts)}
                ${topTable(t('أكثر الروابط'), r.top_paths, { path: true })}
                ${topTable(t('أكثر روابط 404'), r.top_404, { path: true })}
                ${topTable(t('روابط أخطاء 5xx'), r.top_5xx, { path: true })}
                ${topTable(t('أصناف الزوار'), bots, { plain: true })}
                ${topTable(t('أكثر البوتات'), r.top_bots)}
                ${slow ? `<div class="mt-box"><div class="mt-box-title">${t('أبطأ الروابط (متوسط زمن الرد)')}</div><div class="mt-scroll"><table class="mt-table">
                    <thead><tr><th>${t('الرابط')}</th><th>${t('متوسط')}</th><th>${t('أقصى')}</th><th>${t('طلبات')}</th></tr></thead><tbody>${slow}</tbody></table></div></div>` : ''}
            </div>`;
    } catch (e) {
        if (gen === mtGen) fail('logs', e);
    } finally {
        if (gen === mtGen) el('mt-log-go').disabled = false;
    }
}

// ── البريد ──────────────────────────────────────────────────────────────────
function age(s) {
    if (s >= 86400) return t('{0} يوم', Math.floor(s / 86400));
    if (s >= 3600) return t('{0} ساعة', Math.floor(s / 3600));
    return t('{0} دقيقة', Math.max(1, Math.floor(s / 60)));
}

async function loadMail(gen) {
    try {
        const d = await API.getMaintMail();
        if (gen !== mtGen) return;
        mtMail = d;
        if (!d.available) {
            el('mt-mail-body').innerHTML = `<div class="mt-muted">${escapeHtml(d.reason || t('Exim غير متاح'))}</div>`;
            return;
        }
        const senders = (d.top_senders || []).map(s => `<tr>
            <td class="mt-mono">${escapeHtml(s.name)}</td><td class="mt-num">${num(s.count)}</td>
            <td>${s.removable ? `<button type="button" class="btn btn-ghost btn-sm" data-mail-sender="${escapeHtml(s.name)}">${t('احذف رسائله')}</button>` : ''}</td></tr>`).join('');
        const oldest = (d.oldest || []).map(m => `<tr>
            <td class="mt-num">${escapeHtml(m.age)}</td><td class="mt-mono">${escapeHtml(m.sender)}</td>
            <td class="mt-path">${escapeHtml(m.rcpt)}</td><td>${m.frozen ? `<span class="mt-badge mt-warn">${t('مجمّدة')}</span>` : ''}</td></tr>`).join('');
        el('mt-mail-body').innerHTML = `
            <div class="mt-stats">
                ${stat(num(d.total), t('رسالة في الطابور'), d.total >= 500 ? 'mt-bad' : (d.total >= 50 ? 'mt-warn' : 'mt-good'))}
                ${stat(num(d.frozen), t('مجمّدة'), d.frozen ? 'mt-warn' : '')}
                ${stat(num(d.bounces), t('ارتدادات (المرسل <>)'))}
                ${stat(d.oldest_s ? age(d.oldest_s) : '—', t('عمر أقدم رسالة'))}
            </div>
            ${d.truncated ? `<div class="mt-note">${t('الطابور كبير — حُلّل أول {0} رسالة فقط.', num(d.parsed))}</div>` : ''}
            <div class="mt-row-actions">
                <button type="button" class="btn btn-primary btn-sm" data-mail="flush" ${d.total ? '' : 'disabled'}>${t('حاول التسليم الآن')}</button>
                <button type="button" class="btn btn-ghost btn-sm" data-mail="rm_frozen" ${d.frozen ? '' : 'disabled'}>${t('احذف المجمّدة')}</button>
                <button type="button" class="btn btn-ghost btn-sm" data-mail="rm_bounces" ${d.bounces ? '' : 'disabled'}>${t('احذف الارتدادات')}</button>
            </div>
            ${d.total ? `<div class="mt-grid" style="margin-top:12px">
                ${senders ? `<div class="mt-box"><div class="mt-box-title">${t('أكثر المرسلين')}</div><div class="mt-scroll"><table class="mt-table"><tbody>${senders}</tbody></table></div></div>` : ''}
                ${topTable(t('نطاقات المستلمين'), d.rcpt_domains)}
            </div>
            ${oldest ? `<div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('أقدم الرسائل')}</div><div class="mt-scroll"><table class="mt-table">
                <thead><tr><th>${t('العمر')}</th><th>${t('المرسل')}</th><th>${t('إلى')}</th><th></th></tr></thead><tbody>${oldest}</tbody></table></div></div>` : ''}` : ''}`;
    } catch (e) { if (gen === mtGen) fail('mail', e); }
}

async function mailAction(action, sender, gen) {
    const texts = {
        flush:      [t('تسليم الطابور الآن'), t('سيحاول Exim تسليم كل الرسائل فوراً. الرسائل التي ترفضها الوجهة تبقى في الطابور. متابعة؟')],
        rm_frozen:  [t('حذف الرسائل المجمّدة'), t('الرسائل المجمّدة فشل تسليمها نهائياً ولن تُسلَّم. ستُحذف من الطابور (قائمة معرّفاتها تُحفظ). متابعة؟')],
        rm_bounces: [t('حذف الارتدادات'), t('رسائل الارتداد (المرسل <>) العالقة غالباً ردود على سبام لم يرسله أحد من عملائك. ستُحذف. متابعة؟')],
        rm_sender:  [t('حذف رسائل {0}', sender), t('ستُحذف كل رسائل {0} من الطابور نهائياً. إن كان الحساب مخترقاً فغيّر كلمة سره أولاً، وإلا سيعود الطابور للامتلاء. متابعة؟', sender)],
    };
    const [title, body] = texts[action];
    if (!await showConfirm(title, body)) return;
    await job(title, () => API.maintMailAction({ action, sender, async: true }), gen, loadMail);
}

// ── القرص ───────────────────────────────────────────────────────────────────
async function loadDisk(gen) {
    try {
        const d = await API.getMaintDisk();
        if (gen !== mtGen) return;
        const mounts = (d.mounts || []).map(m => {
            const cls = m.used_pct >= 90 ? 'var(--danger)' : (m.used_pct >= 75 ? 'var(--warning)' : 'var(--success)');
            return `<tr><td class="mt-mono">${escapeHtml(m.mount)}</td><td class="mt-num">${L(`${bytes(m.used)} / ${bytes(m.size)}`)}</td>
                <td style="width:40%"><div class="mt-bar"><i style="width:${m.used_pct || 0}%;background:${cls}"></i></div></td><td class="mt-num">${L(`${m.used_pct ?? '—'}%`)}</td></tr>`;
        }).join('');
        const targets = Object.entries(d.targets || {}).map(([k, v]) => {
            const meta = MT_DISK[k] || { label: k, hint: '' };
            return `<tr><td><b>${escapeHtml(meta.label)}</b><div class="mt-note" style="margin:2px 0 0">${escapeHtml(meta.hint)}</div></td>
                <td class="mt-num">${v.available === false ? '—' : L(bytes(v.bytes))}</td>
                <td class="mt-num">${v.files ? t('{0} ملف', num(v.files)) : ''}</td>
                <td><button type="button" class="btn btn-ghost btn-sm" data-disk="${k}" ${v.bytes > 0 ? '' : 'disabled'}>${t('نظّف')}</button></td></tr>`;
        }).join('');
        const big = (d.big_logs || []).map(b => `<tr><td class="mt-path">${escapeHtml(b.path)}</td><td class="mt-num">${L(bytes(b.bytes))}</td></tr>`).join('');
        el('mt-disk-body').innerHTML = `
            ${mounts ? `<div class="mt-box"><table class="mt-table"><tbody>${mounts}</tbody></table></div>` : ''}
            <div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('قابل للاسترداد بأمان: {0}', L(bytes(d.reclaimable)))}</div>
                <table class="mt-table"><tbody>${targets}</tbody></table></div>
            ${big ? `<div class="mt-box" style="margin-top:12px"><div class="mt-box-title">${t('أكبر ملفات السجل الحالية (أكثر من 50 MB) — لا تُحذف تلقائياً')}</div>
                <div class="mt-scroll"><table class="mt-table"><tbody>${big}</tbody></table></div></div>` : ''}`;
    } catch (e) { if (gen === mtGen) fail('disk', e); }
}

async function diskClean(target, gen) {
    const meta = MT_DISK[target] || { label: target, hint: '' };
    if (!await showConfirm(t('تنظيف: {0}', meta.label), t('{0}. الحذف نهائي. متابعة؟', meta.hint))) return;
    await job(t('تنظيف: {0}', meta.label), () => API.maintDiskClean({ target, async: true }), gen, loadDisk);
}

// ── sysctl ──────────────────────────────────────────────────────────────────
async function loadSysctl(gen) {
    try {
        const d = await API.getMaintSysctl();
        if (gen !== mtGen) return;
        const rows = (d.keys || []).map(k => `<tr>
            <td class="mt-mono">${escapeHtml(k.key)}</td>
            <td class="mt-num">${L(escapeHtml(k.current ?? '—'))}</td>
            <td class="mt-num ${k.change ? 'mt-good' : ''}">${k.available ? L(escapeHtml(k.recommended)) : '—'}</td>
            <td>${!k.available ? `<span class="mt-badge mt-warn">${t('غير متاح')}</span>` : (k.change ? `<span class="mt-badge mt-good">${t('سيتغيّر')}</span>` : `<span class="mt-badge">${t('مضبوط')}</span>`)}</td>
            <td style="font-size:11.5px;color:var(--text-secondary);min-width:240px">${escapeHtml(k.why)}</td></tr>`).join('');
        const n = Object.keys(d.changes || {}).length;
        el('mt-sysctl-body').innerHTML = `
            <div class="mt-note" style="margin:0 0 10px">${n ? t('{0} قيمة ستتغيّر.', n) : t('كل القيم مضبوطة.')}
                ${d.bbr ? '' : t('BBR غير متاح في هذه النواة، فلا نقترحه.')}
                ${d.writable === false ? '<span class="mt-warn">' + t('يبدو أن هذا VPS حاوية لا تسمح بتغيير النواة — بعض القيم قد تُرفض.') + '</span>' : ''}</div>
            <div class="mt-box"><div class="mt-scroll" style="max-height:none"><table class="mt-table">
                <thead><tr><th>${t('المفتاح')}</th><th>${t('الحالي')}</th><th>${t('المقترح')}</th><th></th><th>${t('لماذا')}</th></tr></thead>
                <tbody>${rows}</tbody></table></div></div>`;
        el('mt-sysctl-apply').disabled = n === 0;
        el('mt-sysctl-revert').disabled = !d.applied;
    } catch (e) { if (gen === mtGen) fail('sysctl', e); }
}

async function sysctlAction(action, gen) {
    if (mtBusy) return;
    const ok = await showConfirm(action === 'apply' ? t('تطبيق ضبط النواة') : t('التراجع عن ضبط النواة'),
        action === 'apply'
            ? t('ستُطبَّق القيم فوراً بلا إعادة تشغيل، وتُكتب في /etc/sysctl.d/90-raad.conf لتبقى بعد الإقلاع. القيم الحالية تُحفظ للتراجع. متابعة؟')
            : t('ستُعاد القيم الأصلية المحفوظة ويُحذف /etc/sysctl.d/90-raad.conf. متابعة؟'));
    if (!ok) return;
    mtBusy = true;
    try {
        const r = await API.maintSysctl({ action });
        if (gen !== mtGen) return;
        showToast(action === 'apply' ? t('طُبّق ضبط النواة') : t('أُعيدت القيم الأصلية'), r.success ? 'success' : 'error');
    } catch (e) {
        if (gen === mtGen) showToast(e?.message || t('فشلت العملية'), 'error');
    } finally {
        mtBusy = false;
        if (gen === mtGen) loadSysctl(gen);
    }
}

// ── قواعد Nginx ─────────────────────────────────────────────────────────────
async function loadNginx(gen) {
    const file = mtNginxFile;
    try {
        const d = await API.getMaintNginx(file);
        if (gen !== mtGen || file !== mtNginxFile) return;
        mtNginxOrig = d.content || '';
        el('mt-nginx-body').innerHTML = `
            <div class="mt-note" style="margin:0 0 8px"><span class="mt-mono">${escapeHtml(d.path)}</span> — ${escapeHtml(MT_NGINX[file].hint)}
                ${d.exists ? '' : ' · ' + t('الملف غير موجود بعد — يُنشأ عند الحفظ.')}</div>
            <textarea class="mt-editor" id="mt-nginx-text" spellcheck="false" ${d.too_large ? 'readonly' : ''}>${escapeHtml(mtNginxOrig)}</textarea>
            <div class="mt-row-actions">
                <button type="button" class="btn btn-primary btn-sm" id="mt-nginx-save" ${d.nginx ? '' : 'disabled'}>${t('اختبر واحفظ')}</button>
                <button type="button" class="btn btn-ghost btn-sm" id="mt-nginx-undo">${t('تجاهل التعديلات')}</button>
                ${d.nginx ? '' : `<span class="mt-warn" style="font-size:12px">${t('Nginx غير مثبّت — لا يمكن اختبار القواعد.')}</span>`}
            </div>
            <pre class="mt-out" id="mt-nginx-out" hidden></pre>`;
    } catch (e) { if (gen === mtGen) fail('nginx', e); }
}

async function nginxSave(gen) {
    if (mtBusy) return;
    const content = el('mt-nginx-text')?.value ?? '';
    const out = el('mt-nginx-out');
    mtBusy = true;
    el('mt-nginx-save').disabled = true;
    out.hidden = false;
    out.className = 'mt-out';
    out.textContent = t('جارٍ الاختبار بـ nginx -t…');
    try {
        const r = await API.saveMaintNginx({ file: mtNginxFile, content });
        if (gen !== mtGen) return;
        out.textContent = r.output || t('حُفظ');
        mtNginxOrig = content;
        showToast(t('اجتاز nginx -t وحُفظ'), 'success');
    } catch (e) {
        if (gen !== mtGen) return;
        out.className = 'mt-out bad';
        out.textContent = `${e?.message || ''}\n\n${e?.data?.output || ''}`.trim();
        showToast(t('رُفضت القواعد — لم يتغيّر شيء'), 'error');
    } finally {
        mtBusy = false;
        const b = el('mt-nginx-save');
        if (b) b.disabled = false;
    }
}

// ── الأحداث ─────────────────────────────────────────────────────────────────
async function onMtClick(e, gen) {
    const r = e.target.closest('[data-reload]');
    if (r) {
        const k = r.dataset.reload;
        ({ ssl: loadSsl, mail: loadMail, disk: loadDisk })[k]?.(gen);
        return;
    }
    if (e.target.closest('#mt-autossl')) {
        if (await showConfirm(t('تشغيل AutoSSL الآن'), t('سيفحص cPanel كل المستخدمين ويجدّد الشهادات القريبة من الانتهاء ويصدر شهادات للدومينات بلا SSL إن أمكن التحقق منها. قد يستغرق دقائق. متابعة؟'))) {
            await job(t('تشغيل AutoSSL'), () => API.maintAutoSsl({ async: true }), gen, loadSsl);
        }
        return;
    }
    if (e.target.closest('#mt-log-go')) { analyzeLog(gen); return; }
    const m = e.target.closest('[data-mail]');
    if (m) { mailAction(m.dataset.mail, undefined, gen); return; }
    const ms = e.target.closest('[data-mail-sender]');
    if (ms) { mailAction('rm_sender', ms.dataset.mailSender, gen); return; }
    const dk = e.target.closest('[data-disk]');
    if (dk) { diskClean(dk.dataset.disk, gen); return; }
    if (e.target.closest('#mt-sysctl-apply')) { sysctlAction('apply', gen); return; }
    if (e.target.closest('#mt-sysctl-revert')) { sysctlAction('revert', gen); return; }
    if (e.target.closest('#mt-nginx-save')) { nginxSave(gen); return; }
    if (e.target.closest('#mt-nginx-undo')) { const ta = el('mt-nginx-text'); if (ta) ta.value = mtNginxOrig; return; }
}

document.addEventListener('change', (e) => {
    if (e.target?.id === 'mt-nginx-file') {
        const ta = el('mt-nginx-text');
        if (ta && ta.value !== mtNginxOrig) {
            showToast(t('لديك تعديلات غير محفوظة — احفظها أو تجاهلها أولاً'), 'info');
            e.target.value = mtNginxFile;
            return;
        }
        mtNginxFile = e.target.value in MT_NGINX ? e.target.value : 'custom_rules';
        el('mt-nginx-body').innerHTML = `<div class="mt-muted">${t('جارٍ التحميل…')}</div>`;
        loadNginx(mtGen);
    }
});
