/**
 * webserver-composer.js — 6 web server pattern selection cards
 * + بطاقة "إعدادات الويب سيرفر" تُبنى ديناميكياً من config/webserver.schema.json (عبر الـ API).
 */
import { API, runLiveJob } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t, RAAD_LOCALE } from '../i18n.js';
import { icon } from '../icons.js';

// النمط المدعوم رسمياً على cPanel هو nginx_apache (و apache_only)؛ الباقي تجريبي
const PATTERNS = [
    {
        id: 'nginx_apache',
        name: 'Nginx + Apache',
        icon: 'layers',
        desc: t('Nginx للملفات الثابتة، Apache للـ PHP. أعلى توافق مع .htaccess وcPanel.'),
        recommended: true,
        experimental: false,
    },
    {
        id: 'apache_only',
        name: t('Apache فقط'),
        icon: 'server',
        desc: t('الإعداد الكلاسيكي. توافق كامل، أداء أقل للملفات الثابتة.'),
        recommended: false,
        experimental: false,
    },
    {
        id: 'nginx_only',
        name: t('Nginx فقط'),
        icon: 'bolt',
        desc: t('أسرع للمواقع الثابتة. يتطلب PHP-FPM مباشرة. لا يدعم .htaccess.'),
        recommended: false,
        experimental: true,
    },
    {
        id: 'nginx_litespeed',
        name: 'Nginx + LiteSpeed',
        icon: 'gauge',
        desc: t('Nginx للـ SSL، LiteSpeed للـ PHP. أداء عالٍ مع .htaccess.'),
        recommended: false,
        experimental: true,
    },
    {
        id: 'full_hybrid',
        name: 'Full Hybrid',
        icon: 'globe',
        desc: t('Nginx + Varnish + Apache/LiteSpeed. للمواقع الكبيرة جداً.'),
        recommended: false,
        experimental: true,
    },
    {
        id: 'adaptive_mesh',
        name: 'Adaptive Mesh™',
        icon: 'spark',
        desc: t('يُوزّع الطلبات ذكياً حسب الحمل الحالي. تجريبي / خوادم قوية.'),
        recommended: false,
        experimental: true,
    },
];

/** النمط الذي تُطبَّق عليه إعدادات الويب سيرفر */
const SETTINGS_PATTERN = 'nginx_apache';

const EXPERIMENTAL_WARNING = t('هذا النمط تجريبي وقد يعطل بعض المواقع على cPanel — يُنصح بـ Nginx + Apache');

/** آخر مخطط/قيم محمّلة من الـ API (لجمع القيم والتحقق قبل الإرسال) */
let wsSchema = null;
let wsBusy   = false;

/** نتيجة فحص التوافق: تعارضات تحجب أنماط Nginx + مفتاح الأنماط التجريبية */
let wsCompat = { conflicts: [], blocks_nginx: false, experimental_enabled: false };

export function initWebserver(container) {
    container.innerHTML = buildHTML();
    loadCompat();
    loadCurrentPattern();
    loadHttp3();
    loadSettings();

    container.querySelectorAll('.mode-card').forEach(card => {
        card.addEventListener('click', () => applyPattern(card.dataset.pattern));
    });

    document.getElementById('http3-toggle').addEventListener('change', toggleHttp3);
    document.getElementById('ws-exp-toggle').addEventListener('change', toggleExperimental);
    document.getElementById('ws-save-btn').addEventListener('click', saveSettings);
    document.getElementById('ws-reset-btn').addEventListener('click', resetSettings);
    document.getElementById('ws-purge-btn').addEventListener('click', purgeCache);

    // تفعيل/تعطيل حقل الرقم عند تغيير "تلقائي" (تفويض حدث — النموذج يُعاد بناؤه)
    document.getElementById('ws-settings-form').addEventListener('change', onAutoToggle);
}

function buildHTML() {
    const cards = PATTERNS.map(p => `
        <div class="mode-card${p.experimental ? ' ws-is-exp' : ''}" data-pattern="${p.id}" id="pattern-${p.id}"${p.experimental ? ' hidden' : ''}>
            ${p.recommended ? `<div class="mode-recommended">${t('موصى به')}</div>` : ''}
            ${p.experimental ? `<div class="mode-recommended ws-exp">${t('تجريبي')}</div>` : ''}
            <div class="mode-icon">${icon(p.icon)}</div>
            <div class="mode-name">${p.name}</div>
            <div class="mode-desc">${p.desc}</div>
        </div>
    `).join('');

    return `
    <h2 class="section-title">${t('الويب سيرفر')}
        <span class="section-sub">${t('اختر نمط تشغيل الخوادم')}</span>
    </h2>
    <div class="card ws-card">
        <div class="card-header">
            <div class="card-title">${icon('layers')}${t('النمط الحالي')}</div>
            <span class="status-badge" id="current-pattern-badge">${t('جارٍ التحميل...')}</span>
        </div>
        <p class="ws-lead">
            ${t('التبديل بين الأنماط يُعيد تحميل خدمات الويب سيرفر تلقائياً. في حال فشل أي دومين سيتم التراجع الفوري. النمط المدعوم على cPanel هو')} <strong>Nginx + Apache</strong> ${t('(أو Apache فقط)؛ الأنماط المعلَّمة "تجريبي" قد تعطل بعض المواقع.')}
        </p>
        <div id="ws-compat"></div>
        <div class="ws-row ws-exp-row">
            <div>
                <div class="ws-label">${t('إظهار الأنماط التجريبية')}</div>
                <div class="ws-help">${t('أربعة أنماط غير مختبرة على كل سيرفرات cPanel. مخفية ومرفوضة حتى تفعّل هذا الخيار.')}</div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="ws-exp-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
    </div>
    <div class="grid-3 ws-patterns">${cards}</div>

    <!-- إعدادات الويب سيرفر — تُبنى من المخطط config/webserver.schema.json -->
    <div class="card ws-card" id="ws-settings-card">
        <div class="card-header">
            <div class="card-title">${icon('settings')}${t('إعدادات الويب سيرفر')}</div>
            <span class="status-badge status-info" id="ws-nginx-badge">Nginx: —</span>
        </div>
        <div id="ws-status-strip" class="ws-strip">
            ${t('جارٍ التحميل...')}
        </div>
        <div id="ws-pattern-note" class="callout info ws-note" style="display:none">${icon('info')}
            <div>${t('الإعدادات تُطبَّق عند تفعيل نمط Nginx + Apache. يمكنك تعديلها وحفظها الآن وستُستخدم تلقائياً عند التفعيل.')}</div>
        </div>
        <div id="ws-settings-form" class="ws-form">${t('جارٍ التحميل...')}</div>
        <div class="ws-actions">
            <button class="btn btn-primary" id="ws-save-btn">${icon('check', 'ico-sm')}${t('حفظ وتطبيق')}</button>
            <button class="btn btn-ghost" id="ws-reset-btn">${icon('refresh', 'ico-sm')}${t('استعادة الافتراضي')}</button>
            <button class="btn btn-ghost" id="ws-purge-btn">${icon('trash', 'ico-sm')}${t('مسح كاش Nginx')}</button>
        </div>
    </div>

    <!-- AUDIT §5.2: HTTP/3 (QUIC) — خيار متقدم فوق أي نمط Nginx حالي -->
    <div class="card ws-card">
        <div class="ws-row">
            <div>
                <div class="card-title ws-row-title">${icon('bolt')}${t('HTTP/3 (QUIC) — خيار متقدم')}</div>
                <div class="ws-help">
                    ${t('يقلّل زمن الاستجابة على الشبكات الخلوية (مفيد خصوصاً للجمهور في السعودية ومصر). يتطلب Nginx مبني بدعم http_v3_module — سيُرفَض تلقائياً لو غير متوفر.')}
                </div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="http3-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
    </div>

    <div class="card ws-card" id="pattern-log" style="display:none">
        <div class="card-title ws-row-title">${icon('file')}${t('مخرجات التطبيق')}</div>
        <pre id="pattern-output" class="mono ws-log"></pre>
    </div>
    <style>
    .ws-card { margin-bottom:24px; }
    .ws-lead { margin:0; color:var(--text-secondary); font-size:13.5px; line-height:1.7; }
    .ws-patterns { margin-bottom:24px; row-gap:24px; padding-top:8px; }
    .ws-exp-row { margin-top:16px; padding-top:16px; border-top:1px solid var(--border); }
    #ws-compat .callout { margin-top:16px; }
    #ws-compat ul { margin:6px 0 0; padding-inline-start:18px; line-height:1.7; }
    .mode-card.ws-blocked { opacity:.55; cursor:not-allowed; }
    .mode-card[hidden] { display:none; }
    .mode-recommended.ws-exp { background:var(--warning-soft); color:var(--warning); border:1px solid var(--warning-border); }
    .ws-strip { display:flex; flex-wrap:wrap; align-items:center; gap:8px 20px; font-size:13px; color:var(--text-secondary); background:var(--bg-subtle); border:1px solid var(--border); border-radius:var(--r-md); padding:12px 16px; margin-bottom:16px; }
    .ws-strip strong { color:var(--text-primary); font-weight:600; }
    .ws-strip details { flex-basis:100%; }
    .ws-strip summary { cursor:pointer; font-weight:500; }
    .ws-strip ul { margin:8px 0 0; padding-inline-start:20px; line-height:1.8; }
    .ws-strip .ws-warnings { color:var(--warning); }
    .ws-strip .ws-docroots-skipped { color:var(--text-muted); }
    .ws-strip .ws-state-error { flex-basis:100%; color:var(--danger); white-space:pre-wrap; }
    .ws-note { margin-bottom:16px; }
    .ws-form { color:var(--text-muted); font-size:13px; }
    .ws-group { margin-bottom:22px; }
    .ws-group-title { font-weight:600; font-size:14px; color:var(--text-primary); padding-bottom:8px; border-bottom:1px solid var(--border); }
    .ws-field { padding:12px 0; border-bottom:1px solid var(--border); }
    .ws-group .ws-field:last-child { border-bottom:0; }
    .ws-row { display:flex; align-items:center; justify-content:space-between; gap:12px 20px; flex-wrap:wrap; }
    .ws-row-title { margin-bottom:4px; }
    .ws-label { font-weight:500; font-size:13.5px; color:var(--text-primary); }
    .ws-help, .ws-opt-help { font-size:12.5px; color:var(--text-muted); margin-top:4px; line-height:1.65; }
    .ws-opt-help { margin-top:6px; }
    .ws-opt-warn { display:flex; gap:6px; align-items:flex-start; color:var(--warning); margin-top:6px; line-height:1.6; }
    .ws-opt-warn .ico { margin-top:2px; }
    .ws-range { font-size:12px; color:var(--text-muted); margin-top:2px; }
    .ws-effective { font-size:12px; color:var(--warning); margin-top:2px; }
    .ws-effective.ws-eff-info { color:var(--accent-light); }
    .ws-field .form-input { height:34px; }
    .ws-wide { min-width:240px; width:auto; }
    .ws-num { width:130px; }
    .ws-auto-box { display:flex; align-items:center; gap:6px; font-size:12.5px; color:var(--text-secondary); cursor:pointer; }
    .ws-num-wrap { display:flex; align-items:center; gap:10px; }
    .ws-bot-note { font-size:12.5px; margin-top:8px; line-height:1.7; color:var(--text-secondary); }
    .ws-bot-on { color:var(--success); margin-top:4px; }
    .ws-bot-off { color:var(--danger); margin-top:4px; }
    .ws-actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:20px; padding-top:16px; border-top:1px solid var(--border); }
    .ws-log { margin:12px 0 0; background:var(--code-bg); color:var(--code-text); padding:14px 16px; border-radius:var(--r-md); font-size:12px; max-height:300px; overflow-y:auto; white-space:pre-wrap; direction:ltr; text-align:left; }
    .ws-err { color:var(--danger); }
    </style>`;
}

async function loadCurrentPattern() {
    try {
        const data = await API.getWebserverPattern();
        const badge = document.getElementById('current-pattern-badge');
        if (badge && data?.pattern) {
            const p = PATTERNS.find(x => x.id === data.pattern);
            badge.textContent = p ? p.name : data.pattern;
            badge.className = `status-badge ${p ? 'status-ok' : 'status-warn'}`;
            const cur = document.getElementById(`pattern-${data.pattern}`);
            if (cur) { cur.classList.add('selected'); cur.hidden = false; }
        }
    } catch { /* silent */ }
}

async function loadHttp3() {
    try {
        const data = await API.getHttp3();
        const toggle = document.getElementById('http3-toggle');
        if (toggle) toggle.checked = !!data?.enabled;
    } catch { /* silent */ }
}

async function toggleHttp3(e) {
    const enabled = e.target.checked;
    try {
        const result = await API.setHttp3(enabled);
        showToast(enabled ? t('HTTP/3 مُفعَّل') : t('HTTP/3 مُعطَّل'), 'success');
        if (result?.output) showLog(result.output);
    } catch (err) {
        e.target.checked = !enabled; // تراجع عن الحالة المرئية عند الفشل
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

async function applyPattern(patternId) {
    const p = PATTERNS.find(x => x.id === patternId);
    if (!p) return;
    if (patternId !== 'apache_only' && wsCompat.blocks_nginx) {
        const why = wsCompat.conflicts.filter(c => c.severity === 'block').map(c => c.title).join(' · ');
        showToast(t('لا يمكن تفعيل نمط Nginx: {0}', why), 'error');
        return;
    }

    const confirmed = await showConfirm(
        t('تطبيق نمط: {0}', p.name),
        t('سيتم إعادة تحميل خدمات الويب سيرفر الآن. هذا يستغرق بضع ثوانٍ. المواقع ستبقى متاحة خلال الانتقال.')
    );
    if (!confirmed) return;

    // تأكيد إضافي للأنماط التجريبية
    if (p.experimental) {
        const sure = await showConfirm(t('نمط تجريبي: {0}', p.name), EXPERIMENTAL_WARNING);
        if (!sure) return;
    }

    const btn = document.querySelector(`[data-pattern="${patternId}"]`);
    if (btn) btn.style.opacity = '0.5';

    const logCard = document.getElementById('pattern-log');
    const logEl   = document.getElementById('pattern-output');
    logCard.style.display = '';
    logEl.textContent = t('جارٍ التطبيق...\n');

    try {
        const result = await runLiveJob({
            title: t('تطبيق نمط الويب سيرفر ({0})', p.name),
            outputEl: logEl,
            fallbackText: t('تم بنجاح'),
        }, () => API.setWebserverPattern(patternId, { async: true }));
        logEl.textContent = result?.output || t('تم بنجاح');

        // Update selected UI
        document.querySelectorAll('.mode-card').forEach(c => c.classList.remove('selected'));
        btn?.classList.add('selected');

        const badge = document.getElementById('current-pattern-badge');
        if (badge) { badge.textContent = p.name; badge.className = 'status-badge status-ok'; }

        showToast(t('تم تطبيق نمط {0} بنجاح', p.name), 'success');
    } catch (err) {
        logEl.textContent += t('\n❌ خطأ: {0}', err.message);
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        if (btn) btn.style.opacity = '1';
        loadSettings(); // النمط يغيّر ملاحظة "تُطبَّق عند التفعيل" وشريط الحالة
    }
}

// ── التوافق والأنماط التجريبية ─────────────────────────────────────────────

async function loadCompat() {
    try {
        wsCompat = await API.getCompat();
    } catch (_) {
        return; // الفحص إرشادي في الواجهة — الحارس الحقيقي في الـ API
    }
    renderCompat();
}

function renderCompat() {
    const box = document.getElementById('ws-compat');
    if (!box) return;
    const list = Array.isArray(wsCompat.conflicts) ? wsCompat.conflicts : [];
    const block = list.filter(c => c.severity === 'block');
    const warn  = list.filter(c => c.severity !== 'block');
    const item  = c => `<li><strong>${escapeHtml(c.title)}</strong> — ${escapeHtml(c.detail)}</li>`;
    // Engintron و ea-nginx يُنقلان إلى رعد بنقرة (نسخة احتياطية + تراجع تلقائي) — LiteSpeed لا
    const migratable = block.filter(c => c.id === 'engintron' || c.id === 'ea_nginx');
    box.innerHTML =
        (block.length ? `<div class="callout error">${icon('alert')}<div>${t('أنماط Nginx معطّلة على هذا السيرفر:')}<ul>${block.map(item).join('')}</ul>`
            + (migratable.length ? `<button class="btn btn-primary btn-sm" id="ws-migrate-btn" style="margin-top:10px">${icon('refresh', 'ico-sm')}${t('الانتقال إلى رعد')}</button>` : '')
            + `</div></div>` : '')
        + (warn.length ? `<div class="callout warn">${icon('info')}<div><ul>${warn.map(item).join('')}</ul></div></div>` : '');

    document.getElementById('ws-migrate-btn')?.addEventListener('click', runMigration);

    document.querySelectorAll('.mode-card').forEach(card => {
        card.classList.toggle('ws-blocked', !!wsCompat.blocks_nginx && card.dataset.pattern !== 'apache_only');
    });
    const tg = document.getElementById('ws-exp-toggle');
    if (tg) tg.checked = !!wsCompat.experimental_enabled;
    showExperimental(!!wsCompat.experimental_enabled);
}

async function runMigration() {
    const btn = document.getElementById('ws-migrate-btn');
    if (btn) btn.disabled = true;
    try {
        const plan = await API.getMigratePlan();
        if (!plan?.can_migrate) {
            const why = (plan?.blockers || []).join(' · ') || t('لا Engintron ولا ea-nginx على هذا السيرفر');
            showToast(t('لا يمكن الانتقال: {0}', why), 'error', 9000);
            return;
        }
        const name = plan.source === 'engintron' ? 'Engintron' : 'ea-nginx';
        const ok = await showConfirm(t('الانتقال من {0} إلى رعد', name),
            String(plan.plan || '')
            + '\n\n' + (plan.handover
                ? t('Apache لا يُعاد تشغيله، وNginx يُعاد تشغيله مرة واحدة: انقطاع نحو ثانية.')
                : t('قد تنقطع المواقع ثوانيَ معدودة أثناء نقل Apache بين المنافذ.'))
            + '\n' + t('للعودة لاحقًا: raad migrate --restore <مجلد النسخة> (يظهر في السجل).'));
        if (!ok) return;
        const r = await runLiveJob({
            title: t('الانتقال من {0} إلى رعد', name),
            fallbackText: t('اكتمل الانتقال'),
        }, () => API.runMigrate({ source: plan.source, confirm: true, async: true }));
        showToast(r?.success ? t('اكتمل الانتقال إلى رعد') : t('فشل الانتقال وأُعيد السيرفر كما كان — راجع السجل'),
            r?.success ? 'success' : 'error', 12000);
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error', 9000);
    } finally {
        if (btn) btn.disabled = false;
        loadCompat();
        loadSettings();
    }
}

function showExperimental(on) {
    document.querySelectorAll('.mode-card.ws-is-exp').forEach(card => {
        // النمط المفعّل حاليًا يبقى ظاهرًا حتى لو كان تجريبيًا — كي يرى المدير ما يعمل
        card.hidden = !on && !card.classList.contains('selected');
    });
}

async function toggleExperimental(e) {
    const enabled = e.target.checked;
    if (enabled) {
        const sure = await showConfirm(t('إظهار الأنماط التجريبية'), EXPERIMENTAL_WARNING);
        if (!sure) { e.target.checked = false; return; }
    }
    try {
        const res = await API.setExperimental(enabled);
        wsCompat.experimental_enabled = !!res?.experimental_enabled;
        showExperimental(wsCompat.experimental_enabled);
    } catch (err) {
        e.target.checked = !enabled;
        showToast(t('فشل: {0}', err.message), 'error');
    }
}

// ── إعدادات الويب سيرفر ─────────────────────────────────────────────────────

function showLog(text) {
    const logCard = document.getElementById('pattern-log');
    const logEl   = document.getElementById('pattern-output');
    if (!logCard || !logEl) return;
    logCard.style.display = '';
    logEl.textContent = String(text ?? '');
}

async function loadSettings() {
    const form = document.getElementById('ws-settings-form');
    if (!form) return;
    try {
        const data = await API.getWebserverSettings();
        wsSchema = data?.schema || null;
        renderSettings(data);
    } catch (err) {
        wsSchema = null;
        form.innerHTML = `<div class="ws-err">${t('تعذّر تحميل الإعدادات: {0}', escapeHtml(err.message))}</div>`;
    }
    loadNginxStatus();
}

async function loadNginxStatus() {
    const badge = document.getElementById('ws-nginx-badge');
    if (!badge) return;
    try {
        const st = await API.getWebserverStatus();
        badge.className = `status-badge ${st?.nginx_running ? 'status-ok' : 'status-warn'}`;
        badge.textContent = st?.nginx_running ? t('Nginx: يعمل') : t('Nginx: متوقف');
    } catch {
        badge.className = 'status-badge status-info';
        badge.textContent = 'Nginx: —';
    }
}

function renderSettings(data) {
    const form = document.getElementById('ws-settings-form');
    if (!form) return;

    const schema    = data?.schema || {};
    const settings  = schema.settings || {};
    const values    = data?.values || {};
    const effective = data?.effective || null;
    // قرار حماية البوتات كما كان لحظة آخر توليد — يُعرض تحت مفتاح bot_protection
    // كي يرى المستخدم من هذه الصفحة أيضاً لماذا لا يُحظر شيء، بلا انتقال للتبويب الآخر
    BOT_STATE = data?.state?.bot_protection || null;
    const pattern   = data?.pattern || 'unknown';

    renderStatusStrip(pattern, data?.state || null);
    const note = document.getElementById('ws-pattern-note');
    if (note) note.style.display = pattern === SETTINGS_PATTERN ? 'none' : '';

    // تجميع حسب group بترتيب المخطط؛ أي مجموعة غير معرّفة تذهب لـ "أخرى"
    const groups = (schema.groups || []).map(g => ({ id: g.id, label: t(g.label), keys: [] }));
    const other  = { id: '_other', label: t('أخرى'), keys: [] };
    Object.keys(settings).forEach(key => {
        const g = groups.find(x => x.id === settings[key].group) || other;
        g.keys.push(key);
    });
    if (other.keys.length) groups.push(other);

    form.innerHTML = groups.filter(g => g.keys.length).map(g => `
        <div class="ws-group" data-group="${escapeHtml(g.id)}">
            <div class="ws-group-title">${escapeHtml(g.label)}</div>
            ${g.keys.map(key => renderField(key, settings[key], values[key], effective)).join('')}
        </div>
    `).join('') || `<div>${t('لا توجد إعدادات في المخطط.')}</div>`;
}

let BOT_STATE = null;

/**
 * سطر الحقيقة تحت مفتاح bot_protection: «سارٍ» أم «مولَّد وغير سارٍ» ولماذا.
 * هذا المفتاح تجاوز لا مصدر: الفئات في تبويب «حماية البوتات» هي ما يحكم افتراضياً.
 */
function botNote() {
    const d = BOT_STATE;
    const base = '<div class="ws-bot-note">'
        + `${t('هذا المفتاح')} <strong>${t('يتبع فئات تبويب «حماية البوتات»')}</strong> ${t('ما لم تتجاوزه هنا بـ «مُفعّل دائماً» أو «مطفأ دائماً».')}`;
    if (!d) {
        return base + '</div>';
    }
    const head  = d.include
        ? `${icon('checkc', 'ico-xs')} ${t('سارٍ في Nginx الآن')}`
        : `${icon('xc', 'ico-xs')} ${t('غير سارٍ في Nginx الآن')}`;
    return base
        + `<div class="${d.include ? 'ws-bot-on' : 'ws-bot-off'}">${head} — ${escapeHtml(String(d.reason || ''))}</div>`
        + (Number.isInteger(d.categories_enabled)
            ? `<div class="ws-range">${t('فئات مُفعّلة ومحفوظة: {0}', escapeHtml(String(d.categories_enabled)))}` +
              (Number.isInteger(d.conf_rules) ? t(' · أسطر قواعد في ملف الحظر: {0}', escapeHtml(String(d.conf_rules))) : '') + '</div>'
            : '')
        + '</div>';
}

function renderField(key, def, value, effective) {
    const k     = escapeHtml(key);
    const label = escapeHtml(def.label ? t(def.label) : key);
    const help  = def.help ? `<div class="ws-help">${escapeHtml(t(def.help))}</div>` : '';
    const hasEff = effective && Object.prototype.hasOwnProperty.call(effective, key);

    if (def.type === 'bool') {
        const on = value === true;
        // للقيم المنطقية: نُظهر الفعلية فقط إن اختلفت عن المحفوظة (لم تُطبَّق بعد)
        const eff = hasEff && effective[key] !== value
            ? `<div class="ws-effective">${t('القيمة الفعلية: {0}', effective[key] ? t('مفعّل') : t('معطّل'))}</div>`
            : '';
        return `
        <div class="ws-field" data-key="${k}" data-type="bool" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <label class="toggle-switch">
                    <input type="checkbox" class="ws-bool" id="ws-in-${k}" ${on ? 'checked' : ''}>
                    <span class="toggle-slider"></span>
                </label>
            </div>
            ${eff}${help}
        </div>`;
    }

    // enum: قائمة اختيار + شرح الخيار المحدد (وتنبيهه إن كان له تنبيه)
    if (def.type === 'enum') {
        const opts = Array.isArray(def.options) ? def.options : [];
        const cur  = opts.some(o => o.value === value) ? value : def.default;
        const effO = hasEff ? opts.find(o => o.value === effective[key]) : null;
        const eff  = hasEff && effective[key] !== cur
            ? `<div class="ws-effective">${t('القيمة الفعلية: {0}', escapeHtml(effO ? (effO.label ? t(effO.label) : effO.value) : effective[key]))}</div>`
            : '';
        const optHelp = opts.map(o => `
            <div class="ws-opt-help" data-value="${escapeHtml(o.value)}"${o.value === cur ? '' : ' style="display:none"'}>${escapeHtml(o.help ? t(o.help) : '')}
                ${o.warn ? `<div class="ws-opt-warn">${icon('alert', 'ico-sm')}<span>${escapeHtml(t(o.warn))}</span></div>` : ''}
            </div>`).join('');
        return `
        <div class="ws-field" data-key="${k}" data-type="enum" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <select class="form-input ws-enum ws-wide" id="ws-in-${k}">
                    ${opts.map(o => `<option value="${escapeHtml(o.value)}"${o.value === cur ? ' selected' : ''}>${escapeHtml(o.label ? t(o.label) : o.value)}</option>`).join('')}
                </select>
            </div>
            ${eff}${help}${optHelp}${key === 'bot_protection' ? botNote() : ''}
        </div>`;
    }

    // string: حقل نصي بنمط صارم من المخطط. الخادم يتحقق مجدداً بالنمط نفسه —
    // القيمة تُكتب حرفياً في إعداد Nginx، فلا تُقبل بلا تحقق في الطرفين.
    if (def.type === 'string') {
        const cur = typeof value === 'string' ? value : (def.default ?? '');
        const eff = hasEff && effective[key] !== cur
            ? `<div class="ws-effective">${t('القيمة الفعلية: {0}', escapeHtml(String(effective[key])))}</div>`
            : '';
        return `
        <div class="ws-field" data-key="${k}" data-type="string" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <input type="text" class="form-input ws-str mono ws-wide" id="ws-in-${k}"
                       maxlength="${escapeHtml(def.maxlen || 128)}" value="${escapeHtml(cur)}"
                       placeholder="${escapeHtml(def.default ?? '')}">
            </div>
            ${eff}${help}
        </div>`;
    }

    // int
    const isAuto  = value === 'auto';
    const effNum  = hasEff && Number.isInteger(effective[key]) ? effective[key] : null;
    const shown   = isAuto ? (effNum ?? '') : (Number.isInteger(value) ? value : '');
    const autoBox = def.auto ? `
        <label class="ws-auto-box">
            <input type="checkbox" class="ws-auto" ${isAuto ? 'checked' : ''}> ${t('تلقائي')}
        </label>` : '';
    const eff = hasEff
        ? `<div class="ws-effective ws-eff-info">${t('القيمة الفعلية: {0}', escapeHtml(effective[key]))}</div>`
        : '';
    return `
        <div class="ws-field" data-key="${k}" data-type="int" >
            <div class="ws-row">
                <label for="ws-in-${k}" class="ws-label">${label}</label>
                <div class="ws-num-wrap">
                    ${autoBox}
                    <input type="number" class="form-input ws-num" id="ws-in-${k}"
                           min="${escapeHtml(def.min)}" max="${escapeHtml(def.max)}" step="1"
                           value="${escapeHtml(shown)}" placeholder="${isAuto ? 'auto' : ''}" ${isAuto ? 'disabled' : ''}>
                </div>
            </div>
            <div class="ws-range">${t('المدى: {0} – {1}', escapeHtml(def.min), escapeHtml(def.max))}</div>
            ${eff}${help}
        </div>`;
}

function renderStatusStrip(pattern, state) {
    const strip = document.getElementById('ws-status-strip');
    if (!strip) return;

    const p = PATTERNS.find(x => x.id === pattern);
    const items = [`<span>${t('النمط:')} <strong>${escapeHtml(p ? p.name : pattern)}</strong></span>`];

    if (!state) {
        items.push(`<span>${t('آخر توليد:')} <strong>${t('لم يُولَّد بعد')}</strong></span>`);
    } else {
        const resultMap = {
            ok:      ['status-ok',    t('نجح')],
            error:   ['status-error', t('فشل')],
            skipped: ['status-info',  t('تخطّى')],
        };
        const [cls, txt] = resultMap[state.result] || ['status-info', String(state.result ?? '—')];
        items.push(`<span>${t('آخر توليد:')} <strong class="mono">${escapeHtml(formatTime(state.generated_at))}</strong>
            <span class="status-badge ${cls}">${escapeHtml(txt)}</span></span>`);
        if (state.nginx_version) {
            items.push(`<span>Nginx: <strong class="mono">${escapeHtml(state.nginx_version)}</strong></span>`);
        }
        items.push(`<span>${t('مواقع HTTP:')} <strong>${escapeHtml(state.http_hosts ?? '—')}</strong></span>`);
        items.push(`<span>${t('مواقع HTTPS:')} <strong>${escapeHtml(state.https_vhosts ?? '—')}</strong></span>`);
        // «الملفات الثابتة» من القرص: من يُقدَّم من القرص فعلاً، ومن بقي على Apache ولماذا
        if (state.static_files && state.static_files !== 'proxy') {
            items.push(`<span class="ws-docroots">${t('تُقدَّم من القرص:')} <strong>${escapeHtml(state.docroot_hosts ?? 0)}</strong> ${t('دومين')}</span>`);
            const skipped = Array.isArray(state.docroots_skipped) ? state.docroots_skipped : [];
            if (skipped.length) {
                items.push(`<details class="ws-docroots-skipped">
                    <summary>${t('{0} دومين بقي على Apache (جذره غير معروف)', escapeHtml(state.docroots_skipped_count ?? skipped.length))}</summary>
                    <ul>${
                        skipped.map(x => `<li>${escapeHtml(x)}</li>`).join('')}</ul></details>`);
            }
        }
        // الحماية من الهجمات كما وُلِّدت فعلًا (لا كما في النموذج قبل الحفظ)
        const ap = state.attack_protection;
        if (ap) {
            const parts = [];
            if (ap.xmlrpc === 'block') parts.push(t('xmlrpc.php محظور'));
            else if (ap.xmlrpc === 'guard') parts.push(t('xmlrpc.php ذكي ({0} دومين بلا ووردبريس ← 404)', escapeHtml(ap.xmlrpc_absent ?? 0)));
            if (ap.post_per_min) parts.push(t('POST {0}/دقيقة لكل IP', escapeHtml(ap.post_per_min)));
            if (ap.conn_per_ip) parts.push(t('{0} طلبًا متزامنًا لكل IP', escapeHtml(ap.conn_per_ip)));
            items.push(`<span class="ws-attack">${t('الحماية من الهجمات:')} <strong>${parts.length ? parts.join(' · ') : t('معطّلة')}</strong></span>`);
        }
        // تحذيرات المولّد (شهادة تخطّاها، PHP بلا سقف عمليات، حماية بوتات لم تُدرَج...)
        const warns = Array.isArray(state.warnings) ? state.warnings : [];
        if (warns.length) {
            items.push(`<details class="ws-warnings"${warns.some(w => w.includes(t('PHP بلا سقف'))) ? ' open' : ''}>
                <summary>${icon('alert', 'ico-sm')} ${t('{0} تنبيه من آخر توليد', escapeHtml(warns.length))}</summary>
                <ul>${
                    warns.map(x => `<li>${escapeHtml(x)}</li>`).join('')}</ul></details>`);
        }
        if (state.result === 'error' && state.error) {
            items.push(`<div class="ws-state-error">${escapeHtml(state.error)}</div>`);
        }
    }
    strip.innerHTML = items.join('');
}

function formatTime(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(iso);
    return d.toLocaleString(RAAD_LOCALE, { hour12: false });
}

function onAutoToggle(e) {
    const box = e.target;
    // enum: إظهار شرح/تنبيه الخيار المحدد فقط
    if (box.classList?.contains('ws-enum')) {
        const f = box.closest('.ws-field');
        f?.querySelectorAll('.ws-opt-help').forEach(h => {
            h.style.display = h.dataset.value === box.value ? '' : 'none';
        });
        return;
    }
    if (!box.classList?.contains('ws-auto')) return;
    const field = box.closest('.ws-field');
    const input = field?.querySelector('.ws-num');
    if (!input) return;
    input.disabled = box.checked;
    input.placeholder = box.checked ? 'auto' : '';
    if (!box.checked && input.value === '') {
        // بداية معقولة: الافتراضي الرقمي إن وُجد، وإلا الحد الأدنى
        const def = wsSchema?.settings?.[field.dataset.key];
        input.value = Number.isInteger(def?.default) ? def.default : (def?.min ?? '');
    }
}

/**
 * يجمع كل القيم من النموذج ويتحقق منها محلياً (الخادم يتحقق مجدداً بصرامة).
 * @returns {object|null} null إن وُجد حقل غير صالح (مع toast وتركيز على الحقل)
 */
function collectValues() {
    const settings = wsSchema?.settings;
    if (!settings) return null;
    const out = {};
    for (const field of document.querySelectorAll('#ws-settings-form .ws-field')) {
        const key = field.dataset.key;
        const def = settings[key];
        if (!def) continue;

        if (def.type === 'bool') {
            out[key] = !!field.querySelector('.ws-bool')?.checked;
            continue;
        }

        if (def.type === 'enum') {
            const sel     = field.querySelector('.ws-enum');
            const v       = String(sel?.value ?? '');
            const allowed = (Array.isArray(def.options) ? def.options : []).map(o => o.value);
            if (!allowed.includes(v)) {
                showToast(t('{0}: اختر قيمة صالحة', (def.label ? t(def.label) : key)), 'error');
                sel?.focus();
                return null;
            }
            out[key] = v;
            continue;
        }

        if (def.type === 'string') {
            const input = field.querySelector('.ws-str');
            const v     = String(input?.value ?? '').trim();
            const max   = Number(def.maxlen || 128);
            let ok      = v.length > 0 && v.length <= max;
            if (ok && typeof def.pattern === 'string') {
                try { ok = new RegExp(`^(?:${def.pattern})$`).test(v); } catch { ok = true; }
            }
            if (!ok) {
                showToast(t('{0}: القيمة لا تطابق الصيغة المطلوبة', (def.label ? t(def.label) : key)), 'error');
                input?.focus();
                return null;
            }
            out[key] = v;
            continue;
        }

        const auto = field.querySelector('.ws-auto');
        if (def.auto && auto?.checked) {
            out[key] = 'auto';
            continue;
        }
        const input = field.querySelector('.ws-num');
        const raw   = String(input?.value ?? '').trim();
        const num   = Number(raw);
        if (raw === '' || !Number.isInteger(num) || num < def.min || num > def.max) {
            showToast(t('{0}: أدخل عدداً صحيحاً بين {1} و {2}', (def.label ? t(def.label) : key), def.min, def.max), 'error');
            input?.focus();
            return null;
        }
        out[key] = num;
    }
    return out;
}

function setBusy(busy) {
    wsBusy = busy;
    ['ws-save-btn', 'ws-reset-btn', 'ws-purge-btn'].forEach(id => {
        const b = document.getElementById(id);
        if (b) b.disabled = busy;
    });
}

/** نتيجة الحفظ/الاستعادة: applied=false مع reason = حُفظ فقط (النمط غير مفعّل) */
function reportSaveResult(result, okMsg) {
    if (result?.output) showLog(result.output);
    if (result?.applied) {
        showToast(okMsg, 'success');
    } else {
        showToast(t('تم الحفظ. {0}', result?.reason || '').trim(), 'info', 6000);
    }
}

async function saveSettings() {
    if (wsBusy) return;
    const values = collectValues();
    if (!values) return;

    setBusy(true);
    try {
        const result = await API.saveWebserverSettings(values);
        reportSaveResult(result, t('تم حفظ الإعدادات وتطبيقها على Nginx'));
    } catch (err) {
        // عند فشل التطبيق يعيد الخادم الإعدادات السابقة — نعرض السبب ونعيد التحميل
        showLog(`❌ ${err.message}`);
        showToast(t('فشل: {0}', err.message), 'error', 8000);
    } finally {
        setBusy(false);
        loadSettings();
    }
}

async function resetSettings() {
    if (wsBusy) return;
    const ok = await showConfirm(
        t('استعادة الإعدادات الافتراضية'),
        t('ستعود كل إعدادات الويب سيرفر إلى قيمها الافتراضية وتُطبَّق فوراً. هل تريد المتابعة؟')
    );
    if (!ok) return;

    setBusy(true);
    try {
        const result = await API.resetWebserverSettings();
        reportSaveResult(result, t('تمت استعادة الإعدادات الافتراضية وتطبيقها'));
    } catch (err) {
        showLog(`❌ ${err.message}`);
        showToast(t('فشل: {0}', err.message), 'error', 8000);
    } finally {
        setBusy(false);
        loadSettings();
    }
}

async function purgeCache() {
    if (wsBusy) return;
    setBusy(true);
    try {
        const result = await API.purgeNginxCache();
        if (result?.output) showLog(result.output);
        showToast(t('تم مسح كاش Nginx'), 'success');
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    } finally {
        setBusy(false);
    }
}
