/**
 * tuning.js — AI Tuning Recommendations view.
 * Shows pending recommendations from tuning_recommender.py with apply/dismiss.
 */
import { API } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t } from '../i18n.js';
import { icon } from '../icons.js';

// AUDIT FIX (Medium 3.4): تُخزَّن التوصيات هنا بدل تمرير نصوصها (خصوصاً
// r.title) مباشرة داخل سلسلة onclick="...('${r.title}')" — كان هذا يسمح
// بكسر سياق الـ JS attribute عبر علامة اقتباس واحدة ضمن أي حقل نصي قادم من
// محرك التوصيات (Python)، وهو ما يتجاوز إشكال innerHTML العادي ويصل لتنفيذ
// كود فعلي، وليس فقط XSS ذاتي بسيط.
let recsById = {};

export function initTuning(container) {
    container.innerHTML = buildHTML();
    loadRecommendations();
    loadElasticFpmStatus();
    document.getElementById('refresh-recs-btn').addEventListener('click', loadRecommendations);
    document.getElementById('elastic-fpm-toggle').addEventListener('change', toggleElasticFpm);
}

function buildHTML() {
    return `
    <h2 class="section-title">${t('الضبط الذكي')}
        <span class="section-sub">${t('توصيات مبنية على بيانات أداء السيرفر الفعلية')}</span>
    </h2>

    <div class="card" style="margin-bottom:24px">
        <div style="display:flex;align-items:center;justify-content:space-between">
            <div>
                <div class="card-title">${icon('spark')}${t('التوصيات المعلّقة')}</div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px">
                    ${t('يُحلَّل الأداء كل ساعة. لا يُطبَّق أي تغيير تلقائياً بدون موافقتك.')}
                </div>
            </div>
            <button class="btn btn-ghost btn-sm" id="refresh-recs-btn">${icon('refresh', 'ico-sm')}${t('تحديث')}</button>
        </div>
    </div>

    <div id="recs-container">
        <div style="text-align:center;padding:48px;color:var(--text-muted)">
            <div class="loading-spinner tn-spin"></div>
            ${t('جارٍ تحليل بيانات السيرفر...')}
        </div>
    </div>

    <!-- AUDIT §5.2: واجهة toggle واضحة لـ Elastic FPM بدل الاعتماد فقط على
         استدعاء API مباشر أو تطبيق توصية AI بعد ظهورها -->
    <div class="card" style="margin-top:24px">
        <div style="display:flex;align-items:center;justify-content:space-between">
            <div>
                <div class="card-title" style="margin-bottom:4px">${icon('cpu')}Elastic FPM</div>
                <div style="font-size:12px;color:var(--text-muted)">
                    ${t('تكيّف pm.max_children تلقائياً حسب الحمل الفعلي بدل قيمة ثابتة. غير مفعّل افتراضياً — فعّله هنا مباشرة.')}
                </div>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" id="elastic-fpm-toggle">
                <span class="toggle-slider"></span>
            </label>
        </div>
    </div>

    <!-- Learning Status -->
    <div class="card" style="margin-top:24px">
        <div class="card-title" style="margin-bottom:12px">${icon('chart')}${t('حالة التعلم الآلي')}</div>
        <div class="grid-3">
            <div style="text-align:center">
                <div style="font-size:22px;font-weight:600;color:var(--accent-light)" id="learning-hours">—</div>
                <div style="font-size:12px;color:var(--text-muted)">${t('ساعة تحليل')}</div>
            </div>
            <div style="text-align:center">
                <div style="font-size:22px;font-weight:600;color:var(--success)" id="recs-applied">—</div>
                <div style="font-size:12px;color:var(--text-muted)">${t('توصية مُطبَّقة')}</div>
            </div>
            <div style="text-align:center">
                <div style="font-size:22px;font-weight:600;color:var(--info)" id="recs-pending">—</div>
                <div style="font-size:12px;color:var(--text-muted)">${t('في الانتظار')}</div>
            </div>
        </div>
    </div>
    <style>
    .tn-spin { margin:0 auto 14px; width:28px; height:28px; }
    .tn-ok { display:grid; place-items:center; width:48px; height:48px; margin:0 auto 12px; border-radius:50%; background:var(--success-soft); color:var(--success); }
    .tn-ok .ico { width:26px; height:26px; }
    </style>`;
}

async function loadRecommendations() {
    const container = document.getElementById('recs-container');
    container.innerHTML = `<div style="text-align:center;padding:48px;color:var(--text-muted)">${t('جارٍ التحليل...')}</div>`;

    try {
        const recs = await API.getRecommendations();

        const pending = document.getElementById('recs-pending');
        if (pending) pending.textContent = recs?.length || 0;

        if (!recs || recs.length === 0) {
            container.innerHTML = `
                <div class="card" style="text-align:center;padding:48px">
                    <div class="tn-ok">${icon('checkc')}</div>
                    <div style="font-weight:700;font-size:16px">${t('لا توصيات الآن')}</div>
                    <div style="color:var(--text-muted);margin-top:8px;font-size:13px">
                        ${t('لم يجد التحليل الدوري ما يقترحه. لفحص كل الأجزاء افتح «حسّن كل شيء».')}
                    </div>
                </div>`;
            return;
        }

        const impactColors = { high: 'danger', medium: 'warn', low: 'info' };
        recsById = {};

        container.innerHTML = recs.map(r => {
            // تخزين الكائن كاملاً بدل تمرير نصوصه داخل onclick
            recsById[r.id] = r;
            const impactLabel = r.impact === 'high' ? t('عالٍ') : r.impact === 'medium' ? t('متوسط') : t('منخفض');
            return `
            <div class="card" style="margin-bottom:16px" id="rec-${escapeHtml(r.id)}">
                <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap">
                    <div style="flex:1">
                        <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
                            <span class="status-badge status-${escapeHtml(impactColors[r.impact] || 'info')}">
                                ${t('تأثير {0}', impactLabel)}
                            </span>
                            <span class="status-badge status-info">${t('{0}% ثقة', escapeHtml(r.confidence ?? '—'))}</span>
                        </div>
                        <div style="font-weight:700;font-size:15px;margin-bottom:6px">${escapeHtml(r.title)}</div>
                        <div style="font-size:13px;color:var(--text-muted);margin-bottom:12px">${escapeHtml(r.reason)}</div>
                        <div style="display:flex;gap:24px;font-size:13px">
                            <div>
                                <span style="color:var(--text-muted)">${t('الحالي:')} </span>
                                <code style="color:var(--danger)">${escapeHtml(r.current_value)}</code>
                            </div>
                            <div>
                                <span style="color:var(--text-muted)">${t('المقترح:')} </span>
                                <code style="color:var(--success)">${escapeHtml(r.recommended_value)}</code>
                            </div>
                        </div>
                    </div>
                    <div style="display:flex;gap:8px;flex-direction:column">
                        <button class="btn btn-success btn-sm" onclick="window._applyRec('${escapeHtml(r.id)}')">
                            ${t('تطبيق')}
                        </button>
                        <button class="btn btn-ghost btn-sm" onclick="window._dismissRec('${escapeHtml(r.id)}')">
                            ${t('تجاهل')}
                        </button>
                    </div>
                </div>
            </div>
        `;
        }).join('');
    } catch (err) {
        container.innerHTML = `<div class="card" style="color:var(--danger)">${t('خطأ: {0}', escapeHtml(err.message))}</div>`;
    }
}

window._applyRec = async (id) => {
    // AUDIT FIX (Medium 3.4): العنوان يُقرأ من recsById المخزَّن بدل تمريره
    // كنص خام داخل onclick، ويُهرَّب أيضاً عبر textContent في showConfirm
    // (والذي يستخدم أصلاً textContent وليس innerHTML — آمن).
    const title = recsById[id]?.title ?? '';
    const confirmed = await showConfirm(t('تطبيق التوصية'), t('سيتم تطبيق: "{0}" الآن.', title));
    if (!confirmed) return;

    try {
        await API.applyRecommendation(id);
        showToast(t('تم تطبيق التوصية بنجاح'), 'success');
        document.getElementById(`rec-${id}`)?.remove();
    } catch (err) {
        showToast(t('فشل: {0}', err.message), 'error');
    }
};

// "تجاهل" = status='dismissed' — كان يستدعي rollback الذي يستعيد ملفات فعلية
window._dismissRec = async (id) => {
    try {
        await API.dismissRecommendation(id);
        document.getElementById(`rec-${id}`)?.remove();
    } catch (err) {
        showToast(t('فشل التجاهل: {0}', err.message), 'error');
    }
};

async function loadElasticFpmStatus() {
    try {
        const data = await API.getElasticFpmStatus();
        const toggle = document.getElementById('elastic-fpm-toggle');
        if (toggle) toggle.checked = !!data?.active;
    } catch { /* silent */ }
}

async function toggleElasticFpm(e) {
    const enabled = e.target.checked;
    try {
        await API.setElasticFpm(enabled);
        showToast(enabled ? t('Elastic FPM مُفعَّل') : t('Elastic FPM مُعطَّل'), 'success');
    } catch (err) {
        e.target.checked = !enabled; // تراجع عن الحالة المرئية عند الفشل
        showToast(t('فشل: {0}', err.message), 'error');
    }
}
