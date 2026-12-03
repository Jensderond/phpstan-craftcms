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

    private ?Lexer $lexer = null;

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

            $expression = $this->render(array_slice($tokens, $start, $index - $start));

            $builder = RuleErrorBuilder::message(sprintf(
                'Element query "%s" runs twice: Twig evaluates the left side of ?? once to compare it with null and again for its value.',
                $expression,
            ))
                ->file($filePath)
                ->line($token->getLine())
                ->identifier('craftcms.twigNullCoalesceQuery');

            $builder = $this->isRedundantFallback($tokens, $index + 1, $method)
                ? $builder->tip(sprintf('%s() already returns %s, so drop the "?? %s".', $method, $method === 'one' || $method === 'nth' ? 'null when nothing matches' : 'an empty array', $this->render($this->fallbackTokens($tokens, $index + 1))))
                : $builder->tip('Set the query result to a variable first, and use the variable with ??.');

            $errors[] = $builder->build();
        }

        return $errors;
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
