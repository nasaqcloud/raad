#!/usr/bin/env python3
"""
رعد — أداة الترجمة (i18n) بأسلوب gettext: النص العربي في الكود هو مفتاح الترجمة.

  python3 tools/i18n.py wrap <file.js|index.php>...   يلفّ كل نص عربي ظاهر في t()
  python3 tools/i18n.py extract                       يحدّث lang/en.json بكل المفاتيح
  python3 tools/i18n.py check                         يفشل إن بقي مفتاح بلا ترجمة أو نص عربي غير ملفوف

لماذا العربي مفتاحاً لا مفاتيح إنجليزية (nav.status...): الواجهة فيها أكثر من 2000 نص،
وإعادة تسميتها كلها تعني إعادة كتابة الواجهة. النص العربي مفتاحاً يُبقي الكود مقروءاً كما هو،
وأي نص بلا ترجمة يظهر بالعربية بدل أن يختفي (fallback طبيعي).

القيم المضمّنة في جملة تصير {0} {1}... كي تستطيع الإنجليزية تغيير ترتيب الكلمات:
    `آخر توليد ${time}`   →   t('آخر توليد {0}', time)

ما لا يُلفّ تلقائياً (ويُطبع للمراجعة اليدوية): نص في مقارنة (=== / includes / case ...)
أو مفتاح كائن — تغييره بالترجمة يكسر المنطق.
"""
from __future__ import annotations

import json
import subprocess
import os
import re
import sys

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
LANG_DIR = os.path.join(REPO, 'lang')
AR = re.compile(r'[\u0600-\u06FF]')

# ملفات الواجهة التي تُستخرج منها المفاتيح (index.php: الهيكل PHP + السكربت المضمّن)
JS_SOURCES = ['dashboard/frontend/js', 'whm-plugin/index.php']
# PHP: المفاتيح تُستخرج بمحلّل PHP نفسه (tools/i18n_php.php scan)
PHP_SOURCES = ['whm-plugin/index.php', 'dashboard/backend/src', 'modules/webserver_composer/nginx_sync.php']
# ملفات لا يُلفّ مصدرها: مخرجاتها تُترجم عند العرض بـ Lang::tr() — قوالبها مفاتيح فقط
PHP_DISPLAY_TRANSLATED = ['modules/webserver_composer/nginx_sync.php']
PHP_EXCLUDE = ['dashboard/backend/src/Services/Lang.php']
# توصيات المحرك (Python): حقلا title/reason نصوص عرض تُترجم عند الإرسال (Lang::trDeep)
PY_DISPLAY_TRANSLATED = ['engine/tuning_recommender.py', 'engine/learning_loop.py']
PY_DISPLAY_FIELD = re.compile(r'"(title|reason)":\s*(f?)"([^"\n]*)"')

# كلمات تسبق «/» فتجعله بداية regex لا قسمة
REGEX_PREV_WORDS = {'return', 'typeof', 'case', 'do', 'else', 'in', 'of', 'new', 'delete', 'void', 'throw'}
# سياقات مقارنة: النص فيها قيمة منطقية لا نص عرض
CMP_BEFORE = re.compile(r'(===|!==|==|!=|\bcase|\.(includes|startsWith|endsWith|indexOf|split|replace|replaceAll|match|test|search|has|get|delete)\s*\()\s*$')
CMP_AFTER = re.compile(r'^\s*(===|!==|==|!=)')


def has_ar(s: str) -> bool:
    return bool(AR.search(s))


# ── فك تهريب نصوص JS (قيمة وقت التشغيل = مفتاح القاموس) ─────────────────────
_ESC = {'n': '\n', 't': '\t', 'r': '\r', 'b': '\b', 'f': '\f', 'v': '\v', '0': '\0'}


def js_unescape(raw: str) -> str:
    out, i = [], 0
    while i < len(raw):
        c = raw[i]
        if c != '\\' or i + 1 >= len(raw):
            out.append(c)
            i += 1
            continue
        n = raw[i + 1]
        if n in _ESC:
            out.append(_ESC[n]); i += 2
        elif n == 'u' and raw[i + 2:i + 3] == '{':
            j = raw.index('}', i); out.append(chr(int(raw[i + 3:j], 16))); i = j + 1
        elif n == 'u':
            out.append(chr(int(raw[i + 2:i + 6], 16))); i += 6
        elif n == 'x':
            out.append(chr(int(raw[i + 2:i + 4], 16))); i += 4
        elif n == '\n':
            i += 2  # استمرار سطر
        else:
            out.append(n); i += 2
    return ''.join(out)


def js_quote(s: str) -> str:
    """نص → لفظ JS بعلامة مفردة."""
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'").replace('\n', '\\n') + "'"


# ── ماسح JS: يحدد النصوص والقوالب والتعليقات بدقة ────────────────────────────
class Scanner:
    def __init__(self, src: str, start: int = 0, end: int | None = None):
        self.s = src
        self.i = start
        self.end = len(src) if end is None else end

    def prev_significant(self, pos: int) -> str:
        """آخر رمز ذي معنى قبل pos (لتمييز regex عن القسمة)."""
        j = pos - 1
        while j >= 0 and self.s[j] in ' \t\r\n':
            j -= 1
        if j < 0:
            return ''
        if self.s[j].isalnum() or self.s[j] in '_$':
            k = j
            while k >= 0 and (self.s[k].isalnum() or self.s[k] in '_$'):
                k -= 1
            return self.s[k + 1:j + 1]
        return self.s[j]

    def regex_allowed(self, pos: int) -> bool:
        p = self.prev_significant(pos)
        if p == '':
            return True
        if p in REGEX_PREV_WORDS:
            return True
        if p[-1].isalnum() or p[-1] in '_$)]':
            return False
        return True


def skip_string(s: str, i: int) -> int:
    q = s[i]; i += 1
    while i < len(s):
        if s[i] == '\\':
            i += 2; continue
        if s[i] == q:
            return i + 1
        if s[i] == '\n':
            return i  # نص غير مغلق — لا نتجاوز السطر
        i += 1
    return i


def skip_regex(s: str, i: int) -> int:
    i += 1; in_class = False
    while i < len(s):
        c = s[i]
        if c == '\\':
            i += 2; continue
        if c == '[':
            in_class = True
        elif c == ']':
            in_class = False
        elif c == '/' and not in_class:
            i += 1
            while i < len(s) and s[i].isalpha():
                i += 1
            return i
        elif c == '\n':
            return i
        i += 1
    return i


def find_template_end(s: str, i: int) -> tuple[int, list]:
    """i عند ` الافتتاحية. يعيد (موضع ما بعد ` الختامية، أجزاء)؛ الجزء ('str', raw) أو ('expr', a, b)."""
    parts = []
    i += 1; buf_start = i
    while i < len(s):
        c = s[i]
        if c == '\\':
            i += 2; continue
        if c == '`':
            parts.append(('str', s[buf_start:i]))
            return i + 1, parts
        if c == '$' and s[i + 1:i + 2] == '{':
            parts.append(('str', s[buf_start:i]))
            a = i + 2
            b = skip_code_until_brace(s, a)
            parts.append(('expr', a, b))
            i = b + 1; buf_start = i
            continue
        i += 1
    raise ValueError('قالب غير مغلق')


def skip_code_until_brace(s: str, i: int) -> int:
    """يتجاوز كود JS حتى } المطابقة؛ يعيد موضعها."""
    depth = 0; sc = Scanner(s)
    while i < len(s):
        c = s[i]
        if c in '\'"':
            i = skip_string(s, i); continue
        if c == '`':
            i, _ = find_template_end(s, i); continue
        if c == '/' and s[i + 1:i + 2] == '/':
            i = s.find('\n', i); i = len(s) if i < 0 else i; continue
        if c == '/' and s[i + 1:i + 2] == '*':
            i = s.find('*/', i + 2) + 2; continue
        if c == '/' and sc.regex_allowed(i):
            i = skip_regex(s, i); continue
        if c in '{([':
            depth += 1
        elif c in '})]':
            if depth == 0:
                return i
            depth -= 1
        i += 1
    raise ValueError('${ غير مغلق')


# ── التحويل ──────────────────────────────────────────────────────────────────
class Wrapper:
    def __init__(self, src: str, name: str):
        self.src = src
        self.name = name
        self.review: list[str] = []
        self.count = 0

    def line_of(self, pos: int) -> int:
        return self.src.count('\n', 0, pos) + 1

    def is_t_arg(self, pos: int) -> bool:
        """النص هو أول وسيط في t( ... ) أصلاً."""
        before = self.src[max(0, pos - 12):pos]
        return bool(re.search(r'(?<![\w$.])t\(\s*$', before))

    def transform_code(self, a: int, b: int) -> str:
        """يحوّل كود JS بين a وb ويعيده."""
        s = self.src; out = []; i = a; last = a; sc = Scanner(s)
        while i < b:
            c = s[i]
            if c == '/' and s[i + 1:i + 2] == '/':
                j = s.find('\n', i); i = b if j < 0 or j > b else j; continue
            if c == '/' and s[i + 1:i + 2] == '*':
                i = s.find('*/', i + 2) + 2; continue
            if c in '\'"':
                j = skip_string(s, i)
                raw = s[i + 1:j - 1]
                if has_ar(raw) and not self.is_t_arg(i):
                    if self.is_comparison(i, j):
                        self.review.append(f'{self.name}:{self.line_of(i)}: مقارنة/مفتاح — لم يُلفّ: {s[i:j][:80]}')
                    elif re.search(r'<[a-zA-Z/!]', raw) and '`' not in raw and '${' not in raw:
                        # نص فيه HTML: يصير قالباً يُلفّ فيه النص وحده، فلا يمر HTML على المترجم
                        cooked = js_unescape(raw).replace('\\', '\\\\')
                        out.append(s[last:i]); out.append(self.transform_html_template([('s', cooked)])); last = j
                    else:
                        out.append(s[last:i]); out.append(f't({s[i:j]})'); last = j; self.count += 1
                i = j; continue
            if c == '`':
                j, parts = find_template_end(s, i)
                if self.template_has_ar(parts):
                    out.append(s[last:i]); out.append(self.transform_template(i, j, parts)); last = j
                elif any(p[0] == 'expr' for p in parts):
                    # لا عربي ثابت، لكن التعبيرات قد تحوي نصوصاً عربية
                    out.append(s[last:i]); out.append(self.rebuild_template(parts)); last = j
                i = j; continue
            if c == '/' and sc.regex_allowed(i):
                i = skip_regex(s, i); continue
            i += 1
        out.append(s[last:b])
        return ''.join(out)

    def is_comparison(self, a: int, b: int) -> bool:
        before = self.src[max(0, a - 40):a]
        after = self.src[b:b + 10]
        if CMP_BEFORE.search(before) or CMP_AFTER.search(after):
            return True
        # مفتاح كائن: { 'نص': ...  أو  , 'نص': ...
        if re.match(r'^\s*:', after) and re.search(r'[{,]\s*$', before):
            return True
        return False

    @staticmethod
    def template_has_ar(parts) -> bool:
        return any(p[0] == 'str' and has_ar(p[1]) for p in parts)

    def rebuild_template(self, parts) -> str:
        out = ['`']
        for p in parts:
            if p[0] == 'str':
                out.append(p[1])
            else:
                out.append('${' + self.transform_code(p[1], p[2]) + '}')
        out.append('`')
        return ''.join(out)

    def transform_template(self, a: int, b: int, parts) -> str:
        """قالب فيه نص عربي ثابت.

        نص بلا وسوم HTML إطلاقاً → t('… {0} …', expr) يحل محل القالب كله.
        قالب HTML → كل «مقطع نص» (نص ثابت + تعبيرات متجاورة بلا وسم بينها) فيه عربي
        يصير ${t('… {0} …', expr)}، وقيم السمات title/placeholder/... كذلك.
        """
        exprs = {}
        tokens = []  # ('s', cooked_raw) | ('e', code)
        for p in parts:
            if p[0] == 'str':
                tokens.append(('s', p[1]))
            else:
                tokens.append(('e', self.transform_code(p[1], p[2])))
        static = ''.join(t[1] for t in tokens if t[0] == 's')
        html = bool(re.search(r'<[a-zA-Z/!]', static))
        if not html:
            return self.t_call(tokens, normalize=False)
        return self.transform_html_template(tokens)

    def t_call(self, tokens, normalize: bool) -> str:
        fmt, args = [], []
        for kind, val in tokens:
            if kind == 's':
                fmt.append(js_unescape(val))
            else:
                fmt.append('{' + str(len(args)) + '}'); args.append(val)
        key = ''.join(fmt)
        if normalize:
            key = re.sub(r'\s+', ' ', key)
        self.count += 1
        return 't(' + js_quote(key) + ''.join(', ' + x for x in args) + ')'

    def transform_html_template(self, tokens) -> str:
        """يمشي على القالب حرفاً حرفاً متتبعاً: داخل وسم؟ داخل قيمة سمة؟"""
        # نحوّل الرموز إلى تسلسل عناصر: حرف ثابت (char, raw_index) أو تعبير
        seq = []
        for kind, val in tokens:
            if kind == 's':
                k = 0
                while k < len(val):
                    if val[k] == '\\' and k + 1 < len(val):
                        seq.append(('c', val[k:k + 2])); k += 2
                    else:
                        seq.append(('c', val[k])); k += 1
            else:
                seq.append(('e', val))
        out = ['`']
        run = []           # مقطع النص الحالي (خارج الوسوم) أو قيمة السمة
        in_tag = False
        attr_q = None      # علامة اقتباس قيمة السمة المفتوحة داخل وسم
        attr_name = ''

        def flush(run, wrap_ok=True):
            if not run:
                return
            if not any(k == 'c' and has_ar(v) for k, v in run) or not wrap_ok:
                for k, v in run:
                    out.append(v if k == 'c' else '${' + v + '}')
                return
            # المسافات الطرفية تبقى خارج t()
            lead, trail = [], []
            while run and run[0][0] == 'c' and run[0][1] in (' ', '\n', '\t', '\r', '\\n'):
                lead.append(run.pop(0)[1])
            while run and run[-1][0] == 'c' and run[-1][1] in (' ', '\n', '\t', '\r', '\\n'):
                trail.insert(0, run.pop()[1])
            # تعبيرات طرفية خارج الجملة: لا تُدرج كوسيط إن كان بعدها/قبلها مسافة فقط؟ تبقى وسيطاً
            toks, buf = [], []
            for k, v in run:
                if k == 'c':
                    buf.append(v)
                else:
                    if buf:
                        toks.append(('s', ''.join(buf))); buf = []
                    toks.append(('e', v))
            if buf:
                toks.append(('s', ''.join(buf)))
            out.append(''.join(lead))
            out.append('${' + self.t_call(toks, normalize=True) + '}')
            out.append(''.join(trail))

        idx = 0
        while idx < len(seq):
            k, v = seq[idx]
            if not in_tag:
                if k == 'c' and v == '<' and idx + 1 < len(seq) and seq[idx + 1][0] == 'c' and re.match(r'[a-zA-Z/!]', seq[idx + 1][1]):
                    flush(run); run = []
                    in_tag = True; out.append(v)
                else:
                    run.append((k, v))
                idx += 1
                continue
            # داخل وسم
            if attr_q:
                if k == 'c' and v == attr_q:
                    wrap = attr_name.lower() in ('title', 'placeholder', 'aria-label', 'alt', 'data-tip', 'data-title', 'label')
                    flush(run, wrap_ok=wrap); run = []
                    out.append(v); attr_q = None
                else:
                    run.append((k, v))
                idx += 1
                continue
            if k == 'c' and v in ('"', "'"):
                # اسم السمة: الكلمة قبل =
                prev = ''.join(x[1] for x in seq[max(0, idx - 30):idx] if x[0] == 'c')
                m = re.search(r'([\w:-]+)\s*=\s*$', prev)
                attr_name = m.group(1) if m else ''
                attr_q = v; out.append(v)
            elif k == 'c' and v == '>':
                in_tag = False; out.append(v)
            else:
                out.append(v if k == 'c' else '${' + v + '}')
            idx += 1
        flush(run)
        out.append('`')
        return ''.join(out)


def wrap_js_region(src: str, a: int, b: int, name: str) -> tuple[str, Wrapper]:
    w = Wrapper(src, name)
    return w.transform_code(a, b), w


def script_regions(src: str):
    """مواضع محتوى <script> (بلا src) في ملف PHP/HTML."""
    for m in re.finditer(r'<script(?![^>]*\bsrc=)[^>]*>', src):
        a = m.end(); b = src.index('</script>', a)
        yield a, b


def wrap_file(path: str) -> Wrapper | None:
    src = open(path, encoding='utf-8').read()
    name = os.path.relpath(path, REPO)
    if path.endswith('.js'):
        new, w = wrap_js_region(src, 0, len(src), name)
    else:
        out, last, total = [], 0, None
        for a, b in script_regions(src):
            seg, w2 = wrap_js_region(src, a, b, name)
            out.append(src[last:a]); out.append(seg); last = b
            total = w2 if total is None else total
            if total is not w2:
                total.review += w2.review; total.count += w2.count
        out.append(src[last:])
        new, w = ''.join(out), total
    if w and new != src:
        open(path, 'w', encoding='utf-8').write(new)
    return w


# ── الاستخراج والفحص ──────────────────────────────────────────────────────────
T_CALL_JS = re.compile(r'(?<![\w$.])t\(\s*(\'(?:[^\'\\\n]|\\.)*\'|"(?:[^"\\\n]|\\.)*")')
T_CALL_PHP = re.compile(r'(?<![\w$>:])(?:raad_t|Lang::t|__t)\(\s*(\'(?:[^\'\\]|\\.)*\'|"(?:[^"\\]|\\.)*")')


def php_unescape(lit: str) -> str:
    q, body = lit[0], lit[1:-1]
    if q == "'":
        return body.replace("\\'", "'").replace('\\\\', '\\')
    return js_unescape(body)


def iter_files(roots, exts):
    for r in roots:
        p = os.path.join(REPO, r)
        if os.path.isfile(p):
            yield p
            continue
        for d, _, fs in os.walk(p):
            for f in sorted(fs):
                if f.endswith(exts):
                    yield os.path.join(d, f)


def collect_keys() -> dict[str, str]:
    """مفتاح → أول موضع ظهر فيه."""
    keys: dict[str, str] = {}
    for f in iter_files(JS_SOURCES, ('.js', '.php')):
        src = open(f, encoding='utf-8').read()
        regions = [(0, len(src))] if f.endswith('.js') else list(script_regions(src))
        for a, b in regions:
            for m in T_CALL_JS.finditer(src, a, b):
                keys.setdefault(js_unescape(m.group(1)[1:-1]), f'{os.path.relpath(f, REPO)}:{src.count(chr(10), 0, m.start()) + 1}')
    for k, where in php_scan()['keys'].items():
        keys.setdefault(k, where)
    # توصيات engine/ (Python): title/reason تصل الواجهة عربية وتُترجم عند العرض بـ Lang::tr()
    # في Router::sendResponse — قيم f-string تصير {0} {1}… كي تطابقها قوالب tr()
    for rel in PY_DISPLAY_TRANSLATED:
        src = open(os.path.join(REPO, rel), encoding='utf-8').read()
        for m in PY_DISPLAY_FIELD.finditer(src):
            n = iter(range(100))
            text = m.group(3)
            if m.group(2):
                text = re.sub(r'\{[^{}]+\}', lambda _m: '{' + str(next(n)) + '}', text)
            if has_ar(text):
                keys.setdefault(text, f'{rel}:{src.count(chr(10), 0, m.start()) + 1}')
    # schema: label/help/options تُترجم في الواجهة عبر t(def.label) — مفاتيح بلا استدعاء حرفي
    schema = json.load(open(os.path.join(REPO, 'config/webserver.schema.json'), encoding='utf-8'))
    for g in schema.get('groups', []):
        keys.setdefault(g['label'], 'config/webserver.schema.json')
    for k, d in schema['settings'].items():
        for f in ('label', 'help'):
            if d.get(f):
                keys.setdefault(d[f], 'config/webserver.schema.json')
        for o in d.get('options', []) or []:
            for f in ('label', 'help', 'warn'):
                if o.get(f):
                    keys.setdefault(o[f], 'config/webserver.schema.json')
    return {k: v for k, v in keys.items() if has_ar(k)}


_php_scan_cache = None


def php_files() -> list[str]:
    ex = {os.path.join(REPO, e) for e in PHP_EXCLUDE}
    return [f for f in iter_files(PHP_SOURCES, ('.php',)) if f not in ex]


def php_scan() -> dict:
    """{keys: {مفتاح: موضع}, unwrapped: [...]} من tools/i18n_php.php لكل ملفات PHP."""
    global _php_scan_cache
    if _php_scan_cache is None:
        files = [os.path.relpath(f, REPO) for f in php_files()]
        out = subprocess.run(['php', os.path.join(REPO, 'tools/i18n_php.php'), 'scan', *files],
                             cwd=REPO, capture_output=True, text=True, check=True).stdout
        _php_scan_cache = json.loads(out)
        if isinstance(_php_scan_cache.get('keys'), list):   # json_encode لمصفوفة فارغة
            _php_scan_cache['keys'] = {}
    return _php_scan_cache


def load_dict(lang: str) -> dict:
    p = os.path.join(LANG_DIR, f'{lang}.json')
    return json.load(open(p, encoding='utf-8')) if os.path.exists(p) else {}


def save_dict(lang: str, d: dict):
    os.makedirs(LANG_DIR, exist_ok=True)
    p = os.path.join(LANG_DIR, f'{lang}.json')
    with open(p, 'w', encoding='utf-8') as fh:
        json.dump(d, fh, ensure_ascii=False, indent=1, sort_keys=True)
        fh.write('\n')


def unwrapped_arabic() -> list[str]:
    """نصوص عربية ظاهرة في كود الواجهة خارج t() (تعليقات مستثناة)."""
    found = []
    for f in iter_files(['dashboard/frontend/js', 'whm-plugin/index.php'], ('.js', '.php')):
        src = open(f, encoding='utf-8').read()
        regions = [(0, len(src))] if f.endswith('.js') else list(script_regions(src))
        for a, b in regions:
            w = Wrapper(src, os.path.relpath(f, REPO))
            new = w.transform_code(a, b)
            if w.count:
                found.append(f'{w.name}: {w.count} نص غير ملفوف')
    skip = tuple(PHP_DISPLAY_TRANSLATED)
    for u in php_scan()['unwrapped']:
        if not u.startswith(skip):
            found.append(u)
    return found


def main(argv):
    cmd = argv[1] if len(argv) > 1 else ''
    if cmd == 'wrap':
        for f in argv[2:]:
            w = wrap_file(os.path.abspath(f))
            print(f'{f}: لُفّ {w.count if w else 0} نصاً')
            for r in (w.review if w else []):
                print('  مراجعة:', r)
        return 0
    if cmd == 'extract':
        keys = collect_keys()
        en = load_dict('en')
        new = {k: en.get(k, '') for k in keys}
        dropped = sorted(set(en) - set(keys))
        save_dict('en', new)
        missing = [k for k, v in new.items() if not v]
        print(f'مفاتيح: {len(new)} | بلا ترجمة: {len(missing)} | أُزيلت (لم تعد مستخدمة): {len(dropped)}')
        return 0
    if cmd == 'missing':
        keys = collect_keys(); en = load_dict('en')
        for k, where in keys.items():
            if not en.get(k):
                print(json.dumps({'k': k, 'at': where}, ensure_ascii=False))
        return 0
    if cmd == 'check':
        keys = collect_keys(); en = load_dict('en')
        missing = [k for k in keys if not en.get(k)]
        ph = lambda x: sorted(re.findall(r'\{\d+\}|%(?:\d+\$)?[-+0#]*\d*(?:\.\d+)?[sdfuxXc]', x))
        bad_ph = [k for k in keys if en.get(k) and ph(k) != ph(en[k])]
        unwrapped = unwrapped_arabic()
        print(f'مفاتيح: {len(keys)} | بلا ترجمة: {len(missing)} | placeholders مختلفة: {len(bad_ph)} | ملفات بنص غير ملفوف: {len(unwrapped)}')
        for k in missing[:20]:
            print('  بلا ترجمة:', k[:100])
        for k in bad_ph[:20]:
            print('  placeholders:', k[:100])
        for u in unwrapped:
            print('  ', u)
        return 1 if (missing or bad_ph or unwrapped) else 0
    print(__doc__)
    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
