/**
 * software.js — «البرامج والتحديثات»: رعد نفسه، إضافات Apache وPHP الأساسية، ومكوّنات السيرفر
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t } from '../i18n.js';
import { icon } from '../icons.js';

const COMPONENTS = [
    { id: 'apache',    icon: 'server', name: 'Apache (httpd)',     desc: t('ويب سيرفر Apache مع mod_rewrite وmod_security') },
    { id: 'nginx',     icon: 'bolt', name: 'Nginx',              desc: t('Nginx كـ Reverse Proxy أو Edge Server') },
    { id: 'php83',     icon: 'code', name: 'PHP 8.3 (EA4)',      desc: t('PHP {0} مع الإضافات الأساسية عبر EasyApache 4', '8.3') },
    { id: 'php84',     icon: 'code', name: 'PHP 8.4 (EA4)',      desc: t('PHP {0} مع الإضافات الأساسية عبر EasyApache 4', '8.4') },
    { id: 'php85',     icon: 'code', name: 'PHP 8.5 (EA4)',      desc: t('PHP {0} مع الإضافات الأساسية عبر EasyApache 4', '8.5') },
    { id: 'mysql',     icon: 'db', name: 'MariaDB / MySQL',   desc: t('قاعدة بيانات MariaDB أو MySQL مع InnoDB') },
    { id: 'redis',     icon: 'mem', name: 'Redis',              desc: t('كاش Object Cache وSession Storage عالي الأداء') },
    { id: 'modsec',    icon: 'shield', name: 'ModSecurity',        desc: t('جدار الحماية WAF — يبدأ بوضع التعلّم (تسجيل فقط)') },
    { id: 'fail2ban',  icon: 'lock', name: 'Fail2ban',           desc: t('حظر تلقائي لمحاولات Brute Force') },
    // memcached / imagick / wpcli / composer أُزيلت: لا سكربتات لها في الـ backend (StackController يرفضها)
];

let eaProfile = 'wordpress';
let eaData = null;
let eaSeq = 0;              // تبديل سريع بين البروفايلات: نتجاهل الاستجابة المتأخرة
let eaPicked = new Set();   // اختيارات «مخصص»

export function initSoftware(container) {
    container.innerHTML = buildHTML();
    eaProfile = 'wordpress';
    eaPicked = new Set();
    document.getElementById('install-stack-btn').addEventListener('click', installSelected);
    document.getElementById('sw-self').addEventListener('click', onSelfClick);
    const ea = document.getElementById('sw-ea');
    ea.addEventListener('click', onEaClick);
    ea.addEventListener('change', onEaChange);
    loadSelf(false);
    loadEssentials();
    loadStatus();
}

function buildHTML() {
    const cards = COMPONENTS.map(c => `
        <label class="card sw-card" for="comp-${c.id}">
            <span class="sw-ico">${icon(c.icon)}</span>
            <div class="sw-body">
                <div class="sw-name">${c.name}</div>
                <div class="sw-desc">${c.desc}</div>
                <span class="status-badge status-info sw-status" id="status-${c.id}">${t('جارٍ الفحص...')}</span>
            </div>
            <span class="toggle-switch">
                <input type="checkbox" class="comp-check" data-component="${c.id}" id="comp-${c.id}">
                <span class="toggle-slider"></span>
            </span>
        </label>
    `).join('');

    return `
    <h2 class="section-title">${t('البرامج والتحديثات')}
        <span class="section-sub">${t('إصدار رعد، وإضافات Apache وPHP، ومكوّنات السيرفر')}</span>
    </h2>

    <div class="card sw-gap" id="sw-self"><div class="sw-desc">${t('جارٍ التحميل…')}</div></div>
    <div class="card sw-gap" id="sw-ea"><div class="sw-desc">${t('جارٍ التحميل…')}</div></div>

    <div class="card sw-gap">
        <div class="sw-head">
            <div>
                <div class="card-title">${icon('box')}${t('مكوّنات السيرفر')}</div>
                <div class="sw-desc">${t('اختر ما تريد تثبيته أو ترقيته. إعادة تثبيت الموجود آمنة')}</div>
            </div>
            <button class="btn btn-primary" id="install-stack-btn">${icon('download', 'ico-sm')}${t('تثبيت المحدد')}</button>
        </div>
    </div>

    <div class="grid-2 sw-gap sw-grid">${cards}</div>

    <!-- Output -->
    <div class="card" id="install-output-card" style="display:none">
        <div class="card-title sw-out-title">${icon('file')}${t('مخرجات التثبيت')}</div>
        <pre id="install-output" class="mono sw-out"></pre>
    </div>

    <style>
    .sw-gap { margin-bottom:24px; }
    .sw-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
    .sw-actions { display:flex; flex-wrap:wrap; gap:8px; }
    .sw-grid > .card { margin-top:0; }
    .sw-card { display:flex; align-items:flex-start; gap:14px; cursor:pointer; transition:border-color .15s ease; }
    .sw-card:hover { border-color:var(--accent-border); }
    .sw-card:has(.comp-check:checked) { border-color:var(--accent); box-shadow:0 0 0 1px var(--accent); }
    .sw-ico { display:grid; place-items:center; width:40px; height:40px; flex:none; border-radius:var(--r-lg); background:var(--bg-sunken); color:var(--text-secondary); }
    .sw-body { flex:1; min-width:0; }
    .sw-name { font-weight:600; font-size:14px; }
    .sw-desc { font-size:12.5px; color:var(--text-muted); margin-top:2px; }
    .sw-status { margin-top:10px; }
    .sw-out-title { margin-bottom:12px; }
    .sw-out { margin:0; background:var(--code-bg); color:var(--code-text); padding:16px; border-radius:var(--r-md); font-size:12px; max-height:400px; overflow-y:auto; white-space:pre-wrap; direction:ltr; text-align:left; }
    .sw-self { display:flex; align-items:center; gap:14px; }
    .sw-self .sw-ico { background:var(--accent-soft, var(--bg-sunken)); color:var(--accent); }
    .sw-self .sw-name { font-size:15px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
    .sw-note { margin-top:14px; }
    .sw-profiles { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:12px; margin:16px 0; }
    .sw-profile { text-align:start; padding:12px 14px; border:1px solid var(--border); border-radius:var(--r-lg); background:var(--bg-card); color:var(--text-primary); cursor:pointer; font:inherit; }
    .sw-profile:hover { border-color:var(--accent-border); }
    .sw-profile[aria-pressed="true"] { border-color:var(--accent); box-shadow:0 0 0 1px var(--accent); }
    .sw-profile b { display:block; font-size:13.5px; }
    .sw-profile small { display:block; margin-top:2px; font-size:12px; color:var(--text-muted); }
    .sw-table-wrap { overflow-x:auto; border:1px solid var(--border); border-radius:var(--r-lg); }
    .sw-table { width:100%; border-collapse:collapse; font-size:13px; }
    .sw-table th, .sw-table td { padding:8px 12px; border-bottom:1px solid var(--border); text-align:start; }
    .sw-table tr:last-child td { border-bottom:0; }
    .sw-table th { font-size:12px; font-weight:600; color:var(--text-muted); background:var(--bg-subtle); }
    .sw-table .sw-c { text-align:center; white-space:nowrap; width:92px; }
    .sw-table label { display:flex; align-items:center; gap:8px; cursor:pointer; }
    .sw-ext { font-family:var(--font-mono, monospace); font-size:12.5px; white-space:nowrap; direction:ltr; unicode-bidi:isolate; }
    .sw-why { color:var(--text-secondary); }
    .sw-yes { color:var(--success); } .sw-add { color:var(--warning); font-weight:600; } .sw-na { color:var(--text-muted); }
    .sw-sub { font-weight:600; font-size:13px; margin:18px 0 8px; }
    .sw-foot { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-top:16px; }
    @media (max-width: 720px) { .sw-profiles { grid-template-columns:minmax(0, 1fr); } .sw-table th, .sw-table td { padding:8px 6px; } .sw-table .sw-c { width:58px; } }
    </style>`;
}

function ltr(text) {
    return `<span dir="ltr">${escapeHtml(text)}</span>`;
}

// ── رعد نفسه: الإصدار والتحديث وإعادة التثبيت والعودة ─────────────────────────
async function loadSelf(refresh) {
    let u;
    try { u = await API.getUpdateInfo(refresh); } catch (err) { u = { error: err.message }; }
    const box = document.getElementById('sw-self');
    if (!box) return;
    const badge = u.dev_build ? `<span class="status-badge status-warn">${t('نسخة تطوير')}</span>`
        : u.update_available ? `<span class="status-badge status-info">${t('متاح: {0}', ltr(`v${u.latest}`))}</span>`
        : u.latest ? `<span class="status-badge status-ok">${t('آخر إصدار')}</span>` : '';
    const sub = u.error ? escapeHtml(u.error)
        : t('التحديث وإعادة التثبيت يُبقيان إعداداتك، ويحفظ رعد نسخة من ملفاته قبلهما.');
    const canInstall = !u.dev_build && !!u.latest;
    const btns = [
        canInstall && u.update_available ? `<button type="button" class="btn btn-primary" data-self="update">${icon('download', 'ico-sm')}${t('تحديث الآن')}</button>` : '',
        canInstall && !u.update_available ? `<button type="button" class="btn btn-ghost" data-self="reinstall">${icon('refresh', 'ico-sm')}${t('إعادة التثبيت')}</button>` : '',
        u.can_rollback ? `<button type="button" class="btn btn-ghost" data-self="rollback">${t('العودة للنسخة السابقة')}</button>` : '',
        `<button type="button" class="btn btn-quiet" data-self="check">${t('فحص التحديثات')}</button>`,
    ].join('');
    const notes = [];
    if (u.dev_build) {
        notes.push(['warn', t('هذه نسخة تطوير فيها ما لم يُنشر بعد، وتحديثها من الموقع يمحوه.')]);
    }
    if (u.last && u.last.ok === false) {
        notes.push(['error', t('آخر محاولة تحديث فشلت، وأعاد رعد ملفاته كما كانت. السجل: {0}', ltr('/opt/raad/data/self-update/last.log'))]);
    }
    box.innerHTML = `
        <div class="sw-head">
            <div class="sw-self">
                <span class="sw-ico">${icon('bolt')}</span>
                <div>
                    <div class="sw-name">${t('رعد')} ${ltr(`v${u.current || '—'}`)} ${badge}</div>
                    <div class="sw-desc">${sub}</div>
                </div>
            </div>
            <div class="sw-actions">${btns}</div>
        </div>
        ${notes.map(([k, text]) => `<div class="callout ${k} sw-note">${icon(k === 'warn' ? 'info' : 'alert')}<div>${text}</div></div>`).join('')}`;
}

async function onSelfClick(e) {
    const btn = e.target.closest('[data-self]');
    if (!btn) return;
    const action = btn.dataset.self;
    if (action === 'check') {
        btn.disabled = true;
        await loadSelf(true);
        showToast(t('اكتمل الفحص'), 'success');
        return;
    }
    const [title, text] = {
        update:    [t('تحديث رعد'), t('يُنزَّل الإصدار الجديد وتُفحص بصمته، ثم يُستبدل رعد وتبقى إعداداتك. قد تنقطع اللوحة ثواني، والمواقع لا تتأثر.')],
        reinstall: [t('إعادة تثبيت رعد'), t('تُنزَّل ملفات رعد من جديد وتُستبدل الموجودة، وتبقى إعداداتك. يفيد إن تلف ملف أو عُدّل. قد تنقطع اللوحة ثواني.')],
        rollback:  [t('العودة للنسخة السابقة'), t('تعود ملفات رعد كما كانت قبل آخر تحديث، وتبقى إعداداتك.')],
    }[action];
    if (!await showConfirm(title, text, { safe: action !== 'rollback' })) return;
    btn.disabled = true;
    try {
        await runLiveJob({ title, maxPollErrors: 90 }, () => API.selfUpdate(action));
        showToast(t('اكتمل. تُعاد الصفحة الآن…'), 'success');
        setTimeout(() => window.location.reload(), 1800);
    } catch (err) {
        showToast(t('لم يكتمل: {0}', err.message), 'error');
        loadSelf(false);
    }
}

// ── الإضافات الأساسية ─────────────────────────────────────────────────────────
async function loadEssentials() {
    const seq = ++eaSeq;
    let d;
    try {
        // «مخصص»: نطلب حالة كل القائمة ثم يختار المستخدم منها
        const items = eaProfile === 'custom' && eaData?.catalog ? eaData.catalog.map(c => c.id) : [];
        d = await API.getEssentials(eaProfile, items);
    } catch (err) {
        d = { available: false, reason: err.message };
    }
    if (seq !== eaSeq || !document.getElementById('sw-ea')) return;
    eaData = { ...d, catalog: d.catalog || eaData?.catalog };
    renderEssentials();
}

function stateCell(state) {
    if (state === 'installed') return `<span class="sw-yes" title="${t('مثبّتة')}">${icon('check', 'ico-sm')}</span>`;
    if (state === 'missing') return `<span class="sw-add">${t('ناقصة')}</span>`;
    return `<span class="sw-na" title="${t('غير متاحة في مستودع cPanel لهذا الإصدار')}">—</span>`;
}

// الحزم التي سيثبّتها الزر الآن
function eaToInstall() {
    const d = eaData;
    const php = (d.php || []).flatMap(v => v.items)
        .filter(i => i.state === 'missing' && (eaProfile !== 'custom' || eaPicked.has(i.id)));
    return [...(d.apache || []).filter(i => i.state === 'missing'), ...php];
}

function renderEssentials() {
    const box = document.getElementById('sw-ea');
    const d = eaData;
    const head = `<div class="card-title">${icon('spark')}${t('الإضافات الأساسية لـ Apache وPHP')}</div>
        <div class="sw-desc">${t('لا تعرف ما المهم في EasyApache؟ اختر نوع مواقعك ويعرض رعد الناقص وسبب أهميته.')}</div>`;
    if (!d.available) {
        box.innerHTML = `${head}<div class="callout warn sw-note">${icon('info')}<div>${escapeHtml(d.reason || t('تعذّر الفحص'))}</div></div>`;
        return;
    }
    const custom = eaProfile === 'custom';
    const profiles = Object.entries(d.profiles).map(([id, p]) => `
        <button type="button" class="sw-profile" data-profile="${escapeHtml(id)}" aria-pressed="${id === eaProfile}">
            <b>${escapeHtml(p.name)}</b><small>${escapeHtml(p.desc)}</small></button>`).join('');
    const rows = (d.php[0]?.items || []).map((first, n) => {
        const name = `<span class="sw-ext">${escapeHtml(first.id)}</span>`;
        return `<tr>
            <td>${custom ? `<label><input type="checkbox" data-ext="${escapeHtml(first.id)}" ${eaPicked.has(first.id) ? 'checked' : ''}>${name}</label>` : name}</td>
            <td class="sw-why">${escapeHtml(first.why)}</td>
            ${d.php.map(v => `<td class="sw-c">${stateCell(v.items[n].state)}</td>`).join('')}</tr>`;
    }).join('');
    const apache = d.apache.map(i => `<tr><td><span class="sw-ext">${escapeHtml(i.id)}</span></td>
        <td class="sw-why">${escapeHtml(i.why)}</td><td class="sw-c">${stateCell(i.state)}</td></tr>`).join('');
    const apacheMissing = d.apache.some(i => i.state === 'missing');

    box.innerHTML = `${head}
        <div class="sw-profiles" role="group" aria-label="${t('نوع المواقع')}">${profiles}</div>
        ${d.php.length ? `<div class="sw-table-wrap"><table class="sw-table">
            <thead><tr><th>${t('الإضافة')}</th><th>${t('ما فائدتها')}</th>${d.php.map(v => `<th class="sw-c">PHP ${escapeHtml(v.version)}</th>`).join('')}</tr></thead>
            <tbody>${rows}</tbody></table></div>`
        : `<div class="callout info">${icon('info')}<div>${t('لا يوجد إصدار PHP مثبّت من EasyApache 4. ثبّت واحدًا من المكوّنات في الأسفل.')}</div></div>`}
        <details ${apacheMissing ? 'open' : ''}><summary class="sw-sub">${t('وحدات Apache')} (${d.apache.filter(i => i.state === 'installed').length}/${d.apache.length})</summary>
            <div class="sw-table-wrap"><table class="sw-table"><tbody>${apache}</tbody></table></div></details>
        <div class="sw-foot">
            <div class="sw-desc" id="sw-ea-sum"></div>
            <div class="sw-actions">
                ${d.last ? `<button type="button" class="btn btn-ghost" data-ea="undo">${t('إزالة ما أضافه رعد ({0})', d.last.added.length)}</button>` : ''}
                <button type="button" class="btn btn-primary" data-ea="apply"></button>
            </div>
        </div>`;
    updateEaButton();
}

function updateEaButton() {
    const n = eaToInstall().length;
    const btn = document.querySelector('#sw-ea [data-ea="apply"]');
    const sum = document.getElementById('sw-ea-sum');
    if (!btn || !sum) return;
    const nothingPicked = eaProfile === 'custom' && eaPicked.size === 0;
    btn.disabled = n === 0 || nothingPicked;
    btn.innerHTML = `${icon('download', 'ico-sm')}${n === 0 || nothingPicked ? t('تثبيت الناقص') : t('تثبيت الناقص ({0})', n)}`;
    sum.textContent = nothingPicked ? t('اختر إضافة واحدة على الأقل')
        : n === 0 ? t('كل الإضافات المختارة مثبّتة.')
        : t('إضافة فقط: لا يحذف رعد شيئًا، ولا يغيّر إصدار PHP لأي موقع.');
}

function onEaChange(e) {
    const ext = e.target.dataset?.ext;
    if (!ext) return;
    if (e.target.checked) eaPicked.add(ext); else eaPicked.delete(ext);
    updateEaButton();
}

async function onEaClick(e) {
    const p = e.target.closest('[data-profile]');
    if (p) {
        if (p.dataset.profile === eaProfile) return;
        eaProfile = p.dataset.profile;
        document.querySelectorAll('#sw-ea .sw-profile').forEach(b => b.setAttribute('aria-pressed', String(b === p)));
        document.querySelector('#sw-ea [data-ea="apply"]').disabled = true;
        await loadEssentials();
        return;
    }
    const btn = e.target.closest('[data-ea]');
    if (!btn) return;
    const undo = btn.dataset.ea === 'undo';
    const names = undo ? eaData.last.added : eaToInstall().map(i => i.pkg);
    const ok = await showConfirm(
        undo ? t('إزالة ما أضافه رعد') : t('تثبيت الإضافات الناقصة'),
        undo
            ? t('تُزال الحزم التي ثبّتها رعد من هذه البطاقة فقط، ويعيد cPanel تشغيل Apache مرة:\n{0}', names.join('\n'))
            : t('ستُثبَّت هذه الحزم من مستودع cPanel، ويعيد cPanel تشغيل Apache مرة:\n{0}', names.join('\n')),
        { safe: !undo }
    );
    if (!ok) return;
    btn.disabled = true;
    try {
        await runLiveJob({ title: undo ? t('إزالة ما أضافه رعد') : t('تثبيت الإضافات الناقصة') }, () => API.essentialsAction(
            undo ? { action: 'undo' } : { action: 'apply', profile: eaProfile, items: eaProfile === 'custom' ? [...eaPicked] : [] }));
        showToast(undo ? t('أُزيلت الإضافات') : t('ثُبّتت الإضافات الناقصة'), 'success');
    } catch (err) {
        showToast(t('لم يكتمل: {0}', err.message), 'error');
    }
    loadEssentials();
}

// ── المكوّنات ─────────────────────────────────────────────────────────────────
async function loadStatus() {
    let s = null;
    try { s = await API.getStackStatus(); } catch (_) { /* الشارة تقول «تعذّر الفحص» */ }
    COMPONENTS.forEach(c => {
        const el = document.getElementById(`status-${c.id}`);
        if (!el) return;
        const x = s?.available ? s.components?.[c.id] : null;
        el.className = `status-badge sw-status ${x?.installed ? 'status-ok' : 'status-neutral'}`;
        el.innerHTML = !x ? t('تعذّر الفحص') : x.installed ? t('مثبّت · {0}', ltr(x.version)) : t('غير مثبّت');
    });
}

async function installSelected() {
    const checked = [...document.querySelectorAll('.comp-check:checked')]
        .map(el => el.dataset.component);

    if (checked.length === 0) {
        showToast(t('اختر مكوناً واحداً على الأقل'), 'warn');
        return;
    }

    const confirmed = await showConfirm(
        t('تثبيت المكونات'),
        t('سيتم تثبيت/ترقية: {0}\nهذا قد يستغرق بضع دقائق.', checked.join(t('، '))),
        { safe: true }
    );
    if (!confirmed) return;

    const btn = document.getElementById('install-stack-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ التثبيت...');

    const outputCard = document.getElementById('install-output-card');
    const outputEl   = document.getElementById('install-output');
    outputCard.style.display = '';
    outputEl.textContent = t('تثبيت: {0}\n', checked.join(', '));

    try {
        const result = await runLiveJob({
            title: t('تثبيت المكونات: {0}', checked.join(t('، '))),
            outputEl,
            fallbackText: t('اكتمل التثبيت'),
        }, () => API.installStack(checked, { async: true }));
        outputEl.textContent = result?.output || t('اكتمل التثبيت');
        showToast(t('تم تثبيت المكونات بنجاح'), 'success');
        document.querySelectorAll('.comp-check').forEach(el => { el.checked = false; });
        loadStatus();
        loadEssentials();
    } catch (err) {
        outputEl.textContent += t('\n❌ خطأ: {0}', err.message);
        showToast(t('فشل التثبيت: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تثبيت المحدد');
    }
}
