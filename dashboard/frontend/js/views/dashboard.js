/**
 * dashboard.js — عرض «الأداء»: مقاييس حية، رسوم CPU/RAM، وملخص التوصيات.
 * حالة الخدمات وإعادة تشغيلها انتقلت إلى صفحة «الحالة» (status.js).
 */

import { API } from '../api.js';
import { showToast, escapeHtml } from '../app.js';
import { t, RAAD_LOCALE } from '../i18n.js';
import { icon, chartColors } from '../icons.js';

let liveInterval = null;
let cpuChart = null, ramChart = null;
let recsLoaded = false;
const MAX_POINTS = 30;

const chartHistory = {
    labels: [],
    cpu:    [],
    ram:    [],
    fpm:    [],
};

// ── Render ─────────────────────────────────────────────────────────────────
export function initDashboard(container) {
    clearInterval(liveInterval);
    recsLoaded = false;
    container.innerHTML = buildHTML();
    initCharts();
    fetchAndRender();
    liveInterval = setInterval(fetchAndRender, 5000);
    document.addEventListener('raad:theme', paintCharts);

    // cleanup on leaving — app.js navigateTo() يُطلق viewleave قبل تبديل العرض
    container.addEventListener('viewleave', () => {
        clearInterval(liveInterval);
        liveInterval = null;
        cpuChart?.destroy(); ramChart?.destroy();
        cpuChart = ramChart = null;
        document.removeEventListener('raad:theme', paintCharts);
    }, { once: true });
}

function buildHTML() {
    return `
    <h2 class="section-title">${t('الأداء')}
        <span class="section-sub">${t('تحديث كل 5 ثواني')}</span>
    </h2>

    <!-- Metric Cards -->
    <div class="grid-4" style="margin-bottom:24px">
        <div class="metric-card">
            <div class="metric-label">${icon('cpu', 'ico-sm')} CPU Load</div>
            <div class="metric-value"><span id="cpu-val">—</span><span class="metric-unit"> avg</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="cpu-bar" style="width:0%"></div></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('mem', 'ico-sm')} ${t('RAM المستخدم')}</div>
            <div class="metric-value"><span id="ram-val">—</span><span class="metric-unit"> MB</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="ram-bar" style="width:0%"></div></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('db', 'ico-sm')} MySQL Connections</div>
            <div class="metric-value"><span id="mysql-val">—</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="mysql-bar" style="width:0%;background:var(--warning)"></div></div>
        </div>
        <div class="metric-card">
            <div class="metric-label">${icon('code', 'ico-sm')} PHP-FPM Active</div>
            <div class="metric-value"><span id="fpm-val">—</span></div>
            <div class="metric-bar"><div class="metric-bar-fill" id="fpm-bar" style="width:0%;background:var(--success)"></div></div>
        </div>
    </div>

    <!-- Charts Row -->
    <div class="grid-2" style="margin-bottom:24px">
        <div class="chart-container">
            <div class="chart-title">${t('CPU Load — مباشر')}</div>
            <div class="chart-box"><canvas id="cpu-chart"></canvas></div>
        </div>
        <div class="chart-container">
            <div class="chart-title">${t('RAM Usage — مباشر')}</div>
            <div class="chart-box"><canvas id="ram-chart"></canvas></div>
        </div>
    </div>

    <!-- Recommendations -->
    <div class="card" id="recs-card" style="display:none">
        <div class="card-header">
            <div class="card-title">${icon('spark')}${t('توصيات الضبط الذكي')}</div>
            <a href="#" class="btn btn-ghost btn-sm" data-view="tuning">${t('عرض الكل')}</a>
        </div>
        <div id="recs-list"></div>
    </div>
    `;
}

// ── Charts Setup ───────────────────────────────────────────────────────────
function initCharts() {
    const chartOpts = (label) => ({
        type: 'line',
        data: {
            labels: [],
            datasets: [{ label, data: [], tension: 0.4, fill: true, pointRadius: 0, borderWidth: 2 }]
        },
        options: {
            animation: false,
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { display: false },
                y: { beginAtZero: true, grid: {}, ticks: { font: { family: "'Raad Mono', monospace" } } }
            }
        }
    });

    const cpuEl = document.getElementById('cpu-chart');
    const ramEl = document.getElementById('ram-chart');

    if (cpuEl) cpuChart = new Chart(cpuEl, chartOpts('CPU Load'));
    if (ramEl) ramChart = new Chart(ramEl, chartOpts('RAM MB'));
    paintCharts();
}

/** ألوان الرسمين من رموز التصميم الحالية (عند الإنشاء وعند تبديل الوضع) */
function paintCharts() {
    const c = chartColors();
    [[cpuChart, c.accent], [ramChart, c.info]].forEach(([chart, color]) => {
        if (!chart) return;
        chart.data.datasets[0].borderColor = color;
        chart.data.datasets[0].backgroundColor = color + '22';
        chart.options.scales.y.grid.color = c.grid;
        chart.options.scales.y.ticks.color = c.text;
        chart.update('none');
    });
}

// ── Fetch & Update ─────────────────────────────────────────────────────────
async function fetchAndRender() {
    try {
        const metrics = await API.getLiveMetrics().catch(() => null);
        if (metrics) updateMetrics(metrics);

        // Recommendations (load once per view init — الشرط السابق كان صحيحاً دائماً)
        if (!recsLoaded) {
            recsLoaded = true;
            loadRecommendations();
        }
    } catch (err) {
        // Silent — will retry next interval
    }
}

function updateMetrics(m) {
    const now = new Date().toLocaleTimeString(RAAD_LOCALE, { hour12: false });

    setMetric('cpu-val',   m.cpu_load_1m?.toFixed(2) ?? '—');
    setMetric('ram-val',   m.ram_used_mb ?? '—');
    setMetric('mysql-val', m.mysql_connections ?? '—');
    setMetric('fpm-val',   m.php_fpm_active_workers ?? '—');

    setBar('cpu-bar',   Math.min((m.cpu_load_1m || 0) * 20, 100));
    setBar('ram-bar',   Math.min((m.ram_used_mb || 0) / 81.92, 100));  // /8192MB
    setBar('mysql-bar', Math.min((m.mysql_connections || 0) * 2, 100));
    setBar('fpm-bar',   Math.min((m.php_fpm_active_workers || 0) * 5, 100));

    // Push to chart history
    chartHistory.labels.push(now);
    chartHistory.cpu.push(m.cpu_load_1m ?? 0);
    chartHistory.ram.push(m.ram_used_mb ?? 0);

    if (chartHistory.labels.length > MAX_POINTS) {
        chartHistory.labels.shift();
        chartHistory.cpu.shift();
        chartHistory.ram.shift();
    }

    if (cpuChart) {
        cpuChart.data.labels = [...chartHistory.labels];
        cpuChart.data.datasets[0].data = [...chartHistory.cpu];
        cpuChart.update('none');
    }
    if (ramChart) {
        ramChart.data.labels = [...chartHistory.labels];
        ramChart.data.datasets[0].data = [...chartHistory.ram];
        ramChart.update('none');
    }
}

async function loadRecommendations() {
    try {
        const recs = await API.getRecommendations();
        if (!recs || recs.length === 0) return;

        const card = document.getElementById('recs-card');
        const list = document.getElementById('recs-list');
        card.style.display = '';

        list.innerHTML = recs.slice(0, 3).map(r => `
            <div style="display:flex;align-items:center;justify-content:space-between;
                        padding:12px 0;border-bottom:1px solid var(--border)">
                <div>
                    <div style="font-weight:700;font-size:13.5px">${escapeHtml(r.title)}</div>
                    <div style="font-size:12px;color:var(--text-muted);margin-top:3px">${escapeHtml(r.reason)}</div>
                </div>
                <span class="status-badge status-warn">${t('{0}% ثقة', escapeHtml(r.confidence ?? '—'))}</span>
            </div>
        `).join('');
    } catch { /* silent */ }
}

// ── Helpers ────────────────────────────────────────────────────────────────
function setMetric(id, val) {
    const el = document.getElementById(id);
    if (el) el.textContent = val;
}

function setBar(id, pct) {
    const el = document.getElementById(id);
    if (!el) return;
    el.style.width = `${pct}%`;
    el.className = 'metric-bar-fill' +
        (pct > 85 ? ' danger' : pct > 65 ? ' warn' : '');
}
