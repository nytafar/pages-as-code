<?php
/**
 * The structure check, suite kit v2.8: every break of the suite's code rules in this plugin, against a baseline that may
 * only shrink. Plain PHP, no WordPress, about a second. The commit hook runs it when tools/structure/rules.php exists.
 *
 *   php tools/structure.php                 list the breaks, compare with the baseline; exit 1 on a new one
 *   php tools/structure.php --quiet         only the counts, the new breaks and the verdict
 *   php tools/structure.php --accept        rewrite the baseline; refused when the total rose or a rule gained breaks
 *   php tools/structure.php --adopt=<rule>[,<rule>…]   take a rule's breaks into the baseline the first time it is used
 *
 * Copied, not shared: keep every plugin's tools/structure.php identical to docs/kit/structure.php. What differs is data, in
 * tools/structure/rules.php (its keys: docs/kit/README.md, "The structure check"); the accepted breaks are in
 * tools/structure/baseline.txt. Output: one line per break, `rule<TAB>file:line<TAB>what`. A break is compared by rule,
 * file and what, not by line, so code may move within a file.
 *
 * Rules that always run: strict (a file without strict types), const-type (a class constant without a type), open-prop (a
 * public property anyone can write), long (a file over 600 lines), foreign (a class of another Kaupang plugin or the
 * theme named here), missing (a class of its own that no file declares, or a static member it doesn't have), sql ($wpdb outside sql_homes), error-log (error_log outside error_log_home), kit-copy (a copy of a kit
 * class or script, marked @kit, that was edited here and not in docs/kit/src).
 * Rules that run when their data is there: layer, front-call, hook, and the plugin's own under 'homes' and 'extra'.
 *
 * Grown from kaupang-subscriptions' and kaupang-accounts' tools/structure.php.
 */

declare(strict_types=1);

namespace Kaupang\Kit\Structure;

PHP_SAPI === 'cli' || exit;

/**
 * The fingerprint of a copied kit class (docs/kit/src): its text without the @kit line and what stands between
 * "// @own" and "// @/own", with the plugin's namespace neutral. The same in every plugin that has the same copy.
 */
function kitHash(string $src): string {
    $src = preg_replace('~^.*@kit [\w/]+ v\d+.*\R~m', '', $src);
    $src = preg_replace('#(// @own\b[^\n]*\n).*?([ \t]*// @/own)#s', '$1$2', $src);
    return substr(sha1(preg_replace('/\bKaupang\\\\\w+/', 'Kaupang\\X', $src)), 0, 8);
}
if (str_starts_with($argv[1] ?? '', '--kit-hash=')) {
    echo kitHash((string) file_get_contents(substr($argv[1], 11))), "\n";
    exit(0);
}

$root     = dirname(__DIR__);
$rules    = (require __DIR__ . '/structure/rules.php') + ['wiring' => [], 'layers' => [], 'files' => [], 'sideways' => [],
    'only' => [], 'never' => [], 'fronts' => [], 'sql_homes' => [], 'error_log_home' => [], 'foreign' => [], 'homes' => [], 'extra' => [],
    'hooks_in_wiring_only' => false, 'long' => 600];
$baseFile = __DIR__ . '/structure/baseline.txt';
$accept   = in_array('--accept', $argv, true);
$quiet    = in_array('--quiet', $argv, true);
$adopt    = [];
foreach ($argv as $a) {
    if (str_starts_with($a, '--adopt=')) {
        $adopt = explode(',', substr($a, 8));
    }
}
define(__NAMESPACE__ . '\NS', $rules['ns']);

// ---------------------------------------------------------------------------------------------------------------
// Reading the source.

/** Every file the check reads, relative to the plugin's root. */
function files(string $root, array $scope): array {
    $out = [];
    foreach ($scope as $entry) {
        $path = $root . '/' . $entry;
        if (is_file($path)) {
            $out[] = $entry;
            continue;
        }
        if (!is_dir($path)) {
            continue;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $out[] = substr($f->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($out);
    return $out;
}

/**
 * One file, parsed: its classes (methods, constants, properties), every reference to a class, every static call and
 * callable, and its code with comments blanked out (strings kept), for the pattern rules.
 */

function parse(string $rel, string $src): array {
    $tokens = token_get_all($src);
    $f = [
        'rel'     => $rel,
        'lines'   => substr_count($src, "\n") + 1,
        'ns'      => '',
        'uses'    => [],      // alias => fqcn
        'classes' => [],      // fqcn => class info
        'refs'    => [],      // [name (unresolved), line, kind]
        'calls'   => [],      // [class (unresolved), method, line, kind (call|callable), in (Class::method or '')]
        'strings' => [],      // [value, line, raw, marker (the /* =X::Y */ before it) or null, in]
        'idents'  => [],      // [text, line] identifiers, variables and strings, for gateway-name
        'wpdb'    => [],      // lines
        'strict'  => (bool) preg_match('/declare\s*\(\s*strict_types\s*=\s*1\s*\)/', $src),
        'untyped' => [],      // [Class::CONST, line]
        'open'    => [],      // [Class::$prop, line] public and writable from anywhere
        'code'    => '',      // the source with comments blanked, newlines kept
    ];
    $n = count($tokens);
    $depth = 0;
    $class = null;        // fqcn of the class being read
    $classDepth = -1;
    $func = null;         // name of the method being read
    $funcDepth = -1;
    $pendingFunc = false;
    $doc = '';
    $mods = [];
    $lastComment = null;  // [text, index]
    $line = 1;
    $sig = static function (int $i) use ($tokens, $n): int { // index of the next significant token
        for ($j = $i + 1; $j < $n; $j++) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $j;
        }
        return $n;
    };
    $prevSig = static function (int $i) use ($tokens): int {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $j;
        }
        return -1;
    };
    $text = static fn(int $i): string => $i < $n ? (is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]) : '';
    $id   = static fn(int $i): int => $i < $n && is_array($tokens[$i]) ? $tokens[$i][0] : 0;

    $code = '';
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        $tid = is_array($t) ? $t[0] : 0;
        $tx  = is_array($t) ? $t[1] : $t;
        if (is_array($t)) {
            $line = $t[2];
        }
        if ($tid === T_COMMENT || $tid === T_DOC_COMMENT) {
            $code .= preg_replace('/[^\n]/', ' ', $tx);
            if ($tid === T_DOC_COMMENT) {
                $doc = $tx;
            } else {
                $lastComment = [$tx, $i];
            }
            continue;
        }
        $code .= $tid === T_INLINE_HTML ? preg_replace('/[^\n]/', ' ', $tx) : $tx;
        if ($tid === T_WHITESPACE) {
            continue;
        }
        $in = $class !== null ? substr($class, strrpos($class, '\\') + 1) . ($func !== null ? '::' . $func : '') : '';

        if (defined('T_PRIVATE_SET') && in_array($tid, [\T_PRIVATE_SET, \T_PROTECTED_SET, \T_PUBLIC_SET], true)) {
            $mods[] = $tid === \T_PUBLIC_SET ? T_PUBLIC : T_READONLY; // closed to writes from outside, as readonly is
            continue;
        }
        if (in_array($tid, [T_PRIVATE, T_PROTECTED], true) && $text($i + 1) === '(' && $text($i + 2) === 'set' && $text($i + 3) === ')') {
            $mods[] = T_READONLY; // the same, read by a PHP that has no token for it
            $i += 3;
            continue;
        }
        if (in_array($tid, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY], true)
            && $text($sig($i)) !== '::') {
            $mods[] = $tid;
            continue;
        }
        if ($tid === T_NAMESPACE && $class === null) {
            $j = $sig($i);
            if (in_array($id($j), [T_NAME_QUALIFIED, T_STRING], true)) {
                $f['ns'] = $text($j) . '\\';
                $i = $j;
            }
            continue;
        }
        if ($tid === T_USE && $class === null && $depth === 0) {
            // use A\B; use A\B as C; use A\{B, C}; use function ...; (skipped)
            $j = $sig($i);
            if ($text($j) === '(') {
                continue; // a closure's use (...)
            }
            if ($id($j) === T_FUNCTION || $id($j) === T_CONST) {
                while ($i < $n && $text($i) !== ';') { $i++; }
                continue;
            }
            $stmt = '';
            $useLine = $line;
            for ($k = $i + 1; $k < $n && $text($k) !== ';'; $k++) {
                if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $stmt .= $text($k);
                }
            }
            $i = $k;
            $stmt = trim(preg_replace('/\s+/', ' ', $stmt));
            $list = [];
            if (preg_match('/^(.*)\\\\\{(.*)\}$/', $stmt, $m)) {
                foreach (explode(',', $m[2]) as $part) {
                    if (trim($part) !== '') {
                        $list[] = ltrim($m[1], '\\') . '\\' . trim($part);
                    }
                }
            } else {
                $list = array_map('trim', explode(',', $stmt));
            }
            foreach ($list as $u) {
                $parts = preg_split('/\s+as\s+/i', $u);
                $fq    = ltrim($parts[0], '\\');
                $alias = $parts[1] ?? substr($fq, (int) strrpos($fq, '\\') + ((strrpos($fq, '\\') === false) ? 0 : 1));
                $f['uses'][$alias] = $fq;
                $f['refs'][] = ['\\' . $fq, $useLine, 'use'];
            }
            continue;
        }
        if (in_array($tid, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            $p = $prevSig($i);
            if ($p >= 0 && ($text($p) === '::' || $id($p) === T_NEW)) { // Foo::class, new class
                $mods = [];
                if ($text($p) === '::') {
                    continue;
                }
            }
            $j = $sig($i);
            if ($id($j) === T_STRING && $class === null) {
                $fq = $f['ns'] . $text($j);
                $info = ['name' => $fq, 'kind' => strtolower($tx), 'line' => $line, 'extends' => null, 'implements' => [],
                    'methods' => [], 'consts' => [], 'props' => [], 'doc' => $doc, 'readonly' => in_array(T_READONLY, $mods, true)];
                // extends / implements up to the brace
                $k = $sig($j);
                $mode = null;
                while ($k < $n && $text($k) !== '{') {
                    if ($id($k) === T_EXTENDS) { $mode = 'extends'; }
                    elseif ($id($k) === T_IMPLEMENTS) { $mode = 'implements'; }
                    elseif (in_array($id($k), [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $f['refs'][] = [$text($k), $tokens[$k][2], 'extends'];
                        if ($mode === 'extends') { $info['extends'] = $text($k); }
                        elseif ($mode === 'implements') { $info['implements'][] = $text($k); }
                    }
                    $k = $sig($k);
                }
                $f['classes'][$fq] = $info;
                $class = $fq;
                $classDepth = $depth;
                $i = $k - 1;
            }
            $mods = [];
            $doc = '';
            continue;
        }
        if ($tid === T_FUNCTION) {
            $j = $sig($i);
            if ($text($j) === '&') { $j = $sig($j); }
            if ($class !== null && $func === null && $id($j) === T_STRING && $depth === $classDepth + 1) {
                $vis = in_array(T_PRIVATE, $mods, true) ? 'private' : (in_array(T_PROTECTED, $mods, true) ? 'protected' : 'public');
                $f['classes'][$class]['methods'][$text($j)] = ['vis' => $vis, 'line' => $line, 'doc' => $doc,
                    'static' => in_array(T_STATIC, $mods, true)];
                $func = $text($j);
                $pendingFunc = true;
                $i = $j;
            }
            $mods = [];
            $doc = '';
            continue;
        }
        if ($tid === T_CONST && $class !== null && $depth === $classDepth + 1) {
            // const [type] NAME = value, NAME2 = value;
            $k = $sig($i);
            while ($k < $n && $text($k) !== ';') {
                if ($id($k) === T_STRING && $text($sig($k)) === '=') {
                    $name = $text($k);
                    $v = $sig($sig($k));
                    $val = null;
                    if ($id($v) === T_CONSTANT_ENCAPSED_STRING && in_array($text($sig($v)), [',', ';'], true)) {
                        $val = unquote($text($v));
                    } elseif ($id($v) === T_LNUMBER && in_array($text($sig($v)), [',', ';'], true)) {
                        $val = (int) $text($v);
                    }
                    if ($prevSig($k) === $i) {
                        $f['untyped'][] = [substr($class, (int) strrpos('\\' . $class, '\\')) . '::' . $name, $tokens[$k][2]];
                    }
                    $f['classes'][$class]['consts'][$name] = ['line' => $tokens[$k][2], 'value' => $val,
                        'vis' => in_array(T_PRIVATE, $mods, true) ? 'private' : (in_array(T_PROTECTED, $mods, true) ? 'protected' : 'public')];
                    $k = $v;
                }
                $k = $sig($k);
            }
            // fall through to scan the value's tokens as well
            $mods = [];
            $doc = '';
        }
        if ($tid === T_VARIABLE && $class !== null && $mods !== [] && ($pendingFunc || ($func === null && $depth === $classDepth + 1))) {
            if (in_array(T_PUBLIC, $mods, true) && !in_array(T_READONLY, $mods, true) && !$f['classes'][$class]['readonly']) {
                $f['open'][] = [substr($class, (int) strrpos('\\' . $class, '\\')) . '::' . $tx, $line];
            }
            $f['classes'][$class]['props'][substr($tx, 1)] = ['line' => $line, 'doc' => $doc];
            $mods = [];
            $doc = '';
        }
        if (($tid === 0 && $tx === '{') || $tid === T_CURLY_OPEN || $tid === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            if ($pendingFunc) {
                $funcDepth = $depth;
                $pendingFunc = false;
            }
            $doc = '';
            $mods = [];
            continue;
        }
        if ($tid === 0 && $tx === '}') {
            if ($func !== null && $depth === $funcDepth) {
                $func = null;
                $funcDepth = -1;
            }
            $depth--;
            if ($class !== null && $depth === $classDepth) {
                $class = null;
                $classDepth = -1;
            }
            continue;
        }
        if ($tid === 0 && $tx === ';') {
            if ($pendingFunc) { // abstract or interface method: no body
                $pendingFunc = false;
                $func = null;
            }
            $mods = [];
            $doc = '';
            continue;
        }

        if ($tid === T_VARIABLE) {
            if ($tx === '$wpdb') {
                $f['wpdb'][] = $line;
            }
            $f['idents'][] = [$tx, $line, 'var'];
            continue;
        }
        if ($tid === T_LNUMBER && $lastComment !== null && preg_match('#^/\*\s*=\s*([\\\\\w]+)::(\w+)\s*\*/$#', trim($lastComment[0]), $mm)) {
            // a marked integer literal (tied): the marker is the comment right before it
            $between = '';
            for ($k = $lastComment[1] + 1; $k < $i; $k++) { $between .= $text($k); }
            if (trim($between) === '') {
                $f['numbers'][] = [(int) $tx, $line, $tx, [$mm[1], $mm[2]]];
            }
        }
        if ($tid === T_CONSTANT_ENCAPSED_STRING || $tid === T_ENCAPSED_AND_WHITESPACE) {
            $raw = $tx;
            $val = $tid === T_CONSTANT_ENCAPSED_STRING ? unquote($tx) : stripcslashes($tx); // "Kaupang\\Core\\$x" names Kaupang\Core
            $marker = null;
            if ($lastComment !== null && preg_match('#^/\*\s*=\s*([\\\\\w]+)::(\w+)\s*\*/$#', trim($lastComment[0]), $mm)) {
                // the marker must be the comment right before this string
                $between = '';
                for ($k = $lastComment[1] + 1; $k < $i; $k++) { $between .= $text($k); }
                if (trim($between) === '') {
                    $marker = [$mm[1], $mm[2]];
                }
            }
            if ($tid === T_CONSTANT_ENCAPSED_STRING && preg_match('/^(\\\\?' . preg_quote(NS, '/') . '[\\\\\w]+)(?:::(\w+))?$/', $val, $cm)) {
                $f['refs'][] = ['\\' . ltrim($cm[1], '\\'), $line, 'string'];
                if (isset($cm[2])) {
                    $f['calls'][] = ['\\' . ltrim($cm[1], '\\'), $cm[2], $line, 'callable', $in];
                }
            }
            $f['strings'][] = [$val, $line, $raw, $marker, $in];
            $f['idents'][] = [$val, $line, 'string'];
            continue;
        }
        if ($tid === T_STRING || $tid === T_NAME_QUALIFIED || $tid === T_NAME_FULLY_QUALIFIED || $tid === T_NAME_RELATIVE
            || $tid === T_STATIC) {
            $p = $prevSig($i);
            $ptx = $p >= 0 ? $text($p) : '';
            $nx = $sig($i);
            $ntx = $text($nx);
            if ($tid !== T_STATIC) {
                $f['idents'][] = [$tx, $line, 'name'];
            }
            if ($ptx === '->' || $ptx === '?->' || $ptx === '::' || ($p >= 0 && in_array($id($p), [T_FUNCTION, T_CONST, T_GOTO], true))) {
                continue; // a member, a declaration
            }
            if ($ntx === '::') {
                $target = $tx;
                if (in_array(strtolower($tx), ['self', 'static'], true)) {
                    $target = $class !== null ? '\\' . $class : null;
                } elseif (strtolower($tx) === 'parent') {
                    $target = null;
                }
                $m = $sig($nx);
                if ($target !== null && $id($m) === T_STRING) {
                    $after = $text($sig($m));
                    if ($after === '(') {
                        $f['calls'][] = [$target, $text($m), $line, 'call', $in];
                    }
                    if ($target !== '\\' . $class) {
                        $f['refs'][] = [$target, $line, 'static'];
                    }
                } elseif ($target !== null && $id($m) === T_CLASS) {
                    // [Foo::class, 'method']
                    $c = $sig($m);
                    $s = $sig($c);
                    $e = $sig($s);
                    $b = $prevSig($i);
                    if ($text($e) === ',') {
                        $e = $sig($e);
                    }
                    if ($text($c) === ',' && $id($s) === T_CONSTANT_ENCAPSED_STRING && $text($e) === ']' && $b >= 0 && $text($b) === '[') {
                        $f['calls'][] = [$target, unquote($text($s)), $line, 'callable', $in];
                    }
                    if ($target !== '\\' . $class) {
                        $f['refs'][] = [$target, $line, 'class'];
                    }
                }
                continue;
            }
            if ($tid === T_STATIC) {
                continue;
            }
            if ($ntx === '(' && $ptx !== 'new') {
                continue; // a function call
            }
            if ($ntx === ':' && $ptx !== '?' ) {
                continue; // a named argument or a label
            }
            // After `new` and `instanceof`, in a catch and before a typed variable only a class can stand.
            $typed = $id($nx) === T_VARIABLE && !in_array(strtolower($tx), ['self', 'parent', 'array', 'bool', 'callable', 'false', 'float', 'int', 'iterable', 'mixed', 'null', 'object', 'string', 'true'], true)
                && !in_array(strtolower($ptx), ['global', 'echo', 'print', 'return', 'and', 'or', 'xor', 'as'], true);
            $class_ = in_array($ptx, ['new', 'instanceof'], true) || $typed;
            $f['refs'][] = [$tx, $line, $class_ && $tid === T_STRING && !in_array(strtolower($tx), ['self', 'parent'], true) ? 'type' : 'name'];
            continue;
        }
    }
    $f['code'] = $code;
    return $f;
}


/** A name as written, resolved against the file's namespace and imports. */
function resolve(array $f, string $name): string {
    if ($name === '') {
        return '';
    }
    if ($name[0] === '\\') {
        return substr($name, 1);
    }
    if (str_starts_with(strtolower($name), 'namespace\\')) {
        return $f['ns'] . substr($name, 10);
    }
    $first = strstr($name, '\\', true);
    if ($first !== false) {
        return isset($f['uses'][$first]) ? $f['uses'][$first] . substr($name, strlen($first)) : $f['ns'] . $name;
    }
    return $f['uses'][$name] ?? $f['ns'] . $name;
}

// ---------------------------------------------------------------------------------------------------------------
// Where a file and a class sit.

/** A string literal's value as PHP reads it: single quotes know only \\ and \'. */
function unquote(string $lit): string {
    $q = $lit[0];
    $body = substr($lit, 1, -1);
    return $q === "'" ? strtr($body, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($body);
}

/** Our short name for a class: Kaupang\Stock\Costing\Fifo is Costing\Fifo. */
function short(string $fq): string {
    return str_starts_with($fq, NS) ? substr($fq, strlen(NS)) : $fq;
}

/** The module of a class's short name (Costing\Fifo: Costing; Clock: Clock). */
function moduleOf(string $short): string {
    $p = strpos($short, '\\');
    return $p === false ? $short : substr($short, 0, $p);
}


/** Where a class sits: [the key it is placed by (a class entry, else its module), its layer]. */
function placeOf(array $rules, string $short): array {
    if (array_key_exists($short, $rules['layers'])) {
        return [$short, $rules['layers'][$short]];
    }
    $m = moduleOf($short);
    return [$m, $rules['layers'][$m] ?? null];
}

/** The unit a file belongs to: [key, layer, short class name or the file]. */
function unitOf(array $rules, array $f): array {
    foreach ($rules['files'] as $prefix => $module) {
        if (str_starts_with($f['rel'], $prefix)) {
            return [$module, $rules['layers'][$module] ?? null, $f['rel']];
        }
    }
    $cls = array_key_first($f['classes']);
    if ($cls === null || !str_starts_with($cls, NS)) {
        return ['', null, $f['rel']];
    }
    $s = short($cls);
    [$key, $layer] = placeOf($rules, $s);
    return [$key, $layer, $s];
}

/** Whether $rel is one of $prefixes (a file, or a folder ending in /). */
function under(string $rel, array $prefixes): bool {
    foreach ($prefixes as $p) {
        if ($p === '*' || $rel === $p || (str_ends_with($p, '/') && str_starts_with($rel, $p))) {
            return true;
        }
    }
    return false;
}

/** Whether a foreign class is one of $names: a class, or a namespace ending in \\. */
function allowed(string $fq, array $names): bool {
    foreach ($names as $n) {
        if ($fq === $n || (str_ends_with($n, '\\') && str_starts_with($fq . '\\', $n))) {
            return true;
        }
    }
    return false;
}

/** Every match of $pattern in the comment-free code: [match groups, line]. */
function matches(string $code, string $pattern): array {
    $out = [];
    if (preg_match_all($pattern, $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $set) {
            $out[] = [array_map(static fn($g) => $g[0], $set), substr_count(substr($code, 0, $set[0][1]), "\n") + 1];
        }
    }
    return $out;
}

/** The code with what is in quotes blanked out, newlines kept. */
function unquoted(string $code): string {
    return preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', static fn(array $m): string => preg_replace('/[^\n]/', ' ', $m[0]), $code) ?? $code;
}

/** Whether a class of ours has a static member, itself or from a parent; null when that can't be seen from here. */
function has(array $parsed, array $known, string $fq, string $kind, string $member): ?bool {
    $f = $parsed[$known[$fq]];
    $c = $f['classes'][$fq];
    $as = ['methods' => '/\bfunction\s+&?\s*%s\s*\(/i', 'consts' => '/\bconst\s+(?:[?\w\\\\|]+\s+)?%s\s*=/'][$kind] ?? null; // a member named as a keyword: list, for, DEFAULT
    if (isset($c[$kind][$member]) || $as !== null && preg_match(sprintf($as, $member), $f['code']) === 1 || $c['kind'] === 'enum' && ($kind === 'consts' ? preg_match('/\bcase\s+' . $member . '\b/', $f['code']) === 1
        : in_array($member, ['cases', 'from', 'tryFrom'], true))) {
        return true;
    }
    $from = [...($c['extends'] !== null ? [$c['extends']] : []), ...($kind === 'consts' ? $c['implements'] : [])];
    $sure = $c['kind'] !== 'trait' && preg_match('/^\s+use\s+[\w\\\\]+(\s*,\s*[\w\\\\]+)*\s*[;{]/m', $f['code']) !== 1; // a trait's members
    foreach ($from as $name) {
        $up = resolve($f, $name);
        $in = isset($known[$up]) ? has($parsed, $known, $up, $kind, $member) : null;
        if ($in === true) {
            return true;
        }
        $sure = $sure && $in === false;
    }
    return $sure ? false : null;
}

/** The arguments of the call whose '(' is at $open, split at depth 0. */
function args(string $code, int $open): array {
    $depth = 0;
    $cur = '';
    $out = [];
    $len = strlen($code);
    for ($i = $open; $i < $len; $i++) {
        $c = $code[$i];
        if ($c === '(' || $c === '[' || $c === '{') {
            if ($depth++ === 0 && $c === '(') {
                continue;
            }
        } elseif ($c === ')' || $c === ']' || $c === '}') {
            if (--$depth === 0) {
                $out[] = trim($cur);
                return $out;
            }
        } elseif ($c === ',' && $depth === 1) {
            $out[] = trim($cur);
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------
// The rules.

$parsed = [];
$known  = []; // every class of ours: fqcn => file
$spaces = []; // every namespace of ours, so a `use` of one is not taken for a class
foreach (files($root, $rules['scope']) as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    $parsed[$rel] = parse($rel, $src);
    $parsed[$rel]['kit'] = preg_match('~@kit ([\w/]+) v\d+ ([0-9a-f]{8})\b~', $src, $m) && kitHash($src) !== $m[2] ? $m[1] : '';
    $parsed[$rel]['copy'] = $m !== [] && $parsed[$rel]['kit'] === '';
    foreach ($parsed[$rel]['classes'] as $fq => $info) {
        $known[$fq] = $rel;
        for ($ns = $fq; ($at = strrpos($ns, '\\')) !== false;) {
            $spaces[$ns = substr($ns, 0, $at)] = true;
        }
    }
}

$breaks = [];
$add = static function (string $rule, string $rel, int $line, string $what) use (&$breaks): void {
    $breaks[] = [$rule, $rel, $line, $what];
};

foreach ($parsed as $rel => $f) {
    $wiring = in_array($rel, $rules['wiring'], true);
    [$sKey, $sLayer, $sName] = unitOf($rules, $f);
    $sModule = moduleOf($sKey);
    $own = array_key_first($f['classes']);

    // ---- layer: a file names classes of its own module, of a lower layer, or 'free' ones
    if (!$wiring && $rules['layers'] !== []) {
        $seen = [];
        foreach ($f['refs'] as [$name, $line]) {
            $fq = resolve($f, $name);
            if (!isset($known[$fq]) || $fq === $own || isset($seen[$fq])) {
                continue;
            }
            $seen[$fq] = true;
            $t = short($fq);
            [$tKey, $tLayer] = placeOf($rules, $t);
            $tModule = moduleOf($t);
            $why = null;
            if ($tLayer === 'free') {
                // names any file may read
            } elseif ($tLayer === 'wiring') {
                $why = 'wiring';
            } elseif ($tKey === $sKey) {
                // its own module
            } elseif ($tLayer === null || $sLayer === null || $sLayer === 'free') {
                $why = $tLayer === null ? "{$t} is not placed" : "{$sName} is not placed";
            } elseif ($tLayer > $sLayer) {
                $why = "upward ({$tLayer} > {$sLayer})";
            } elseif ($tLayer === $sLayer && !in_array($tModule, $rules['sideways'][$sModule] ?? [], true)) {
                $why = "sideways (layer {$sLayer})";
            }
            if ($why === null && isset($rules['only'][$sModule]) && !in_array($tModule, $rules['only'][$sModule], true)) {
                $why = "{$sModule} may name only " . implode(', ', $rules['only'][$sModule]);
            }
            if ($why === null && in_array($tModule, $rules['never'][$sModule] ?? [], true)) {
                $why = "{$sModule} never names {$tModule}";
            }
            if ($why !== null) {
                $add('layer', $rel, $line, "{$sName} names {$t}: {$why}");
            }
        }
    }

    // ---- front-call: from outside a module, only the methods its front lists
    if (!$wiring && $rules['fronts'] !== []) {
        foreach ($f['calls'] as [$cname, $method, $line]) {
            $fq = resolve($f, $cname);
            $t  = short($fq);
            if (!isset($known[$fq]) || !array_key_exists($t, $rules['fronts']) || placeOf($rules, $t)[0] === $sKey) {
                continue;
            }
            if (!in_array($method, $rules['fronts'][$t], true)) {
                $add('front-call', $rel, $line, "{$sName} calls {$t}::{$method}, not in its front");
            }
        }
    }

    // ---- sql: a kit class that is still the kit's own text is judged in the kit
    if (!under($rel, $rules['sql_homes']) && !$f['copy']) {
        foreach (array_unique($f['wpdb']) as $line) {
            $add('sql', $rel, $line, "{$sName} uses \$wpdb");
        }
    }

    // ---- error-log
    if (!under($rel, $rules['error_log_home'])) {
        foreach (matches($f['code'], '/(?<![\w>:$])\\\\?error_log\s*\(/') as [, $line]) {
            $add('error-log', $rel, $line, "{$sName} calls error_log");
        }
    }

    // ---- hook: hooks are added in the wiring only
    if (!$wiring && $rules['hooks_in_wiring_only'] && !$f['copy']) {
        foreach (matches($f['code'], '/(?<![\w>:$])\\\\?(add_action|add_filter)\s*\(\s*([^,)]+)/') as [$g, $line]) {
            $hook = preg_replace('/\s+/', ' ', trim($g[2]));
            $add('hook', $rel, $line, "{$sName} {$g[1]}({$hook})");
        }
    }

    // ---- foreign: another plugin's or the theme's class. Plugins meet in hooks and listed fronts ('foreign' names those).
    foreach ($f['refs'] as [$name, $line, $kind]) {
        $fq = resolve($f, $name);
        if (preg_match('/^(Kaupang|Ousia|Myrvann)\\\\/', $fq) && !str_starts_with($fq . '\\', NS) && !allowed($fq, $rules['foreign']) && $kind !== 'use') {
            $add('foreign', $rel, $line, "{$sName} names {$fq}");
        }
    }
    // ---- missing: a class of the plugin's own that no file here declares. Not caught by lint, only by the request that needs it.
    foreach ($f['refs'] as [$name, $line, $kind]) {
        $fq = resolve($f, $name);
        $class = $kind !== 'string' && ($kind !== 'name' || str_contains($name, '\\')) && !in_array($name, ['string', 'int'], true); // an enum's type
        if ($class && str_starts_with($fq, NS) && !isset($known[$fq]) && !isset($spaces[$fq]) && !allowed($fq, $rules['foreign'])) {
            $add('missing', $rel, $line, "{$sName} names {$fq}, which no file declares");
        }
    }
    // ... and a static method, property or constant that its own class doesn't have
    foreach (matches(unquoted($f['code']), '/(?<![\w\\\\$>])((?:\\\\?\w+)(?:\\\\\w+)*)::(\$?)(\w+)\b(\s*\()?/') as [$g, $line]) {
        [, $name, $var, $member] = $g;
        $here = '';
        foreach ($f['classes'] as $c => $info) {
            $here = $info['line'] <= $line ? $c : $here;
        }
        $fq = in_array($name, ['self', 'static'], true) ? $here : resolve($f, $name);
        if ($member !== 'class' && !($name === 'static' && isset($known[$fq])) && !($var !== '' && isset($g[4])) && isset($known[$fq]) && has($parsed, $known, $fq, $var !== '' ? 'props' : (isset($g[4]) ? 'methods' : 'consts'), $member) === false) {
            $add('missing', $rel, $line, "{$sName} names " . short($fq) . "::{$var}{$member}, which isn't there");
        }
    }
    foreach ($f['strings'] as [$val, $line]) {
        if (preg_match('/^\\\\?((?:Kaupang|Ousia|Myrvann)\\\\[\\\\\w]+)/', $val, $m) && !str_starts_with($m[1] . '\\', NS) && !allowed($m[1], $rules['foreign'])) {
            $add('foreign', $rel, $line, "{$sName} names {$m[1]} in a string");
        }
    }

    // ---- strict, const-type, open-prop, long
    if (!$f['strict'] && $f['classes'] + $f['calls'] !== [] || !$f['strict'] && trim(strstr($f['code'], "\n") ?: '') !== '') {
        $add('strict', $rel, 1, 'no strict types');
    }
    foreach ($f['untyped'] as [$name, $line]) {
        $add('const-type', $rel, $line, "{$name} has no type");
    }
    foreach ($f['open'] as [$name, $line]) {
        $add('open-prop', $rel, $line, "{$name} can be written from anywhere");
    }
    if ($f['kit'] !== '') {
        $add('kit-copy', $rel, 1, "{$f['kit']} was edited here: change docs/kit/src/{$f['kit']}.php and run docs/kit/copy.php");
    }
    if ($f['lines'] > $rules['long']) {
        $add('long', $rel, 1, "over {$rules['long']} lines");
    }

    // ---- the plugin's own homes: a call, a name, a string, a static method or a pattern that lives in named files only
    foreach ($rules['homes'] as $rule => $h) {
        if (under($rel, $h['in'])) {
            continue;
        }
        if (isset($h['calls'])) {
            foreach (matches($f['code'], '/(?<![\w>:$])\\\\?(' . implode('|', array_map('preg_quote', $h['calls'])) . ')\s*\(/') as [$g, $line]) {
                $add($rule, $rel, $line, "{$sName} calls {$g[1]}");
            }
        }
        foreach ($h['names'] ?? [] as $n) {
            foreach (matches($f['code'], '/\b' . preg_quote($n, '/') . '\b/') as [, $line]) {
                $add($rule, $rel, $line, "{$sName} names {$n}");
            }
        }
        foreach ($f['strings'] as [$val, $line]) {
            if (in_array($val, $h['strings'] ?? [], true)) {
                $add($rule, $rel, $line, "{$sName} names '{$val}'");
            }
        }
        foreach ($f['calls'] as [$cname, $method, $line]) {
            $m = short(resolve($f, $cname)) . '::' . $method;
            if (in_array($m, $h['methods'] ?? [], true)) {
                $add($rule, $rel, $line, "{$sName} calls {$m}");
            }
        }
        foreach ($h['patterns'] ?? [] as $what => $re) {
            foreach (matches($f['code'], $re) as [, $line]) {
                $add($rule, $rel, $line, "{$sName} {$what}");
            }
        }
    }
    foreach ($rules['extra'] as $rule => $fn) {
        foreach ($fn($f, $sName) as [$line, $what]) {
            $add($rule, $rel, $line, $what);
        }
    }
}

// ---- kit-copy, the scripts
foreach (glob($root . '/src/kit/*.js') ?: [] as $file) {
    $src = (string) file_get_contents($file);
    if (preg_match('~@kit ([\w/]+) v\d+ ([0-9a-f]{8})\b~', $src, $m) && kitHash($src) !== $m[2]) {
        $add('kit-copy', substr($file, strlen($root) + 1), 1, "{$m[1]} was edited here: change docs/kit/src/{$m[1]}.js and run docs/kit/copy.php");
    }
}

// ---------------------------------------------------------------------------------------------------------------
// Report and compare.

usort($breaks, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);
$lines = array_map(static fn(array $b): string => "{$b[0]}\t{$b[1]}:{$b[2]}\t{$b[3]}", $breaks);
$key = static fn(string $l): string => preg_replace('/^([^\t]*)\t([^\t]*):\d+\t/', "$1\t$2\t", $l);

if (!$quiet) {
    echo implode("\n", $lines), "\n";
}
$perRule = [];
foreach ($breaks as $b) {
    $perRule[$b[0]] = ($perRule[$b[0]] ?? 0) + 1;
}
ksort($perRule);
echo "\n";
foreach ($perRule as $r => $c) {
    printf("%-13s %d\n", $r, $c);
}
$total = count($breaks);
printf("%-13s %d\n", 'total', $total);

$base = is_file($baseFile) ? array_values(array_filter(explode("\n", (string) file_get_contents($baseFile)), static fn($l) => $l !== '' && $l[0] !== '#')) : null;
if ($base === null) {
    echo "\nno baseline yet: run with --accept to write tools/structure/baseline.txt\n";
    if ($accept) {
        if (file_put_contents($baseFile, implode("\n", $lines) . ($lines === [] ? '' : "\n")) === false) {
            echo "could not write {$baseFile}\n";
            exit(1);
        }
        echo "baseline written: {$total}\n";
        exit(0);
    }
    exit(1);
}
foreach ($adopt as $rule) {
    if (preg_grep('/^' . preg_quote($rule, '/') . "\t/", $base)) {
        echo "\nrefused: the baseline already has {$rule} breaks, so a new one is fixed, not adopted\n";
        exit(1);
    }
    $base = [...$base, ...array_values(preg_grep('/^' . preg_quote($rule, '/') . "\t/", $lines))];
}
if ($adopt !== []) {
    sort($base);
    if (file_put_contents($baseFile, $base === [] ? '' : implode("\n", $base) . "\n") === false) {
        echo "\ncould not write {$baseFile}\n";
        exit(1);
    }
}
$count = [];
foreach ($base as $l) {
    $k = $key($l);
    $count[$k] = ($count[$k] ?? 0) + 1;
}
$new = [];
foreach ($lines as $l) {
    $k = $key($l);
    if (($count[$k] ?? 0) > 0) {
        $count[$k]--;
    } else {
        $new[] = $l;
    }
}
$baseTotal = count($base);
echo "\nbaseline      {$baseTotal}\n";
if ($new !== []) {
    echo "\nnot in the baseline (" . count($new) . "):\n";
    foreach ($new as $l) {
        echo "  {$l}\n";
    }
}
if ($accept) {
    if ($total > $baseTotal) {
        echo "\nrefused: the total rose from {$baseTotal} to {$total}\n";
        exit(1);
    }
    // a break that moved with its code keeps its rule: per rule, the new may not outnumber the vanished
    $gone = [];
    foreach ($count as $k => $left) {
        $r = strstr($k, "\t", true);
        $gone[$r] = ($gone[$r] ?? 0) + $left;
    }
    $fresh = [];
    foreach ($new as $l) {
        $r = strstr($l, "\t", true);
        $fresh[$r] = ($fresh[$r] ?? 0) + 1;
    }
    foreach ($fresh as $r => $n) {
        if ($n > ($gone[$r] ?? 0)) {
            echo "\nrefused: {$n} new {$r} break(s), and only " . ($gone[$r] ?? 0) . " {$r} break(s) went away. A new break is fixed, not accepted.\n";
            exit(1);
        }
    }
    if (file_put_contents($baseFile, implode("\n", $lines) . ($lines === [] ? '' : "\n")) === false) {
        echo "\ncould not write {$baseFile}\n";
        exit(1);
    }
    echo "\nbaseline written: {$total}\n";
    exit(0);
}
if ($total > $baseTotal) {
    echo "\nFAIL: the total rose from {$baseTotal} to {$total}\n";
    exit(1);
}
if ($new !== []) {
    echo "\nFAIL: " . count($new) . " break(s) not in the baseline\n";
    exit(1);
}
echo "\nOK: no new break, total {$total} (baseline {$baseTotal})\n";
exit(0);
