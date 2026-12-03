# Element queries before `??` in Twig

Identifier: `craftcms.twigNullCoalesceQuery`

## The problem

Twig compiles `a ?? b` to `(a is defined and a is not null) ? a : b` unless `a`
is a plain variable, so it evaluates the left side for each check and again for
the value. An element query on the left of `??` runs more than once: twice for
`block.image.one() ?? x`, three times for `block.image.one().url ?? x`.

```twig
{# Two identical queries when the block has an image #}
{% set image = block.image.one() ?? fallbackImage %}
```

The rule reports a `??` whose left side calls `all`, `one`, `ids` or `collect`,
with or without parentheses, or `nth`, `count`, `exists`, `column`, `scalar`,
`sum`, `average`, `min` or `max` with parentheses. Without parentheses, such as
`field.min` or `settings.max`, those are usually fields or settings, not queries.

## The fix

Run the query once, store the result in a variable, and use the variable with
`??`. A plain variable on the left of `??` is evaluated once.

```twig
{% set image = block.image.one() %}
{% set image = image ?? fallbackImage %}
```

`one()` and `nth()` already return `null` when nothing matches, and `all()`
returns an empty array, so a `?? null` or `?? []` after them can go:

```twig
{# Before #}
{% set image = block.image.one() ?? null %}
{# After #}
{% set image = block.image.one() %}
```

Each error message ends with the exact rewrite for that line, quoted from the
template as written.

## Instructions for coding agents

If you are an agent that got this error, for example from a pre-commit check:

1. Take the errors with the identifier `craftcms.twigNullCoalesceQuery`. Each
   message gives the file, the line, and after "Fix:" the exact text to
   replace, quoted as written in the template, and what to replace it with.
   Apply it literally.
2. Fix one error per line at a time, then run PHPStan again. Several `??` on
   one line are reported separately, and their fixes overlap: after the first
   fix the next error shows the rewritten line. When a message says to fix the
   error for an earlier `??` on the line first, do that and run PHPStan again.
3. Where a fix says to add a `{% set %}` before a tag, it names that tag and
   the line it starts on, which can be earlier than the reported line. For an
   `{% elseif %}` that is the `{% if %}` it belongs to.
4. When the quoted code spans several lines in the template, the message says
   so and shows it on one line, with each line break and its indentation as a
   single space. Match it in the template ignoring those whitespace
   differences. The replacement can be on one line.
5. Keep what the template renders, and which queries run, the same:
   - `??` also guards against `null` and undefined values earlier in the
     expression. The message names the variable the expression starts from;
     when that variable can be `null` or undefined there, use the guarded
     form the message gives (`(x ?? null) ? x.field.one() : null`), which also
     works with `strict_variables` (devMode). `entry` on an entry page and a
     block inside its own block template are always set.
   - When the expression only runs under a condition (`? :`, `and`, `or`,
     `?:`, the right of another `??`, or an `{% elseif %}` after earlier
     branches), the fix guards the new `{% set %}` with all of those
     conditions (`{% set image = cond ? query : null %}`), so the query still
     only runs when it did before. Keep that guard.
   - Use the variable names the fix gives. They are not used anywhere in the
     template, and never Craft's global or route variables such as `entry`, so
     the new variable cannot change what the rest of the template, its
     includes or its parent template read.
6. Some code cannot be rewritten mechanically. Then the message says "rewrite
   this one by hand" and why: a query inside an arrow function (`=>`), in a
   `{% case %}`, in a condition that runs a query itself, in a tag that a
   `{% set %}` cannot go before, or code the rule cannot quote exactly.
   Rewrite it so the query runs once, and only when it ran before, for example
   with a `{% for %}` loop instead of `map`/`filter`, or `{% if %}`/`{% elseif %}`
   instead of `{% switch %}`, then run PHPStan again.
7. Repeat until no `craftcms.twigNullCoalesceQuery` errors remain. Do not add
   these errors to an ignore list or the baseline.

The rule cannot see what a variable holds. A field eager-loaded with `.with()`
returns a collection, and `.one()` on it runs no query. Applying the fix there
is still harmless, so apply it rather than ignoring the error.
