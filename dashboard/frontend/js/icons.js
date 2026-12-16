// أيقونات SVG من الـ sprite المضمَّن في هيكل الصفحة، وألوان الرسوم البيانية من رموز التصميم.
// نسخة مطابقة في IIFE الخاص بـ whm-plugin/index.php (الوحدات تُنسخ هناك بلا import).
export function icon(name, cls = '') {
    return `<svg class="ico${cls ? ' ' + cls : ''}" aria-hidden="true"><use href="#i-${name}"/></svg>`;
}

/** قيمة رمز تصميم من #raad-root (تتغيّر مع الوضع الفاتح/الداكن) */
export function cssVar(name) {
    const root = document.getElementById('raad-root') || document.documentElement;
    return getComputedStyle(root).getPropertyValue(name).trim();
}

/**
 * ألوان Chart.js من الرموز — Canvas لا يقرأ var() فتُقرأ القيم الفعلية هنا.
 * العروض تستدعيها عند الإنشاء وعند حدث raad:theme.
 */
export function chartColors() {
    const c = {
        grid:   cssVar('--chart-grid'),
        text:   cssVar('--text-muted'),
        accent: cssVar('--accent'),
        info:   cssVar('--info'),
        ok:     cssVar('--success'),
        warn:   cssVar('--warning'),
        font:   "'Raad Sans', system-ui, sans-serif",
    };
    if (window.Chart) {
        Chart.defaults.color = c.text;
        Chart.defaults.font.family = c.font;
        Chart.defaults.borderColor = c.grid;
    }
    return c;
}
