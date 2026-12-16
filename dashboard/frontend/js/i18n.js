/**
 * رعد — الترجمة (i18n) بأسلوب gettext: النص العربي في الكود هو المفتاح.
 *
 * الصفحة (whm-plugin/index.php) تحقن قبل أي سكربت:
 *   window.RAAD_LANG = 'ar' | 'en'
 *   window.RAAD_I18N = { "النص العربي": "English text", ... }   (فارغ للعربية)
 *
 * t('آخر توليد {0}', time) → "Last generated {0}" بعد التعويض. نص بلا ترجمة يظهر
 * بالعربية كما هو — لا يختفي أبداً. الأداة tools/i18n.py تلفّ النصوص وتستخرج المفاتيح.
 *
 * ⚠ نسخة مطابقة من t() معرَّفة أعلى سكربت whm-plugin/index.php (الوحدات تُنسخ هناك
 *   بلا سطور import عبر tools/sync_whm.py).
 */
export const RAAD_LANG = (typeof window !== 'undefined' && window.RAAD_LANG) || 'ar';
export const RAAD_LOCALE = RAAD_LANG === 'ar' ? 'ar' : 'en-US';
const DICT = (typeof window !== 'undefined' && window.RAAD_I18N) || {};

export function t(s, ...args) {
    let out = (RAAD_LANG !== 'ar' && DICT[s]) || s;
    if (args.length) {
        out = out.replace(/\{(\d+)\}/g, (m, i) => (i < args.length ? String(args[i] ?? '') : m));
    }
    return out;
}
