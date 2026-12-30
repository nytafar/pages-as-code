#!/usr/bin/env php
<?php
/**
 * The plugin's rules without WordPress and without a database, in milliseconds. (kit v2.9, docs/kit/)
 *
 *   php tools/pure.php          every file in tests/pure
 *   php tools/pure.php cost     only the files with "cost" in their name
 *
 * A file in tests/pure is a list of cases: it says `$is('what holds', $got, $want);` and may echo a heading. The plugin's
 * classes load as they are named (its namespace: tools/structure/rules.php). WordPress isn't here, so a rule that calls it
 * stops with "undefined function". When a rule only wants a word translated or a text cleaned, tests/pure/_wordpress.php
 * defines those few functions; files that begin with _ are read first and hold no cases.
 *
 * Ends with "all N passed", or exits 1. The commit hook runs it. Copied, not shared: keep every plugin's tools/pure.php
 * identical to docs/kit/pure.php.
 */
declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
define('ABSPATH', __DIR__);

$ns = (require __DIR__ . '/structure/rules.php')['ns'];
spl_autoload_register(static function (string $class) use ($ns): void {
    $file = dirname(__DIR__) . '/includes/' . strtr(substr($class, strlen($ns)), '\\', '/') . '.php';
    if (str_starts_with($class, $ns) && is_file($file)) {
        require $file;
    }
});

$n = $failed = 0;
$is = static function (string $name, mixed $got, mixed $want) use (&$n, &$failed): void {
    $n++;
    $ok = is_float($want) && is_float($got) ? abs($got - $want) < 1e-9 : $got === $want;
    $failed += $ok ? 0 : 1;
    echo $ok ? "  ok   {$name}\n" : "  FAIL {$name} -- got " . json_encode($got, JSON_UNESCAPED_UNICODE) . ', want ' . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
};
$cases = static function (string $file) use ($is): void { require $file; };

$files = glob(dirname(__DIR__) . '/tests/pure/*.php') ?: [];
foreach ($files as $file) {
    if (basename($file)[0] === '_') {
        require $file;
    }
}
foreach ($files as $file) {
    if (basename($file)[0] !== '_' && str_contains(basename($file), $argv[1] ?? '')) {
        $cases($file);
    }
}
echo $failed === 0 ? "all {$n} passed\n" : "{$failed} of {$n} failed\n";
exit($failed === 0 && ($n > 0 || $files === []) ? 0 : 1);
