<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Rule;

use Jensderond\PhpstanCraftcms\Helper\TwigTemplateFinder;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Lexer;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\Token;

/**
 * Reports element queries that run twice because they are on the left side of Twig's `??`.
 *
 * Twig compiles `a ?? b` to `(a is defined and a is not null) ? a : b` unless `a`
 * is a plain variable, so the left side is evaluated twice when it is not null.
 * With an element query there, such as `block.image.one() ?? null`, that is two
 * identical database queries.
 *
 * @implements Rule<CollectedDataNode>
 */
final class TwigNullCoalesceQueryRule implements Rule
{
    /**
     * Element query methods that run a database query.
     */
    private const QUERY_METHODS = [
        'all', 'one', 'nth', 'ids', 'count', 'exists', 'collect',
        'column', 'scalar', 'sum', 'average', 'min', 'max',
    ];

    /**
     * The rule's documentation, with instructions for coding agents.
     */
    private const DOCS_URL = 'https://github.com/jensderond/phpstan-craftcms/blob/master/docs/rules/twig-null-coalesce-query.md';

    private ?Lexer $lexer = null;

    /**
     * Source of the template being scanned, to quote code exactly as it is written.
     */
    private string $contents = '';

    /**
     * @param  list<string>  $templatePaths
     */
    public function __construct(
        private readonly array $templatePaths,
    ) {}

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    /**
     * @param  CollectedDataNode  $node
     * @return list<RuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! class_exists(Lexer::class)) {
            return [];
        }

        $errors = [];

        foreach (TwigTemplateFinder::find($this->templatePaths) as $filePath) {
            foreach ($this->scanTwigFile($filePath) as $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * @return list<RuleError>
     */
    public function scanTwigFile(string $filePath): array
    {
        $contents = file_get_contents($filePath);

        if ($contents === false || ! str_contains($contents, '??')) {
            return [];
        }

        $this->contents = $contents;
        $tokens = $this->tokenize($contents, $filePath);
        $errors = [];

        foreach ($tokens as $index => $token) {
            if (! $token->test(Token::OPERATOR_TYPE, '??')) {
                continue;
            }

            $start = $this->findLeftOperandStart($tokens, $index);
            $method = $this->findQueryMethod($tokens, $start, $index);

            if ($method === null) {
                continue;
            }

            $end = $this->findRightOperandEnd($tokens, $index + 1);
            $left = $this->source(array_slice($tokens, $start, $index - $start));
            $right = $this->source(array_slice($tokens, $index + 1, $end - $index - 1));

            $builder = RuleErrorBuilder::message(sprintf(
                'Element query "%s" runs twice: Twig evaluates the left side of ?? twice. Fix: %s Instructions: %s',
                $left,
                $this->suggestFix($tokens, $start, $index, $end, $method, $left, $right).$this->chainNote($tokens, $index, $end),
                self::DOCS_URL,
            ))
                ->file($filePath)
                ->line($token->getLine())
                ->identifier('craftcms.twigNullCoalesceQuery')
                ->tip('Twig compiles "a ?? b" to "(a is defined and a is not null) ? a : b" unless a is a plain variable, so a query on the left runs once for the null check and once for the value. The fix in the message runs it once and keeps the output the same.');

            $errors[] = $builder->build();
        }

        return $errors;
    }

    /**
     * For `a.one() ?? b.one() ?? c`: the later `??` has an error of its own.
     *
     * @param  list<Token>  $tokens
     */
    private function chainNote(array $tokens, int $operator, int $end): string
    {
        for ($i = $operator + 1; $i < $end; $i++) {
            if ($tokens[$i]->test(Token::OPERATOR_TYPE, '??') && $this->findQueryMethod($tokens, $operator + 1, $i) !== null) {
                return ' The query on the right of ?? is reported separately: apply this fix first, then run PHPStan again and fix that one in the rewritten line.';
            }
        }

        return '';
    }

    /**
     * A rewrite that runs the query once.
     *
     * @param  list<Token>  $tokens
     */
    private function suggestFix(array $tokens, int $start, int $operator, int $end, string $method, string $left, string $right): string
    {
        $setVariable = $this->setVariable($tokens, $start, $end);
        $expression = $this->source(array_slice($tokens, $start, $end - $start));
        $original = $setVariable !== null
            ? $this->source(array_slice($tokens, $start - 4, $end - $start + 5))
            : $expression;
        $redundant = $this->isRedundantFallback($tokens, $operator + 1, $method);
        $returns = in_array($method, ['one', 'nth'], true) ? 'null when nothing matches' : 'an empty array';

        // Keep whitespace control, such as `{%-` and `-%}`, in the rewritten tag.
        $open = preg_match('/^\{%[-~]?/', $original, $m) === 1 ? $m[0] : '{%';
        $close = preg_match('/[-~]?%\}$/', $original, $m) === 1 ? $m[0] : '%}';

        $before = $this->describeTagStart($tokens, $start);
        // In `cond ? (x.one() ?? y) : z` the query only runs when cond holds;
        // the {% set %} before the tag has to keep that.
        $condition = $this->findCondition($tokens, $start);
        $guard = fn (string $query): string => $condition === null ? $query : sprintf('%s ? %s : null', $condition, $query);
        $conditional = $condition === null ? '' : sprintf(' The "%s ?" guard keeps the query from running when it did not before.', $condition);
        $root = $condition === null ? $this->rootVariable($tokens, $start) : null;

        // `item.partner.one().image.one() ?? null`: the ?? also guards against
        // the first query finding nothing, so that check has to stay.
        $firstEnd = $this->findNullableQueryEnd($tokens, $start, $operator);

        if ($firstEnd !== null) {
            $first = $this->unusedVariableName($tokens, $this->variableName($tokens, $start, $firstEnd));
            $firstQuery = $this->source(array_slice($tokens, $start, $firstEnd - $start));
            $rest = $this->source(array_slice($tokens, $firstEnd, $operator - $firstEnd));
            $guarded = sprintf('%1$s ? %1$s%2$s : null', $first, $rest);

            if ($redundant) {
                return sprintf(
                    'add "{%% set %s = %s %%}" %s, and replace "%s" with "%s". The ?? also covers %s returning null, so keep that check.%s',
                    $first, $guard($firstQuery), $before, $expression, $guarded, $firstQuery, $conditional,
                );
            }

            $second = $this->unusedVariableName($tokens, $this->variableName($tokens, $start, $this->findQueryEnd($tokens, $start, $operator)), [$first]);

            return sprintf(
                'add "{%% set %s = %s %%}{%% set %s = %s %%}" %s, and replace "%s" with "%s ?? %s". The ?? also covers %s returning null, so keep that check.%s',
                $first, $guard($firstQuery), $second, $guarded, $before, $expression, $second, $right, $firstQuery, $conditional,
            );
        }

        if ($redundant) {
            return sprintf(
                'replace "%s" with "%s"; %s() already returns %s.%s',
                $original,
                $setVariable !== null ? sprintf('%s set %s = %s %s', $open, $setVariable, $left, $close) : $left,
                $method,
                $returns,
                $root !== null ? sprintf(' If "%s" can be null or undefined here, the ?? also guards that: then use "%s ? %s : %s" instead.', $root, $root, $left, $right) : '',
            );
        }

        if ($setVariable !== null) {
            return sprintf(
                'replace "%2$s" with "%5$s set %1$s = %3$s %6$s%5$s set %1$s = %1$s ?? %4$s %6$s".%7$s',
                $setVariable, $original, $left, $right, $open, $close,
                $root !== null ? sprintf(' If "%s" can be null or undefined here, set "%s = %s ? %s : null" in the first tag instead.', $root, $setVariable, $root, $left) : '',
            );
        }

        // Split `entry.image.one().url` into the query and what follows it.
        $queryEnd = $this->findQueryEnd($tokens, $start, $operator);
        $variable = $this->unusedVariableName($tokens, $this->variableName($tokens, $start, $queryEnd));
        $query = $this->source(array_slice($tokens, $start, $queryEnd - $start));
        $rest = $this->source(array_slice($tokens, $queryEnd, $operator - $queryEnd));

        return sprintf(
            'add "{%% set %1$s = %2$s %%}" %6$s, and replace "%3$s" with "%1$s%4$s ?? %5$s".%7$s%8$s',
            $variable, $guard($query), $expression, $rest, $right, $before,
            $root !== null ? sprintf(' If "%s" can be null or undefined there, set "%s = %s ? %s : null" instead.', $root, $variable, $root, $query) : '',
            $conditional,
        );
    }

    /**
     * Where to add a `{% set %}`: before the tag the expression is in.
     *
     * @param  list<Token>  $tokens
     */
    private function describeTagStart(array $tokens, int $start): string
    {
        for ($i = $start; $i >= 0; $i--) {
            if ($tokens[$i]->test(Token::VAR_START_TYPE)) {
                return sprintf('right before the "{{ … }}" that starts on line %d', $tokens[$i]->getLine());
            }

            if ($tokens[$i]->test(Token::BLOCK_START_TYPE)) {
                $tag = isset($tokens[$i + 1]) ? (string) $tokens[$i + 1]->getValue() : '';

                return in_array($tag, ['elseif', 'else'], true)
                    ? sprintf('right before the "{%% if %%}" that the "{%% %s %%}" on line %d belongs to', $tag, $tokens[$i]->getLine())
                    : sprintf('right before the "{%% %s %%}" tag that starts on line %d', $tag, $tokens[$i]->getLine());
            }
        }

        return 'right before the tag that contains it';
    }

    /**
     * The condition under which the expression runs, when it is in a branch of
     * `? :`, `and`, `or` or `?:` in its tag: `cond` for the `?` branch and the
     * right of `and`, `not (cond)` for the `:` branch and the right of `or`.
     *
     * @param  list<Token>  $tokens
     */
    private function findCondition(array $tokens, int $start): ?string
    {
        $depth = 0;
        $elseBranch = false;

        for ($i = $start - 1; $i >= 0; $i--) {
            $token = $tokens[$i];

            if ($token->test(Token::VAR_START_TYPE) || $token->test(Token::BLOCK_START_TYPE) || $token->test(Token::OPERATOR_TYPE, '=')) {
                return null;
            }

            if ($token->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                $depth++;

                continue;
            }

            if ($token->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                // Leaving a group: the condition can be outside it.
                $depth = max(0, $depth - 1);
                $elseBranch = false;

                continue;
            }

            if ($depth > 0) {
                continue;
            }

            // Another argument or hash entry: skip to the start of the enclosing group.
            if ($token->test(Token::PUNCTUATION_TYPE, ',') || $this->isHashColon($tokens, $i)) {
                $i = $this->findEnclosingOpener($tokens, $i);

                if ($i === null) {
                    return null;
                }

                $elseBranch = false;

                continue;
            }

            if ($token->test(Token::PUNCTUATION_TYPE, ':')) {
                $elseBranch = true;

                continue;
            }

            $negate = match (true) {
                $token->test(Token::PUNCTUATION_TYPE, '?') => $elseBranch,
                $token->test(Token::OPERATOR_TYPE, 'and') => false,
                $token->test(Token::OPERATOR_TYPE, ['or', '?:']) => true,
                default => null,
            };

            if ($negate === null) {
                continue;
            }

            $condition = $this->source(array_slice($tokens, $this->findConditionStart($tokens, $i), $i - $this->findConditionStart($tokens, $i)));

            if (! $negate) {
                return $condition;
            }

            return preg_match('/^[\w.]+$/', $condition) === 1 ? 'not '.$condition : sprintf('not (%s)', $condition);
        }

        return null;
    }

    /**
     * Where the condition before `?`, `and`, `or` or `?:` at $end starts.
     *
     * @param  list<Token>  $tokens
     */
    private function findConditionStart(array $tokens, int $end): int
    {
        $depth = 0;

        for ($i = $end - 1; $i >= 0; $i--) {
            $token = $tokens[$i];

            if ($token->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                $depth++;
            } elseif ($token->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                if ($depth === 0) {
                    return $i + 1;
                }
                $depth--;
            } elseif ($depth === 0 && (
                $token->test(Token::VAR_START_TYPE)
                || $token->test(Token::PUNCTUATION_TYPE, [',', '?', ':'])
                || $token->test(Token::OPERATOR_TYPE, ['=', 'and', 'or', '?:'])
            )) {
                return $i + 1;
            } elseif ($token->test(Token::BLOCK_START_TYPE)) {
                // Skip the tag name, such as `if`.
                return $i + 2;
            }
        }

        return 0;
    }

    /**
     * Whether the `:` at $i separates a hash key from its value.
     *
     * @param  list<Token>  $tokens
     */
    private function isHashColon(array $tokens, int $i): bool
    {
        return $tokens[$i]->test(Token::PUNCTUATION_TYPE, ':')
            && $i >= 2
            && ($tokens[$i - 1]->test(Token::NAME_TYPE) || $tokens[$i - 1]->test(Token::STRING_TYPE) || $tokens[$i - 1]->test(Token::NUMBER_TYPE))
            && $tokens[$i - 2]->test(Token::PUNCTUATION_TYPE, ['{', ',']);
    }

    /**
     * The index of the bracket that opens the group $i is in.
     *
     * @param  list<Token>  $tokens
     */
    private function findEnclosingOpener(array $tokens, int $i): ?int
    {
        $depth = 0;

        for ($j = $i - 1; $j >= 0; $j--) {
            if ($tokens[$j]->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                $depth++;
            } elseif ($tokens[$j]->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                if ($depth === 0) {
                    return $j + 1;
                }
                $depth--;
            } elseif ($tokens[$j]->test(Token::VAR_START_TYPE) || $tokens[$j]->test(Token::BLOCK_START_TYPE)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The variable the expression starts from, such as `block` in
     * `block.image.one()`, when it is one that can be null: not `craft`, and
     * not a function call.
     *
     * @param  list<Token>  $tokens
     */
    private function rootVariable(array $tokens, int $start): ?string
    {
        if (! $tokens[$start]->test(Token::NAME_TYPE) || $tokens[$start]->test(Token::NAME_TYPE, ['craft', '_context'])) {
            return null;
        }

        if (isset($tokens[$start + 1]) && $tokens[$start + 1]->test(Token::PUNCTUATION_TYPE, '(')) {
            return null;
        }

        return (string) $tokens[$start]->getValue();
    }

    /**
     * The index just after the first one()/nth() call when another query follows
     * it on the left of `??`, as in `item.partner.one().image.one()`.
     *
     * @param  list<Token>  $tokens
     */
    private function findNullableQueryEnd(array $tokens, int $start, int $operator): ?int
    {
        $lastEnd = $this->findQueryEnd($tokens, $start, $operator);

        if (! $tokens[$start]->test(Token::NAME_TYPE)) {
            return null;
        }

        for ($i = $start; $i < $operator - 1; $i++) {
            if (! $tokens[$i]->test(Token::PUNCTUATION_TYPE, '.') || ! $tokens[$i + 1]->test(Token::NAME_TYPE, ['one', 'nth'])) {
                continue;
            }

            $end = $this->callEnd($tokens, $i + 2, $operator);

            return $end < $lastEnd ? $end : null;
        }

        return null;
    }

    /**
     * The index after `(…)` when a call's arguments start at $i, else $i.
     *
     * @param  list<Token>  $tokens
     */
    private function callEnd(array $tokens, int $i, int $limit): int
    {
        if (! isset($tokens[$i]) || ! $tokens[$i]->test(Token::PUNCTUATION_TYPE, '(')) {
            return $i;
        }

        $depth = 0;

        for ($j = $i; $j < $limit; $j++) {
            if ($tokens[$j]->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                $depth++;
            } elseif ($tokens[$j]->test(Token::PUNCTUATION_TYPE, [')', ']', '}']) && --$depth === 0) {
                return $j + 1;
            }
        }

        return $i;
    }

    /**
     * The name, or the name with a number added, that no variable in the template uses yet.
     *
     * @param  list<Token>  $tokens
     * @param  list<string>  $taken  Names already picked for the same fix
     */
    private function unusedVariableName(array $tokens, string $name, array $taken = []): string
    {
        $used = array_fill_keys($taken, true);

        foreach ($tokens as $i => $token) {
            if (
                ! $token->test(Token::NAME_TYPE)
                || ($i > 0 && $tokens[$i - 1]->test(Token::PUNCTUATION_TYPE, ['.', '|']))
                // A hash key, such as `image` in `{ image: … }`
                || ($i > 0 && $tokens[$i - 1]->test(Token::PUNCTUATION_TYPE, ['{', ',']) && isset($tokens[$i + 1]) && $tokens[$i + 1]->test(Token::PUNCTUATION_TYPE, ':'))
            ) {
                continue;
            }

            $used[(string) $token->getValue()] = true;

        }

        $candidate = $name;

        for ($n = 2; isset($used[$candidate]); $n++) {
            $candidate = $name.$n;
        }

        return $candidate;
    }

    /**
     * The index just after the last query method call on the left of `??`, when
     * everything before it is one balanced chain; otherwise the end of the left side.
     *
     * @param  list<Token>  $tokens
     */
    private function findQueryEnd(array $tokens, int $start, int $operator): int
    {
        if (! $tokens[$start]->test(Token::NAME_TYPE)) {
            return $operator;
        }

        $end = $operator;

        for ($i = $start; $i < $operator - 1; $i++) {
            if (! $tokens[$i]->test(Token::PUNCTUATION_TYPE, '.') || ! $tokens[$i + 1]->test(Token::NAME_TYPE, self::QUERY_METHODS)) {
                continue;
            }

            $end = $i + 2;

            if (isset($tokens[$end]) && $tokens[$end]->test(Token::PUNCTUATION_TYPE, '(')) {
                $depth = 0;

                for ($j = $end; $j < $operator; $j++) {
                    if ($tokens[$j]->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                        $depth++;
                    } elseif ($tokens[$j]->test(Token::PUNCTUATION_TYPE, [')', ']', '}']) && --$depth === 0) {
                        $end = $j + 1;
                        break;
                    }
                }
            }
        }

        // Only split when the query is a whole chain of its own: no brackets left open.
        $depth = 0;

        for ($i = $start; $i < $end; $i++) {
            if ($tokens[$i]->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                $depth++;
            } elseif ($tokens[$i]->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                $depth--;
            }
        }

        return $depth === 0 ? $end : $operator;
    }

    /**
     * The variable name when the whole `??` expression is the value of `{% set name = … %}`.
     *
     * @param  list<Token>  $tokens
     */
    private function setVariable(array $tokens, int $start, int $end): ?string
    {
        if (
            $start >= 4
            && $tokens[$start - 1]->test(Token::OPERATOR_TYPE, '=')
            && $tokens[$start - 2]->test(Token::NAME_TYPE)
            && $tokens[$start - 3]->test(Token::NAME_TYPE, 'set')
            && $tokens[$start - 4]->test(Token::BLOCK_START_TYPE)
            && isset($tokens[$end])
            && $tokens[$end]->test(Token::BLOCK_END_TYPE)
        ) {
            return (string) $tokens[$start - 2]->getValue();
        }

        return null;
    }

    /**
     * A variable name for the query result: the last field in the chain, such as
     * `image` for `block.image.eagerly().one()`.
     *
     * @param  list<Token>  $tokens
     */
    private function variableName(array $tokens, int $start, int $end): string
    {
        $name = 'result';

        // A group such as `(entry.things.all()|first).title` has no field to name it after.
        if (! $tokens[$start]->test(Token::NAME_TYPE)) {
            return $name;
        }

        for ($i = $start + 1; $i < $end; $i++) {
            if (
                $tokens[$i]->test(Token::NAME_TYPE)
                && $tokens[$i - 1]->test(Token::PUNCTUATION_TYPE, '.')
                && ! (isset($tokens[$i + 1]) && $tokens[$i + 1]->test(Token::PUNCTUATION_TYPE, '('))
                && ! $tokens[$i]->test(Token::NAME_TYPE, self::QUERY_METHODS)
            ) {
                $name = (string) $tokens[$i]->getValue();
            }
        }

        return $name;
    }

    /**
     * The index just after the right side of `??`. `??` binds more tightly than
     * every other binary operator and is right-associative, so the right side ends
     * at the first other operator, or where the enclosing expression ends.
     *
     * @param  list<Token>  $tokens
     */
    private function findRightOperandEnd(array $tokens, int $from): int
    {
        $depth = 0;

        for ($i = $from; isset($tokens[$i]); $i++) {
            $token = $tokens[$i];

            if (in_array($token->getType(), [Token::VAR_END_TYPE, Token::BLOCK_END_TYPE, Token::EOF_TYPE], true)) {
                return $i;
            }

            if ($token->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                $depth++;
            } elseif ($token->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                if ($depth === 0) {
                    return $i;
                }
                $depth--;
            } elseif (
                $depth === 0
                && $i > $from
                && ($token->test(Token::PUNCTUATION_TYPE, [',', ':', '?']) || ($token->test(Token::OPERATOR_TYPE) && ! $token->test(Token::OPERATOR_TYPE, '??')))
            ) {
                return $i;
            }
        }

        return $i;
    }

    /**
     * @return list<Token>
     */
    private function tokenize(string $contents, string $filePath): array
    {
        $this->lexer ??= new Lexer(new Environment(new ArrayLoader));

        try {
            $stream = $this->lexer->tokenize(new Source($contents, basename($filePath), $filePath));
        } catch (SyntaxError) {
            return [];
        }

        $tokens = [];

        while (true) {
            $token = $stream->getCurrent();
            $tokens[] = $token;

            if ($token->getType() === Token::EOF_TYPE) {
                return $tokens;
            }

            $stream->next();
        }
    }

    /**
     * Walks back from `??` over the postfix expression on its left: a variable,
     * literal or group followed by attributes, method calls, subscripts and filters.
     * Every other operator binds less tightly than `??`, so that is the whole left side.
     *
     * @param  list<Token>  $tokens
     */
    private function findLeftOperandStart(array $tokens, int $operator): int
    {
        $start = $operator;
        $i = $operator - 1;

        while ($i >= 0) {
            $token = $tokens[$i];

            if ($token->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                $open = $this->findOpeningBracket($tokens, $i);

                if ($open === null) {
                    break;
                }

                $start = $open;
                $i = $open - 1;

                // A call (`name(…)`) or a chained subscript (`a[0][1]`) continues
                // the expression; a group or literal (`(…)`, `[…]`, `{…}`) starts it.
                if ($i >= 0 && ($this->isChainName($tokens, $i) || $tokens[$i]->test(Token::PUNCTUATION_TYPE, [')', ']']))) {
                    continue;
                }

                break;
            }

            if ($token->test(Token::NAME_TYPE) || $token->test(Token::NUMBER_TYPE)) {
                // The name right after `{%` is the tag, not part of the expression.
                if ($i > 0 && $tokens[$i - 1]->test(Token::BLOCK_START_TYPE)) {
                    break;
                }

                $start = $i;
                $i--;

                if ($i >= 0 && $tokens[$i]->test(Token::PUNCTUATION_TYPE, ['.', '|'])) {
                    $start = $i;
                    $i--;

                    continue;
                }

                break;
            }

            if ($token->test(Token::STRING_TYPE)) {
                $start = $i;
            }

            break;
        }

        return $start;
    }

    /**
     * @param  list<Token>  $tokens
     */
    private function isChainName(array $tokens, int $i): bool
    {
        return $tokens[$i]->test(Token::NAME_TYPE)
            && ! ($i > 0 && $tokens[$i - 1]->test(Token::BLOCK_START_TYPE));
    }

    /**
     * @param  list<Token>  $tokens
     */
    private function findOpeningBracket(array $tokens, int $close): ?int
    {
        $depth = 0;

        for ($i = $close; $i >= 0; $i--) {
            if ($tokens[$i]->test(Token::PUNCTUATION_TYPE, [')', ']', '}'])) {
                $depth++;
            } elseif ($tokens[$i]->test(Token::PUNCTUATION_TYPE, ['(', '[', '{'])) {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            } elseif (in_array($tokens[$i]->getType(), [Token::BLOCK_START_TYPE, Token::VAR_START_TYPE], true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The query method called last in the left side of `??`, if any.
     *
     * @param  list<Token>  $tokens
     */
    private function findQueryMethod(array $tokens, int $start, int $end): ?string
    {
        $found = null;

        for ($i = $start; $i < $end - 1; $i++) {
            if (
                $tokens[$i]->test(Token::PUNCTUATION_TYPE, '.')
                && $tokens[$i + 1]->test(Token::NAME_TYPE, self::QUERY_METHODS)
            ) {
                $found = (string) $tokens[$i + 1]->getValue();
            }
        }

        return $found;
    }

    /**
     * Whether the right side of `??` is `null` after one()/nth(), or `[]` after all().
     *
     * @param  list<Token>  $tokens
     */
    private function isRedundantFallback(array $tokens, int $from, string $method): bool
    {
        // The fallback only adds nothing when the query method is the last step.
        $i = $from - 2;

        if ($i >= 0 && $tokens[$i]->test(Token::PUNCTUATION_TYPE, ')')) {
            $i = ($this->findOpeningBracket($tokens, $i) ?? 0) - 1;
        }

        if ($i < 1 || ! $tokens[$i]->test(Token::NAME_TYPE, $method) || ! $tokens[$i - 1]->test(Token::PUNCTUATION_TYPE, '.')) {
            return false;
        }

        $fallback = $this->fallbackTokens($tokens, $from);

        return match ($method) {
            'one', 'nth' => count($fallback) === 1 && $fallback[0]->test(Token::NAME_TYPE, ['null', 'none']),
            'all', 'ids', 'column' => count($fallback) === 2 && $fallback[0]->test(Token::PUNCTUATION_TYPE, '[') && $fallback[1]->test(Token::PUNCTUATION_TYPE, ']'),
            default => false,
        };
    }

    /**
     * The tokens of a simple right side of `??`, up to the end of the expression.
     *
     * @param  list<Token>  $tokens
     * @return list<Token>
     */
    private function fallbackTokens(array $tokens, int $from): array
    {
        $fallback = [];

        for ($i = $from; isset($tokens[$i]) && count($fallback) < 3; $i++) {
            if (in_array($tokens[$i]->getType(), [Token::VAR_END_TYPE, Token::BLOCK_END_TYPE, Token::EOF_TYPE], true) || $tokens[$i]->test(Token::PUNCTUATION_TYPE, [')', ',', ':', '}'])) {
                break;
            }

            $fallback[] = $tokens[$i];
        }

        return $fallback;
    }

    /**
     * The tokens as they are written in the template, or rebuilt from the tokens
     * when they cannot be found.
     *
     * @param  list<Token>  $tokens
     */
    private function source(array $tokens): string
    {
        if ($tokens === []) {
            return '';
        }

        $parts = [];
        $group = 0;

        foreach ($tokens as $token) {
            $value = preg_quote((string) $token->getValue(), '/');

            $parts[] = match (true) {
                $token->test(Token::BLOCK_START_TYPE) => '\{%[-~]?',
                $token->test(Token::BLOCK_END_TYPE) => '[-~]?%\}',
                $token->test(Token::VAR_START_TYPE) => '\{\{[-~]?',
                $token->test(Token::VAR_END_TYPE) => '[-~]?\}\}',
                // Either quote, the same one at both ends
                $token->test(Token::STRING_TYPE) => sprintf('([\'"])%s\%d', $value, ++$group),
                default => $value,
            };
        }

        $pattern = implode('\s*', $parts);

        // Search from the start of the line the first token is on.
        $offset = 0;

        for ($line = 1; $line < $tokens[0]->getLine(); $line++) {
            $next = strpos($this->contents, "\n", $offset);

            if ($next === false) {
                break;
            }

            $offset = $next + 1;
        }

        if (preg_match('/'.$pattern.'/', $this->contents, $match, 0, $offset) === 1) {
            return $match[0];
        }

        return $this->render($tokens);
    }

    /**
     * @param  list<Token>  $tokens
     */
    private function render(array $tokens): string
    {
        $code = '';

        foreach ($tokens as $token) {
            $value = (string) $token->getValue();

            $code .= match (true) {
                $token->test(Token::STRING_TYPE) => "'".addcslashes($value, "'\\")."'",
                $token->test(Token::OPERATOR_TYPE), $token->test(Token::ARROW_TYPE) => ' '.$value.' ',
                $token->test(Token::PUNCTUATION_TYPE, [',', ':']) => $value.' ',
                default => $value,
            };
        }

        return $code;
    }
}
