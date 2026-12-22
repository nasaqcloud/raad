/**
 * cache-manager.js — 4 cache level radio buttons with descriptions.
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t } from '../i18n.js';
import { icon } from '../icons.js';

const LEVELS = [
    { id: 'off',      icon: 'stop', num: '0', name: t('إيقاف'),     desc: t('بدون كاش. كل طلب يصل لـ PHP مباشرة.') },
    { id: 'light',    icon: 'moon', num: '1', name: t('خفيف'),      desc: t('OPcache فقط. أداء أفضل بدون تعقيد.') },
    { id: 'medium',   icon: 'bolt', num: '2', name: t('متوسط'),     desc: t('OPcache + FastCGI Cache لـ Nginx.') },
    { id: 'high',     icon: 'gauge', num: '3', name: t('عالٍ'),      desc: 'OPcache + FastCGI + Redis Object Cache.' },
    { id: 'maxturbo', icon: 'spark', num: '4', name: 'Max Turbo', desc: t('كل طبقات الكاش + APCu + Varnish TTL.') },
];

export function initCache(container) {
    container.innerHTML = buildHTML();
    loadCurrentLevel();
    loadAdvanced();

    container.querySelectorAll('.cache-option').forEach(el => {
        el.addEventListener('click', () => selectLevel(el.dataset.level));
    });

    document.getElementById('apply-cache-btn').addEventListener('click', applyLevel);
    document.getElementById('flush-cache-btn').addEventListener('click', flushCache);
    document.getElementById('brotli-toggle').addEventListener('change', toggleBrotli);
    document.getElementById('apcu-apply-btn').addEventListener('click', applyApcu);

    // برق (Barq)
    loadBarq();
    document.getElementById('barq-install-btn')?.addEventListener('click', installBarq);
    document.getElementById('barq-addon-install-btn')?.addEventListener('click', () => barqAddon('install'));
    document.getElementById('barq-addon-remove-btn')?.addEventListener('click', () => barqAddon('remove'));
    document.getElementById('barq-kill-toggle')?.addEventListener('change', toggleBarqKill);
    document.getElementById('barq-hosts')?.addEventListener('change', onBarqHostToggle);

    // الكاش لكل دومين + المسح لدومين أو رابط + إضافة ووردبريس
    loadDomainCache();
    document.getElementById('dc-purge-url-btn')?.addEventListener('click', purgeUrls);
    document.getElementById('dc-table')?.addEventListener('change', onDomainCacheChange);
    document.getElementById('dc-table')?.addEventListener('click', onDomainCacheClick);
}

function buildHTML() {
    const options = LEVELS.map(l => `
        <div class="cache-option" data-level="${l.id}" id="cache-${l.id}">
            <div class="cache-level-ico">${icon(l.icon)}</div>
            <div class="cache-level-num">${l.num}</div>
            <div class="cache-level-name">${l.name}</div>
            <div class="cache-level-desc">${l.desc}</div>
        </div>
    `).join('');

    return `
    <h2 class="section-title">${t('إدارة الكاش')}
        <span class="section-sub">${t('الكاش الخماسي — اختر المستوى المناسب')}</span>
    </h2>

    <div class="card cm-card">
        <div class="card-header">
            <div class="card-title">${icon('layers')}${t('المستوى الحالي')}</div>
            <span id="current-cache-badge" class="status-badge status-info">${t('جارٍ التحميل...')}</span>
        </div>
        <div class="cache-options cm-options">${options}</div>
        <div class="cm-actions">
            <button class="btn btn-primary" id="apply-cache-btn" disabled>${icon('check', 'ico-sm')}${t('تطبيق المستوى')}</button>
            <button class="btn btn-ghost" id="flush-cache-btn">${icon('trash', 'ico-sm')}${t('مسح الكاش الكامل')}</button>
            <label class="cm-check">
                <input type="checkbox" id="flush-warm-checkbox">
                ${t('تسخين تلقائي بعد المسح (يمنع ضغط PHP المفاجئ)')}
            </label>
        </div>
    </div>

    <!-- AUDIT §5.1: Brotli + APCu — ضبط فعلي بدل وصف تسويقي فقط -->
    <div class="card cm-card">
        <div class="card-title cm-title">${icon('settings')}${t('إعدادات كاش متقدّمة')}</div>
        <div class="cm-row">
            <div>
                <div class="cm-row-title">Brotli Compression</div>
                <div class="cm-row-desc">${t('يعمل جنباً إلى جنب مع gzip — يقلّل حجم النقل 15-20% إضافية للمحتوى النصي')}</div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="brotli-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
        <div class="cm-row">
            <div>
                <div class="cm-row-title">APCu</div>
                <div class="cm-row-desc" id="apcu-status">${t('جارٍ التحميل...')}</div>
            </div>
            <button class="btn btn-ghost btn-sm" id="apcu-apply-btn">${t('ضبط الآن')}</button>
        </div>
    </div>

    <!-- الكاش لكل دومين: بلا كاش / مدة خاصة، مسح دومين أو رابط، وإضافة ووردبريس -->
    <div class="card cm-card" id="dc-card">
        <div class="card-header">
            <div class="card-title">${icon('globe')}${t('الكاش لكل دومين')}</div>
            <span class="status-badge status-info" id="dc-badge">${t('جارٍ التحميل...')}</span>
        </div>
        <div class="cm-row-desc" style="margin-bottom:12px">${t('«افتراضي» يتبع إعداد السيرفر العام. «بلا كاش» لمتجر أو لوحة لا تُكاش صفحاتها. المدة الأطول لموقع لا يتغير كثيرًا. كل تغيير يُختبر بـ nginx -t قبل إعادة التحميل.')}</div>
        <div id="dc-notes" class="cm-master"></div>
        <div class="dc-purge">
            <textarea id="dc-purge-urls" class="mono" rows="2" dir="ltr" placeholder="https://example.com/page/&#10;https://example.com/blog/*"></textarea>
            <button class="btn btn-ghost btn-sm" id="dc-purge-url-btn">${icon('trash', 'ico-sm')}${t('مسح هذه الروابط')}</button>
        </div>
        <div class="cm-row-desc" style="margin:6px 0 14px">${t('رابط في كل سطر (حتى 20). «/*» في آخره يمسح كل ما تحته. يُمسح الرابط بنسختيه http/https والجوال.')}</div>
        <div style="overflow-x:auto"><table class="data-table" id="dc-table"><tbody><tr><td>${t('جارٍ التحميل...')}</td></tr></tbody></table></div>
    </div>

    <!-- برق (Barq) غير مثبَّت: إضافة اختيارية يثبّتها المستخدم إن أراد -->
    <div class="card cm-card" id="barq-offer-card" hidden>
        <div class="card-header">
            <div class="card-title">${icon('bolt')}${t('برق (Barq) — إضافة اختيارية · تجريبي')}</div>
            <span class="status-badge status-info">${t('غير مثبَّتة')}</span>
        </div>
        <p class="cm-note">${t('محرك كاش صفحات من نسق يعمل خلف Nginx: يخدم الصفحات من الذاكرة ويمسحها بالوسوم عند النشر. رعد يعمل كاملًا بدونه.')}</p>
        <p class="cm-note">${t('التثبيت ينزّل الإضافة من nasaqcloud.com ويتحقق من بصمتها، ولا يغيّر أي موقع: برق لا يعمل لدومين قبل أن تفعّله له بنفسك. ويُزال بزر واحد.')}</p>
        <div class="cm-actions">
            <button class="btn btn-primary btn-sm" id="barq-addon-install-btn">${icon('download', 'ico-sm')}${t('تثبيت برق')}</button>
        </div>
        <pre class="mono cm-out" id="barq-addon-output" style="display:none"></pre>
    </div>

    <!-- برق (Barq): كاش صفحات بالوسوم، دومينًا دومينًا -->
    <div class="card cm-card" id="barq-card" hidden>
        <div class="card-header">
            <div class="card-title">${icon('bolt')}${t('برق (Barq) — كاش الصفحات بالوسوم · تجريبي')}</div>
            <span class="status-badge status-info" id="barq-engine-badge">${t('جارٍ التحميل...')}</span>
        </div>
        <div id="barq-notes" class="cm-notes"></div>
        <div id="barq-master" class="cm-master"></div>
        <div id="barq-hosts">${t('جارٍ التحميل...')}</div>
        <div class="cm-actions cm-actions-sep">
            <button class="btn btn-ghost btn-sm" id="barq-install-btn">${icon('download', 'ico-sm')}${t('تثبيت / تحديث المحرك')}</button>
            <button class="btn btn-ghost btn-sm" id="barq-addon-remove-btn">${icon('trash', 'ico-sm')}${t('إزالة برق')}</button>
            <label class="cm-check cm-kill">
                <input type="checkbox" id="barq-kill-toggle">
                ${t('مفتاح الطوارئ: إيقاف كاش برق فورًا لكل المواقع')}
            </label>
        </div>
        <pre class="mono cm-out" id="barq-install-output" style="display:none"></pre>
    </div>

    <!-- Cache Stats -->
    <div class="grid-3">
        <div class="metric-card">
            <div class="metric-label">${icon('gauge', 'ico-sm')} Cache Hit Rate</div>
            <div class="metric-value" id="cache-hit-rate">—</div>
            <div class="cm-row-desc">${t('آخر 24 ساعة')}</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('mem', 'ico-sm')} Redis Memory</div>
            <div class="metric-value" id="redis-mem">—</div>
            <div class="cm-row-desc">${t('الذاكرة المستخدمة')}</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('bolt', 'ico-sm')} OPcache</div>
            <div class="metric-value" id="opcache-hits">—</div>
            <div class="cm-row-desc">Hit Rate</div>
        </div>
    </div>
    <style>
    .cm-card { margin-bottom:24px; }
    .cm-title { margin-bottom:8px; }
    .cm-options { margin-bottom:20px; }
    .cache-level-ico { display:grid; place-items:center; width:40px; height:40px; margin:0 auto 8px; border-radius:var(--r-lg); background:var(--accent-dim); color:var(--accent-light); }
    .cm-actions { display:flex; gap:10px 12px; flex-wrap:wrap; align-items:center; }
    .cm-actions-sep { margin-top:16px; padding-top:16px; border-top:1px solid var(--border); }
    .cm-check { display:flex; align-items:center; gap:8px; font-size:13px; color:var(--text-secondary); cursor:pointer; }
    .cm-kill { color:var(--warning); }
    .cm-row { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:12px 0; border-bottom:1px solid var(--border); }
    .cm-row:last-child { border-bottom:0; padding-bottom:0; }
    .cm-row-title { font-weight:600; }
    .cm-row-desc { font-size:12.5px; color:var(--text-muted); margin-top:3px; }
    .metric-label .ico { color:var(--text-muted); }
    .cm-note { font-size:13px; line-height:1.85; color:var(--text-secondary); margin:0 0 10px; }
    .cm-notes { font-size:12.5px; line-height:1.9; color:var(--text-secondary); background:var(--bg-subtle); border:1px solid var(--border); border-radius:var(--r-md); padding:12px 16px; margin-bottom:14px; }
    .cm-master { font-size:12.5px; margin-bottom:14px; }
    .dc-purge { display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap; }
    .dc-purge textarea { flex:1; min-width:240px; font-size:12.5px; }
    .dc-select { min-width:130px; }
    .dc-actions { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
    .cm-out { margin-top:12px; padding:14px; background:var(--code-bg); color:var(--code-text); border-radius:var(--r-md); max-height:240px; overflow:auto; direction:ltr; text-align:left; font-size:12px; white-space:pre-wrap; }
    </style>    </div>`;
}

let selectedLevel = null;

function selectLevel(levelId) {
    selectedLevel = levelId;
    document.querySelectorAll('.cache-option').forEach(c => c.classList.remove('active'));
    document.getElementById(`cache-${levelId}`)?.classList.add('active');
    document.getElementById('apply-cache-btn').disabled = false;
}

async function loadCurrentLevel() {
    try {
        const data = await API.getCacheLevel();
        if (data?.level) {
            const badge = document.getElementById('current-cache-badge');
            const l = LEVELS.find(x => x.id === data.level);
            if (badge) badge.textContent = l?.name || data.level;
            selectLevel(data.level);
        }
        if (data?.stats) {
            const s = data.stats;
            const hitEl = document.getElementById('cache-hit-rate');
            if (hitEl) hitEl.textContent = s.hit_ratio != null ? `${(s.hit_ratio * 100).toFixed(1)}%` : '—';
            const redisEl = document.getElementById('redis-mem');
            // الـ backend يُعيد redis_mem بصيغة redis-cli البشرية (مثل "1.02M")
            if (redisEl) redisEl.textContent = s.redis_mem != null ? `${s.redis_mem}B` : '—';
        }
    } catch { /* silent */ }
}

async function applyLevel() {
    if (!selectedLevel) return;
    const l = LEVELS.find(x => x.id === selectedLevel);

    const confirmed = await showConfirm(
        t('تطبيق مستوى الكاش'),
        t('سيتم تطبيق كاش مستوى "{0}" وإعادة تحميل الخدمات المطلوبة.', l?.name)
    );
    if (!confirmed) return;

    const btn = document.getElementById('apply-cache-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ التطبيق...');

    try {
        await runLiveJob({
            title: t('تفعيل مستوى الكاش ({0})', l?.name || selectedLevel),
            fallbackText: t('مستوى الكاش "{0}" مُطبَّق', l?.name || selectedLevel),
        }, () => API.setCacheLevel(selectedLevel, { async: true }));
        showToast(t('مستوى الكاش "{0}" مُطبَّق', l?.name), 'success');
        const badge = document.getElementById('current-cache-badge');
        if (badge) badge.textContent = l?.name || '';
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('تطبيق المستوى');
    }
}

async function flushCache() {
    const confirmed = await showConfirm(t('مسح الكاش الكامل'), t('سيتم حذف كل الملفات المُخزَّنة مؤقتاً. أداء الموقع سيعود تدريجياً.'));
    if (!confirmed) return;

    const warm = document.getElementById('flush-warm-checkbox')?.checked || false;

    try {
        await API.flushCache(warm);
        showToast(warm ? t('تم مسح الكاش وبدء التسخين التلقائي') : t('تم مسح الكاش بالكامل'), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

async function loadAdvanced() {
    try {
        const data = await API.getCacheAdvanced();
        const brotliToggle = document.getElementById('brotli-toggle');
        if (brotliToggle) brotliToggle.checked = !!data?.brotli_enabled;

        const apcuStatus = document.getElementById('apcu-status');
        if (apcuStatus) {
            apcuStatus.textContent = data?.apcu_shm_size
                ? t('مضبوط فعلياً — apc.shm_size={0}', data.apcu_shm_size)
                : t('غير مضبوط بعد — اضغط "ضبط الآن"');
        }
    } catch { /* silent */ }
}

async function toggleBrotli(e) {
    const enabled = e.target.checked;
    try {
        await API.setBrotli(enabled);
        showToast(enabled ? t('Brotli مُفعَّل') : t('Brotli مُعطَّل'), 'success');
    } catch (err) {
        e.target.checked = !enabled; // تراجع عن الحالة المرئية عند الفشل
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

async function applyApcu() {
    const btn = document.getElementById('apcu-apply-btn');
    btn.disabled = true;
    btn.textContent = t('جارٍ الضبط...');
    try {
        await API.setApcu();
        showToast(t('APCu مضبوط الآن'), 'success');
        await loadAdvanced();
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = t('ضبط الآن');
    }
}


// ── برق (Barq) ──────────────────────────────────────────────────────────────
// الحقيقة المعروضة هنا كلها من قرار المولّد في data/webserver_state.json —
// لا يُعاد حسابها في الواجهة. «مُفعَّل» و«سارٍ» شيئان مختلفان ويُعرضان مختلفين.

let BARQ = null;

async function loadBarq() {
    const box = document.getElementById('barq-hosts');
    if (!box) return;
    try {
        BARQ = await API.getBarq();
    } catch (err) {
        BARQ = null;
        return;   // البطاقة مخفية أصلًا؛ لا خطأ يُعرض عن إضافة قد لا تكون مثبَّتة
    }
    // برق إضافة اختيارية: بدونها تظهر بطاقة العرض (تثبيت) بدل بطاقة الإدارة
    const offer = document.getElementById('barq-offer-card');
    const card  = document.getElementById('barq-card');
    if (!BARQ?.addon) {
        card?.setAttribute('hidden', '');
        if (BARQ?.installable) offer?.removeAttribute('hidden');
        return;
    }
    offer?.setAttribute('hidden', '');
    card?.removeAttribute('hidden');
    const rm = document.getElementById('barq-addon-remove-btn');
    if (rm) {
        rm.disabled = !BARQ.removable;
        rm.title = BARQ.removable ? '' : t('عطّل برق لكل الدومينات أولًا');
    }
    renderBarq(BARQ);
}

function renderBarq(d) {
    const notes = document.getElementById('barq-notes');
    if (notes) {
        notes.innerHTML = (Array.isArray(d?.notes) ? d.notes : [])
            .map(n => `<div>• ${escapeHtml(n)}</div>`).join('');
    }

    const badge = document.getElementById('barq-engine-badge');
    const e = d?.engine || {};
    if (badge) {
        let cls = 'status-warn', txt = t('المحرك: غير مثبَّت');
        if (e.available && e.installed && e.running && e.listening) { cls = 'status-ok'; txt = t('المحرك: يعمل ({0})', e.engine_addr || ''); }
        else if (e.available && e.installed && e.running)           { cls = 'status-warn'; txt = t('المحرك: يعمل ولا يستمع على المنفذ'); }
        else if (e.available && e.installed)                        { cls = 'status-error'; txt = t('المحرك: مثبَّت ومتوقف'); }
        badge.className = `status-badge ${cls}`;
        badge.textContent = txt;
    }

    const kill = document.getElementById('barq-kill-toggle');
    if (kill) kill.checked = !!e.kill_switch;

    const master = document.getElementById('barq-master');
    if (master) {
        const lines = [];
        if (!d?.master) {
            lines.push(`<div style="color:var(--warning)">${t('المفتاح العام «برق» مطفأ — لا يُصدَر أي إعداد لبرق، ولا أثر لأي مفتاح دومين أدناه.')} `
                + `${t('فعّله من «الويب سيرفر ← إعدادات الويب سيرفر ← الكاش ← برق».')}</div>`);
        } else {
            lines.push(`<div style="color:var(--success)">${t('المفتاح العام «برق» مُفعَّل.')}</div>`);
        }
        if (d?.pattern && d.pattern !== 'nginx_apache') {
            lines.push(`<div style="color:var(--warning)">${t('النمط الحالي «{0}» — برق يعمل في نمط «Nginx أمام Apache» وحده.', escapeHtml(d.pattern))}</div>`);
        }
        if (e.available && e.installed && !e.secret_present) {
            lines.push(`<div style="color:var(--warning)">${t('لا سرّ مشترك بعد: الكاش سيعمل بالمدة (TTL) وحدها ولن يعمل الإبطال بالوسوم. اضغط «تثبيت / تحديث المحرك».')}</div>`);
        }
        if (e.available && e.installed && e.apache_modules === false) {
            lines.push(`<div style="color:var(--danger)">${t('mod_setenvif أو mod_headers غير محمَّل في Apache — التفعيل سيُرفض حتى تُثبَّتا (dnf install ea-apache24-mod_setenvif ea-apache24-mod_headers).')}</div>`);
        }
        if (e.rotating) {
            lines.push(`<div style="color:var(--info)">${t('تدوير السرّ جارٍ: السرّ القديم والجديد مقبولان الآن.')}</div>`);
        }
        const unknown = Array.isArray(d?.unknown) ? d.unknown : [];
        if (unknown.length) {
            lines.push(`<div style="color:var(--warning)">${t('دومينات مُفعَّلة لا توجد في إعداد Apache فلم يُصدَر لها شيء: {0}', escapeHtml(unknown.join(t('، '))))}</div>`);
        }
        if (d?.decision?.reason) {
            lines.push(`<div style="color:var(--text-muted)">${t('قرار المولّد: {0}', escapeHtml(String(d.decision.reason)))}</div>`);
        }
        master.innerHTML = lines.join('');
    }

    const box = document.getElementById('barq-hosts');
    if (!box) return;
    const hosts = Array.isArray(d?.hosts) ? d.hosts : [];
    if (!hosts.length) {
        box.innerHTML = `<div style="color:var(--text-muted);font-size:13px">${t('لا دومينات على هذا السيرفر (أو تعذّرت قراءة /etc/userdatadomains).')}</div>`;
        return;
    }
    box.innerHTML = hosts.map(h => {
        const dom = escapeHtml(h.domain);
        const state = h.enabled
            ? (h.applied
                ? `<span class="status-badge status-ok">${t('سارٍ في Nginx')}</span>`
                : `<span class="status-badge status-warn">${t('مُفعَّل وغير سارٍ')}</span>`)
            : `<span class="status-badge status-info">${t('مطفأ')}</span>`;
        return `
        <div class="barq-host" data-domain="${dom}" style="display:flex;align-items:center;justify-content:space-between;
             gap:12px;flex-wrap:wrap;padding:10px 0;border-bottom:1px solid var(--border)">
            <div style="display:flex;align-items:center;gap:10px">
                <strong class="mono" style="font-size:13.5px">${dom}</strong>${state}
            </div>
            <label class="toggle-switch">
                <input type="checkbox" class="barq-host-toggle" data-domain="${dom}" ${h.enabled ? 'checked' : ''}>
                <span class="toggle-slider"></span>
            </label>
        </div>`;
    }).join('');
}

/**
 * نص التأكيد: يقول بالضبط ما سيحدث وكيف يُلغى — ولا يُخفي أن برق غير مُجرَّب
 * تحت حمل هنا، ولا أن الإبطال بالوسوم يحتاج إضافة غير مثبَّتة بعد.
 */
function barqConfirmText(domain, on) {
    if (!on) {
        return t('سيعود {0} إلى سلوك رعد الحالي بالضبط: تُحذف كتلة Nginx الخاصة به ', domain)
            + t('وملف Apache الخاص به، ويُعاد توليد الإعداد ويُختبر بـ nginx -t قبل أي إعادة تحميل. ')
            + t('لا يتغيّر أي دومين آخر.');
    }
    return t('سيمر {0} عبر محرك برق: Nginx يُنشئ كتلة server خاصة بهذا الدومين وحده تمرّر ', domain)
        + t('الطلبات الديناميكية إلى المحرك، والمحرك يخدم من الكاش ويمرر ما لم يُكاش إلى Apache. ')
        + t('الملفات الثابتة و‎/.well-known‎ تبقى كما هي.\n\n')
        + t('• برق جديد وغير مُجرَّب تحت حمل على هذا السيرفر.\n')
        + t('• سقوط المحرك لا يُسقط الموقع: Nginx يحوّل الطلب إلى Apache مباشرةً بمنفذه الصحيح.\n')
        + t('• الإبطال بالوسوم يحتاج إضافة «كاش نسق» على الموقع، وهي غير مثبَّتة بعد — ')
        + t('فالكاش سيعمل بالمدة (TTL) وحدها، ومقال تُعدّله يبقى قديمًا حتى تنتهي مدته.\n')
        + t('• برق كاش صفحات ولا يشترط ووردبريس؛ لكن الإبطال بالوسوم يشترط الإضافة.\n\n')
        + t('للإلغاء: أطفئ المفتاح نفسه (أو احذف الدومين من هنا) — يعود السلوك السابق حرفيًا في أقل من دقيقة. ')
        + t('وللإيقاف الفوري لكل المواقع: مفتاح الطوارئ أسفل هذه البطاقة.');
}

async function onBarqHostToggle(e) {
    const box = e.target;
    if (!box.classList?.contains('barq-host-toggle')) return;
    const domain = box.dataset.domain;
    const want   = box.checked;

    const ok = await showConfirm(
        want ? t('تفعيل برق على {0}', domain) : t('تعطيل برق على {0}', domain),
        barqConfirmText(domain, want)
    );
    if (!ok) { box.checked = !want; return; }

    box.disabled = true;
    try {
        const r = await API.setBarqHost(domain, want);
        if (r?.error) showToast(r.error, 'error', 9000);
        else {
            showToast(want ? t('برق مُفعَّل على {0}', domain) : t('برق مُعطَّل على {0}', domain), 'success');
            // ملاحظات لا تمنع التفعيل (لا «كاش نسق»، إضافة كاش أخرى، ليس ووردبريس)
            for (const w of (Array.isArray(r?.warnings) ? r.warnings : [])) showToast(w, 'warning', 15000);
        }
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        box.disabled = false;
        loadBarq();
    }
}

async function installBarq() {
    const btn = document.getElementById('barq-install-btn');
    const outEl = document.getElementById('barq-install-output');
    const ok = await showConfirm(t('تثبيت محرك برق'),
        t('سيُثبَّت محرك برق كخدمة محلية (barq-engine) مع Redis/Valkey، ويُولَّد السرّ المشترك مع Apache مرة واحدة. ')
        + t('لا يتغيّر سلوك أي موقع: لا موقع يمر على برق قبل أن تفعّله له بنفسك.'));
    if (!ok) return;
    if (btn) btn.disabled = true;
    if (outEl) {
        outEl.style.display = '';
        outEl.textContent = t('جارٍ تثبيت / تحديث محرك برق...\n');
    }
    try {
        const r = await runLiveJob({
            title: t('تثبيت / تحديث محرك برق (Barq)'),
            outputEl: outEl,
            fallbackText: t('محرك برق مثبَّت'),
        }, () => API.installBarq({ async: true }));
        showToast(r?.success ? t('محرك برق مثبَّت') : t('فشل التثبيت — راجع المخرجات'), r?.success ? 'success' : 'error', 9000);
    } catch (err) {
        showToast(t('فشل التثبيت — راجع المخرجات: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
        loadBarq();
    }
}

async function barqAddon(action) {
    const install = action === 'install';
    const btn = document.getElementById(install ? 'barq-addon-install-btn' : 'barq-addon-remove-btn');
    const outEl = document.getElementById(install ? 'barq-addon-output' : 'barq-install-output');
    const ok = await showConfirm(
        install ? t('تثبيت إضافة برق') : t('إزالة إضافة برق'),
        install
            ? t('ستُنزَّل إضافة برق من nasaqcloud.com ويُتحقَّق من بصمتها SHA-256 قبل فكّها. ')
              + t('لا يتغيّر سلوك أي موقع: تفعّل برق لكل دومين بنفسك بعد التثبيت.')
            : t('سيُوقَف محرك برق وتُحذف خدمته وملفاته من رعد. إعداده في /etc/barq يبقى لإعادة التثبيت. ')
              + t('المواقع لا تتأثر: لا دومين يمرّ على برق الآن.'));
    if (!ok) return;
    if (btn) btn.disabled = true;
    if (outEl) {
        outEl.style.display = '';
        outEl.textContent = install ? t('جارٍ تثبيت إضافة برق...\n') : t('جارٍ إزالة إضافة برق...\n');
    }
    try {
        const r = await runLiveJob({
            title: install ? t('تثبيت إضافة برق (Barq)') : t('إزالة إضافة برق (Barq)'),
            outputEl: outEl,
            fallbackText: install ? t('برق مثبَّت') : t('أُزيل برق'),
        }, () => API.barqAddon(action));
        const good = !!r?.success;
        showToast(good ? (install ? t('برق مثبَّت') : t('أُزيل برق')) : t('فشلت العملية — راجع المخرجات'),
            good ? 'success' : 'error', 9000);
    } catch (err) {
        showToast(t('فشلت العملية — راجع المخرجات: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
        loadBarq();
    }
}

async function toggleBarqKill(e) {
    const want = e.target.checked;
    const ok = await showConfirm(
        want ? t('إيقاف كاش برق فورًا') : t('إعادة تشغيل كاش برق'),
        want
            ? t('سيمرر المحرك كل الطلبات إلى Apache بلا كاش، فورًا وبلا توليد إعداد ولا إعادة تحميل Nginx. ')
              + t('كتل برق تبقى في مكانها، والمواقع تعمل كما لو لم يكن هناك كاش صفحات.')
            : t('سيعود المحرك إلى الخدمة من الكاش للدومينات المفعَّلة.')
    );
    if (!ok) { e.target.checked = !want; return; }
    e.target.disabled = true;
    try {
        await API.setBarqKillSwitch(want);
        showToast(want ? t('مفتاح الطوارئ مُفعَّل') : t('مفتاح الطوارئ مُطفأ'), 'success');
    } catch (err) {
        e.target.checked = !want;
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        e.target.disabled = false;
        loadBarq();
    }
}

// ── الكاش لكل دومين ─────────────────────────────────────────────────────────

function fmtTtl(s) {
    if (s < 60) return t('{0} ث', s);
    if (s < 3600) return t('{0} د', s / 60);
    return t('{0} س', s / 3600);
}

async function loadDomainCache() {
    const table = document.getElementById('dc-table');
    if (!table) return;
    let d;
    try {
        d = await API.getDomainCache();
    } catch (err) {
        table.innerHTML = `<tbody><tr><td style="color:var(--danger)">${escapeHtml(err.message)}</td></tr></tbody>`;
        return;
    }
    const badge = document.getElementById('dc-badge');
    const active = d?.pattern === 'nginx_apache';
    if (badge) {
        badge.className = `status-badge ${active ? 'status-ok' : 'status-warn'}`;
        badge.textContent = active ? t('سارٍ في Nginx') : t('Nginx غير مفعّل');
    }
    const notes = [];
    if (!active) {
        notes.push(`<div style="color:var(--warning)">${t('النمط الحالي «{0}»: الإعداد يُحفظ ويسري حين تفعّل «Nginx أمام Apache». المسح يعمل على كاش Nginx الموجود فقط.', escapeHtml(d?.pattern || 'unknown'))}</div>`);
    }
    if (d && d.spool === false) {
        notes.push(`<div style="color:var(--warning)">${t('طابور المسح من ووردبريس (/var/spool/raad-purge) غير موجود — أعد تشغيل install.sh.')}</div>`);
    }
    const notesEl = document.getElementById('dc-notes');
    if (notesEl) notesEl.innerHTML = notes.join('');

    const presets = Array.isArray(d?.presets) ? d.presets : [];
    const rows = Array.isArray(d?.domains) ? d.domains : [];
    if (!rows.length) {
        table.innerHTML = `<tbody><tr><td style="color:var(--text-muted)">${t('لا دومينات على هذا السيرفر (أو تعذّرت قراءة /etc/userdatadomains).')}</td></tr></tbody>`;
        return;
    }
    const head = `<thead><tr><th>${t('الدومين')}</th><th>${t('الكاش')}</th><th>${t('ووردبريس')}</th><th></th></tr></thead>`;
    const body = rows.map(r => {
        const dom = escapeHtml(r.domain);
        const cur = r.cache === 'ttl' ? `ttl:${r.ttl}` : r.cache;
        const opts = [`<option value="default">${t('افتراضي')}</option>`, `<option value="off">${t('بلا كاش')}</option>`]
            .concat(presets.map(p => `<option value="ttl:${p}">${fmtTtl(p)}</option>`))
            .map(o => o.replace(`value="${cur}"`, `value="${cur}" selected`)).join('');
        const barq = r.barq ? ` <span class="status-badge status-info" title="${t('برق يدير كاش هذا الدومين')}">Barq</span>` : '';
        let wp = '<span style="color:var(--text-muted)">—</span>';
        if (r.helper) {
            wp = `<span class="status-badge status-ok">${t('المسح التلقائي مفعّل')}</span>
                  <button class="btn btn-ghost btn-sm dc-wp" data-action="remove" data-domain="${dom}">${t('إزالة')}</button>`;
        } else if (r.wp) {
            wp = `<button class="btn btn-ghost btn-sm dc-wp" data-action="install" data-domain="${dom}">${icon('download', 'ico-sm')}${t('تثبيت المسح التلقائي')}</button>`;
        }
        return `<tr>
            <td><strong class="mono" style="font-size:13px">${dom}</strong>${barq}<div class="cm-row-desc">${escapeHtml(r.user)}</div></td>
            <td><select class="dc-select" data-domain="${dom}" data-prev="${escapeHtml(cur)}" ${r.barq ? 'disabled' : ''}>${opts}</select></td>
            <td>${wp}</td>
            <td><div class="dc-actions"><button class="btn btn-ghost btn-sm dc-purge-domain" data-domain="${dom}">${icon('trash', 'ico-sm')}${t('مسح كاش الدومين')}</button></div></td>
        </tr>`;
    }).join('');
    table.innerHTML = head + `<tbody>${body}</tbody>`;
}

async function onDomainCacheChange(e) {
    const sel = e.target;
    if (!sel.classList?.contains('dc-select')) return;
    const domain = sel.dataset.domain;
    const v = sel.value;
    const body = v.startsWith('ttl:') ? { domain, mode: 'ttl', ttl: parseInt(v.slice(4), 10) } : { domain, mode: v };
    sel.disabled = true;
    try {
        const r = await API.setDomainCache(body);
        if (r?.success === false || r?.error) {
            sel.value = sel.dataset.prev;
            showToast(r?.error || r?.output || t('فشل التطبيق — أُعيد الإعداد السابق'), 'error', 9000);
        } else {
            sel.dataset.prev = v;
            showToast(t('كاش {0}: {1}', domain, sel.options[sel.selectedIndex].text), 'success');
        }
    } catch (err) {
        sel.value = sel.dataset.prev;
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        sel.disabled = false;
    }
}

async function onDomainCacheClick(e) {
    const btn = e.target.closest?.('button');
    if (!btn) return;
    const domain = btn.dataset.domain;
    if (btn.classList.contains('dc-purge-domain')) {
        btn.disabled = true;
        try {
            const r = await API.purgeCache({ domain });
            if (r?.success === false) showToast(r?.output || t('فشل المسح'), 'error', 9000);
            else showToast(t('مُسح كاش {0}: {1} ملف', domain, r?.purge?.deleted ?? 0), 'success');
        } catch (err) {
            showToast(t('فشل: {0}', err.message), 'error', 9000);
        } finally {
            btn.disabled = false;
        }
        return;
    }
    if (btn.classList.contains('dc-wp')) {
        const install = btn.dataset.action === 'install';
        const ok = await showConfirm(
            install ? t('تثبيت المسح التلقائي على {0}', domain) : t('إزالة المسح التلقائي من {0}', domain),
            install
                ? t('تُنسخ إضافة «Raad Cache Helper» (ملف واحد) إلى wp-content/mu-plugins بصلاحيات صاحب الموقع. ')
                  + t('عند نشر مقال أو تعديله، أو تغيّر مخزون منتج، أو موافقة على تعليق، تُمسح صفحاته من كاش Nginx خلال ثوانٍ. ')
                  + t('لا شبكة ولا مفاتيح: الطلب ملف محلي، ورعد لا يمسح إلا دومينات صاحب الموقع.')
                : t('يُحذف ملف الإضافة من wp-content/mu-plugins. لا يتغير شيء آخر في الموقع.')
        );
        if (!ok) return;
        btn.disabled = true;
        try {
            const r = await API.wpHelper({ domain, action: install ? 'install' : 'remove' });
            if (r?.success === false) showToast(r?.output || t('فشل'), 'error', 9000);
            else showToast(install ? t('المسح التلقائي مفعّل على {0}', domain) : t('أُزيل المسح التلقائي من {0}', domain), 'success');
        } catch (err) {
            showToast(t('فشل: {0}', err.message), 'error', 9000);
        } finally {
            loadDomainCache();
        }
    }
}

async function purgeUrls() {
    const ta = document.getElementById('dc-purge-urls');
    const btn = document.getElementById('dc-purge-url-btn');
    const urls = (ta?.value || '').split(/\s+/).map(u => u.trim()).filter(Boolean);
    if (!urls.length) { showToast(t('أدخل رابطًا واحدًا على الأقل (حتى {0})', 20), 'error'); return; }
    if (btn) btn.disabled = true;
    try {
        const r = await API.purgeCache({ urls });
        if (r?.success === false) showToast(r?.output || t('فشل المسح'), 'error', 9000);
        else showToast(t('مُسح {0} ملف من الكاش', r?.purge?.deleted ?? 0), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
    }
}
