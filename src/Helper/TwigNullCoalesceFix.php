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
 *
 * `??` checks the whole attribute chain on its left: an undefined variable, a
 * null attribute or a missing key before the query gives the fallback instead
 * of an error with strict_variables. The fix keeps that with a
 * `(receiver ?? null) ? receiver.one() : null` check, where the receiver is the
 * chain before the query; `??` on a chain without a query is cheap.
 */
final class TwigNullCoalesceFix
{
    /**
     * New variables start with this, so that includes, embedded and parent
     * templates, which see the same context, are unlikely to read them.
     */
    private const NAME_PREFIX = 'queried';

    /**
     * Tags that a `{% set %}` cannot go right before.
     */
    private const NO_SET_BEFORE = ['macro', 'block', 'extends', 'use', 'import', 'from', 'deprecated', 'types', 'guard'];

    /**
     * The `?:` operator: Twig 3.21 and later lex `? :` as one operator.
     */
    private const ELVIS = ['?:', '? :'];

    /**
     * Tags whose expression the rule knows where it starts, so that it can
     * tell under which conditions code in it runs.
     */
    private const KNOWN_TAGS = ['set', 'if', 'elseif', 'for', 'nav', 'include', 'embed', 'do', 'with', 'switch', 'paginate'];

    /**
     * Whether code quoted for the current error spans several lines.
     */
    private bool $collapsed = false;

    /**
     * Whether the current fix has a `(receiver ?? null) ?` check.
     */
    private bool $checked = false;

    /**
     * The operator of the current error, `??` or `?:`, for the messages.
     */
    private string $operator = '??';

    /**
     * Variable names used in the template or given to an earlier fix, so that
     * the fixes from one run never pick the same name.
     *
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

        $this->operator = '??';
        $this->collapsed = false;
        $this->checked = false;
        $end = $t->rightOperandEnd($operator + 1);
        $label = $this->label($start, $operator);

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

    /**
     * For a `?:` at $operator with an element query on its left: the query as
     * written, and the fix.
     *
     * Twig compiles `a ?: b` to `a ? a : b` (3.21 and later through
     * ElvisBinary, which tests a clone of `a`; earlier versions build a
     * ConditionalTernary with `a` as both its condition and its value), so
     * the left side runs again for the value whenever it is truthy.
     *
     * @return array{string, string}|null
     */
    public function describeElvis(int $operator): ?array
    {
        $t = $this->tokens;
        $tagStart = $t->tagStart($operator);

        try {
            $floor = $this->floor($tagStart, $operator);
        } catch (RuntimeException) {
            $floor = $tagStart + ($t->tagName($tagStart) === null ? 1 : 2);
        }

        $start = $t->elvisLeftOperandStart($operator, $floor);

        if (! $t->containsQuery($start, $operator)) {
            return null;
        }

        $this->operator = '?:';
        $this->collapsed = false;
        $this->checked = false;
        $label = $this->label($start, $operator);

        try {
            $fix = $this->elvisFix($start, $operator, $tagStart, $floor);
        } catch (RuntimeException $byHand) {
            $fix = $byHand->getMessage();
        }

        if ($this->quotedSeveralLines()) {
            $fix .= ' The quoted code spans several lines in the template; it is shown here on one line, with each line break and its indentation as a single space.';
        }

        return [$label, $fix];
    }

    private function elvisFix(int $start, int $operator, int $tagStart, int $floor): string
    {
        $t = $this->tokens;
        $left = $this->quote($start, $operator);
        $after = $t->afterElvis($operator);

        // A `??` on the left with a query before it has an error of its own,
        // and its fix replaces that query with a variable.
        for ($i = $start; $i < $operator; $i++) {
            if ($t->is($i, Token::OPERATOR_TYPE, '??') && $t->containsQuery($t->leftOperandStart($i), $i)) {
                throw new RuntimeException(sprintf('fix the error for "%s ??" on this line first, then run PHPStan again: its fix takes the query out of the left side of this ?:, and if one is left, the rewritten line gets a fix of its own.', $this->quote($t->leftOperandStart($i), $i)));
            }
        }

        $redundant = $this->redundantElvis($start, $operator, $after);

        if ($redundant !== null) {
            [$end, $method, $empty] = $redundant;

            return sprintf(
                'replace %s with "%s". %s() returns %s when nothing matches and a non-empty result otherwise, so the ?: changes nothing.',
                $this->replaced($start, $end),
                $left,
                $method,
                $empty,
            );
        }

        $tagEnd = $t->tagEnd($tagStart);
        $setVariable = $this->setVariable($floor, $tagEnd);

        if ($setVariable !== null && $t->isElvisChain($floor, $tagEnd)) {
            return $this->splitElvisSet($floor, $start, $operator, $tagEnd, $setVariable);
        }

        [$where, $conditions, $open] = $this->insertion($tagStart);

        // `a ?: b.one() ?: c`: the query only runs when the left side of
        // each earlier `?:` is empty.
        $from = $start;
        $earlier = [];

        while (($previous = $t->elvisBefore($from)) !== null) {
            $previousStart = $t->elvisLeftOperandStart($previous, $floor);
            $condition = $this->quote($previousStart, $previous);

            if ($t->containsQuery($previousStart, $previous)) {
                throw new RuntimeException(sprintf('fix the error for "%s ?:" on this line first, then run PHPStan again: this query only runs when that left side is empty, and the rewritten line gets a fix of its own.', $condition));
            }

            $this->checkCopyable($previousStart, $previous, $condition, 'false');
            $earlier[] = [$this->negate($condition), false];
            $from = $previousStart;
        }

        $conditions = [...$conditions, ...$this->conditions($from, $tagStart), ...array_reverse($earlier)];
        $condition = $this->joinConditions($conditions);
        $name = $this->newName($this->variableName($start, $operator));
        $value = $condition === null
            ? $left
            : sprintf('%s ? %s : null', $condition, $t->chain($start, $operator) === null ? '('.$left.')' : $left);

        return sprintf(
            'replace %s with "%s", and add "%s set %s = %s %%}" %s.%s',
            $this->replaced($start, $operator),
            $name,
            $open,
            $name,
            $value,
            $where,
            $condition === null ? '' : sprintf(' The "%s" condition keeps the query from running when it did not before.', $condition),
        );
    }

    /**
     * `{% set x = query ?: fallback %}`: set the query result first, then
     * apply the `?:` to it. With earlier `?:` before the query
     * (`a ?: query ?: fallback`), the first `{% set %}` keeps those, and the
     * query moves to their right, where it runs once.
     */
    private function splitElvisSet(int $floor, int $start, int $operator, int $tagEnd, string $setVariable): string
    {
        $t = $this->tokens;
        $open = $this->quote($floor - 4, $floor - 3);
        $close = $this->quote($tagEnd, $tagEnd + 1);
        $after = $t->afterElvis($operator);

        // `{% set image = image.one() ?: image %}`: the fallback reads the old
        // value, so the query result needs a name of its own.
        $readsOld = in_array($setVariable, $t->variables($after, $tagEnd), true);
        $target = $readsOld ? $this->newName($this->variableName($start, $operator)) : $setVariable;

        return sprintf(
            'replace %s with "%s set %s = %s %s%s set %s = %s ?: %s %s".%s',
            $this->replaced($floor - 4, $tagEnd + 1),
            $open, $target, $this->quote($floor, $operator), $close,
            $open, $setVariable, $target, $this->quote($after, $tagEnd), $close,
            $readsOld ? sprintf(' The query result gets a name of its own because the code after ?: reads the old "%s".', $setVariable) : '',
        );
    }

    /**
     * `x.one() ?: null` or `x.all() ?: []`: the query returns that when
     * nothing matches, and a truthy result otherwise (an element, a non-empty
     * array), so the `?:` can go. Returns where the fallback ends, the query
     * method and its empty result.
     *
     * @return array{int, string, string}|null
     */
    private function redundantElvis(int $start, int $operator, int $after): ?array
    {
        $t = $this->tokens;
        $parts = $t->chain($start, $operator);

        if ($parts === null) {
            return null;
        }

        $last = $parts[count($parts) - 1][0];

        if (! $t->isQueryCall($last)) {
            return null;
        }

        $method = (string) $t->at($last + 1)->getValue();

        if (in_array($method, ['one', 'nth'], true) && $t->is($after, Token::NAME_TYPE, ['null', 'none'])) {
            [$end, $empty] = [$after + 1, 'null'];
        } elseif (in_array($method, ['all', 'ids', 'column'], true) && $t->is($after, Token::PUNCTUATION_TYPE, '[') && $t->is($after + 1, Token::PUNCTUATION_TYPE, ']')) {
            [$end, $empty] = [$after + 2, 'an empty array'];
        } else {
            return null;
        }

        // The fallback must be the whole right side.
        if (! ($t->isTagEnd($end) || $t->isCloser($end) || $t->is($end, Token::PUNCTUATION_TYPE, [',', '?', ':']))) {
            return null;
        }

        return [$end, $method, $empty];
    }

    /**
     * The query code on the left of the operator, for the message.
     */
    private function label(int $start, int $operator): string
    {
        $label = $this->tokens->oneLine($start, $operator) ?? $this->tokens->rebuild($start, $operator);

        // PHPStan cannot print a message that is not valid UTF-8, such as a Latin-1 template.
        if (preg_match('//u', $label) !== 1) {
            $label = (string) preg_replace('/[\x80-\xff]+/', '?', $label);
        }

        return $label;
    }

    private function fix(int $start, int $operator, int $end): string
    {
        $t = $this->tokens;
        $parts = $t->chain($start, $operator) ?? throw $this->byHand('the rule cannot split the expression on the left of ?? into its parts.');
        $segments = $this->segments($parts, $start);
        $last = $segments[count($segments) - 1];
        $right = $this->quote($operator + 1, $end);
        $setVariable = $this->setVariable($start, $end);
        $method = $last['call'] === null ? null : (string) $t->at($last['call'] + 1)->getValue();

        // `?? null` after one(), or `?? []` after all(), is what the query
        // returns anyway when nothing matches: the last query stays in place,
        // behind the check that replaces the ??.
        $inline = $method !== null && $last['end'] === $operator && $this->isEmptyResult($method, $operator + 1, $end);
        $hoisted = $inline ? array_slice($segments, 0, -1) : $segments;
        $empty = $inline ? sprintf(' %s() already returns %s when nothing matches.', $method, in_array($method, ['one', 'nth'], true) ? 'null' : 'an empty array') : '';

        if ($hoisted === []) {
            $value = $this->segmentValue($last, '', [], $right);

            if ($setVariable !== null) {
                return sprintf(
                    'replace %s with "%s set %s = %s %s".%s%s',
                    $this->replaced($start - 4, $end + 1),
                    $this->quote($start - 4, $start - 3), $setVariable, $value, $this->quote($end, $end + 1),
                    $empty,
                    $this->checkNote(),
                );
            }

            return sprintf(
                'replace %s with "%s".%s%s',
                $this->replaced($start, $end),
                $this->checked ? '('.$value.')' : $value,
                $empty,
                $this->checkNote(),
            );
        }

        if ($setVariable !== null && ! $inline && count($hoisted) === 1) {
            return $this->splitSet($start, $operator, $end, $setVariable, $hoisted[0], $right);
        }

        $tagStart = $t->tagStart($start);
        [$where, $conditions, $open] = $this->insertion($tagStart);
        $conditions = [...$conditions, ...$this->conditions($start, $tagStart)];
        $names = [];
        $sets = '';

        foreach ($hoisted as $k => $segment) {
            $names[$k] = $this->newName($this->variableName($start, $segment['end']));
            $value = $this->segmentValue($segment, $k === 0 ? '' : $names[$k - 1], $k === 0 ? $conditions : [], 'null');
            $sets .= sprintf('%s set %s = %s %%}', $open, $names[$k], $value);
        }

        $variable = $names[count($names) - 1];
        $replacement = $inline
            ? '('.$this->segmentValue($last, $variable, [], $right).')'
            : $variable.$this->quote($last['end'], $operator).' ?? '.$right;
        $condition = $this->joinConditions($conditions);

        return sprintf(
            'replace %s with "%s", and add "%s" %s.%s%s%s',
            $this->replaced($start, $end),
            $replacement,
            $sets,
            $where,
            $empty,
            $this->checkNote(),
            $condition === null ? '' : sprintf(' The "%s" condition keeps the query from running when it did not before.', $condition),
        );
    }

    /**
     * `{% set x = query ?? fallback %}`: set the query result first, then the fallback.
     *
     * @param  array{from: int, call: int|null, end: int, check: bool}  $segment
     */
    private function splitSet(int $start, int $operator, int $end, string $setVariable, array $segment, string $right): string
    {
        $t = $this->tokens;
        $open = $this->quote($start - 4, $start - 3);
        $close = $this->quote($end, $end + 1);

        // `{% set entry = entry.parent.one() ?? entry %}` or `{% set i = entry.items.all()[i] ?? x %}`:
        // the code after the query reads the old value, so the query result needs a name of its own.
        $readsOld = in_array($setVariable, $t->variables($segment['end'], $end), true);
        $target = $readsOld ? $this->newName($this->variableName($start, $segment['end'])) : $setVariable;

        return sprintf(
            'replace %s with "%s set %s = %s %s%s set %s = %s%s ?? %s %s".%s%s',
            $this->replaced($start - 4, $end + 1),
            $open, $target, $this->segmentValue($segment, '', [], 'null'), $close,
            $open, $setVariable, $target, $this->quote($segment['end'], $operator), $right, $close,
            $readsOld ? sprintf(' The query result gets a name of its own because the code after the query reads the old "%s".', $setVariable) : '',
            $this->checkNote(),
        );
    }

    /**
     * Splits the left side of `??` into the parts that each get a variable:
     * one per query call such as `.one()` (an earlier one() can return null,
     * and the ?? guards against that too), and before those, the start of the
     * expression up to its last filter, function call or group, which ?? does
     * not guard.
     *
     * Each part has where it starts, its query call, where it ends, and
     * whether it needs a `(receiver ?? null) ?` check.
     *
     * @param  list<array{int, int}>  $parts
     * @return non-empty-list<array{from: int, call: int|null, end: int, check: bool}>
     */
    private function segments(array $parts, int $start): array
    {
        $t = $this->tokens;

        // ?? guards the attributes, method calls and subscripts after the last
        // filter, function call, group or literal; that one and what comes
        // before it run unguarded, as they would without ??.
        $unguarded = -1;
        $last = 0;

        foreach ($parts as $k => [$from, $to]) {
            if ($k === 0 ? ! $t->isVariable($from) : $t->is($from, Token::PUNCTUATION_TYPE, '|')) {
                $unguarded = $k;
            }

            if ($t->containsQuery($from, $to)) {
                $last = $k;
            }
        }

        // `(entry.image).one()` and `attribute(entry, 'image').one()`: ?? also
        // guards the chain inside, which a variable for it would not.
        [$firstStart, $firstEnd] = $parts[0];

        if (
            ($t->is($firstStart, Token::PUNCTUATION_TYPE, '(') && $this->endsWithAttribute($firstStart + 1, $firstEnd - 1))
            || ($t->is($firstStart, Token::NAME_TYPE, 'attribute') && $t->is($firstStart + 1, Token::PUNCTUATION_TYPE, '('))
        ) {
            throw $this->byHand(sprintf('?? also guards the chain inside "%s": with strict_variables (devMode), an undefined variable or a null or missing attribute there gives the fallback instead of an error. Write the chain without the parentheses or attribute(), and run PHPStan again for a fix.', $this->quote($firstStart, $firstEnd)));
        }

        $segments = [];
        $from = $start;

        // The unguarded start gets a variable of its own: up to the query when
        // that is in it, otherwise all of it, so that the checks after it do
        // not run it again. It runs unguarded anyway, so that is the same.
        $base = min($last, $unguarded);

        if ($base >= 0) {
            [$partStart, $partEnd] = $parts[$base];
            $segments[] = ['from' => $start, 'call' => $t->isQueryCall($partStart) ? $partStart : null, 'end' => $partEnd, 'check' => false];
            $from = $partEnd;
        }

        for ($k = $unguarded + 1; $k <= $last; $k++) {
            [$partStart, $partEnd] = $parts[$k];

            if ($t->isQueryCall($partStart)) {
                $segments[] = ['from' => $from, 'call' => $partStart, 'end' => $partEnd, 'check' => true];
                $from = $partEnd;
            } elseif ($t->containsQuery($partStart, $partEnd)) {
                $lookup = $this->quote($partStart, $partEnd);

                throw $this->byHand(sprintf('the query is inside "%s", a lookup that the ?? also guards: with strict_variables (devMode), a missing key or attribute there gives the fallback instead of an error. Set the query result in a variable before the tag, use that variable in "%s", and keep the ?? on the lookup.', $lookup, $lookup));
            }
        }

        if ($segments === []) {
            throw $this->unclear();
        }

        return $segments;
    }

    /**
     * Whether the code between $from and $to is a chain that does not end
     * with a filter: ?? guards its attributes like those outside the group.
     */
    private function endsWithAttribute(int $from, int $to): bool
    {
        $parts = $this->tokens->chain($from, $to);

        return $parts !== null && ! $this->tokens->is($parts[count($parts) - 1][0], Token::PUNCTUATION_TYPE, '|');
    }

    /**
     * The value for the variable of $segment: the query, behind the
     * conditions and the `(receiver ?? null) ?` check it needs.
     *
     * @param  array{from: int, call: int|null, end: int, check: bool}  $segment
     * @param  string  $prefix  The variable of the part before it
     * @param  list<array{string, bool}>  $conditions
     */
    private function segmentValue(array $segment, string $prefix, array $conditions, string $else): string
    {
        $code = $prefix.$this->quote($segment['from'], $segment['end']);

        if ($segment['check'] && $segment['call'] !== null) {
            $this->checkReceiver($segment['from'], $segment['call']);
            $conditions[] = [sprintf('(%s ?? null)', $prefix.$this->quote($segment['from'], $segment['call'])), false];
            $this->checked = true;
        }

        $check = $this->joinConditions($conditions);

        return $check === null ? $code : sprintf('%s ? %s : %s', $check, $code, $else);
    }

    /**
     * Element query methods that only set criteria: calling them again builds the
     * same query without touching the database, so they may be repeated in the
     * `(receiver ?? null) ?` check, such as `eagerly()` or `section('news')`.
     */
    private const CRITERIA_METHODS = [
        'eagerly', 'with', 'section', 'sectionId', 'type', 'typeId', 'field', 'fieldId',
        'id', 'uid', 'slug', 'uri', 'title', 'site', 'siteId', 'status', 'limit', 'offset',
        'orderBy', 'inReverse', 'fixedOrder', 'unique', 'preferSites', 'relatedTo',
        'andRelatedTo', 'notRelatedTo', 'level', 'descendantOf', 'ancestorOf', 'siblingOf',
        'prevSiblingOf', 'nextSiblingOf', 'positionedBefore', 'positionedAfter', 'leaves',
        'search', 'kind', 'volume', 'volumeId', 'folderId', 'filename', 'group', 'groupId',
        'authorId', 'postDate', 'expiryDate', 'dateCreated', 'dateUpdated', 'owner', 'ownerId',
        'primaryOwner', 'primaryOwnerId', 'drafts', 'revisions', 'trashed', 'where', 'andWhere',
    ];

    /**
     * The receiver between $from and $to is copied into the `(receiver ?? null) ?`
     * check, so it runs once more there and once in each check of ??. That is
     * only the same when it calls no function, method or filter, such as
     * `craft.app.entries.getEntryById(12)`, which looks up the entry each time.
     * Element query criteria methods (CRITERIA_METHODS) are fine, as long as
     * their arguments call nothing themselves.
     */
    private function checkReceiver(int $from, int $to): void
    {
        $t = $this->tokens;

        for ($i = $from; $i < $to; $i++) {
            if ($this->isCriteriaCall($i, $from)) {
                $i = ($t->groupEnd($i) ?? $to) - 1;

                continue;
            }

            if (
                $t->is($i, Token::PUNCTUATION_TYPE, '|')
                || ($i > $from && $t->is($i, Token::PUNCTUATION_TYPE, '(') && ($t->is($i - 1, Token::NAME_TYPE) || $t->isCloser($i - 1)))
            ) {
                throw $this->byHand(sprintf('the fix would copy "%s" before the query into a "(… ?? null) ?" check, and the function, method or filter call there would run again for each check. Set the result of that call in a variable before the tag, under the same conditions, use that variable before the query, and run PHPStan again for a fix.', $this->quote($from, $to)));
            }
        }
    }

    /**
     * Whether $i is the `(` of a criteria method call such as `.section('news')`
     * whose arguments call no function, method, filter or query method.
     */
    private function isCriteriaCall(int $i, int $from): bool
    {
        $t = $this->tokens;

        if (
            $i < $from + 2
            || ! $t->is($i, Token::PUNCTUATION_TYPE, '(')
            || ! $t->is($i - 1, Token::NAME_TYPE, self::CRITERIA_METHODS)
            || ! $t->isDot($i - 2)
        ) {
            return false;
        }

        $end = $t->groupEnd($i);

        if ($end === null) {
            return false;
        }

        for ($j = $i + 1; $j < $end - 1; $j++) {
            if (
                $t->is($j, Token::PUNCTUATION_TYPE, ['(', '|'])
                || $t->isQueryName($j)
                || $t->is($j, Token::INTERPOLATION_START_TYPE)
            ) {
                return false;
            }
        }

        return true;
    }

    private function checkNote(): string
    {
        return $this->checked
            ? ' The "(… ?? null) ?" check keeps what ?? did when something before the query is null, undefined or missing: no query and no error, also with strict_variables (devMode).'
            : '';
    }

    /**
     * The code to replace, quoted, and which occurrence it is when the line has it more than once.
     */
    private function replaced(int $from, int $to): string
    {
        $t = $this->tokens;
        $quoted = '"'.$this->quote($from, $to).'"';
        $code = $t->code($from, $to);
        $offset = $t->offset($from);

        if ($code === null || $code === '' || $offset === null) {
            return $quoted;
        }

        $lineStart = strrpos(substr($t->source, 0, $offset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $lineEnd = strpos($t->source, "\n", $offset + strlen($code));
        $lines = substr($t->source, $lineStart, ($lineEnd === false ? strlen($t->source) : $lineEnd) - $lineStart);
        $count = 0;
        $nth = 0;

        for ($p = strpos($lines, $code); $p !== false; $p = strpos($lines, $code, $p + 1)) {
            $count++;

            if ($lineStart + $p === $offset) {
                $nth = $count;
            }
        }

        if ($count < 2) {
            return $quoted;
        }

        return sprintf('%s (occurrence %d of %d of that text on line %d, counting from the left)', $quoted, $nth, $count, $t->at($from)->getLine());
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
            return [sprintf('right before the "{{ … }}" tag that contains it, which starts on line %d', $line), [], $open];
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

        if (in_array($name, ['include', 'embed'], true)) {
            for ($i = $tagStart + 2; $i < $t->tagEnd($tagStart) - 1; $i++) {
                if ($t->is($i, Token::NAME_TYPE, 'ignore') && $t->is($i + 1, Token::NAME_TYPE, 'missing')) {
                    throw $this->byHand(sprintf('it is in an "{%% %s %%}" with "ignore missing", which only evaluates the rest of the tag when the template exists, so a {%% set %%} before the tag would run the query when it did not before.', $name));
                }
            }
        }

        if (! in_array($name, self::KNOWN_TAGS, true)) {
            throw $this->byHand(sprintf('the rule does not know the syntax of the "{%% %s %%}" tag it is in, so it cannot tell under which conditions this expression runs. Set the query result in a variable before the tag, under the same conditions, and use that variable with %s.', $name, $this->operator));
        }

        return [sprintf('right before the "{%% %s %%}" tag that contains it, which starts on line %d', $name, $line), [], $open];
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
                    $this->fixFirst($i + 2, $t->tagEnd($i), $condition);

                    throw $this->byHand(sprintf('it only runs when the earlier condition "%s" is false, and that condition runs a query itself, so a {%% set %%} before the {%% if %%} guarded by it would run that query again.', $condition));
                }

                $this->checkCopyable($i + 2, $t->tagEnd($i), $condition, 'false');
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
        // Whether the walk passed a unary operator since it left the last group
        $unary = false;

        for ($i = $from - 1; $i >= $floor; $i--) {
            if ($t->isCloser($i)) {
                $i = $t->groupStart($i) ?? throw $this->unclear();

                continue;
            }

            // Leaving the group the expression is in
            if ($t->isOpener($i)) {
                $this->checkNullSafe($i);
                $this->checkSubscript($i, $floor);
                $unary = false;

                continue;
            }

            if ($this->isUnary($i)) {
                $unary = true;
            }

            if ($t->is($i, Token::ARROW_TYPE)) {
                throw $this->byHand(sprintf('it is inside an arrow function (=>), and a {%% set %%} cannot go inside one. Rewrite the expression without the arrow function, for example as a {%% for %%} loop that sets the query result to a variable once per item and uses that variable with %s.', $this->operator));
            }

            // Another argument or hash entry: on to the enclosing group.
            if ($t->is($i, Token::PUNCTUATION_TYPE, ',') || $t->isHashColon($i)) {
                $opener = $t->enclosingOpener($i);

                if ($opener === null || $opener < $floor) {
                    break;
                }

                $this->checkNullSafe($opener);
                $this->checkSubscript($opener, $floor);
                $unary = false;
                $i = $opener;

                continue;
            }

            if ($t->is($i, Token::OPERATOR_TYPE, self::ELVIS) || ($t->is($i, Token::PUNCTUATION_TYPE, ':') && $t->is($i - 1, Token::PUNCTUATION_TYPE, '?'))) {
                throw $this->elvis();
            }

            if ($t->is($i, Token::PUNCTUATION_TYPE, ':')) {
                $question = $this->matchingQuestionMark($i, $floor);

                if ($t->is($question + 1, Token::PUNCTUATION_TYPE, ':')) {
                    throw $this->elvis();
                }

                $i = $this->addCondition($conditions, $question, 'ternary', true, $floor);
            } elseif ($t->is($i, Token::PUNCTUATION_TYPE, '?')) {
                $i = $this->addCondition($conditions, $i, 'ternary', false, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, 'and')) {
                $i = $this->addCondition($conditions, $i, 'and', false, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, 'or')) {
                $i = $this->addCondition($conditions, $i, 'or', true, $floor);
            } elseif ($t->is($i, Token::OPERATOR_TYPE, '??') && $unary) {
                // `a ?? not b * c`: `not` takes more than the next operand, so
                // the right side of `??` is longer than the rule can tell.
                throw $this->byHand(sprintf('it is after the "%s ??" there, and a unary operator (not, - or +) in between makes it unclear whether it is on the right of that ??, which only runs when the left is null.', $this->quote($t->leftOperandStart($i), $i)));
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

                $this->checkCopyable($chainStart, $i, $chain, 'null');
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
            $this->fixFirst($start, $at, $condition);

            throw $this->byHand(sprintf('it only runs when "%s" is %s, and that condition runs a query itself, so a {%% set %%} guarded by it would run that query again.', $condition, $negate ? 'false' : 'true'));
        }

        $this->checkCopyable($start, $at, $condition, $negate ? 'false' : 'true');

        $hasOr = false;

        for ($i = $start; $i < $at; $i++) {
            if ($t->is($i, Token::OPERATOR_TYPE, ['xor', ...self::ELVIS]) || ($t->is($i, Token::PUNCTUATION_TYPE, '?') && $t->is($i + 1, Token::PUNCTUATION_TYPE, ':'))) {
                throw $this->byHand(sprintf('it only runs depending on "%s", and the rule cannot tell exactly how "xor" or "?:" there combines with the other conditions in every Twig version.', $condition));
            }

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
     * A condition is copied into the `{% set %}`, so it runs once more there.
     * That is only the same when it has no function, method or filter call,
     * such as `random()` or `craft.app.session.getFlash()`, and no query
     * method name, such as `entry.gallery.count`, which runs a query without
     * parentheses too.
     */
    private function checkCopyable(int $from, int $to, string $condition, string $when): void
    {
        $t = $this->tokens;

        for ($i = $from; $i < $to; $i++) {
            if ($t->isQueryName($i)) {
                throw $this->byHand(sprintf('it only runs when "%s" is %s, and "%s" there may run a query itself, so a {%% set %%} guarded by that condition would run it again.', $condition, $when, $this->quote($i, $i + 2)));
            }

            if (
                $t->is($i, Token::PUNCTUATION_TYPE, '|')
                || ($i > $from && $t->is($i, Token::PUNCTUATION_TYPE, '(') && ($t->is($i - 1, Token::NAME_TYPE) || $t->isCloser($i - 1)))
            ) {
                throw $this->byHand(sprintf('it only runs when "%s" is %s, and a {%% set %%} guarded by that condition would evaluate it again, which is only the same when it calls no function, method or filter.', $condition, $when));
            }
        }
    }

    /**
     * When the group that opens at $opener holds the arguments or subscript of
     * a chain with `?.` before it: Twig skips them when the receiver is null,
     * so a {% set %} before the tag would run the query when it did not before.
     */
    private function checkNullSafe(int $opener): void
    {
        $t = $this->tokens;

        for ($i = $t->leftOperandStart($opener); $i < $opener; $i++) {
            if ($t->isOpener($i)) {
                $i = ($t->groupEnd($i) ?? $opener) - 1;
            } elseif ($t->is($i, Token::PUNCTUATION_TYPE, '?.')) {
                throw $this->byHand(sprintf('it is in the arguments or subscript after "%s", which Twig skips when the receiver of ?. is null, so a {%% set %%} before the tag would run the query when it did not before.', $this->quote($t->leftOperandStart($opener), $opener)));
            }
        }
    }

    /**
     * When the group that opens at $opener is a subscript, such as
     * `labels[…]`: Twig skips it when, with strict_variables off, the value
     * before it is null, empty or not an array, so a {% set %} before the tag
     * would run the query when it did not before.
     */
    private function checkSubscript(int $opener, int $floor): void
    {
        $t = $this->tokens;

        if (
            $opener > $floor
            && $t->is($opener, Token::PUNCTUATION_TYPE, '[')
            && ($t->is($opener - 1, Token::NAME_TYPE) || $t->is($opener - 1, Token::STRING_TYPE) || $t->is($opener - 1, Token::NUMBER_TYPE) || $t->is($opener - 1, Token::INTERPOLATION_END_TYPE) || $t->isCloser($opener - 1))
        ) {
            throw $this->byHand(sprintf('it is in the subscript of "%s[…]", which Twig skips when, with strict_variables off, the value before it is null, empty or not an array, so a {%% set %%} before the tag would run the query when it did not before.', $this->quote($t->leftOperandStart($opener), $opener)));
        }
    }

    /**
     * Whether $i is the unary `not`, `-` or `+`.
     */
    private function isUnary(int $i): bool
    {
        $t = $this->tokens;

        if ($t->is($i, Token::OPERATOR_TYPE, 'not')) {
            return true;
        }

        return $t->is($i, Token::OPERATOR_TYPE, ['-', '+'])
            && ! $t->is($i - 1, Token::NAME_TYPE)
            && ! $t->is($i - 1, Token::NUMBER_TYPE)
            && ! $t->is($i - 1, Token::STRING_TYPE)
            && ! $t->is($i - 1, Token::INTERPOLATION_END_TYPE)
            && ! $t->isCloser($i - 1);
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
                || $t->is($i, Token::OPERATOR_TYPE, [...self::ELVIS, '='])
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
        $loop = in_array($name, ['for', 'nav'], true);
        // Whether the tag's own `=` (`set a, b =`) or `in` (`for k, v in`) is
        // passed, and whether only names and commas came before.
        $assigned = false;
        $targets = true;

        for ($i = $floor; $i < $position; $i++) {
            $own = false;

            if ($t->isOpener($i)) {
                $i = ($t->groupEnd($i) ?? $position) - 1;
                $targets = false;

                continue;
            }

            if ($t->is($i, Token::OPERATOR_TYPE, '=') || ($loop && $t->is($i, Token::OPERATOR_TYPE, 'in'))) {
                // `{% for i in k in ks ? … %}` or `{% do c ? x = … %}`: only the
                // first is the tag's own; after another, the expression starts
                // earlier than the rule can tell.
                if ($assigned || ! $targets) {
                    throw $this->byHand(sprintf('the "{%% %s %%}" tag has another "%s" before this expression, so the rule cannot tell where the expression starts and under which conditions it runs.', $name, $t->at($i)->getValue()));
                }

                $assigned = true;
                $own = true;
            } elseif (in_array($name, ['include', 'embed'], true) && $t->is($i, Token::NAME_TYPE, 'with') && $t->isVariable($i)) {
                $own = true;
            } elseif (! $t->is($i, Token::NAME_TYPE) && ! $t->is($i, Token::PUNCTUATION_TYPE, ',')) {
                $targets = false;
            }

            if ($own) {
                $floor = $i + 1;
                $targets = false;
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
     * A variable name for the result of the left side up to $end: the prefix
     * and the last field in the chain, such as `queriedImage` for
     * `block.image.eagerly().one()`.
     */
    private function variableName(int $start, int $end): string
    {
        $t = $this->tokens;
        $parts = $t->chain($start, $end) ?? [];
        $craft = $t->is($start, Token::NAME_TYPE, 'craft');
        $name = 'result';

        foreach (array_slice($parts, 1) as $k => [$from, $to]) {
            // `craft.entries` is a service, not a field.
            if ($t->isDot($from) && $to === $from + 2 && ! $t->isQueryCall($from) && $t->is($from + 1, Token::NAME_TYPE) && ! ($craft && $k === 0)) {
                $name = (string) $t->at($from + 1)->getValue();
            }
        }

        return self::NAME_PREFIX.ucfirst($name);
    }

    /**
     * The name, or the name with a number added, that no variable in the
     * template and no earlier fix for it uses yet.
     */
    private function newName(string $name): string
    {
        $this->usedNames ??= array_fill_keys($this->tokens->variables(0, count($this->tokens->tokens)), true);

        $candidate = $name;

        for ($n = 2; isset($this->usedNames[$candidate]); $n++) {
            $candidate = $name.$n;
        }

        $this->usedNames[$candidate] = true;

        return $candidate;
    }

    /**
     * When the condition between $from and $to has a query before `??` that
     * is reported itself: says to fix that first, as the rewritten condition
     * no longer runs a query.
     */
    private function fixFirst(int $from, int $to, string $condition): void
    {
        $t = $this->tokens;

        for ($i = $from; $i < $to; $i++) {
            if ($t->is($i, Token::OPERATOR_TYPE, '??') && $t->containsQuery($t->leftOperandStart($i), $i)) {
                throw new RuntimeException(sprintf('fix the error for the query in "%s" first, then run PHPStan again: this expression only runs depending on that condition, which runs a query itself, and the rewritten condition gets this one a fix of its own.', $condition));
            }
        }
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

        // PHPStan cannot print a message that is not valid UTF-8.
        if (preg_match('//u', $code) !== 1) {
            throw $this->byHand('the code is not valid UTF-8 (the template may be saved in another encoding, such as Latin-1), so the rule cannot quote it exactly.');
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

    private function elvis(): RuntimeException
    {
        return $this->byHand('it only runs depending on a "?:", and Twig versions differ in how "?:" combines with "? :" and other operators, so the rule cannot give a condition that is right in every version.');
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
