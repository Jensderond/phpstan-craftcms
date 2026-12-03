<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Helper;

use LogicException;
use Twig\Lexer;
use Twig\Token;

/**
 * The tokens of a Twig template, with where each one is in the source, and
 * helpers to walk the expressions they make up without a parser.
 */
final class TwigTokens
{
    /**
     * Element query methods that run a database query, also when written without
     * parentheses (`block.image.one`).
     */
    private const QUERY_PROPERTIES = ['one', 'all', 'ids', 'collect'];

    /**
     * Element query methods that run a database query only as a call: without
     * parentheses, `field.min` or `settings.max` is usually a field or setting.
     */
    private const QUERY_CALLS = ['nth', 'count', 'exists', 'column', 'scalar', 'sum', 'average', 'min', 'max'];

    /**
     * Operators that Twig 3.21 and later lex as operator tokens, and earlier
     * versions as punctuation. They are punctuation here on every version.
     */
    private const PUNCTUATION_OPERATORS = ['.', '?.', '(', '[', '|', '?'];

    /**
     * Start and end offset of each token in the source, for the tokens that could be found.
     *
     * @var array<int, array{int, int}>
     */
    private array $offsets = [];

    /**
     * @var list<Token>
     */
    public readonly array $tokens;

    /**
     * The type of each token. Token::getType() is deprecated since Twig 3.19.
     *
     * @var list<int>
     */
    private array $types = [];

    /**
     * Token types by their short name, such as `NAME_TYPE`.
     *
     * @var array<string, int>|null
     */
    private static ?array $typesByName = null;

    /**
     * @param  list<Token>  $tokens
     */
    public function __construct(
        public readonly string $source,
        array $tokens,
    ) {
        $normalized = [];

        foreach ($tokens as $token) {
            $type = self::typeOf($token);

            if ($type === Token::OPERATOR_TYPE && in_array($token->getValue(), self::PUNCTUATION_OPERATORS, true)) {
                $type = Token::PUNCTUATION_TYPE;
                $token = new Token($type, $token->getValue(), $token->getLine());
            }

            $normalized[] = $token;
            $this->types[] = $type;
        }

        $this->tokens = $normalized;
        $this->locate();
    }

    /**
     * The type of $token, without Token::getType(), which is deprecated since
     * Twig 3.19: from its string form, such as `NAME_TYPE(entry)`.
     */
    private static function typeOf(Token $token): int
    {
        if (self::$typesByName === null) {
            self::$typesByName = [];

            for ($type = Token::EOF_TYPE; $type <= Token::SPREAD_TYPE; $type++) {
                self::$typesByName[Token::typeToString($type, true)] = $type;
            }
        }

        return self::$typesByName[strstr((string) $token, '(', true)] ?? throw new LogicException('Unknown Twig token: '.$token);
    }

    public function at(int $i): Token
    {
        return $this->tokens[$i];
    }

    public function has(int $i): bool
    {
        return $i >= 0 && isset($this->tokens[$i]);
    }

    /**
     * @param  string|list<string>|null  $values
     */
    public function is(int $i, int $type, string|array|null $values = null): bool
    {
        if (! $this->has($i)) {
            return false;
        }

        $value = $this->tokens[$i]->getValue();

        // Twig 3.21 and later lex `=>` as an operator.
        if ($type === Token::ARROW_TYPE && $this->types[$i] === Token::OPERATOR_TYPE && $value === '=>') {
            return true;
        }

        return $this->types[$i] === $type && ($values === null || in_array($value, (array) $values, true));
    }

    /**
     * Whether $i is `.` or the null-safe `?.` of Twig 3.21 and later.
     */
    public function isDot(int $i): bool
    {
        return $this->is($i, Token::PUNCTUATION_TYPE, ['.', '?.']);
    }

    /**
     * Where token $i starts in the source, or null when it cannot be found.
     */
    public function offset(int $i): ?int
    {
        return $this->offsets[$i][0] ?? null;
    }

    /**
     * Whether $i opens a group: a bracket, or the `#{` of a string
     * interpolation, which is an expression boundary like a bracket.
     */
    public function isOpener(int $i): bool
    {
        return $this->is($i, Token::PUNCTUATION_TYPE, ['(', '[', '{']) || $this->is($i, Token::INTERPOLATION_START_TYPE);
    }

    /**
     * Whether $i closes a group: a bracket, or the `}` that ends a string interpolation.
     */
    public function isCloser(int $i): bool
    {
        return $this->is($i, Token::PUNCTUATION_TYPE, [')', ']', '}']) || $this->is($i, Token::INTERPOLATION_END_TYPE);
    }

    public function isTagStart(int $i): bool
    {
        return $this->is($i, Token::VAR_START_TYPE) || $this->is($i, Token::BLOCK_START_TYPE);
    }

    public function isTagEnd(int $i): bool
    {
        return $this->is($i, Token::VAR_END_TYPE) || $this->is($i, Token::BLOCK_END_TYPE) || $this->is($i, Token::EOF_TYPE);
    }

    /**
     * Whether $i is the `.` of a query method call, such as `.one()`, `.one` or `.count()`.
     */
    public function isQueryCall(int $i): bool
    {
        if (! $this->isDot($i)) {
            return false;
        }

        return $this->is($i + 1, Token::NAME_TYPE, self::QUERY_PROPERTIES)
            || ($this->is($i + 1, Token::NAME_TYPE, self::QUERY_CALLS) && $this->is($i + 2, Token::PUNCTUATION_TYPE, '('));
    }

    /**
     * Whether $i is the `.` before the name of a query method, with or without
     * parentheses, such as `.count` or `.exists`: that may run a query even
     * where isQueryCall() does not report it.
     */
    public function isQueryName(int $i): bool
    {
        return $this->isDot($i) && $this->is($i + 1, Token::NAME_TYPE, [...self::QUERY_PROPERTIES, ...self::QUERY_CALLS]);
    }

    /**
     * The query method called last between $from and $to, at any depth.
     */
    public function queryMethod(int $from, int $to): ?string
    {
        $found = null;

        for ($i = $from; $i < $to - 1; $i++) {
            if ($this->isQueryCall($i)) {
                $found = (string) $this->tokens[$i + 1]->getValue();
            }
        }

        return $found;
    }

    public function containsQuery(int $from, int $to): bool
    {
        return $this->queryMethod($from, $to) !== null;
    }

    /**
     * The index after the bracket that closes the one at $open.
     */
    public function groupEnd(int $open): ?int
    {
        $depth = 0;

        for ($i = $open; $this->has($i) && ! $this->isTagEnd($i); $i++) {
            if ($this->isOpener($i)) {
                $depth++;
            } elseif ($this->isCloser($i) && --$depth === 0) {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * The index of the bracket that opens the one at $close.
     */
    public function groupStart(int $close): ?int
    {
        $depth = 0;

        for ($i = $close; $i >= 0; $i--) {
            if ($this->isCloser($i)) {
                $depth++;
            } elseif ($this->isOpener($i)) {
                if (--$depth === 0) {
                    return $i;
                }
            } elseif ($this->isTagStart($i)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The index of the bracket that opens the group $i is in.
     */
    public function enclosingOpener(int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($this->isCloser($j)) {
                $j = $this->groupStart($j);

                if ($j === null) {
                    return null;
                }
            } elseif ($this->isOpener($j)) {
                return $j;
            } elseif ($this->isTagStart($j)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The `{{` or `{%` of the tag $i is in.
     */
    public function tagStart(int $i): int
    {
        for ($j = $i; $j > 0; $j--) {
            if ($this->isTagStart($j)) {
                return $j;
            }
        }

        return 0;
    }

    /**
     * The `}}` or `%}` of the tag that starts at $start.
     */
    public function tagEnd(int $start): int
    {
        for ($j = $start + 1; $this->has($j); $j++) {
            if ($this->isTagEnd($j)) {
                return $j;
            }
        }

        return count($this->tokens) - 1;
    }

    /**
     * The name of the block tag that starts at $start, such as `if`, or null for `{{ … }}`.
     */
    public function tagName(int $start): ?string
    {
        return $this->is($start, Token::BLOCK_START_TYPE) && $this->is($start + 1, Token::NAME_TYPE)
            ? (string) $this->tokens[$start + 1]->getValue()
            : null;
    }

    /**
     * Whether the `:` at $i separates a hash key from its value (`{key: …}`,
     * `{(expr): …}`), or a named argument from its value (`f(name: …)`).
     */
    public function isHashColon(int $i): bool
    {
        if (! $this->is($i, Token::PUNCTUATION_TYPE, ':')) {
            return false;
        }

        if ($this->is($i - 1, Token::NAME_TYPE) || $this->is($i - 1, Token::STRING_TYPE) || $this->is($i - 1, Token::NUMBER_TYPE)) {
            $before = $i - 2;
        } elseif ($this->is($i - 1, Token::PUNCTUATION_TYPE, ')')) {
            $before = ($this->groupStart($i - 1) ?? 0) - 1;
        } else {
            return false;
        }

        if ($this->is($before, Token::PUNCTUATION_TYPE, ['{', ','])) {
            return true;
        }

        // A named argument: right after the `(` of a call
        return $this->is($i - 1, Token::NAME_TYPE) && $this->is($before, Token::PUNCTUATION_TYPE, '(') && $this->is($before - 1, Token::NAME_TYPE);
    }

    /**
     * Whether the name at $i is a variable: not an attribute, filter, function, test or hash key.
     */
    public function isVariable(int $i): bool
    {
        return $this->is($i, Token::NAME_TYPE)
            && ! $this->is($i - 1, Token::PUNCTUATION_TYPE, ['.', '?.', '|'])
            && ! $this->is($i - 1, Token::OPERATOR_TYPE, ['is', 'is not'])
            && ! $this->is($i - 1, Token::BLOCK_START_TYPE)
            && ! $this->is($i + 1, Token::PUNCTUATION_TYPE, '(')
            && ! ($this->is($i - 1, Token::PUNCTUATION_TYPE, ['{', ',']) && $this->is($i + 1, Token::PUNCTUATION_TYPE, ':'));
    }

    /**
     * @return list<string> Names used as variables between $from and $to
     */
    public function variables(int $from, int $to): array
    {
        $names = [];

        for ($i = $from; $i < $to; $i++) {
            if ($this->isVariable($i)) {
                $names[] = (string) $this->tokens[$i]->getValue();
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Walks back from `??` over the postfix expression on its left: a variable,
     * literal or group followed by attributes, method calls, subscripts and filters.
     * Every other operator binds less tightly than `??`, so that is the whole left side.
     */
    public function leftOperandStart(int $operator): int
    {
        $start = $operator;
        $i = $operator - 1;

        while ($i >= 0) {
            // A string with `#{…}` in it is not part of a chain.
            if ($this->is($i, Token::INTERPOLATION_END_TYPE)) {
                break;
            }

            if ($this->isCloser($i)) {
                $open = $this->groupStart($i);

                if ($open === null) {
                    break;
                }

                $start = $open;
                $i = $open - 1;

                // A call (`name(…)`) or a chained subscript (`a[0][1]`) continues
                // the expression; a group or literal (`(…)`, `[…]`, `{…}`) starts it.
                if (($this->is($i, Token::NAME_TYPE) && ! $this->is($i - 1, Token::BLOCK_START_TYPE)) || $this->is($i, Token::PUNCTUATION_TYPE, [')', ']'])) {
                    continue;
                }

                break;
            }

            if ($this->is($i, Token::NAME_TYPE) || $this->is($i, Token::NUMBER_TYPE)) {
                // The name right after `{%` is the tag, not part of the expression.
                if ($this->is($i - 1, Token::BLOCK_START_TYPE)) {
                    break;
                }

                $start = $i;
                $i--;

                if ($this->is($i, Token::PUNCTUATION_TYPE, ['.', '?.', '|'])) {
                    $start = $i;
                    $i--;

                    continue;
                }

                break;
            }

            if ($this->is($i, Token::STRING_TYPE)) {
                $start = $i;
            }

            break;
        }

        return $start;
    }

    /**
     * Whether $i is the Elvis operator `?:`: one operator token on Twig 3.21
     * and later (also when written `? :`), a `?` and a `:` before that.
     */
    public function isElvis(int $i): bool
    {
        return $this->is($i, Token::OPERATOR_TYPE, ['?:', '? :'])
            || ($this->is($i, Token::PUNCTUATION_TYPE, '?') && $this->is($i + 1, Token::PUNCTUATION_TYPE, ':'));
    }

    /**
     * The index just after the Elvis operator at $i.
     */
    public function afterElvis(int $i): int
    {
        return $this->is($i, Token::OPERATOR_TYPE) ? $i + 1 : $i + 2;
    }

    /**
     * The `?:` that ends right before $i, or null.
     */
    public function elvisBefore(int $i): ?int
    {
        if ($this->is($i - 1, Token::OPERATOR_TYPE, ['?:', '? :'])) {
            return $i - 1;
        }

        return $this->isElvis($i - 2) && $this->is($i - 2, Token::PUNCTUATION_TYPE) ? $i - 2 : null;
    }

    /**
     * Walks back from `?:` over the expression on its left. `?:` binds less
     * tightly than every operator but the ternary `? :` and `=`, and is
     * right-associative, so the left side goes back to the start of the
     * expression ($floor), the enclosing group, an argument or hash entry, a
     * ternary `?` or `:`, an arrow function, or another `?:`.
     */
    public function elvisLeftOperandStart(int $operator, int $floor): int
    {
        for ($i = $operator - 1; $i >= $floor; $i--) {
            if ($this->isCloser($i)) {
                $open = $this->groupStart($i);

                if ($open === null) {
                    return $i + 1;
                }

                $i = $open;

                continue;
            }

            if (
                $this->isOpener($i)
                || $this->isTagStart($i)
                || $this->is($i, Token::PUNCTUATION_TYPE, [',', '?', ':'])
                || $this->is($i, Token::ARROW_TYPE)
                || $this->is($i, Token::OPERATOR_TYPE, ['?:', '? :', '='])
            ) {
                return $i + 1;
            }
        }

        return $floor;
    }

    /**
     * Whether the code between $from and $to is a chain of `?:` and the
     * operators that bind more tightly: no ternary, argument or hash entry
     * separator, arrow function or assignment outside brackets.
     */
    public function isElvisChain(int $from, int $to): bool
    {
        for ($i = $from; $i < $to; $i++) {
            if ($this->isOpener($i)) {
                $end = $this->groupEnd($i);

                if ($end === null) {
                    return false;
                }

                $i = $end - 1;

                continue;
            }

            if (
                $this->isCloser($i)
                || $this->is($i, Token::PUNCTUATION_TYPE, [',', '?', ':'])
                || $this->is($i, Token::ARROW_TYPE)
                || $this->is($i, Token::OPERATOR_TYPE, '=')
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The index just after the right side of `??`. `??` binds more tightly than
     * every other binary operator and is right-associative, so the right side ends
     * at the first other operator, or where the enclosing expression ends.
     */
    public function rightOperandEnd(int $from): int
    {
        $depth = 0;

        for ($i = $from; $this->has($i); $i++) {
            if ($this->isTagEnd($i)) {
                return $i;
            }

            if ($this->isOpener($i)) {
                $depth++;
            } elseif ($this->isCloser($i)) {
                if ($depth === 0) {
                    return $i;
                }
                $depth--;
            } elseif (
                $depth === 0
                && $i > $from
                && (
                    $this->is($i, Token::PUNCTUATION_TYPE, [',', ':', '?'])
                    || $this->is($i, Token::ARROW_TYPE)
                    || ($this->is($i, Token::OPERATOR_TYPE) && ! $this->is($i, Token::OPERATOR_TYPE, '??'))
                )
            ) {
                return $i;
            }
        }

        return $i;
    }

    /**
     * Splits a postfix expression into its parts: the variable, literal, group or
     * function call it starts with, then each `.attribute`, `.method(…)`,
     * `[subscript]` and `|filter(…)`.
     *
     * @return list<array{int, int}>|null Start and end index of each part, or null when it is not such a chain
     */
    public function chain(int $from, int $to): ?array
    {
        $parts = [];
        $i = $from;

        if ($this->is($i, Token::NAME_TYPE)) {
            $end = $this->is($i + 1, Token::PUNCTUATION_TYPE, '(') ? $this->groupEnd($i + 1) : $i + 1;
        } elseif ($this->isOpener($i)) {
            $end = $this->groupEnd($i);
        } elseif (
            ($this->is($i, Token::STRING_TYPE) || $this->is($i, Token::NUMBER_TYPE))
            && ! $this->is($i + 1, Token::STRING_TYPE)
            && ! $this->is($i + 1, Token::INTERPOLATION_START_TYPE)
        ) {
            $end = $i + 1;
        } else {
            return null;
        }

        while ($end !== null && $end <= $to) {
            $parts[] = [$i, $end];
            $i = $end;

            if ($i === $to) {
                return $parts;
            }

            if ($this->is($i, Token::PUNCTUATION_TYPE, ['.', '?.', '|']) && ($this->is($i + 1, Token::NAME_TYPE) || $this->is($i + 1, Token::NUMBER_TYPE))) {
                $end = $this->is($i + 2, Token::PUNCTUATION_TYPE, '(') ? $this->groupEnd($i + 2) : $i + 2;
            } elseif ($this->is($i, Token::PUNCTUATION_TYPE, '[')) {
                $end = $this->groupEnd($i);
            } else {
                return null;
            }
        }

        return null;
    }

    /**
     * The code between token $from and token $to (exclusive), as written in the
     * template; null when it cannot be found exactly.
     */
    public function code(int $from, int $to): ?string
    {
        if ($to <= $from) {
            return '';
        }

        if (! isset($this->offsets[$from], $this->offsets[$to - 1])) {
            return null;
        }

        return substr($this->source, $this->offsets[$from][0], $this->offsets[$to - 1][1] - $this->offsets[$from][0]);
    }

    /**
     * The code between $from and $to on one line: as written when it is on one
     * line, otherwise with the whitespace between tokens shown as one space.
     * Null when it cannot be quoted, such as a string with a line break in it.
     */
    public function oneLine(int $from, int $to): ?string
    {
        $code = $this->code($from, $to);

        if ($code === null || ! str_contains($code, "\n")) {
            return $code;
        }

        $line = '';

        for ($i = $from; $i < $to; $i++) {
            $token = (string) $this->code($i, $i + 1);

            if (str_contains($token, "\n")) {
                return null;
            }

            if ($i > $from) {
                $gap = substr($this->source, $this->offsets[$i - 1][1], $this->offsets[$i][0] - $this->offsets[$i - 1][1]);

                if (trim($gap) !== '') {
                    // An inline comment
                    return null;
                }

                $line .= $gap === '' ? '' : ' ';
            }

            $line .= $token;
        }

        return $line;
    }

    public function spansLines(int $from, int $to): bool
    {
        return str_contains((string) $this->code($from, $to), "\n");
    }

    /**
     * The code rebuilt from the tokens on one line, for labels when the source cannot be quoted.
     */
    public function rebuild(int $from, int $to): string
    {
        $code = '';

        for ($i = $from; $i < $to; $i++) {
            $token = $this->tokens[$i];
            $value = (string) $token->getValue();

            $code .= match (true) {
                $this->is($i, Token::STRING_TYPE) => "'".addcslashes($value, "'\\\n\r\t")."'",
                $this->is($i, Token::OPERATOR_TYPE), $this->is($i, Token::ARROW_TYPE) => ' '.$value.' ',
                $this->is($i, Token::PUNCTUATION_TYPE, [',', ':']) => $value.' ',
                default => $value,
            };
        }

        return $code;
    }

    /**
     * Finds where each token is in the source. Stops at the first token it cannot
     * place exactly, so code() never quotes the wrong text.
     */
    private function locate(): void
    {
        $cursor = 0;
        $inTag = false;
        // For each string with `#{…}` in it that is open: 'string' while in its
        // text, 'interpolation' while in a `#{…}`.
        $strings = [];
        $stringStart = null;

        foreach ($this->tokens as $i => $token) {
            $type = $this->types[$i];

            if ($type === Token::EOF_TYPE) {
                return;
            }

            if ($type === Token::TEXT_TYPE) {
                // The text starts at the cursor, or after whitespace, comments and
                // {% verbatim %} or {% line %} tags there that the lexer skipped.
                // Searching for it instead could find it inside a comment.
                $value = (string) $token->getValue();

                while (substr($this->source, $cursor, strlen($value)) !== $value) {
                    if (preg_match('/\s|\{#.*?#\}|\{%[-~]?\s*(?:end)?verbatim\s*[-~]?%\}|\{%[-~]?\s*line\s+\d+\s*[-~]?%\}/As', $this->source, $match, 0, $cursor) !== 1) {
                        return;
                    }

                    $cursor += strlen($match[0]);
                }

                $this->offsets[$i] = [$cursor, $cursor + strlen($value)];
                $cursor += strlen($value);

                continue;
            }

            // The closing `"` of strings that end before this token
            while (end($strings) === 'string' && $type !== Token::STRING_TYPE && $type !== Token::INTERPOLATION_START_TYPE) {
                if (($this->source[$cursor] ?? '') !== '"' || ! isset($this->offsets[$i - 1])) {
                    return;
                }

                $this->offsets[$i - 1][1] = ++$cursor;
                array_pop($strings);
            }

            if (end($strings) !== 'string') {
                $gap = $inTag
                    ? '/(?:\s+|#[^\n]*)*/A'
                    : '/(?:\s+|\{#.*?#\}|\{%[-~]?\s*(?:end)?verbatim\s*[-~]?%\}|\{%[-~]?\s*line\s+\d+\s*[-~]?%\})*/As';
                preg_match($gap, $this->source, $match, 0, $cursor);
                $cursor += strlen($match[0] ?? '');

                // A string with `#{…}` in it: its parts are tokens of their own.
                if (
                    ($type === Token::STRING_TYPE || $type === Token::INTERPOLATION_START_TYPE)
                    && ($this->source[$cursor] ?? '') === '"'
                    && ($type === Token::INTERPOLATION_START_TYPE || preg_match(Lexer::REGEX_STRING, $this->source, $match, 0, $cursor) !== 1)
                ) {
                    $stringStart = $cursor++;
                    $strings[] = 'string';
                }
            }

            $pattern = match ($type) {
                Token::BLOCK_START_TYPE => '/\{%[-~]?/A',
                Token::VAR_START_TYPE => '/\{\{[-~]?/A',
                Token::BLOCK_END_TYPE => '/[-~]?%\}/A',
                Token::VAR_END_TYPE => '/[-~]?\}\}/A',
                Token::NUMBER_TYPE => Lexer::REGEX_NUMBER,
                Token::STRING_TYPE => end($strings) === 'string' ? Lexer::REGEX_DQ_STRING_PART : Lexer::REGEX_STRING,
                Token::INTERPOLATION_START_TYPE => '/#\{\s*/A',
                Token::INTERPOLATION_END_TYPE => '/\}/A',
                Token::OPERATOR_TYPE => '/'.implode('\s+', array_map(fn (string $word): string => preg_quote($word, '/'), explode(' ', (string) $token->getValue()))).'/A',
                default => '/'.preg_quote((string) $token->getValue(), '/').'/A',
            };

            if (preg_match($pattern, $this->source, $match, 0, $cursor) !== 1 || ($type === Token::STRING_TYPE && end($strings) === 'string' && $match[0] === '')) {
                return;
            }

            $this->offsets[$i] = [$stringStart ?? $cursor, $cursor + strlen($match[0])];
            $cursor += strlen($match[0]);
            $stringStart = null;

            match ($type) {
                Token::BLOCK_START_TYPE, Token::VAR_START_TYPE => $inTag = true,
                Token::BLOCK_END_TYPE, Token::VAR_END_TYPE => $inTag = false,
                Token::INTERPOLATION_START_TYPE => $strings[] = 'interpolation',
                Token::INTERPOLATION_END_TYPE => array_pop($strings),
                default => null,
            };
        }
    }
}
