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

1. Take the errors with the identifier `craftcms.twigNullCoalesceQuery`. Each
   message gives the file, the line, and after "Fix:" the exact text to
   replace, quoted as written in the template, and what to replace it with.
2. Fix one error per line at a time, then run PHPStan again. Several `??` on
   one line are reported separately, and their fixes overlap: after the first
   fix the next error shows the rewritten line.
3. Where a fix says to add a `{% set %}` before a tag, it names that tag and
   the line it starts on, which can be earlier than the reported line.
4. Keep what the template renders, and which queries run, the same:
   - `??` also guards against `null` and undefined values earlier in the
     expression. The message names the variable the expression starts from;
     when that variable can be `null` or undefined there, use the guarded
     form the message gives (`x ? x.field.one() : null`). `entry` on an entry
     page and a block inside its own block template are always set.
   - When the message says the expression sits in a condition (`? :`, `and`,
     `or`), do not add the `{% set %}` unconditionally before the tag: that
     runs the query when it did not run before, and can fail for elements
     without that field. Split the tag into `{% if %}` and `{% else %}`
     instead, and set the variable inside the branch.
   - Do not overwrite a variable that is read again later in the template
     with a different meaning.
5. Repeat until no `craftcms.twigNullCoalesceQuery` errors remain. Do not add
   these errors to an ignore list or the baseline.

The rule cannot see what a variable holds. A field eager-loaded with `.with()`
returns a collection, and `.one()` on it runs no query. Applying the fix there
is still harmless, so apply it rather than ignoring the error.
