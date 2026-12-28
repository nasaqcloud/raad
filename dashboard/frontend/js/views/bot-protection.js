/**
 * bot-protection.js — Bot & AI Crawler Protection view.
 * واجهة التحكم بحماية البوتات — تفعيل/تعطيل كل فئة.
 */

import { API } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t, RAAD_LOCALE } from '../i18n.js';
import { icon } from '../icons.js';

// درجة الخطر → شارة؛ أيقونة كل فئة من الـ sprite (أيقونة الـ API إيموجي قديم لا يُعرض)
const RISK_META = {
    critical: { badge: 'status-error', label: t('حرج') },
    high:     { badge: 'status-warn',  label: t('عالي') },
    medium:   { badge: 'status-info',  label: t('متوسط') },
};
const BOT_ICONS = {
    chinese: 'globe', ai_crawlers: 'bot', seo: 'chart', spam: 'mail', scanners: 'search',
    empty_ua: 'xc', content_scrapers: 'download', sensitive_files: 'lock',
};

export function initBotProtection(container) {
    container.innerHTML = buildSkeletonHTML();
    loadCategories(container);
}

function buildSkeletonHTML() {
    return `
    <h2 class="section-title">${t('حماية البوتات و AI Crawlers')}
        <span class="section-sub">${t('تفعيل/تعطيل فئات الحظر')}</span>
    </h2>

    <!-- الحالة الفعلية: هل الحظر سارٍ في Nginx أصلاً؟ «مولَّد» ≠ «سارٍ» -->
    <div id="bp-effective" class="bp-gap"></div>

    <!-- Summary Bar -->
    <div class="grid-3 bp-gap" id="bp-summary">
        <div class="metric-card">
            <div class="metric-label">${t('فئات مفعّلة')}</div>
            <div class="metric-value"><span id="bp-active">—</span><span class="metric-unit"> / <span id="bp-total">—</span></span></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${t('مستوى الحماية')}</div>
            <div class="metric-value"><span id="bp-level">—</span></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${t('آخر تحديث')}</div>
            <div class="metric-value"><span id="bp-updated">—</span></div>
        </div>
    </div>

    <!-- Master Controls -->
    <div class="bp-actions bp-gap">
        <button class="btn btn-primary btn-sm" id="bp-enable-all">${icon('shield', 'ico-sm')}${t('تفعيل الكل')}</button>
        <button class="btn btn-ghost btn-sm" id="bp-disable-all">${icon('x', 'ico-sm')}${t('تعطيل الكل')}</button>
    </div>

    <!-- طمأنة دائمة: الاستثناء بنيوي لا إعداد — لا يمكن لأي فئة أن تكسر AutoSSL -->
    <div class="callout ok bp-gap" id="bp-acme-note">${icon('checkc')}
        <div>
        <div class="bp-note-title">${t('مسارات')} <code>/.well-known/</code> ${t('مستثناة دائماً')}</div>
        <div class="bp-note-body">
            ${t('أياً كانت الفئات المُفعّلة أدناه، لا يُحجب أبداً أي طلب على')}
            <code>/.well-known/</code> ${t('— ولا حتى لـ User-Agent محظور أو فارغ. لذلك لا يمكن لحماية البوتات أن توقف تجديد شهادات AutoSSL (')}<code>acme-challenge</code>${t(') ولا أن تحجب')} <code>security.txt</code>${t('. الاستثناء مبنيّ في الإعداد نفسه (خريطة')} <code>$raad_ua</code>${t(') وليس خياراً يُطفأ. الاستثناء للبادئة وحدها: مسار مثل')} <code>/foo/.well-known/x</code> ${t('يبقى محميّاً.')}
        </div>
        </div>
    </div>

    <!-- Categories Grid -->
    <div class="grid-2" id="bp-categories">
        <div class="bp-loading">${t('جاري التحميل...')}</div>
    </div>
    <style>
    .bp-gap { margin-bottom:24px; }
    .bp-actions { display:flex; gap:8px; flex-wrap:wrap; }
    .bp-note-title { font-weight:600; margin-bottom:4px; }
    .bp-note-body { color:var(--text-secondary); font-size:13px; line-height:1.9; }
    .bp-loading { grid-column:1/-1; text-align:center; padding:60px; color:var(--text-muted); }
    .bp-cat { display:flex; align-items:center; gap:14px; padding:16px 18px; transition:border-color .2s ease, background-color .2s ease; }
    .bp-cat.on { border-color:var(--success-border); }
    .bp-cat-ico { display:grid; place-items:center; width:40px; height:40px; flex:none; border-radius:var(--r-lg); background:var(--bg-sunken); color:var(--text-muted); }
    .bp-cat.on .bp-cat-ico { background:var(--success-soft); color:var(--success); }
    .bp-cat-body { flex:1; min-width:0; }
    .bp-cat-title { font-weight:600; font-size:14px; margin-bottom:2px; }
    .bp-cat-desc { font-size:12.5px; color:var(--text-muted); line-height:1.6; }
    .bp-cat-end { display:flex; align-items:center; gap:12px; flex:none; }
    .bp-eff-title { font-weight:600; font-size:14px; margin-bottom:4px; }
    .bp-eff-body { font-size:12.5px; color:var(--text-secondary); line-height:1.8; }
    </style>
    `;
}

async function loadCategories(container) {
    try {
        const data = await API.request('GET', '/api/security/bot-protection');
        if (!data || !data.categories) {
            showToast(t('فشل تحميل إعدادات حماية البوتات'), 'error');
            return;
        }

        renderCategories(container, data.categories);
        renderEffective(container, data.effective);
        updateSummary(data);
        bindMasterControls(container, data.categories);
    } catch (err) {
        showToast(t('خطأ في الاتصال: ') + (err.message || err), 'error');
    }
}

function renderCategories(container, categories) {
    const grid = container.querySelector('#bp-categories');
    grid.innerHTML = categories.map(cat => {
        const risk = RISK_META[cat.risk] || RISK_META.medium;
        return `
        <div class="card bp-cat${cat.enabled ? ' on' : ''}" id="bp-card-${escapeHtml(cat.slug)}">
            <span class="bp-cat-ico">${icon(BOT_ICONS[cat.slug] || 'shield')}</span>
            <div class="bp-cat-body">
                <div class="bp-cat-title">${escapeHtml(cat.title)}</div>
                <div class="bp-cat-desc">${escapeHtml(cat.description)}</div>
            </div>
            <div class="bp-cat-end">
                <span class="status-badge ${risk.badge}">${risk.label}</span>
                <label class="toggle-switch">
                    <input type="checkbox" ${cat.enabled ? 'checked' : ''}
                           data-slug="${escapeHtml(cat.slug)}"
                           onchange="window.__bpToggle(this)">
                    <span class="toggle-slider"></span>
                </label>
            </div>
        </div>`;
    }).join('');
}

/**
 * «مولَّد» ليس «سارٍ»: العطب الذي كان هنا هو أن هذه الصفحة كانت تقول «مُفعّل»
 * بينما Nginx لا يحتوي أي قاعدة حظر، لأن سطر include كان مرهوناً بمفتاح منفصل
 * في «إعدادات الويب سيرفر» افتراضه مطفأ. الآن نقول الحقيقة صراحةً: أيّ تبويب
 * كان المستخدم فيه، يجب أن يرى لماذا لا يُحظر شيء.
 */
function renderEffective(container, eff) {
    const box = container.querySelector('#bp-effective');
    if (!box) return;
    if (!eff) { box.innerHTML = ''; return; }

    // applied === true → أخضر · false → أحمر (مُضلِّل سابقاً) · null → رمادي (لا نعرف)
    const tone = eff.applied === true
        ? { cls: 'ok',    icon: 'checkc' }
        : eff.applied === false
            ? { cls: 'error', icon: 'xc' }
            : { cls: '',      icon: 'info' };

    const parts = [];
    if (eff.reason) parts.push(escapeHtml(eff.reason));
    if (eff.hint)   parts.push(escapeHtml(eff.hint));
    if (eff.conf_file) {
        parts.push(`${t('ملف الحظر:')} <code>` + escapeHtml(eff.conf_file) + '</code>'
            + (eff.conf_rules !== null && eff.conf_rules !== undefined ? ' (' + escapeHtml(String(eff.conf_rules)) + t(' سطر قاعدة)') : ''));
    }

    box.innerHTML = `
    <div class="callout ${tone.cls}" id="bp-eff-card" data-applied="${eff.applied === true ? '1' : eff.applied === false ? '0' : ''}">
        ${icon(tone.icon)}
        <div>
            <div class="bp-eff-title">
                ${t('الحالة الفعلية في Nginx:')} <span id="bp-eff-label">${escapeHtml(eff.label || '—')}</span>
            </div>
            <div class="bp-eff-body">${parts.join(' · ')}</div>
        </div>
    </div>`;
}

function updateSummary(data) {
    const el = (id) => document.getElementById(id);
    el('bp-active').textContent = data.active;
    el('bp-total').textContent  = data.total;
    el('bp-updated').textContent = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });

    const pct = (data.active / data.total) * 100;
    let level = t('منخفض');
    if (pct >= 90)      level = t('أقصى حماية');
    else if (pct >= 70) level = t('عالي');
    else if (pct >= 50) level = t('متوسط');

    // «أقصى حماية» لفئات لا يطبّقها Nginx مُضلِّلة
    el('bp-level').textContent = data.effective && data.effective.applied !== true ? t('غير مطبّقة') : level;
}

function bindMasterControls(container, categories) {
    container.querySelector('#bp-enable-all').addEventListener('click', async () => {
        const ok = await showConfirm(t('تفعيل الكل'), t('هل تريد تفعيل جميع فئات حماية البوتات؟'));
        if (!ok) return;
        await bulkUpdate(container, categories, true);
    });

    container.querySelector('#bp-disable-all').addEventListener('click', async () => {
        const ok = await showConfirm(t('تعطيل الكل'), t('هذا سيوقف كل حماية البوتات. متأكد؟'));
        if (!ok) return;
        await bulkUpdate(container, categories, false);
    });
}

async function bulkUpdate(container, categories, enabled) {
    const payload = {};
    categories.forEach(c => { payload[c.slug] = enabled; });

    try {
        showToast(t('جاري التحديث...'), 'info', 2000);
        await API.request('POST', '/api/security/bot-protection/bulk', { categories: payload });
        showToast(enabled ? t('تم تفعيل جميع الفئات') : t('تم تعطيل جميع الفئات'), enabled ? 'success' : 'warn');
        loadCategories(container);
    } catch (err) {
        showToast(t('فشل التحديث: ') + (err.message || err), 'error');
    }
}

// Global toggle handler (called from inline onclick)
window.__bpToggle = async function(checkbox) {
    const slug    = checkbox.dataset.slug;
    const enabled = checkbox.checked;
    const card    = document.getElementById(`bp-card-${slug}`);

    try {
        const result = await API.request('POST', '/api/security/bot-protection', {
            category: slug,
            enabled:  enabled,
        });

        if (result.applied) {
            showToast(`${result.title}: ${enabled ? t('مفعّل') : t('معطّل')}`, enabled ? 'success' : 'warn');
            if (card) card.classList.toggle('on', enabled);
            // Refresh summary + الحالة الفعلية (تفعيل أول فئة يُظهر سطر include، وإطفاء
            // آخر فئة يُخفيه — فاللافتة يجب أن تتغيّر مع كل تبديل لا مع تحميل الصفحة فقط)
            const data = await API.request('GET', '/api/security/bot-protection');
            if (data) {
                updateSummary(data);
                const root = card ? card.closest('.view') || document : document;
                renderEffective(root, data.effective);
            }
        } else {
            showToast(t('فشل تطبيق التغيير'), 'error');
            checkbox.checked = !enabled; // revert
        }
    } catch (err) {
        showToast(t('خطأ: ') + (err.message || err), 'error');
        checkbox.checked = !enabled; // revert
    }
};
