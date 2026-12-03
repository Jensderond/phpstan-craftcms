<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Rule;

use Exception;
use Jensderond\PhpstanCraftcms\Helper\TwigNullCoalesceFix;
use Jensderond\PhpstanCraftcms\Helper\TwigTemplateFinder;
use Jensderond\PhpstanCraftcms\Helper\TwigTokens;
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
 * Reports element queries that run more than once because they are on the left side of Twig's `??` or `?:`.
 *
 * Twig compiles `a ?? b` to `(a is defined and a is not null) ? a : b` unless `a`
 * is a plain variable, so the left side is evaluated for each check and again
 * for the value. With an element query there, such as `block.image.one() ?? null`,
 * that is two or three identical database queries.
 *
 * Twig compiles `a ?: b` to `a ? a : b`, so the left side is evaluated again
 * for the value whenever it is truthy: `block.mobileImage.one() ?: block.image.one()`
 * runs the first query twice when the block has a mobile image. These errors
 * have an identifier of their own, so that a project can ignore them separately.
 *
 * @implements Rule<CollectedDataNode>
 */
final class TwigNullCoalesceQueryRule implements Rule
{
    /**
     * The rule's documentation, with instructions for coding agents.
     */
    private const DOCS_URL = 'https://github.com/jensderond/phpstan-craftcms/blob/master/docs/rules/twig-null-coalesce-query.md';

    /**
     * The documentation of the `?:` errors, with instructions for coding agents.
     */
    private const ELVIS_DOCS_URL = 'https://github.com/jensderond/phpstan-craftcms/blob/master/docs/rules/twig-elvis-query.md';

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

        // `??`, or `?:`, which can be written `? :`
        if ($contents === false || preg_match('/\?\?|\?\s*:/', $contents) !== 1) {
            return [];
        }

        // As the lexer does, so that the tokens can be found in the source.
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);

        try {
            $found = $this->find($contents, $filePath);
        } catch (Exception) {
            // Such as a token type that a later Twig version adds: skip this
            // template rather than fail the whole PHPStan run.
            return [];
        }

        $errors = [];
        $perTag = array_count_values(array_column($found, 1));

        foreach ($found as [$line, $tag, $query, $suggestion, $elvis]) {
            if ($perTag[$tag] > 1) {
                $suggestion .= sprintf(' This tag has %d of these errors: apply one fix to it, then run PHPStan again for the next, as each fix changes the tag.', $perTag[$tag]);
            }

            if ($elvis) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Element query "%s" runs more than once: Twig evaluates the left side of ?: to test it and, when it is truthy, again for its value. Fix: %s Instructions: %s',
                    $query,
                    $suggestion,
                    self::ELVIS_DOCS_URL,
                ))
                    ->file($filePath)
                    ->line($line)
                    ->identifier('craftcms.twigElvisQuery')
                    ->tip('Twig compiles "a ?: b" to "a ? a : b", so a query on the left runs again whenever its result is truthy. The fix in the message runs it once and keeps the output the same.')
                    ->build();

                continue;
            }

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Element query "%s" runs more than once: Twig evaluates the left side of ?? for its checks and again for its value. Fix: %s Instructions: %s',
                $query,
                $suggestion,
                self::DOCS_URL,
            ))
                ->file($filePath)
                ->line($line)
                ->identifier('craftcms.twigNullCoalesceQuery')
                ->tip('Twig compiles "a ?? b" to "(a is defined and a is not null) ? a : b" unless a is a plain variable, so a query on the left runs for each check and again for the value. The fix in the message runs it once and keeps the output the same.')
                ->build();
        }

        return $errors;
    }

    /**
     * @return list<array{int, int, string, string, bool}> The line, the tag start, the query and the fix of each error, and whether it is for `?:`
     */
    private function find(string $contents, string $filePath): array
    {
        $tokens = new TwigTokens($contents, $this->tokenize($contents, $filePath));
        $fix = new TwigNullCoalesceFix($tokens);
        $found = [];

        foreach ($tokens->tokens as $index => $token) {
            if ($tokens->is($index, Token::OPERATOR_TYPE, '??')) {
                $described = $fix->describe($index);
                $elvis = false;
            } elseif ($tokens->isElvis($index)) {
                $described = $fix->describeElvis($index);
                $elvis = true;
            } else {
                continue;
            }

            if ($described !== null) {
                $found[] = [$token->getLine(), $tokens->tagStart($index), ...$described, $elvis];
            }
        }

        return $found;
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

            if ($token->test(Token::EOF_TYPE)) {
                return $tokens;
            }

            $stream->next();
        }
    }
}
