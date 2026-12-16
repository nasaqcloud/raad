<?php
/**
 * i18n لكود PHP — يعمل على token_get_all (محلّل PHP نفسه) لا على regex.
 *
 *   php tools/i18n_php.php wrap <file.php>...       يلفّ النصوص العربية في Lang::t() (في مكانها)
 *   php tools/i18n_php.php scan <file.php>...       JSON: {keys, unwrapped, templates, review}
 *
 * كل سلسلة دمج ('نص ' . $x . ' نص') أو نص بمتغيرات ("نص $x") تصبح استدعاءً واحداً:
 *   Lang::t('نص {0} نص', $x)
 * فيُترجم السطر كاملاً بسياقه لا قطعاً متفرقة.
 *
 * لا يُلفّ (ولا يُعدّ «غير ملفوف»):
 *   - التعليقات وheredoc/nowdoc
 *   - نص يبدأ بـ # (تعليق في ملف إعداد مولَّد — يجب أن يبقى ثابتاً بايتياً)
 *   - وسائط error_log/syslog (سجلات للمطوّر)
 *   - سطر فيه التعليق i18n:skip
 * ويُبلَّغ للمراجعة اليدوية (لا يُلفّ): مفتاح مصفوفة، مقارنة، case، وسياق ثابت
 * (const، قيمة افتراضية لخاصية أو وسيط، static) حيث لا يُسمح باستدعاء دالة.
 *
 * templates: قوالب كل سلاسل الملف دون تعديله — لملف لا يُعدَّل مصدره (nginx_sync.php)
 * فتُترجم مخرجاته عند العرض بـ Lang::tr().
 */
declare(strict_types=1);

const T_FUNCS = ['t', '__t', 'raad_t'];
const LOG_FUNCS = ['error_log', 'syslog', 'trigger_error'];

function has_ar(string $s): bool
{
    return (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $s);
}

final class Tok
{
    public function __construct(public int|string $id, public string $text, public int $line) {}
    public function is(int|string ...$ids): bool
    {
        return in_array($this->id, $ids, true);
    }
}

final class PhpI18n
{
    /** @var Tok[] */
    public array $t = [];
    public int $n;
    /** @var array<int,int> فهرس " الفاتح → فهرس " الغالق (والعكس) */
    private array $dq = [];
    /** @var array<int,int> قوس فاتح → غالق وغالق → فاتح */
    private array $match = [];
    /** @var array<int,bool> */
    private array $constCtx = [];
    /** @var array<int,bool> أسطر فيها i18n:skip */
    private array $skipLines = [];
    public array $review = [];
    public array $templates = [];  // قالب → سطر
    public array $unwrapped = [];
    public int $count = 0;

    public function __construct(public string $src, public string $name, public string $call = 'Lang::t')
    {
        $line = 1;
        foreach (token_get_all($src) as $tk) {
            if (is_array($tk)) {
                $this->t[] = new Tok($tk[0], $tk[1], $tk[2]);
                $line = $tk[2] + substr_count($tk[1], "\n");
            } else {
                $this->t[] = new Tok($tk, $tk, $line);
            }
        }
        $this->n = count($this->t);
        foreach ($this->t as $tk) {
            if ($tk->is(T_COMMENT) && str_contains($tk->text, 'i18n:skip')) {
                $this->skipLines[$tk->line] = true;
            }
        }
        $this->index();
    }

    private function sig(int $i, int $dir): int
    {
        for ($i += $dir; $i >= 0 && $i < $this->n; $i += $dir) {
            if (!$this->t[$i]->is(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT)) {
                return $i;
            }
        }
        return -1;
    }

    /** أزواج الأقواس وعلامات " وسياق الثوابت */
    private function index(): void
    {
        $stack = [];      // [فهرس, نوع الكتلة]
        $pendingClass = false;
        $pendingFunc = false;
        $constUntilSemi = 0;   // عمق > 0: داخل const/static حتى ;
        $constDepth = -1;
        $paramParen = [];      // فهارس ( وسائط دالة
        $dqOpen = null;
        $hd = false;
        for ($i = 0; $i < $this->n; $i++) {
            $tk = $this->t[$i];
            if ($tk->is(T_START_HEREDOC)) { $hd = true; }
            if ($tk->is(T_END_HEREDOC)) { $hd = false; }
            if ($tk->id === '"' && !$hd) {
                if ($dqOpen === null) { $dqOpen = $i; } else { $this->dq[$dqOpen] = $i; $this->dq[$i] = $dqOpen; $dqOpen = null; }
            }
            $p = $this->sig($i, -1);
            if ($tk->is(T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM) && !($p >= 0 && $this->t[$p]->is(T_DOUBLE_COLON))) {
                $pendingClass = true;
            }
            if ($tk->is(T_FUNCTION, T_FN)) {
                $pendingFunc = true;
                $q = $this->sig($i, 1);
                while ($q >= 0 && $this->t[$q]->id !== '(') { $q = $this->sig($q, 1); }
                if ($q >= 0) { $paramParen[$q] = true; }
            }
            if ($tk->is(T_CONST) || ($tk->is(T_STATIC) && ($q = $this->sig($i, 1)) >= 0 && $this->t[$q]->is(T_VARIABLE))) {
                if ($constDepth < 0) { $constDepth = count($stack); $constUntilSemi = 1; }
            }
            $inClassBody = false;
            for ($s = count($stack) - 1; $s >= 0; $s--) {
                if ($stack[$s][1] === 'class') { $inClassBody = true; break; }
                if ($stack[$s][1] === 'func') { break; }
            }
            if ($inClassBody || $constUntilSemi || array_filter($stack, fn($e) => $e[1] === 'param')) {
                $this->constCtx[$i] = true;
            }
            if (in_array($tk->id, ['{', '(', '['], true) || $tk->is(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES)) {
                $type = 'other';
                if ($tk->id === '(' && isset($paramParen[$i])) { $type = 'param'; }
                elseif ($tk->id !== '(' && $tk->id !== '[') {
                    if ($pendingClass) { $type = 'class'; } elseif ($pendingFunc) { $type = 'func'; }
                    $pendingClass = $pendingFunc = false;
                }
                $stack[] = [$i, $type];
            } elseif (in_array($tk->id, ['}', ')', ']'], true)) {
                [$o] = array_pop($stack) ?? [null];
                if ($o !== null) { $this->match[$o] = $i; $this->match[$i] = $o; }
            } elseif ($tk->id === ';') {
                $pendingFunc = false;
                if ($constUntilSemi && count($stack) === $constDepth) { $constUntilSemi = 0; $constDepth = -1; }
            }
        }
    }

    /** حدود السلسلة: كل ما أسبقيته أدنى من «.» يقطعها */
    private function isBoundary(Tok $tk): bool
    {
        static $ids = null;
        $ids ??= [T_DOUBLE_ARROW, T_COALESCE, T_CONCAT_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL,
            T_MOD_EQUAL, T_COALESCE_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL, T_POW_EQUAL,
            T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL,
            T_SPACESHIP, T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_RETURN, T_ECHO,
            T_PRINT, T_THROW, T_YIELD, T_YIELD_FROM, T_CASE, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_ELSE,
            T_INLINE_HTML, T_AS, T_START_HEREDOC, T_END_HEREDOC];
        return in_array($tk->id, [',', ';', '?', ':', '=', '<', '>', '&', '|', '^', '{', '}', '(', ')', '[', ']'], true)
            || $tk->is(...$ids);
    }

    /** [a, b] حدود سلسلة الدمج التي تحوي الرمز i (شاملة) */
    private function chain(int $i, int $lo, int $hi): array
    {
        if (isset($this->dq[$i]) || $this->t[$i]->is(T_ENCAPSED_AND_WHITESPACE)) {
            // داخل "…": ابدأ من علامة الفتح
            for ($j = $i; $j >= $lo; $j--) {
                if ($this->t[$j]->id === '"' && isset($this->dq[$j]) && $this->dq[$j] > $j && $this->dq[$j] >= $i) { $i = $j; break; }
            }
        }
        $a = $i;
        for ($j = $i - 1; $j >= $lo; $j--) {
            $tk = $this->t[$j];
            if ($tk->is(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT)) { continue; }
            if ($tk->id === '"' && isset($this->dq[$j]) && $this->dq[$j] < $j) { $j = $this->dq[$j]; $a = $j; continue; }
            if (in_array($tk->id, [')', ']', '}'], true) && isset($this->match[$j]) && $this->match[$j] >= $lo) { $j = $this->match[$j]; $a = $j; continue; }
            if ($this->isBoundary($tk)) { break; }
            $a = $j;
        }
        $b = $i;
        if (isset($this->dq[$i]) && $this->dq[$i] > $i) { $b = $this->dq[$i]; }
        for ($j = $b + 1; $j <= $hi; $j++) {
            $tk = $this->t[$j];
            if ($tk->is(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT)) { continue; }
            if ($tk->id === '"' && isset($this->dq[$j]) && $this->dq[$j] > $j) { $j = $this->dq[$j]; $b = $j; continue; }
            if (in_array($tk->id, ['(', '[', '{'], true) && isset($this->match[$j]) && $this->match[$j] <= $hi) { $j = $this->match[$j]; $b = $j; continue; }
            if ($tk->is(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES)) { break; }
            if ($this->isBoundary($tk)) { break; }
            $b = $j;
        }
        return [$a, $b];
    }

    private function text(int $a, int $b): string
    {
        $s = '';
        for ($i = $a; $i <= $b; $i++) { $s .= $this->t[$i]->text; }
        return $s;
    }

    /** يقسم [a,b] عند «.» في العمق صفر → [[a,b], ...] */
    private function operands(int $a, int $b): array
    {
        $ops = [];
        $start = $a;
        for ($j = $a; $j <= $b; $j++) {
            $tk = $this->t[$j];
            if ($tk->id === '"' && isset($this->dq[$j]) && $this->dq[$j] > $j) { $j = $this->dq[$j]; continue; }
            if (isset($this->match[$j]) && $this->match[$j] > $j) { $j = $this->match[$j]; continue; }
            if ($tk->id === '.') { $ops[] = [$start, $j - 1]; $start = $j + 1; }
        }
        $ops[] = [$start, $b];
        // قصّ المسافات
        return array_map(function ($o) {
            [$x, $y] = $o;
            while ($x <= $y && $this->t[$x]->is(T_WHITESPACE, T_COMMENT)) { $x++; }
            while ($y >= $x && $this->t[$y]->is(T_WHITESPACE, T_COMMENT)) { $y--; }
            return [$x, $y];
        }, $ops);
    }

    private static function decode(string $lit): string
    {
        return eval('return ' . $lit . ';');
    }

    /** أجزاء نص "…" بمتغيرات: [['lit', نص] | ['expr', كود]] */
    private function dqParts(int $a, int $b): array
    {
        $parts = [];
        for ($j = $a + 1; $j < $b; $j++) {
            $tk = $this->t[$j];
            if ($tk->is(T_ENCAPSED_AND_WHITESPACE)) {
                $parts[] = ['lit', self::decode('"' . $tk->text . '"')];
            } elseif ($tk->is(T_CURLY_OPEN)) {
                $e = $this->match[$j];
                $parts[] = ['expr', trim($this->text($j + 1, $e - 1))];
                $j = $e;
            } elseif ($tk->is(T_DOLLAR_OPEN_CURLY_BRACES)) {
                $e = $this->match[$j];
                $parts[] = ['expr', '$' . trim($this->text($j + 1, $e - 1))];
                $j = $e;
            } elseif ($tk->is(T_VARIABLE)) {
                $code = $tk->text;
                $nx = $this->t[$j + 1] ?? null;
                if ($nx && $nx->id === '[') {           // "$a[key]" → $a['key']
                    $k = $this->t[$j + 2];
                    $key = $k->is(T_STRING) ? var_export($k->text, true) : $k->text;
                    $code .= '[' . $key . ']';
                    $j += 3;
                } elseif ($nx && $nx->is(T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR)) {
                    $code .= $nx->text . $this->t[$j + 2]->text;
                    $j += 2;
                }
                $parts[] = ['expr', $code];
            } else {
                throw new RuntimeException("{$this->name}:{$tk->line}: رمز غير متوقع داخل \"…\": " . token_name((int) $tk->id));
            }
        }
        return $parts;
    }

    private static function literal(string $s): string
    {
        if (preg_match('/[\x00-\x1F]/', $s)) {
            return '"' . strtr($s, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']) . '"';
        }
        return "'" . strtr($s, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    /** اسم الدالة المحيطة بالموضع a (أقرب ( غير مغلق) ورقم الوسيط */
    private function enclosingCall(int $a, int $lo): array
    {
        $argNo = 0;
        for ($j = $a - 1; $j >= $lo; $j--) {
            $tk = $this->t[$j];
            if (in_array($tk->id, [')', ']', '}'], true) && isset($this->match[$j])) { $j = $this->match[$j]; continue; }
            if ($tk->id === '"' && isset($this->dq[$j]) && $this->dq[$j] < $j) { $j = $this->dq[$j]; continue; }
            if ($tk->id === ',') { $argNo++; continue; }
            if (in_array($tk->id, ['(', '[', '{'], true) || $tk->is(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES)) {
                if ($tk->id !== '(') { return ['', $argNo]; }
                $f = $this->sig($j, -1);
                return [$f >= 0 && $this->t[$f]->is(T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED) ? ltrim($this->t[$f]->text, '\\') : '', $argNo];
            }
            if ($tk->id === ';') { break; }
        }
        return ['', $argNo];
    }

    private function isTCall(int $paren): bool
    {
        $f = $this->sig($paren, -1);
        if ($f < 0 || !$this->t[$f]->is(T_STRING) || !in_array($this->t[$f]->text, T_FUNCS, true)) { return false; }
        $p = $this->sig($f, -1);
        if ($this->t[$f]->text === 't') {
            return $p >= 0 && $this->t[$p]->is(T_DOUBLE_COLON);   // Lang::t فقط، لا ->t
        }
        return !($p >= 0 && $this->t[$p]->is(T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION));
    }

    /** يعيد نص المدى [lo,hi] بعد لفّ كل سلسلة عربية فيه */
    public function rewrite(int $lo, int $hi): string
    {
        $out = '';
        $pos = [];   // فهرس الرمز → موضعه في $out (لإعادة بناء سلسلة بدأت قبله)
        for ($i = $lo; $i <= $hi; $i++) {
            $pos[$i] = strlen($out);
            $tk = $this->t[$i];
            // استدعاء t قائم: الوسيط الأول مفتاح جاهز، والبقية تُعالج تكرارياً
            if ($tk->id === '(' && isset($this->match[$i]) && $this->isTCall($i)) {
                $e = $this->match[$i];
                $first = $this->sig($i, 1);
                $out .= '(';
                $from = $i + 1;
                $after = $first >= 0 ? $this->sig($first, 1) : -1;
                if ($first >= 0 && $this->t[$first]->is(T_CONSTANT_ENCAPSED_STRING)
                    && $after >= 0 && in_array($this->t[$after]->id, [',', ')'], true)) {
                    // الوسيط الأول مفتاح جاهز: يُسجَّل ويُنسخ كما هو
                    $k = self::decode($this->t[$first]->text);
                    $this->templates[$k] ??= $this->t[$first]->line;
                    $out .= $this->text($i + 1, $first);
                    $from = $first + 1;
                }
                $out .= ($from <= $e - 1 ? $this->rewrite($from, $e - 1) : '') . ')';
                $i = $e;
                continue;
            }
            if ($tk->is(T_START_HEREDOC)) {          // heredoc كما هو
                $j = $i;
                while (!$this->t[$j]->is(T_END_HEREDOC)) { $j++; }
                $out .= $this->text($i, $j);
                $i = $j;
                continue;
            }
            $isStr = $tk->is(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE);
            if (!$isStr || !has_ar($tk->text)) {
                $out .= $tk->text;
                continue;
            }
            [$a, $b] = $this->chain($i, $lo, $hi);
            if ($a < $i) {
                // السلسلة بدأت قبل i: ما أُخرج منها يُعاد بناؤه
                if (!isset($pos[$a])) {
                    throw new RuntimeException($this->where($a) . ': بداية سلسلة داخل مدى مُعالَج');
                }
                $out = substr($out, 0, $pos[$a]);
            }
            $out .= $this->chainCode($a, $b);
            $i = $b;
        }
        return $out;
    }

    private function where(int $i): string
    {
        return "{$this->name}:{$this->t[$i]->line}";
    }

    /** كود السلسلة [a,b] بعد اللف — أو كما هي (مع لفّ ما بداخل معاملاتها) إن لم يجز لفّها */
    private function chainCode(int $a, int $b): string
    {
        $ops = $this->operands($a, $b);
        $tpl = '';
        $args = [];
        $plain = true;   // سلسلة نصوص حرفية فقط
        foreach ($ops as [$x, $y]) {
            $tk = $this->t[$x];
            if ($x === $y && $tk->is(T_CONSTANT_ENCAPSED_STRING)) {
                $tpl .= self::decode($tk->text);
            } elseif ($tk->id === '"' && ($this->dq[$x] ?? -1) === $y) {
                foreach ($this->dqParts($x, $y) as [$kind, $v]) {
                    if ($kind === 'lit') { $tpl .= $v; } else { $tpl .= '{' . count($args) . '}'; $args[] = $v; $plain = false; }
                }
            } else {
                $tpl .= '{' . count($args) . '}';
                $args[] = $this->rewrite($x, $y);   // نص عربي داخل المعامل يُلفّ بدوره
                $plain = false;
            }
        }
        $keep = fn() => $this->rewriteOperandsOnly($ops, $a, $b);
        if (!has_ar($tpl)) {
            return $keep();
        }
        $line = $this->t[$a]->line;
        $prev = $this->sig($a, -1);
        $next = $this->sig($b, 1);
        $pt = $prev >= 0 ? $this->t[$prev] : null;
        $nt = $next >= 0 ? $this->t[$next] : null;
        [$fn, $argNo] = $this->enclosingCall($a, 0);
        $short = mb_substr(preg_replace('/\s+/u', ' ', $tpl), 0, 70);
        // صامت: تعليق إعداد مولَّد، نمط regex، سجل، سطر مستثنى
        if ($plain && preg_match('/^([\/#!@%~]).+\1[imsxuUDn]*$/su', $tpl)) {
            return $keep();
        }
        if (preg_match('/(^|\n|\})[ \t]*#/u', $tpl) || in_array($fn, LOG_FUNCS, true) || isset($this->skipLines[$line])) {
            return $keep();
        }
        $why = null;
        $ppt = $prev >= 0 ? $this->sig($prev, -1) : -1;
        if ($pt && $pt->id === '[' && $nt && $nt->id === ']' && $ppt >= 0
            && ($this->t[$ppt]->is(T_VARIABLE, T_STRING) || in_array($this->t[$ppt]->id, [']', ')', '}'], true))) { $why = 'فهرس مصفوفة'; }
        elseif (($pt && ($pt->is(T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL, T_CASE)))
            || ($nt && $nt->is(T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL))) { $why = 'مقارنة'; }
        elseif (isset($this->constCtx[$a])) { $why = 'سياق ثابت (const/قيمة افتراضية)'; }
        elseif (str_starts_with($fn, 'preg_') || in_array($fn, ['in_array', 'array_search', 'str_contains', 'str_starts_with', 'strpos'], true)) { $why = "وسيط $fn"; }
        elseif (preg_match('/\{\d+\}/', $tpl) && $plain) { $why = 'النص يحوي {رقم} حرفياً'; }
        if ($why !== null && isset($this->constCtx[$a]) && $plain && $why === 'سياق ثابت (const/قيمة افتراضية)') {
            // نص ثابت (const): يُسجَّل مفتاحاً ويُترجم عند الاستخدام Lang::t(self::X) — لا يُلفّ هنا
            $this->templates[$tpl] ??= $line;
            $this->review[] = "{$this->name}:$line: [$why — يُترجم عند الاستخدام] $short";
            return $keep();
        }
        if ($why !== null) {
            $this->review[] = "{$this->name}:$line: [$why] $short";
            $this->unwrapped[] = "{$this->name}:$line: $short";
            return $keep();
        }
        $this->templates[$tpl] ??= $line;
        $this->count++;
        $this->unwrapped[] = "{$this->name}:$line: $short";
        return $this->call . '(' . self::literal($tpl) . ($args ? ', ' . implode(', ', $args) : '') . ')';
    }

    /** السلسلة كما هي، مع معالجة ما داخل معاملاتها غير النصية */
    private function rewriteOperandsOnly(array $ops, int $a, int $b): string
    {
        $out = '';
        $cur = $a;
        foreach ($ops as [$x, $y]) {
            $out .= $this->text($cur, $x - 1);
            $tk = $this->t[$x];
            $literalOp = ($x === $y && $tk->is(T_CONSTANT_ENCAPSED_STRING)) || ($tk->id === '"' && ($this->dq[$x] ?? -1) === $y);
            $out .= $literalOp ? $this->text($x, $y) : $this->rewrite($x, $y);
            $cur = $y + 1;
        }
        return $out . $this->text($cur, $b);
    }
}

function usage(): never
{
    fwrite(STDERR, "usage: php tools/i18n_php.php wrap|scan <file.php>...\n");
    exit(2);
}

$cmd = $argv[1] ?? '';
$files = array_slice($argv, 2);
if (!in_array($cmd, ['wrap', 'scan'], true) || !$files) { usage(); }

$report = ['keys' => [], 'unwrapped' => [], 'review' => []];
foreach ($files as $f) {
    $src = file_get_contents($f);
    $p = new PhpI18n($src, $f, preg_match('/^namespace\s+Raad\\\\/m', $src) ? 'Lang::t' : '__t');
    $new = $p->rewrite(0, $p->n - 1);
    // غير ملفوف = ما سيُلفّ + ما يحتاج مراجعة يدوية (النص الثابت المسجَّل مفتاحاً لا يُعدّ)
    foreach ($p->unwrapped as $u) { $report['unwrapped'][] = $u; }
    $p->review = array_values(array_unique($p->review));
    $p->unwrapped = array_values(array_unique($p->unwrapped));
    foreach ($p->templates as $k => $line) { $report['keys'][$k] ??= "$f:$line"; }
    $report['review'] = array_merge($report['review'], $p->review);
    if ($cmd === 'wrap' && $new !== $src) {
        if ($p->call === 'Lang::t' && !preg_match('/^namespace\s+Raad\\\\Services;/m', $new)
            && !preg_match('/^use\s+Raad\\\\Services\\\\Lang;/m', $new)) {
            $new = preg_replace('/^(namespace\s+Raad\\\\[^;]+;\n(?:\n?use [^;]+;\n)*)/m', "$1use Raad\\Services\\Lang;\n", $new, 1);
        }
        file_put_contents($f, $new);
        echo "$f: لُفّ {$p->count}\n";
        foreach ($p->review as $r) { echo "  مراجعة: $r\n"; }
    }
}
if ($cmd === 'scan') {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
}
