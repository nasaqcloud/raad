/**
 * optimize.js — معالج «حسّن كل شيء»: فحص واحد ← خطة ← زر واحد.
 * كل خطوة مختارة تُنفَّذ كمهمة مستقلة بسجل حي وصفّ في سجل التغييرات، واحدة بعد أخرى:
 * فشل خطوة لا يوقف ما بعدها (إلا ما يعتمد عليها، مثل كاش الصفحات بلا Nginx).
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { icon } from '../icons.js';
import { t } from '../i18n.js';

const OP_AREA_ICON = { sysctl: 'cpu', disk: 'disk', db: 'db', webserver: 'globe', cache: 'bolt', security: 'shield', ssl: 'lock' };
const OP_RISK = {
    safe:   { cls: 'good', label: t('آمن') },
    reload: { cls: 'info', label: t('يعيد تحميل خدمة') },
    ports:  { cls: 'warn', label: t('ينقل المنفذين 80/443') },
};
const OP_STATE = {
    queued:  { cls: '',     label: t('في الانتظار') },
    running: { cls: 'info', label: t('قيد التنفيذ') },
    done:    { cls: 'good', label: t('تم') },
    failed:  { cls: 'bad',  label: t('فشل') },
    skipped: { cls: 'warn', label: t('تُخطّي') },
};

let opGen = 0;
let opPlan = null;
let opBusy = false;
let opResult = null;   // نتائج آخر تنفيذ — تبقى ظاهرة بعد إعادة الفحص

export function initOptimize(container) {
    const gen = ++opGen;
    opPlan = null;
    opBusy = false;
    container.innerHTML = buildHTML();
    const onClick = (e) => onOpClick(e, gen);
    const onChange = (e) => { if (e.target.closest('[data-op-pick]')) updateGo(); };
    container.addEventListener('click', onClick);
    container.addEventListener('change', onChange);
    container.addEventListener('viewleave', () => {
        opGen++;
        container.removeEventListener('click', onClick);
        container.removeEventListener('change', onChange);
    }, { once: true });
    loadPlan(gen, false);
}

function buildHTML() {
    return `
    <div class="card op-hero">
        <div class="op-hero-main">
            <div>
                <div class="op-title">${icon('play')}${t('حسّن كل شيء بضغطة')}</div>
                <p class="op-lead">${t('فحص واحد يمرّ على كل أدوات رعد: النواة، القرص، قاعدة البيانات، الويب سيرفر، الكاش، التحصين وشهادات SSL. تختار ما تريد، وزر واحد ينفّذه خطوة بعد خطوة، لكل خطوة سجل حي ونسخة احتياطية في سجل التغييرات.')}</p>
            </div>
            <div class="op-hero-actions">
                <button type="button" class="btn btn-primary op-go" id="op-go" disabled>${t('حسّن الآن')}</button>
                <button type="button" class="btn btn-ghost btn-sm" id="op-rescan">${icon('refresh', 'ico-sm')}${t('أعد الفحص')}</button>
            </div>
        </div>
        <div class="op-stats" id="op-stats"></div>
        <div id="op-result"></div>
    </div>
    <div id="op-body"><div class="card"><div class="op-muted">${t('جارٍ فحص السيرفر… (قراءة فقط، لا يتغيّر شيء)')}</div></div></div>
    <style>
    .op-hero { margin-bottom:20px; }
    .op-hero-main { display:flex; gap:16px; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; }
    .op-title { display:flex; gap:8px; align-items:center; font-size:18px; font-weight:800; }
    .op-lead { font-size:12.5px; color:var(--text-secondary); margin:6px 0 0; line-height:1.8; max-width:760px; }
    .op-hero-actions { display:flex; flex-direction:column; gap:8px; align-items:stretch; min-width:180px; }
    .op-go { font-size:15px; padding:11px 22px; }
    .op-stats { display:flex; gap:10px; flex-wrap:wrap; margin-top:14px; }
    .op-stat { background:var(--bg-input); border:1px solid var(--border); border-radius:10px; padding:8px 14px; font-size:12.5px; color:var(--text-secondary); }
    .op-stat b { font-size:18px; font-family:var(--font-mono); margin-inline-end:6px; color:var(--text-primary); }
    .op-muted { color:var(--text-muted); font-size:12.5px; }
    .op-sec { font-size:13px; font-weight:700; margin:22px 0 10px; color:var(--text-secondary); }
    .op-step { display:grid; grid-template-columns:auto 1fr auto; gap:12px; align-items:start; padding:14px 16px; margin-bottom:10px; }
    .op-step.off { opacity:.6; }
    .op-step input[type=checkbox] { width:18px; height:18px; margin-top:3px; accent-color:var(--accent); }
    .op-step-title { display:flex; gap:8px; align-items:center; font-weight:700; font-size:14px; flex-wrap:wrap; }
    .op-badge { font-size:10.5px; padding:1px 8px; border-radius:20px; border:1px solid currentColor; font-weight:600; white-space:nowrap; }
    .op-good { color:var(--success); } .op-warn { color:var(--warning); } .op-bad { color:var(--danger); } .op-info { color:var(--info); }
    .op-change { display:grid; grid-template-columns:auto 1fr; gap:3px 10px; font-size:12px; margin-top:8px; }
    .op-change span { color:var(--text-muted); }
    .op-change div { word-break:break-word; }
    .op-why { font-size:12px; color:var(--text-secondary); margin-top:8px; line-height:1.75; }
    .op-more { margin-top:6px; font-size:11.5px; }
    .op-more summary { cursor:pointer; color:var(--text-muted); }
    .op-more pre { background:var(--code-bg, var(--bg-input)); border:1px solid var(--border); border-radius:8px; padding:8px; margin:6px 0 0;
                   direction:ltr; text-align:left; white-space:pre-wrap; word-break:break-all; font-size:11px; }
    .op-state { font-size:11.5px; font-weight:700; white-space:nowrap; }
    .op-list { display:grid; gap:0; }
    .op-row { display:flex; gap:10px; align-items:center; padding:9px 4px; border-bottom:1px solid var(--border); font-size:12.5px; }
    .op-row:last-child { border-bottom:0; }
    .op-row .op-row-t { font-weight:600; min-width:200px; display:flex; gap:6px; align-items:center; }
    .op-row .op-row-d { color:var(--text-secondary); flex:1; line-height:1.7; }
    .op-summary { margin-top:14px; padding:10px 14px; border-radius:10px; border:1px solid var(--border); background:var(--bg-input); font-size:12.5px; line-height:1.9; }
    </style>`;
}

function el(id) { return document.getElementById(id); }

async function loadPlan(gen, refresh) {
    const btn = el('op-rescan');
    if (btn) btn.disabled = true;
    try {
        const p = await API.getOptimizePlan(refresh);
        if (gen !== opGen) return;
        opPlan = p;
        render();
    } catch (e) {
        if (gen !== opGen) return;
        el('op-body').innerHTML = `<div class="card"><div class="op-bad" style="font-size:12.5px">${escapeHtml(e?.message || String(e))}</div></div>`;
    } finally {
        if (gen === opGen && el('op-rescan')) el('op-rescan').disabled = opBusy;
    }
}

function render() {
    const p = opPlan;
    const steps = p.steps || [];
    const todo = steps.filter(s => s.status === 'todo');
    const okS = steps.filter(s => s.status === 'ok');
    const man = steps.filter(s => s.status === 'manual');
    const at = new Date((p.generated_at || 0) * 1000).toLocaleTimeString();
    el('op-stats').innerHTML = `
        <div class="op-stat"><b class="${todo.length ? 'op-warn' : 'op-good'}">${todo.length}</b>${t('تحسين متاح')}</div>
        <div class="op-stat"><b class="op-good">${okS.length}</b>${t('مضبوط أصلاً')}</div>
        <div class="op-stat"><b class="${man.length ? 'op-info' : ''}">${man.length}</b>${t('يحتاج قرارك')}</div>
        <div class="op-stat">${t('آخر فحص: {0}', `<bdi dir="ltr">${escapeHtml(at)}</bdi>`)}</div>`;

    const stepCard = (s) => {
        const r = OP_RISK[s.risk] || OP_RISK.safe;
        // نتيجة التنفيذ تظهر في الملخص أعلاه؛ بعد إعادة الفحص البطاقة تعرض الحالة الجديدة فقط
        return `<div class="card op-step${s.default ? '' : ' off'}" data-step="${escapeHtml(s.id)}">
            <input type="checkbox" data-op-pick="${escapeHtml(s.id)}" ${s.default ? 'checked' : ''} ${opBusy ? 'disabled' : ''} aria-label="${escapeHtml(s.title)}">
            <div>
                <div class="op-step-title">${icon(OP_AREA_ICON[s.area] || 'settings', 'ico-sm')}${escapeHtml(s.title)}
                    <span class="op-badge op-${r.cls}">${escapeHtml(r.label)}</span>
                    ${s.needs ? `<span class="op-badge op-info">${escapeHtml(t('يعتمد على خطوة Nginx'))}</span>` : ''}</div>
                <div class="op-change">
                    <span>${t('الآن')}</span><div>${escapeHtml(s.current || '—')}</div>
                    <span>${t('بعد')}</span><div class="op-good">${escapeHtml(s.proposed || '—')}</div>
                </div>
                <div class="op-why">${escapeHtml(s.why || '')}</div>
                <details class="op-more"><summary>${t('ما الذي سيُنفَّذ وكيف أتراجع؟')}</summary>
                    <pre>${escapeHtml((s.commands || []).join('\n'))}</pre>
                    <div class="op-why">${t('التراجع')}: ${escapeHtml(s.undo || '—')}</div>
                </details>
            </div>
            <div id="op-st-${escapeHtml(s.id)}"></div>
        </div>`;
    };
    const row = (s, extra = '') => `<div class="op-row">
        <div class="op-row-t">${icon(OP_AREA_ICON[s.area] || 'settings', 'ico-sm')}${escapeHtml(s.title)}</div>
        <div class="op-row-d">${escapeHtml(s.status === 'ok' ? (s.current || '') : (s.why || ''))}</div>${extra}</div>`;

    el('op-body').innerHTML = `
        ${todo.length ? `<div class="op-sec">${t('التحسينات المتاحة — اختر ما تريد')}</div>${todo.map(stepCard).join('')}`
            : `<div class="card"><div class="op-good" style="font-weight:700">${icon('checkc', 'ico-sm')} ${t('لا تحسين متاح — كل ما يضبطه المعالج مضبوط.')}</div></div>`}
        ${man.length ? `<div class="op-sec">${t('يحتاج قرارك — لا يتخذه المعالج عنك')}</div>
            <div class="card op-list">${man.map(s => row(s, s.link ? `<button type="button" class="btn btn-ghost btn-sm" data-op-open="${escapeHtml(s.link)}">${t('افتح')}</button>` : '')).join('')}</div>` : ''}
        ${okS.length ? `<div class="op-sec">${t('مضبوط أصلاً')}</div><div class="card op-list">${okS.map(s => row(s, `<span class="op-good">${icon('check', 'ico-sm')}</span>`)).join('')}</div>` : ''}
        <p class="op-muted" style="margin-top:14px;line-height:1.8">${t('ما لا يلمسه المعالج أبداً: حد عمليات PHP-FPM لكل موقع (يُضبط من تبويب PHP لأنه يعتمد على زيارات كل موقع)، إعادة تشغيل MariaDB، حذف بيانات من قواعد البيانات، والبنود الأمنية التي قد تكسر موقعاً.')}</p>`;
    updateGo();
    renderResult();
}

function picked() {
    return [...document.querySelectorAll('[data-op-pick]')].filter(c => c.checked).map(c => c.dataset.opPick);
}

function updateGo() {
    const n = picked().length;
    document.querySelectorAll('[data-op-pick]').forEach(c => c.closest('.op-step')?.classList.toggle('off', !c.checked));
    const go = el('op-go');
    if (!go) return;
    go.disabled = opBusy || n === 0;
    go.textContent = opBusy ? t('جارٍ التحسين…') : (n ? t('حسّن الآن ({0})', n) : t('حسّن الآن'));
}

function setState(id, st) {
    opResult.states[id] = st;
    const box = el(`op-st-${id}`);
    if (box) box.innerHTML = `<span class="op-state op-${OP_STATE[st].cls}">${escapeHtml(OP_STATE[st].label)}</span>`;
}

function renderResult() {
    const box = el('op-result');
    if (!box) return;
    if (!opResult?.finished) { box.innerHTML = ''; return; }
    const lines = opResult.order.map(id => {
        const st = OP_STATE[opResult.states[id]];
        const note = opResult.notes[id] ? ` — ${escapeHtml(opResult.notes[id])}` : '';
        return `<div><span class="op-${st.cls}" style="font-weight:700">${escapeHtml(st.label)}</span> · ${escapeHtml(opResult.titles[id])}${note}</div>`;
    }).join('');
    const c = Object.values(opResult.states);
    box.innerHTML = `<div class="op-summary">
        <div style="font-weight:700;margin-bottom:4px">${t('النتيجة: نجح {0}، فشل {1}، تُخطّي {2}', c.filter(x => x === 'done').length, c.filter(x => x === 'failed').length, c.filter(x => x === 'skipped').length)}</div>
        ${lines}
        <div class="op-muted" style="margin-top:6px">${t('كل خطوة لها صف في المراقبة ← سجل التغييرات، ومنه التراجع عن الملفات التي عدّلتها.')}</div></div>`;
}

async function runAll(gen) {
    if (opBusy || !opPlan) return;
    const ids = picked();
    const steps = (opPlan.steps || []).filter(s => s.status === 'todo' && ids.includes(s.id));
    if (!steps.length) return;
    const ports = steps.some(s => s.risk === 'ports');
    const ok = await showConfirm(t('تنفيذ {0} خطوة', steps.length),
        steps.map((s, i) => `${i + 1}. ${s.title}`).join('\n') + '\n\n'
        + (ports ? t('خطوة Nginx تنقل المنفذين 80/443 إلى Nginx وتفحص كل الدومينات، وتعيد Apache تلقائياً إن فشل أي منها. قد تنقطع الاتصالات لثوانٍ.') + '\n\n' : '')
        + t('الخطوات تُنفَّذ واحدة بعد أخرى، وفشل خطوة لا يلغي ما نجح قبلها. متابعة؟'));
    if (!ok || gen !== opGen) return;

    opBusy = true;
    opResult = { states: {}, notes: {}, titles: {}, order: steps.map(s => s.id), finished: false };
    steps.forEach(s => { opResult.titles[s.id] = s.title; });
    document.querySelectorAll('[data-op-pick]').forEach(c => { c.disabled = true; });
    el('op-rescan').disabled = true;
    steps.forEach(s => setState(s.id, 'queued'));
    updateGo();

    for (const s of steps) {
        if (gen !== opGen) return;
        if (s.needs && opResult.states[s.needs] !== 'done') {
            setState(s.id, 'skipped');
            opResult.notes[s.id] = t('يحتاج نجاح خطوة Nginx أولاً');
            continue;
        }
        setState(s.id, 'running');
        el(`op-st-${s.id}`)?.closest('.op-step')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        try {
            await runLiveJob({ title: s.title, start: () => API.optimizeStep({ id: s.id, async: true }) });
            setState(s.id, 'done');
        } catch (e) {
            setState(s.id, 'failed');
            opResult.notes[s.id] = (e?.message || '').slice(0, 220);
        }
    }
    if (gen !== opGen) return;
    opBusy = false;
    opResult.finished = true;
    const failed = Object.values(opResult.states).filter(x => x === 'failed').length;
    showToast(failed ? t('انتهى التحسين مع {0} خطوة فاشلة — راجع النتيجة', failed) : t('اكتمل التحسين'), failed ? 'error' : 'success');
    await loadPlan(gen, true);
}

async function onOpClick(e, gen) {
    if (e.target.closest('#op-go')) { runAll(gen); return; }
    if (e.target.closest('#op-rescan')) {
        if (opBusy) return;
        opResult = null;
        el('op-body').innerHTML = `<div class="card"><div class="op-muted">${t('جارٍ فحص السيرفر… (قراءة فقط، لا يتغيّر شيء)')}</div></div>`;
        loadPlan(gen, true);
        return;
    }
    const open = e.target.closest('[data-op-open]');
    if (open) {
        const v = open.dataset.opOpen;
        document.querySelector(`.raad-nav-btn[data-view="${CSS.escape(v)}"], .nav-item[data-view="${CSS.escape(v)}"]`)?.click();
    }
}
