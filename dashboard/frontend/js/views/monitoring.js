/**
 * monitoring.js — Live charts + Audit Log with Rollback button.
 */
import { API } from '../api.js';
import { showToast, showConfirm, escapeHtml } from '../app.js';
import { t, RAAD_LOCALE } from '../i18n.js';
import { icon, chartColors } from '../icons.js';

let liveInterval = null;
let liveChart = null;
const MAX_PTS = 60;

const hist = { labels: [], cpu: [], ram: [], fpm: [], cache: [] };

export function initMonitor(container) {
    clearInterval(liveInterval);
    container.innerHTML = buildHTML();
    initChart();
    loadChangeLog();
    liveInterval = setInterval(() => updateChart(), 5000);
    updateChart();
    // الوضع الفاتح/الداكن: إعادة تلوين الرسم من الرموز بلا إعادة إنشائه
    document.addEventListener('raad:theme', paintChart);

    // إيقاف التحديث الدوري عند مغادرة العرض
    container.addEventListener('viewleave', () => {
        clearInterval(liveInterval);
        liveInterval = null;
        liveChart?.destroy();
        liveChart = null;
        document.removeEventListener('raad:theme', paintChart);
    }, { once: true });
}

function buildHTML() {
    return `
    <h2 class="section-title">${t('المراقبة')}
        <span class="section-sub">${t('بيانات حية + سجل التغييرات')}</span>
    </h2>

    <!-- Range Selector -->
    <div class="card" style="margin-bottom:24px">
        <div class="card-header">
            <div class="card-title">${icon('chart')}${t('الرسم البياني التاريخي')}</div>
            <div style="display:flex;gap:8px">
                ${['1h','6h','24h','7d'].map(r =>
                    `<button class="btn btn-ghost btn-sm range-btn" data-range="${r}">${r}</button>`
                ).join('')}
            </div>
        </div>
        <div class="chart-box chart-box-lg"><canvas id="live-chart"></canvas></div>
    </div>

    <!-- Audit Log -->
    <div class="card">
        <div class="card-header">
            <div class="card-title">${icon('file')}${t('سجل التغييرات (Audit Log)')}</div>
            <button class="btn btn-ghost btn-sm" id="refresh-log-btn">${icon('refresh', 'ico-sm')}${t('تحديث')}</button>
        </div>
        <div style="overflow-x:auto">
            <table class="audit-table" id="audit-table">
                <thead><tr>
                    <th>${t('الوقت')}</th>
                    <th>${t('الموديول')}</th>
                    <th>${t('الإجراء')}</th>
                    <th>${t('القيمة السابقة')}</th>
                    <th>${t('القيمة الجديدة')}</th>
                    <th>${t('المُطبَّق بواسطة')}</th>
                    <th>${t('الحالة')}</th>
                    <th>${t('إجراء')}</th>
                </tr></thead>
                <tbody id="audit-tbody">
                    <tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:24px">
                        ${t('جارٍ التحميل...')}
                    </td></tr>
                </tbody>
            </table>
        </div>
    </div>`;
}

function initChart() {
    const el = document.getElementById('live-chart');
    if (!el) return;

    liveChart = new Chart(el, {
        type: 'line',
        data: {
            labels: [],
            datasets: [
                { label: 'CPU Load', data: [], tension: 0.4, fill: true, pointRadius: 0, borderWidth: 2 },
                { label: 'RAM (100MB)', data: [], tension: 0.4, fill: false, pointRadius: 0, borderWidth: 2 },
                { label: 'FPM Workers', data: [], backgroundColor: 'transparent', tension: 0.4, fill: false, pointRadius: 0, borderWidth: 2 },
            ]
        },
        options: {
            animation: false,
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { labels: { boxWidth: 12, boxHeight: 2 } } },
            scales: {
                x: { display: false },
                y: { beginAtZero: true, grid: {}, ticks: {} }
            }
        }
    });
    paintChart();

    // Range buttons
    document.querySelectorAll('.range-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.range-btn').forEach(b => {
                b.classList.toggle('btn-primary', b === btn);
                b.classList.toggle('btn-ghost', b !== btn);
                b.setAttribute('aria-pressed', String(b === btn));
            });
            loadHistory(btn.dataset.range);
        });
    });

    document.getElementById('refresh-log-btn').addEventListener('click', loadChangeLog);
}

/** ألوان الرسم من رموز التصميم الحالية (تُستدعى عند الإنشاء وعند تبديل الوضع) */
function paintChart() {
    if (!liveChart) return;
    const c = chartColors();
    const [cpu, ram, fpm] = liveChart.data.datasets;
    cpu.borderColor = c.accent; cpu.backgroundColor = c.accent + '22';
    ram.borderColor = c.info;
    fpm.borderColor = c.ok;
    liveChart.options.plugins.legend.labels.color = c.text;
    liveChart.options.scales.y.grid.color = c.grid;
    liveChart.options.scales.y.ticks.color = c.text;
    liveChart.update('none');
}

async function updateChart() {
    try {
        const m = await API.getLiveMetrics();
        if (!m) return;

        const now = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });
        hist.labels.push(now);
        hist.cpu.push(m.cpu_load_1m ?? 0);
        hist.ram.push((m.ram_used_mb ?? 0) / 100);
        hist.fpm.push(m.php_fpm_active_workers ?? 0);

        if (hist.labels.length > MAX_PTS) {
            ['labels','cpu','ram','fpm'].forEach(k => hist[k].shift());
        }

        if (!liveChart) return;
        liveChart.data.labels = [...hist.labels];
        liveChart.data.datasets[0].data = [...hist.cpu];
        liveChart.data.datasets[1].data = [...hist.ram];
        liveChart.data.datasets[2].data = [...hist.fpm];
        liveChart.update('none');
    } catch { /* silent */ }
}

async function loadHistory(range) {
    try {
        const data = await API.getHistory(range);
        if (!liveChart || !data?.samples) return;

        const labels = data.samples.map(s => s.ts.slice(11, 16));
        liveChart.data.labels = labels;
        liveChart.data.datasets[0].data = data.samples.map(s => s.cpu_load_1m ?? 0);
        liveChart.data.datasets[1].data = data.samples.map(s => (s.ram_used_mb ?? 0) / 100);
        liveChart.data.datasets[2].data = data.samples.map(s => s.php_fpm_active_workers ?? 0);
        liveChart.update();
    } catch (err) {
        showToast(t('خطأ في تحميل التاريخ: {0}', err.message), 'error'); // showToast يستخدم textContent
    }
}

async function loadChangeLog() {
    const tbody = document.getElementById('audit-tbody');
    if (!tbody) return;

    try {
        const log = await API.getChangeLog();
        if (!log || log.length === 0) {
            tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:24px">${t('لا توجد سجلات بعد')}</td></tr>`;
            return;
        }

        tbody.innerHTML = log.map(entry => {
            const rolledBack = !!entry.rolled_back;
            const failed = entry.snapshot_reason === 'exec_failed';
            const isAuto = entry.applied_by === 'auto_tuner';
            // AUDIT FIX (Medium 3.4): كل حقل قادم من الـ API يُمرَّر عبر
            // escapeHtml() قبل حقنه في innerHTML — كان سابقاً بلا تهريب.
            const rollbackId = Number.isFinite(Number(entry.id)) ? Number(entry.id) : 0;
            return `
            <tr>
                <td class="mono" style="font-size:11px">${escapeHtml((entry.ts || '').slice(0, 16))}</td>
                <td><span class="badge" style="background:var(--accent-dim);color:var(--accent-light)">${escapeHtml(entry.module)}</span></td>
                <td>${escapeHtml(entry.action)}</td>
                <td class="mono" style="color:var(--text-muted)">${escapeHtml(entry.old_value || '—')}</td>
                <td class="mono" style="color:var(--text-primary)">${escapeHtml(entry.new_value || '—')}</td>
                <td><span class="status-badge ${isAuto ? 'status-info' : 'status-ok'}">${isAuto ? t('تلقائي') : t('مستخدم')}</span></td>
                <td>${failed
                    ? `<span class="status-badge status-error">${t('فشل')}</span>`
                    : rolledBack
                    ? `<span class="status-badge status-warn">${t('تم التراجع')}</span>`
                    : `<span class="status-badge status-ok">${t('مُطبَّق')}</span>`
                }</td>
                <td>${entry.can_rollback
                    ? `<button class="btn btn-ghost btn-sm" onclick="window._rollback(${rollbackId})">${t('تراجع')}</button>`
                    : `<span title="${escapeHtml(entry.rollback_note || '')}">—</span>`
                }</td>
            </tr>`;
        }).join('');
    } catch (err) {
        tbody.innerHTML = `<tr><td colspan="8" style="color:var(--danger);padding:16px">${t('خطأ: {0}', escapeHtml(err.message))}</td></tr>`;
    }
}

window._rollback = async (id) => {
    const confirmed = await showConfirm(t('تراجع عن التغيير'), t('ستُستعاد الملفات التي عدّلها هذا الإجراء وتُحذف التي أنشأها. إن فشل اختبار الإعداد لا يتغيّر شيء.'));
    if (!confirmed) return;

    try {
        const res = await API.rollback(id);
        const notes = res?.notes || [];
        // ما لم يُعَد يظهر للمدير بدل «نجح» مطلقة
        showToast([t('تم التراجع عن التغيير بنجاح'), ...notes].join(' · '), notes.length ? 'warn' : 'success');
        loadChangeLog();
    } catch (err) {
        showToast(t('فشل التراجع: {0}', err.message), 'error');
    }
};
