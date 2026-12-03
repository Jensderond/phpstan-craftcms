<?php

/*
 * Regression suite for TwigNullCoalesceQueryRule.
 *
 * Usage: php tests/twig-null-coalesce/run.php [--vendor=<dir>] [name filter]
 *
 * --vendor (or the TWIG_TEST_VENDOR environment variable) is a project
 * directory with vendor/, a vendor/ directory or an autoload.php whose
 * autoloader loads this repository's src/; it defaults to this repository's
 * vendor/autoload.php. Set VERBOSE=1 to print each fix and its result.
 *
 * Runs every case in cases/ and every pair in pairs.php:
 *
 * - 'fix' cases apply the fixes literally as an agent would: one error per
 *   PHPStan run, and all errors of a run together where the messages allow it,
 *   until no errors are left. The original and the fixed templates are then
 *   rendered with each context, strict_variables off and on, and must give the
 *   same output; every query object must run at most once, and never when it
 *   did not run before.
 * - 'byhand' cases must get at least one "rewrite this one by hand" message;
 *   'none' cases no message at all.
 * - Pairs compare a hand-written rewrite with the original the same way.
 *
 * Case keys: tpl, expect ('fix', 'byhand' or 'none'), contexts (factories of
 * render contexts, so each render counts fresh query objects), templates
 * (other templates, for include/extends), contains/lacks (text the messages
 * must or must not have), fixed (the expected template after one-by-one
 * fixing), twig (minimum Twig version), batchAll (also batch fixes whose
 * message says to run PHPStan again), maxRuns and why (a query object may run
 * up to maxRuns times after the fix, as it is used at that many ?? sites; never
 * more than before).
 */

use Jensderond\PhpstanCraftcms\Rule\TwigNullCoalesceQueryRule;

$filter = null;
$vendor = getenv('TWIG_TEST_VENDOR') ?: dirname(__DIR__, 2).'/vendor/autoload.php';

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--vendor=')) {
        $vendor = substr($arg, 9);
    } else {
        $filter = $arg;
    }
}

foreach ([$vendor, $vendor.'/autoload.php', $vendor.'/vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

if (! class_exists(TwigNullCoalesceQueryRule::class) || ! class_exists(Twig\Environment::class)) {
    fwrite(STDERR, "No autoloader with this package and twig/twig at $vendor; run composer install or pass --vendor=<dir>.\n");
    exit(2);
}

require __DIR__.'/stubs.php';

$cases = [];
foreach (glob(__DIR__.'/cases/*.php') as $file) {
    $cases += require $file;
}
$pairs = require __DIR__.'/pairs.php';

$rule = new TwigNullCoalesceQueryRule([]);
$tmp = sys_get_temp_dir().'/twig-regress-'.getmypid().'.twig';
$failures = 0;
$count = 0;
$skipped = 0;

/** @return list<array{int, string, string}> The line, message and identifier of each error */
function messages(TwigNullCoalesceQueryRule $rule, string $tmp, string $tpl): array
{
    file_put_contents($tmp, $tpl);
    $out = [];
    foreach ($rule->scanTwigFile($tmp) as $error) {
        $out[] = [$error->getLine(), $error->getMessage(), $error->getIdentifier()];
    }

    return $out;
}

function fixPart(string $message): string
{
    $message = preg_replace('/ Instructions: https:\S+$/', '', $message);

    return substr($message, strpos($message, ' Fix: ') + 6);
}

/** Regex for code quoted in a message; whitespace may have been collapsed. */
function codePattern(string $code): string
{
    return implode('\s+', array_map(fn ($p) => preg_quote($p, '/'), explode(' ', $code)));
}

/** Applies a fix literally; returns the new template or an error string prefixed with "!". */
function apply(string $tpl, int $line, string $fix): string
{
    $occurrence = '(?: \(occurrence (\d+) of \d+ of that text on line (\d+), counting from the left\))?';
    if (preg_match('/^replace "(.*?)"'.$occurrence.' with "(.*?)", and add "(.*?)" right before the "(.*?)" (.*?)\.(?: |$)/', $fix, $m)) {
        [, $a, $nth, $nthLine, $b, $insert, $tag, $desc] = $m;
    } elseif (preg_match('/^replace "(.*?)"'.$occurrence.' with "(.*?)"\.(?: |$)/', $fix, $m)) {
        [, $a, $nth, $nthLine, $b] = $m;
        $insert = null;
    } else {
        return '!unparsable fix: '.$fix;
    }

    // Offset where line $l starts, or the template length past the last line
    $lineStart = function (int $l) use ($tpl): int {
        $o = 0;
        for ($k = 1; $k < $l; $k++) {
            $p = strpos($tpl, "\n", $o);
            if ($p === false) {
                return strlen($tpl);
            }
            $o = $p + 1;
        }

        return $o;
    };
    preg_match_all('/'.codePattern($a).'/', $tpl, $all, PREG_OFFSET_CAPTURE);
    $best = null;
    if ($nth !== '') {
        // The nth occurrence that starts on the given line
        $from = $lineStart((int) $nthLine);
        $to = $lineStart((int) $nthLine + 1);
        $k = 0;
        foreach ($all[0] as [$text, $offset]) {
            if ($offset >= $from && $offset < max($to, $from + 1) && ++$k === (int) $nth) {
                $best = [$text, $offset];
            }
        }
    } else {
        // The occurrence that starts closest before the end of the reported line
        $end = $lineStart($line + 1);
        foreach ($all[0] as [$text, $offset]) {
            if ($offset < $end) {
                $best = [$text, $offset];
            }
        }
    }
    if ($best === null) {
        return '!text to replace not found: '.$a;
    }
    [$text, $offset] = $best;
    $tpl = substr_replace($tpl, $b, $offset, strlen($text));

    if ($insert !== null) {
        $before = substr($tpl, 0, $offset);
        $pos = null;
        if (str_contains($desc, 'that the "{% elseif %}"')) {
            // The {% if %} that the {% elseif %} belongs to: walk back over nested ifs.
            preg_match_all('/\{%[-~]?\s*(if|elseif|endif)\b/', $before, $tags, PREG_OFFSET_CAPTURE);
            $depth = 0;
            for ($k = count($tags[0]) - 1; $k >= 0; $k--) {
                $kind = $tags[1][$k][0];
                if ($kind === 'endif') {
                    $depth++;
                } elseif ($kind === 'if' && $depth-- === 0) {
                    $pos = $tags[0][$k][1];
                    break;
                }
            }
        } elseif (str_starts_with($desc, 'tag that contains it')) {
            // The tag that contains the replaced code: the last opening of that kind before it
            $regex = $tag === '{{ … }}' ? '/\{\{/' : '/\{%[-~]?\s*'.preg_quote(trim($tag, '{%} '), '/').'\b/';
            preg_match_all($regex, $before, $tags, PREG_OFFSET_CAPTURE);
            $pos = $tags[0] === [] ? null : end($tags[0])[1];
            preg_match('/line (\d+)/', $desc, $lm);
            if ($pos !== null && substr_count(substr($tpl, 0, $pos), "\n") + 1 !== (int) $lm[1]) {
                return '!insertion tag is not on the line the message says: '.$desc;
            }
        }
        if ($pos === null) {
            return '!insertion point not found: '.$tag.' '.$desc;
        }
        $tpl = substr_replace($tpl, $insert, $pos, 0);
    }

    return $tpl;
}

/** Applies the errors of each run until none are left: the first one per run, or all that may go together. */
function fixAll(TwigNullCoalesceQueryRule $rule, string $tmp, string $tpl, array $errors, bool $batch, array &$problems, bool $all = false): string
{
    for ($round = 0; $errors !== [] && $round < 8; $round++) {
        $pick = [$errors[0]];
        if ($batch) {
            $independent = array_values(array_filter($errors, fn ($e) => ($all || ! str_contains($e[1], 'run PHPStan again')) && ! str_contains(fixPart($e[1]), 'by hand')));
            if ($independent !== []) {
                $pick = $independent;
            }
        }
        // Bottom-up, so earlier positions stay put
        $pick = array_reverse($pick);
        foreach ($pick as [$line, $message]) {
            $fix = fixPart($message);
            if (str_starts_with($fix, 'rewrite this one by hand')) {
                $problems[] = 'got "by hand": '.$fix;

                return $tpl;
            }
            $next = apply($tpl, $line, $fix);
            if (str_starts_with($next, '!')) {
                $problems[] = ($batch ? 'batch: ' : '').substr($next, 1);

                return $tpl;
            }
            $tpl = $next;
        }
        $errors = messages($rule, $tmp, $tpl);
    }
    if ($errors !== [] && $problems === []) {
        $problems[] = ($batch ? 'batch: ' : '').'errors left after fixing: '.$errors[0][1];
    }

    return $tpl;
}

/**
 * Renders template 't' with a fresh context from $context.
 *
 * @return array{string, list<int>} The output, and how often each query object of the context ran
 */
function render(array $templates, Closure $context, bool $strict): array
{
    // Before building the context: its query objects register themselves.
    Q::$registry = [];
    $variables = $context();
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader($templates), ['strict_variables' => $strict, 'autoescape' => false, 'cache' => false]);
    $twig->addFunction(new Twig\TwigFunction('foo', fn ($x = null) => $x));
    // PHP warnings, such as "Array to string conversion", are part of the output.
    $warnings = '';
    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings .= ' [PHP warning: '.$message.']';

        return true;
    }, E_WARNING | E_NOTICE);
    try {
        $out = $twig->render('t', $variables).$warnings;
    } catch (Throwable $e) {
        $out = 'EXC: '.get_class($e).': '.$e->getMessage();
    } finally {
        restore_error_handler();
    }

    return [$out, array_map(fn (Q $q) => $q->n, Q::$registry)];
}

/**
 * Compares rendering $original and $rewrite with each context.
 *
 * @return list<string> Problems found
 */
function compare(array $templates, string $original, string $rewrite, array $contexts, int $maxRuns, string $label = ''): array
{
    $problems = [];
    foreach ($contexts as $k => $context) {
        foreach ([false, true] as $strict) {
            [$before, $nBefore] = render(['t' => $original] + $templates, $context, $strict);
            [$after, $nAfter] = render(['t' => $rewrite] + $templates, $context, $strict);
            $where = sprintf('%scontext %d strict=%d', $label, $k, $strict);
            $threw = str_starts_with($before, 'EXC: ');
            if ($threw !== str_starts_with($after, 'EXC: ') || (! $threw && $before !== $after)) {
                $problems[] = sprintf('%s: output %s became %s', $where, json_encode($before), json_encode($after));
            }
            foreach ($nAfter as $i => $n) {
                $was = $nBefore[$i] ?? 0;
                if ($n > $maxRuns || $n > $was) {
                    $problems[] = sprintf('%s: query #%d ran %d times, before %d', $where, $i, $n, $was);
                }
            }
        }
    }

    return $problems;
}

// The query counts must be live: a query on the left of ?? runs more than once.
[, $runs] = render(['t' => "{{ a.one().url ?? 'd' }}"], fn () => ['a' => q(e(['url' => 'U']))], false);
if ($runs !== [3] && $runs !== [2]) {
    fwrite(STDERR, 'Query counting does not work: '.json_encode($runs)."\n");
    exit(2);
}

foreach ($cases as $name => $case) {
    if ($filter !== null && ! str_contains($name, $filter)) {
        continue;
    }
    if (isset($case['twig']) && version_compare(Twig\Environment::VERSION, $case['twig'], '<')) {
        printf("skip %s (needs Twig %s)\n", $name, $case['twig']);
        $skipped++;

        continue;
    }
    $count++;
    $problems = [];
    $tpl = $case['tpl'];
    $expect = $case['expect'];
    $errors = messages($rule, $tmp, $tpl);
    $first = $errors[0][1] ?? '';

    foreach ($errors as [, $m]) {
        if (str_contains($m, "\n")) {
            $problems[] = 'message has a line break';
        }
        if (str_contains($m, 'twice')) {
            $problems[] = 'message says "twice"';
        }
        if (! mb_check_encoding($m, 'UTF-8')) {
            $problems[] = 'message is not valid UTF-8';
        }
    }
    foreach ($case['contains'] ?? [] as $needle) {
        if (! str_contains(implode("\n", array_column($errors, 1)), $needle)) {
            $problems[] = 'messages lack: '.$needle;
        }
    }
    if (isset($case['identifiers']) && array_values(array_unique(array_column($errors, 2))) !== $case['identifiers']) {
        $problems[] = 'identifiers: '.implode(', ', array_unique(array_column($errors, 2)));
    }
    foreach ($case['lacks'] ?? [] as $needle) {
        if (str_contains(implode("\n", array_column($errors, 1)), $needle)) {
            $problems[] = 'messages contain: '.$needle;
        }
    }

    if ($expect === 'none') {
        if ($errors !== []) {
            $problems[] = 'expected no error, got: '.$first;
        }
    } elseif ($expect === 'byhand') {
        if ($errors === [] || ! preg_grep('/ Fix: rewrite this one by hand/', array_column($errors, 1))) {
            $problems[] = 'expected a "by hand" error, got: '.($first ?: 'none');
        }
    } elseif ($expect === 'fix') {
        if ($errors === []) {
            $problems[] = 'expected an error, got none';
        }
        $fixed = fixAll($rule, $tmp, $tpl, $errors, false, $problems);
        $batched = $problems === [] ? fixAll($rule, $tmp, $tpl, $errors, true, $problems, $case['batchAll'] ?? false) : $fixed;
        if (isset($case['fixed']) && $fixed !== $case['fixed']) {
            $problems[] = "fixed template differs:\n      got:  ".$fixed."\n      want: ".$case['fixed'];
        }
        if ($problems === []) {
            foreach (array_unique([$fixed, $batched]) as $v => $version) {
                array_push($problems, ...compare($case['templates'] ?? [], $tpl, $version, $case['contexts'], $case['maxRuns'] ?? 1, $v ? 'batch: ' : ''));
            }
        }
        $case['result'] = $fixed.($batched !== $fixed ? "\n     => batch: ".$batched : '');
    } else {
        $problems[] = 'unknown expectation: '.$expect;
    }

    if ($problems === []) {
        printf("ok   %s\n", $name);
    } else {
        $failures++;
        printf("FAIL %s\n  template: %s\n  - %s\n", $name, str_replace("\n", "\n            ", $tpl), implode("\n  - ", $problems));
    }
    if (getenv('VERBOSE')) {
        foreach ($errors as [$l, $m]) {
            echo "     $l: ", fixPart($m), "\n";
        }
        if (isset($case['result'])) {
            echo '     => ', str_replace("\n", "\n        ", $case['result']), "\n";
        }
    }
}

// Pairs checked directly: a hand-written rewrite against the original.
foreach ($pairs as $name => [$original, $rewrite, $contexts]) {
    if ($filter !== null && ! str_contains($name, $filter)) {
        continue;
    }
    $count++;
    $problems = compare([], $original, $rewrite, $contexts, 1);
    if ($problems === []) {
        printf("ok   %s\n", $name);
    } else {
        $failures++;
        printf("FAIL %s\n  - %s\n", $name, implode("\n  - ", $problems));
    }
}

@unlink($tmp);
printf("\nTwig %s: %d checks, %d failed, %d skipped\n", Twig\Environment::VERSION, $count, $failures, $skipped);
exit($failures === 0 ? 0 : 1);
