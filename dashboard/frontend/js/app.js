/**
 * app.js — Main application controller.
 * Handles routing between views, sidebar nav, toasts, and live clock.
 */

import { icon } from './icons.js';
import { API } from './api.js';
import { initStatus }     from './views/status.js';
import { initDashboard }  from './views/dashboard.js';
import { initWebserver }  from './views/webserver-composer.js';
import { initCache }      from './views/cache-manager.js';
import { initPhp }        from './views/php-manager.js';
import { initDb }         from './views/db-manager.js';
import { initSecurity }   from './views/security.js';
import { initMonitor }    from './views/monitoring.js';
import { initSoftware }   from './views/software.js';
import { initMaintenance } from './views/maintenance.js';
import { initOptimize }   from './views/optimize.js';
import { initTuning }     from './views/tuning.js';
import { initBotProtection } from './views/bot-protection.js';
import { t, RAAD_LOCALE } from './i18n.js';

// ── View Registry ──────────────────────────────────────────────────────────
const VIEW_INITS = {
    status:     initStatus,
    webserver:  initWebserver,
    cache:      initCache,
    php:        initPhp,
    db:         initDb,
    security:   initSecurity,
    'bot-protection': initBotProtection,
    dashboard:  initDashboard,
    monitor:    initMonitor,
    tuning:     initTuning,
    maint:      initMaintenance,
    optimize:   initOptimize,
    software:   initSoftware,
};

const VIEW_TITLES = {
    status:     t('الحالة'),
    webserver:  t('الويب سيرفر'),
    cache:      t('الكاش'),
    php:        t('إدارة PHP'),
    db:         t('قواعد البيانات'),
    security:   t('الحماية'),
    'bot-protection': t('حماية البوتات'),
    dashboard:  t('الأداء'),
    monitor:    t('المراقبة'),
    tuning:     t('الضبط الذكي'),
    maint:      t('الصيانة'),
    optimize:   t('حسّن كل شيء'),
    software:   t('البرامج والتحديثات'),
};

let currentView = null;

// ── Navigation ─────────────────────────────────────────────────────────────
function navigateTo(viewName) {
    const viewEl = document.querySelector(`[data-view="${viewName}"].view`);
    const navEl  = document.querySelector(`[data-view="${viewName}"].nav-item`);
    if (!viewEl) return;

    // إطلاق viewleave على العرض السابق ليوقف مؤقّتاته (لم يكن يُطلَق أبداً)
    if (currentView) {
        document.querySelector(`[data-view="${currentView}"].view`)
            ?.dispatchEvent(new CustomEvent('viewleave'));
    }

    // Deactivate current
    document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
    document.querySelectorAll('.nav-item').forEach(n => n.classList.remove('active'));

    // Activate new
    viewEl.classList.add('active');
    viewEl.classList.add('fade-in');
    if (navEl) navEl.classList.add('active');

    document.getElementById('page-title').textContent = VIEW_TITLES[viewName] || viewName;

    currentView = viewName;

    // إعادة التهيئة عند كل دخول (بيانات حديثة) — viewleave أعلاه يوقف مؤقّتات الزيارة السابقة
    if (VIEW_INITS[viewName]) {
        VIEW_INITS[viewName](viewEl);
    }
}

// ── Toast System ───────────────────────────────────────────────────────────
/**
 * AUDIT FIX (Medium 3.4): دالة تهريب HTML بسيطة ومشتركة تُستخدم قبل حقن أي
 * نص قادم من الـ API (مثل entry.module, entry.action, err.message...) داخل
 * innerHTML. الخطورة كانت منخفضة (وصول مقيّد لجلسة WHM/root فقط)، لكن أي
 * نص حر ينتهي لاحقاً في change_log.reason أو رسالة خطأ تحتوي مدخلات مستخدم
 * كان يفتح الباب أمام XSS ذاتي. استخدم هذه الدالة بدل حقن القيم مباشرة.
 */
export function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    }[ch]));
}

export function showToast(message, type = 'info', duration = 4000) {
    const icons = { success: 'checkc', error: 'xc', info: 'info', warn: 'alert', warning: 'alert' };
    const container = document.getElementById('toast-container');

    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    // textContent وليس innerHTML — الرسائل تحوي err.message القادم من الخادم
    toast.innerHTML = icon(icons[type] || 'info');
    const text = document.createElement('span');
    text.textContent = String(message ?? '');
    toast.append(text);
    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(10px)';
        toast.style.transition = 'all 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, duration);
}

// ── Confirm Dialog ─────────────────────────────────────────────────────────
/** safe: عملية لا تحذف ولا تقطع شيئًا — زر التأكيد أزرق بدل الأحمر */
export function showConfirm(title, body, { safe = false } = {}) {
    return new Promise(resolve => {
        const overlay = document.getElementById('confirm-overlay');
        document.getElementById('confirm-title').textContent = title;
        document.getElementById('confirm-body').textContent  = body;
        const ok = document.getElementById('confirm-ok');
        ok.classList.toggle('btn-danger', !safe);
        ok.classList.toggle('btn-primary', safe);
        overlay.style.display = 'flex';

        const onOk     = () => { cleanup(); resolve(true); };
        const onCancel = () => { cleanup(); resolve(false); };
        const cleanup  = () => {
            overlay.style.display = 'none';
            document.getElementById('confirm-ok').removeEventListener('click', onOk);
            document.getElementById('confirm-cancel').removeEventListener('click', onCancel);
        };

        document.getElementById('confirm-ok').addEventListener('click', onOk);
        document.getElementById('confirm-cancel').addEventListener('click', onCancel);
    });
}

// ── Live Clock ─────────────────────────────────────────────────────────────
function startClock() {
    const el = document.getElementById('server-time');
    const tick = () => {
        el.textContent = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });
    };
    tick();
    setInterval(tick, 1000);
}

// ── Load Server Profile into sidebar ───────────────────────────────────────
async function loadQuickInfo() {
    try {
        const profile = await API.getSystemProfile();
        if (!profile) return;

        document.getElementById('app-version').textContent = `v${profile.version || '1.0.0'}`;
    } catch {
        // Silently ignore on first load
    }
}

// ── Boot ───────────────────────────────────────────────────────────────────
function boot() {
    // Sidebar toggle (mobile)
    document.getElementById('sidebar-toggle').addEventListener('click', () => {
        document.getElementById('sidebar').classList.toggle('open');
    });

    // Nav clicks
    document.querySelectorAll('.nav-item').forEach(item => {
        item.addEventListener('click', e => {
            e.preventDefault();
            const view = item.dataset.view;
            if (view) navigateTo(view);
        });
    });

    // روابط التنقل داخل العروض (مثل «عرض الكل» → tuning) — نفس سلوك صفحة WHM.
    // حاويات العروض (.view) تحمل data-view أيضًا — تُستبعد وإلا أعادت كل نقرة تهيئة العرض
    document.addEventListener('click', e => {
        const link = e.target.closest('[data-view]');
        if (link && !link.classList.contains('nav-item') && !link.classList.contains('view')) {
            const view = link.getAttribute('data-view');
            if (view && VIEW_INITS[view]) {
                e.preventDefault();
                navigateTo(view);
            }
        }
    });

    // Start services
    startClock();
    loadQuickInfo();

    // العرض الافتراضي: صفحة الحالة
    navigateTo('status');

    // Hide loading overlay
    setTimeout(() => {
        const lo = document.getElementById('loading-overlay');
        lo.classList.add('hidden');
        setTimeout(() => lo.remove(), 400);
    }, 600);
}

// ── Initialize on DOM ready ─────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', boot);
