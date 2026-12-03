<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Helper;

use RuntimeException;
use Twig\Token;

/**
 * Writes the fix for an element query on the left of Twig's `??`: a rewrite
 * that, applied literally, runs the query once, only when it ran before, and
 * renders the same output, also with strict_variables. Says that the code must
 * be rewritten by hand when no such rewrite can be given.
 */
final class TwigNullCoalesceFix
{
    /**
     * Names that a new variable must not take: Craft's and Twig's global and
     * route variables, which includes and parent templates read even when this
     * template does not, and words with a meaning of their own.
     */
    private const RESERVED_NAMES = [
        'entry', 'category', 'tag', 'asset', 'product', 'variant', 'user', 'element', 'object', 'block',
        'craft', 'currentSite', 'currentUser', 'primarySite', 'devMode', 'loginUrl', 'logoutUrl',
        'setPasswordUrl', 'now', 'siteName', 'siteUrl', 'systemName', 'view', 'seomatic', 'sprig',
        'loop', '_self', '_context', '_charset', '_key', '_parent', '_seq',
        'true', 'false', 'null', 'none', 'and', 'or', 'not', 'in', 'is', 'matches', 'with', 'only', 'as',
    ];

    /**
     * Tags that a `{% set %}` cannot go right before.
     */
    private const NO_SET_BEFORE = ['macro', 'block', 'extends', 'use', 'import', 'from', 'deprecated', 'types', 'guard'];

    /**
     * Whether code quoted for the current error spans several lines.
     */
    private bool $collapsed = false;

    /**
     * @var array<string, true>|null
     */
    private ?array $usedNames = null;

    public function __construct(
        private readonly TwigTokens $tokens,
    ) {}

    /**
     * For a `??` at $operator with an element query on its left: the query as
     * written, and the fix.
     *
     * @return array{string, string}|null
     */
    public function describe(int $operator): ?array
    {
        $t = $this->tokens;
        $start = $t->leftOperandStart($operator);

        if (! $t->containsQuery($start, $operator)) {
            return null;
        }

        $this->collapsed = false;
        $end = $t->rightOperandEnd($operator + 1);
        $label = $t->oneLine($start, $operator) ?? $t->rebuild($start, $operator);

        try {
            $fix = $this->fix($start, $operator, $end).$this->chainNote($operator, $end);
        } catch (RuntimeException $byHand) {
            $fix = $byHand->getMessage();
        }

        if ($this->quotedSeveralLines()) {
            $fix .= ' The quoted code spans several lines in the template; it is shown here on one line, with each line break and its indentation as a single space.';
        }

        return [$label, $fix];
    }

    private function fix(int $start, int $operator, int $end): string
    {
        $t = $this->tokens;
        $parts = $t->chain($start, $operator);

        // Split after the last part that runs a query, such as `.one()` in
        // `entry.image.one().url`: what follows runs no query and stays on the
        // left of ??. Earlier one()/nth() calls can return null, and the ??
        // also guards against that, so they get a variable of their own.
        $splits = [];
        $queryEnd = $operator;
        $method = null;

        if ($parts !== null) {
            $last = null;

            foreach ($parts as $k => [$from, $to]) {
                if ($t->containsQuery($from, $to)) {
                    $last = $k;
                }
            }

            if ($last !== null) {
                $queryEnd = $parts[$last][1];

                foreach (array_slice($parts, 0, $last) as [$from]) {
                    if ($t->isQueryCall($from) && $t->is($from + 1, Token::NAME_TYPE, ['one', 'nth'])) {
                        $splits[] = $this->partEnd($parts, $from);
                    }
                }

                if ($queryEnd === $operator && $t->isQueryCall($parts[$last][0])) {
                    $method = (string) $t->at($parts[$last][0] + 1)->getValue();
                }
            }
        }

        $splits[] = $queryEnd;
        $redundant = $method !== null && $this->isEmptyResult($method, $operator + 1, $end);
        $setVariable = $this->setVariable($start, $end);

        if ($redundant && count($splits) === 1) {
            return $this->dropFallback($start, $operator, $end, $method, $setVariable);
        }

        if ($setVariable !== null && count($splits) === 1 && $queryEnd === $operator) {
            return $this->splitSet($start, $operator, $end, $setVariable);
        }

        return $this->hoist($start, $operator, $end, $splits, $redundant);
    }

    /**
     * `x.one() ?? null`: one() already returns null.
     */
    private function dropFallback(int $start, int $operator, int $end, string $method, ?string $setVariable): string
    {
        $left = $this->quote($start, $operator);
        $right = $this->quote($operator + 1, $end);
        $root = $this->rootVariable($start);

        if ($setVariable !== null) {
            $original = $this->quote($start - 4, $end + 1);
            $replacement = sprintf('%s set %s = %s %s', $this->quote($start - 4, $start - 3), $setVariable, $left, $this->quote($end, $end + 1));
        } else {
            $original = $this->quote($start, $end);
            $replacement = $left;
        }

        return sprintf(
            'replace "%s" with "%s"; %s() already returns %s.%s',
            $original,
            $replacement,
            $method,
            in_array($method, ['one', 'nth'], true) ? 'null when nothing matches' : 'an empty array',
            $root === null ? '' : sprintf(
                ' If "%1$s" can be null or undefined here, the ?? also guards that: then use "(%1$s ?? null) ? %2$s : %3$s" in place of "%2$s".',
                $root, $left, $right,
            ),
        );
    }

    /**
     * `{% set x = query ?? fallback %}`: set the query first, then the fallback.
     */
    private function splitSet(int $start, int $operator, int $end, string $setVariable): string
    {
        $t = $this->tokens;
        $left = $this->quote($start, $operator);
        $right = $this->quote($operator + 1, $end);
        $open = $this->quote($start - 4, $start - 3);
        $close = $this->quote($end, $end + 1);
        $root = $this->rootVariable($start);

        // `{% set entry = entry.parent.one() ?? entry %}`: the right side reads the
        // old value, so the query result needs a name of its own.
        $readsOld = in_array($setVariable, $t->variables($operator + 1, $end), true);
        $target = $readsOld ? $this->newName($this->variableName($start, $operator)) : $setVariable;

        return sprintf(
            'replace "%s" with "%s set %s = %s %s%s set %s = %s ?? %s %s".%s%s',
            $this->quote($start - 4, $end + 1),
            $open, $target, $left, $close,
            $open, $setVariable, $target, $right, $close,
            $readsOld ? sprintf(' The query result gets a name of its own because the right side of ?? reads the old "%s".', $setVariable) : '',
            $root === null ? '' : sprintf(
                ' If "%1$s" can be null or undefined here, set "%2$s = (%1$s ?? null) ? %3$s : null" in the first tag instead.',
                $root, $target, $left,
            ),
        );
    }

    /**
     * Set the query result in a `{% set %}` before the tag and use that variable with ??.
     *
     * @param  list<int>  $splits  Where each variable's part of the left side ends
     */
    private function hoist(int $start, int $operator, int $end, array $splits, bool $redundant): string
    {
        $t = $this->tokens;
        $tagStart = $t->tagStart($start);
        [$where, $conditions, $open] = $this->insertion($tagStart);
        $guard = $this->joinConditions([...$conditions, ...$this->conditions($start, $tagStart)]);
        $right = $this->quote($operator + 1, $end);
        $names = [];
        $sets = '';

        // With `?? null` after the last one(), that one stays inline.
        $count = $redundant ? count($splits) - 1 : count($splits);

        for ($k = 0; $k < $count; $k++) {
            $names[] = $this->newName($this->variableName($start, $splits[$k]), $names);

            if ($k === 0) {
                $query = $this->quote($start, $splits[0]);
                $value = $guard === null ? $query : sprintf('%s ? %s : null', $guard, $query);
            } else {
                $value = sprintf('%1$s ? %1$s%2$s : null', $names[$k - 1], $this->quote($splits[$k - 1], $splits[$k]));
            }

            $sets .= sprintf('%s set %s = %s %%}', $open, $names[$k], $value);
        }

        $replacement = $redundant
            ? sprintf('%1$s ? %1$s%2$s : %3$s', $names[$count - 1], $this->quote($splits[$count - 1], $operator), $right)
            : sprintf('%s%s ?? %s', $names[$count - 1], $this->quote($splits[$count - 1], $operator), $right);
        $root = $guard === null ? $this->rootVariable($start) : null;

        return sprintf(
            'add "%s" %s, and replace "%s" with "%s".%s%s%s',
            $sets,
            $where,
            $this->quote($start, $end),
            $replacement,
            count($splits) > 1 ? sprintf(' The ?? also covers %s returning null, so keep that check.', $this->quote($start, $splits[0])) : '',
            $guard === null ? '' : sprintf(' The "%s ?" guard keeps the query from running when it did not before.', $guard),
            $root === null ? '' : sprintf(
                ' If "%1$s" can be null or undefined there, set "%2$s = (%1$s ?? null) ? %3$s : null" instead.',
                $root, $names[0], $this->quote($start, $splits[0]),
            ),
        );
    }

    /**
     * Where the `{% set %}` goes: right before the tag the expression is in.
     * Returns the place, the conditions that must hold there for the
     * expression to run, and the `{%` to open the `{% set %}` with, which keeps
     * the tag's whitespace control.
     *
     * @return array{string, list<array{string, bool}>, string}
     */
    private function insertion(int $tagStart): array
    {
        $t = $this->tokens;
        $name = $t->tagName($tagStart);
        $open = '{%'.substr($this->quote($tagStart, $tagStart + 1), 2);
        $line = $t->at($tagStart)->getLine();

        if ($name === null) {
            return [sprintf('right before the "{{ … }}" that starts on line %d', $line), [], $open];
        }

        if ($name === 'elseif') {
            return $this->beforeIf($tagStart);
        }

        if ($name === 'case') {
            throw $this->byHand('it is in a "{% case %}" of a "{% switch %}". A {% set %} before the {% switch %} would also run the query when an earlier case matches. Set the query result before the {% switch %} only under the condition that reaches this case, or turn the {% switch %} into {% if %}/{% elseif %} and run PHPStan again for a fix there.');
        }

        if (in_array($name, self::NO_SET_BEFORE, true)) {
            throw $this->byHand(sprintf('a {%% set %%} cannot go right before the "{%% %s %%}" tag it is in.', $name));
        }

        return [sprintf('right before the "{%% %s %%}" tag that starts on line %d', $name, $line), [], $open];
    }

    /**
     * For `{% elseif %}`: before its `{% if %}`, only when no earlier branch matches.
     *
     * @return array{string, list<array{string, bool}>, string}
     */
    private function beforeIf(int $elseif): array
    {
        $t = $this->tokens;
        $conditions = [];
        $depth = 0;

        for ($i = $elseif - 1; $i >= 0; $i--) {
            $tag = $t->is($i, Token::BLOCK_START_TYPE) ? $t->tagName($i) : null;

            if ($tag === 'endif') {
                $depth++;
            } elseif ($tag === 'if' && $depth > 0) {
                $depth--;
            } elseif (($tag === 'if' || $tag === 'elseif') && $depth === 0) {
                $condition = $this->quote($i + 2, $t->tagEnd($i));

                if ($t->containsQuery($i + 2, $t->tagEnd($i))) {
                    throw $this->byHand(sprintf('it only runs when the earlier condition "%s" is false, and that condition runs a query itself, so a {%% set %%} before the {%% if %%} guarded by it would run that query again.', $condition));
                }

                $conditions[] = [$this->negate($condition), false];

                if ($tag === 'if') {
                    return [
                        sprintf('right before the "{%% if %%}" on line %d that the "{%% elseif %%}" on line %d belongs to', $t->at($i)->getLine(), $t->at($elseif)->getLine()),
                        array_reverse($conditions),
                        '{%'.substr($this->quote($i, $i + 1), 2),
                    ];
                }
            }
        }

        throw $this->byHand('the rule cannot find the "{% if %}" that this "{% elseif %}" belongs to.');
    }

    /**
     * The conditions under which the expression at $from runs within its tag,
     * outermost first: `cond` for the `?` branch and the right of `and`,
     * `not cond` for the `:` branch and the right of `or` and `?:`, and
     * `(a ?? null) is null` for the right of `a ??`.
     *
     * @return list<array{string, bool}> Each condition, and whether it needs
     *                                   parentheses when joined with `and`
     */
    private function conditions(int $from, int $tagStart): array
    {
        $t = $this->tokens;
        $floor = $this->floor($tagStart, $from);
        $conditions = [];

        for ($i = $from - 1; $i >= $floor; $i--) {
            if ($t->isCloser($i)) {
                $i = $t->groupStart($i) ?? throw $this->unclear();

                continue;
            }

            // Leaving the group the expression is in
            if ($t->isOpener($i)) {
                continue;
            }

            if ($t->is($i, Token::ARROW_TYPE)) {
                throw $this->byHand('it is inside an arrow function (=>), and a {% set %} cannot go inside one. Rewrite the expression without the arrow function, for example as a {% for %} loop that sets the query result to a variable once per item and uses that variable with ??.');
            }

            // Another argument or hash entry: on to the enclosing group.
            if ($t->is($i, Token::PUNCTUATION_TYPE, ',') || $t->isHashColon($i)) {
                $opener = $t->enclosingOpener($i);

                if ($opener === null || $opener < $floor) {
                    break;
                }

                $i = $opener;

                continue;
            }

            if ($t->is($i, Token::PUNCTUATION_TYPE, ':')) {
                $i = $this->addCondition($conditions, $this->matchingQuestionMark($i, $floor), 'ternary', true, $floor);
            } elseif ($t->is($i, Token::PUNCTUATION_TYPE, '?')) {
                $i = $this->addCondition($conditions, $i, 'ternary', false, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, '?:')) {
                $i = $this->addCondition($conditions, $i, 'ternary', true, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, 'and')) {
                $i = $this->addCondition($conditions, $i, 'and', false, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, 'or')) {
                $i = $this->addCondition($conditions, $i, 'or', true, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, '??') && $t->rightOperandEnd($i + 1) > $from) {
                // On the right of `a ?? b ??`: runs only when those are null.
                $chainStart = $t->leftOperandStart($i);

                while ($t->is($chainStart - 1, Token::OPERATOR_TYPE, '??')) {
                    $chainStart = $t->leftOperandStart($chainStart - 1);
                }

                $chain = $this->quote($chainStart, $i);

                if ($t->containsQuery($chainStart, $i)) {
                    throw new RuntimeException(sprintf('fix the error for "%s ??" on this line first, then run PHPStan again: this expression is on its right and only runs when that query finds nothing, and the rewritten line gets a fix of its own.', $chain));
                }

                $conditions[] = [sprintf('(%s ?? null) is null', $chain), false];
                $i = $chainStart;
            }
        }

        return array_reverse($conditions);
    }

    /**
     * Adds the condition that ends at $at and returns where it starts.
     *
     * @param  list<array{string, bool}>  $conditions
     */
    private function addCondition(array &$conditions, int $at, string $level, bool $negate, int $floor): int
    {
        $t = $this->tokens;
        $start = $this->conditionStart($at, $level, $floor);
        $condition = $this->quote($start, $at);

        if ($t->containsQuery($start, $at)) {
            throw $this->byHand(sprintf('it only runs when "%s" is %s, and that condition runs a query itself, so a {%% set %%} guarded by it would run that query again.', $condition, $negate ? 'false' : 'true'));
        }

        $hasOr = false;

        for ($i = $start; $i < $at; $i++) {
            if ($t->isOpener($i)) {
                $i = ($t->groupEnd($i) ?? $at) - 1;
            } elseif ($t->is($i, Token::OPERATOR_TYPE, 'or')) {
                $hasOr = true;
            }
        }

        $conditions[] = $negate ? [$this->negate($condition), false] : [$condition, $hasOr];

        return $start;
    }

    /**
     * Where the left operand of the `?`, `?:`, `and` or `or` at $at starts.
     */
    private function conditionStart(int $at, string $level, int $floor): int
    {
        $t = $this->tokens;

        for ($i = $at - 1; $i >= $floor; $i--) {
            if ($t->isCloser($i)) {
                $i = $t->groupStart($i) ?? throw $this->unclear();
            } elseif (
                $t->isOpener($i)
                || $t->is($i, Token::PUNCTUATION_TYPE, [',', '?', ':'])
                || $t->is($i, Token::ARROW_TYPE)
                || $t->is($i, Token::OPERATOR_TYPE, ['?:', '='])
                || ($level === 'and' && $t->is($i, Token::OPERATOR_TYPE, 'or'))
            ) {
                return $i + 1;
            }
        }

        return $floor;
    }

    /**
     * The `?` that the ternary `:` at $colon belongs to.
     */
    private function matchingQuestionMark(int $colon, int $floor): int
    {
        $t = $this->tokens;
        $nested = 0;

        for ($i = $colon - 1; $i >= $floor; $i--) {
            if ($t->isCloser($i)) {
                $i = $t->groupStart($i) ?? throw $this->unclear();
            } elseif ($t->isOpener($i) || $t->is($i, Token::PUNCTUATION_TYPE, ',') || $t->is($i, Token::ARROW_TYPE) || $t->isHashColon($i)) {
                break;
            } elseif ($t->is($i, Token::PUNCTUATION_TYPE, ':')) {
                $nested++;
            } elseif ($t->is($i, Token::PUNCTUATION_TYPE, '?') && $nested-- === 0) {
                return $i;
            }
        }

        throw $this->unclear();
    }

    /**
     * The first token of the expression in the tag that $position is in: after
     * the tag name, `set x =`, `for x in` or `include … with`.
     */
    private function floor(int $tagStart, int $position): int
    {
        $t = $this->tokens;
        $name = $t->tagName($tagStart);

        if ($name === null) {
            return $tagStart + 1;
        }

        $floor = $tagStart + 2;

        for ($i = $floor; $i < $position; $i++) {
            if ($t->isOpener($i)) {
                $i = ($t->groupEnd($i) ?? $position) - 1;
            } elseif (
                $t->is($i, Token::OPERATOR_TYPE, '=')
                || (in_array($name, ['for', 'nav'], true) && $t->is($i, Token::OPERATOR_TYPE, 'in'))
                || (in_array($name, ['include', 'embed'], true) && $t->is($i, Token::NAME_TYPE, 'with') && $t->isVariable($i))
            ) {
                $floor = $i + 1;
            }
        }

        return $floor;
    }

    /**
     * @param  list<array{string, bool}>  $conditions
     */
    private function joinConditions(array $conditions): ?string
    {
        if ($conditions === []) {
            return null;
        }

        if (count($conditions) === 1) {
            return $conditions[0][0];
        }

        return implode(' and ', array_map(
            fn (array $condition): string => $condition[1] ? '('.$condition[0].')' : $condition[0],
            $conditions,
        ));
    }

    private function negate(string $condition): string
    {
        return preg_match('/^[\w.]+$/', $condition) === 1 ? 'not '.$condition : sprintf('not (%s)', $condition);
    }

    /**
     * For `a.one() ?? b.one() ?? c`: the later `??` has an error of its own.
     */
    private function chainNote(int $operator, int $end): string
    {
        $t = $this->tokens;

        for ($i = $operator + 1; $i < $end; $i++) {
            if ($t->is($i, Token::OPERATOR_TYPE, '??') && $t->containsQuery($operator + 1, $i)) {
                return ' The query on the right of ?? is reported separately: apply this fix first, then run PHPStan again and fix that one in the rewritten line.';
            }
        }

        return '';
    }

    /**
     * Whether the right side of `??` is `null` after one()/nth(), or `[]` after all().
     */
    private function isEmptyResult(string $method, int $from, int $to): bool
    {
        $t = $this->tokens;

        return match ($method) {
            'one', 'nth' => $to - $from === 1 && $t->is($from, Token::NAME_TYPE, ['null', 'none']),
            'all', 'ids', 'column' => $to - $from === 2 && $t->is($from, Token::PUNCTUATION_TYPE, '[') && $t->is($from + 1, Token::PUNCTUATION_TYPE, ']'),
            default => false,
        };
    }

    /**
     * The variable name when the whole `??` expression is the value of `{% set name = … %}`.
     */
    private function setVariable(int $start, int $end): ?string
    {
        $t = $this->tokens;

        if (
            $t->is($start - 1, Token::OPERATOR_TYPE, '=')
            && $t->is($start - 2, Token::NAME_TYPE)
            && $t->is($start - 3, Token::NAME_TYPE, 'set')
            && $t->is($start - 4, Token::BLOCK_START_TYPE)
            && $t->is($end, Token::BLOCK_END_TYPE)
        ) {
            return (string) $t->at($start - 2)->getValue();
        }

        return null;
    }

    /**
     * The variable the expression starts from, such as `block` in
     * `block.image.one()`, when it is one that can be null: not `craft`, and
     * not a function call.
     */
    private function rootVariable(int $start): ?string
    {
        $t = $this->tokens;

        if (! $t->is($start, Token::NAME_TYPE) || $t->is($start, Token::NAME_TYPE, ['craft', '_context', '_self']) || $t->is($start + 1, Token::PUNCTUATION_TYPE, '(')) {
            return null;
        }

        return (string) $t->at($start)->getValue();
    }

    /**
     * A variable name for the result of the left side up to $end: the last field
     * in the chain, such as `image` for `block.image.eagerly().one()`.
     */
    private function variableName(int $start, int $end): string
    {
        $t = $this->tokens;
        $parts = $t->chain($start, $end);

        // A group or function call, such as `(entry.things.all()|first)`, has no field to name it after.
        if ($parts === null || ! $t->isVariable($start)) {
            return 'result';
        }

        $craft = $t->is($start, Token::NAME_TYPE, 'craft');
        $previous = $craft ? null : (string) $t->at($start)->getValue();
        $name = null;

        foreach (array_slice($parts, 1) as $k => [$from, $to]) {
            if (! $t->is($from, Token::PUNCTUATION_TYPE, '.') || $to !== $from + 2 || $t->isQueryCall($from) || ! $t->is($from + 1, Token::NAME_TYPE)) {
                continue;
            }

            $field = (string) $t->at($from + 1)->getValue();

            // `craft.entries` is a service, not a field.
            if ($craft && $k === 0) {
                continue;
            }

            if ($name !== null) {
                $previous = $name;
            }

            $name = $field;
        }

        if ($name === null) {
            return 'result';
        }

        // `block.entry.one()` gets `blockEntry`, not the page's `entry`.
        if (in_array($name, self::RESERVED_NAMES, true) && $previous !== null) {
            return $previous.ucfirst($name);
        }

        return $name;
    }

    /**
     * The name, or the name with a number added, that no variable in the
     * template uses yet and that is not reserved.
     *
     * @param  list<string>  $taken  Names already picked for the same fix
     */
    private function newName(string $name, array $taken = []): string
    {
        $this->usedNames ??= array_fill_keys([
            ...$this->tokens->variables(0, count($this->tokens->tokens)),
            ...self::RESERVED_NAMES,
        ], true);

        $candidate = $name;

        for ($n = 2; isset($this->usedNames[$candidate]) || in_array($candidate, $taken, true); $n++) {
            $candidate = $name.$n;
        }

        return $candidate;
    }

    /**
     * @param  list<array{int, int}>  $parts
     */
    private function partEnd(array $parts, int $from): int
    {
        foreach ($parts as [$start, $end]) {
            if ($start === $from) {
                return $end;
            }
        }

        return $from;
    }

    /**
     * The code between $from and $to, quoted on one line.
     */
    private function quote(int $from, int $to): string
    {
        $code = $this->tokens->oneLine($from, $to);

        if ($code === null) {
            throw $this->byHand('the rule cannot quote this code exactly as it is written in the template, so it gives no exact replacement.');
        }

        if ($this->tokens->spansLines($from, $to)) {
            $this->collapsed = true;
        }

        return $code;
    }

    private function quotedSeveralLines(): bool
    {
        return $this->collapsed;
    }

    private function unclear(): RuntimeException
    {
        return $this->byHand('the rule cannot tell under which conditions this expression runs.');
    }

    private function byHand(string $reason): RuntimeException
    {
        return new RuntimeException('rewrite this one by hand, so that the query runs once and only when it ran before: '.$reason);
    }
}
