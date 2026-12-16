/**
 * software.js — Stack installer view (Apache, Nginx, PHP, MySQL, Redis, etc.)
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm } from '../app.js';
import { t } from '../i18n.js';
import { icon } from '../icons.js';

const COMPONENTS = [
    { id: 'apache',    icon: 'server', name: 'Apache (httpd)',     desc: t('ويب سيرفر Apache مع mod_rewrite وmod_security') },
    { id: 'nginx',     icon: 'bolt', name: 'Nginx',              desc: t('Nginx كـ Reverse Proxy أو Edge Server') },
    { id: 'php83',     icon: 'code', name: 'PHP 8.3 (EA4)',      desc: t('PHP 8.3 + OPcache + FPM عبر EasyApache 4') },
    { id: 'php84',     icon: 'code', name: 'PHP 8.4 (EA4)',      desc: t('PHP 8.4 + OPcache + FPM عبر EasyApache 4') },
    { id: 'mysql',     icon: 'db', name: 'MariaDB / MySQL',   desc: t('قاعدة بيانات MariaDB أو MySQL مع InnoDB') },
    { id: 'redis',     icon: 'mem', name: 'Redis',              desc: t('كاش Object Cache وSession Storage عالي الأداء') },
    { id: 'modsec',    icon: 'shield', name: 'ModSecurity',        desc: t('جدار الحماية WAF — يبدأ بوضع التعلّم (تسجيل فقط)') },
    { id: 'fail2ban',  icon: 'lock', name: 'Fail2ban',           desc: t('حظر تلقائي لمحاولات Brute Force') },
    // memcached / imagick / wpcli / composer أُزيلت: لا سكربتات لها في الـ backend (StackController يرفضها)
];

export function initSoftware(container) {
    container.innerHTML = buildHTML();
    document.getElementById('install-stack-btn').addEventListener('click', installSelected);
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
    <h2 class="section-title">${t('تثبيت البرامج')}
        <span class="section-sub">${t('اختر المكونات التي تريد تثبيتها أو ترقيتها')}</span>
    </h2>

    <div class="card sw-gap">
        <div class="sw-head">
            <div>
                <div class="card-title">${icon('box')}${t('اختر المكونات')}</div>
                <div class="sw-desc">${t('الموديولات idempotent — آمن التثبيت أكثر من مرة')}</div>
            </div>
            <button class="btn btn-primary" id="install-stack-btn">${icon('download', 'ico-sm')}${t('تثبيت المحدد')}</button>
        </div>
    </div>

    <div class="grid-2 sw-gap">${cards}</div>

    <!-- Output -->
    <div class="card" id="install-output-card" style="display:none">
        <div class="card-title sw-out-title">${icon('file')}${t('مخرجات التثبيت')}</div>
        <pre id="install-output" class="mono sw-out"></pre>
    </div>

    <style>
    .sw-gap { margin-bottom:24px; }
    .sw-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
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
    </style>`;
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
        t('سيتم تثبيت/ترقية: {0}\nهذا قد يستغرق بضع دقائق.', checked.join(t('، ')))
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
    } catch (err) {
        outputEl.textContent += t('\n❌ خطأ: {0}', err.message);
        showToast(t('فشل التثبيت: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تثبيت المحدد');
    }
}
