# Element queries before `??` in Twig

Identifier: `craftcms.twigNullCoalesceQuery`

## The problem

Twig compiles `a ?? b` to `(a is defined and a is not null) ? a : b` unless `a`
is a plain variable, so it evaluates the left side twice when it is not null.
An element query on the left of `??` runs twice:

```twig
{# Two identical queries when the block has an image #}
{% set image = block.image.one() ?? fallbackImage %}
```

The rule reports a `??` whose left side calls `all`, `one`, `nth`, `ids`,
`count`, `exists`, `collect`, `column`, `scalar`, `sum`, `average`, `min` or
`max`, with or without parentheses.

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

1. Take every error with the identifier `craftcms.twigNullCoalesceQuery`. The
   message gives the file, the line, and after "Fix:" the exact text to
   replace and what to replace it with.
2. Apply each fix as given. Where the fix says to add a `{% set %}` "right
   before the tag that contains it", put it before the start of that whole
   `{% … %}` or `{{ … }}` tag, which can begin on an earlier line than the one
   reported, and inside the same `{% for %}`, `{% if %}` or block as the tag.
3. Keep what the template renders the same:
   - Drop `?? null` or `?? []` only when the variable at the start of the
     expression is always defined there, such as `entry`, `block` or a loop
     variable. If it may be undefined, for example an optional variable passed
     to an include, keep the fallback and set the query result to a variable
     first instead.
   - Do not overwrite a variable that is read again later in the template
     with a different meaning.
   - Where one line has several `??` with queries, every one is reported
     separately. Give each query its own `{% set %}`.
4. Run PHPStan again and repeat until no `craftcms.twigNullCoalesceQuery`
   errors remain. Do not add these errors to an ignore list or the baseline.

The rule cannot see what a variable holds. A field eager-loaded with `.with()`
returns a collection, and `.one()` on it runs no query. Applying the fix there
is still harmless, so apply it rather than ignoring the error.
