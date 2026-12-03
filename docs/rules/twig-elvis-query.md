# Element queries before `?:` in Twig

Identifier: `craftcms.twigElvisQuery`

## The problem

Twig compiles `a ?: b` to PHP `((a) ? (a) : (b))`: it evaluates the left side
once to test it and, when it is truthy, again for its value. An element query
on the left of `?:` therefore runs twice whenever it finds something, and inside
a `{% for %}` loop that is one extra query per iteration.

```twig
{# Two identical queries when the review has a mobile image #}
{% set image = review.mobileImage.eagerly().one() ?: review.image.one() %}
```

Twig 3.21 and later build `?:` as an `ElvisBinary` node that tests a clone of
the left side. Earlier versions build a `ConditionalTernary` whose condition
and value are the same node. Both run the left side twice. `??` has the same
cause and gets its own error, `craftcms.twigNullCoalesceQuery`; see
[twig-null-coalesce-query.md](twig-null-coalesce-query.md).

The rule reports a `?:` whose left side runs a query, the same way as for
`??`: a call to `all`, `one`, `ids` or `collect`, with or without parentheses,
or to `nth`, `count`, `exists`, `column`, `scalar`, `sum`, `average`, `min` or
`max` with parentheses, anywhere on the left side. That includes chains such
as `entry.field.eagerly().one()`, `entry.relatedEntries.all()|length` and
`craft.entries.section('news').one()`. The left side of `?:` is everything
back to the start of the expression, the enclosing brackets, a ternary `?` or
`:`, or an earlier `?:`, as `?:` binds less tightly than every other operator
but the ternary. So in `a ?? b.one() ?: c` the left side is
`a ?? b.one()`.

It does not report:

- a plain variable, a literal, or an attribute of a value that is already
  loaded, such as `image ?: fallback`, `image.url ?: ''` or
  `entry.title ?: 'Untitled'`;
- a query on the right of `?:` only, such as `image ?: entry.image.one()`;
- a query that is only built, not run, such as
  `craft.entries.section('news') ?: null`;
- a full ternary `a ? b : c`, even when `b` repeats the query in `a`.

## The fix

Run the query once, store the result in a variable, and use the variable with
`?:`.

In a `{% set %}`, set the query result first, then apply `?:` to it:

```twig
{# Before #}
{% set image = review.mobileImage.eagerly().one() ?: review.image.one() %}
{# After #}
{% set image = review.mobileImage.eagerly().one() %}
{% set image = image ?: review.image.one() %}
```

The query result gets a name of its own when the fallback reads the variable
being set, such as `{% set entry = entry.parent.one() ?: entry %}`.

`one()` and `nth()` return `null` when nothing matches, and `all()`, `ids()`
and `column()` an empty array, so a `?: null` or `?: []` after them changes
nothing and can go:

```twig
{# Before #}
{% for item in entry.items.all() ?: [] %}
{# After #}
{% for item in entry.items.all() %}
```

Elsewhere, the left side gets a new variable in a `{% set %}` before the tag,
under the conditions the expression runs under:

```twig
{# Before #}
{{ show ? (block.image.one().url ?: 'none') : '' }}
{# After #}
{% set queriedUrl = show ? block.image.one().url : null %}
{{ show ? (queriedUrl ?: 'none') : '' }}
```

In a chain such as `a ?: b.one() ?: c`, the query only runs when `a` is empty,
so the condition is `not a`. Each error message ends with the exact rewrite for
that line, quoted from the template as written.

## Instructions for coding agents

If you are an agent that got this error, for example from a pre-commit check:

1. Take the errors with the identifier `craftcms.twigElvisQuery`. Each message
   gives the file, the line, and after "Fix:" the exact text to replace,
   quoted as written in the template, and what to replace it with. Apply it
   literally. When the line has that text more than once, the message says
   which occurrence, counting from the left.
2. Apply at most one fix per tag (`{{ … }}` or `{% … %}`), then run PHPStan
   again. This counts `craftcms.twigNullCoalesceQuery` errors on the same tag
   too: when a tag has several errors, the messages say so. When a message
   says to fix another error first, such as the `??` on the left of the `?:`,
   do that and run PHPStan again.
3. Where a fix says to add a `{% set %}` before a tag, it means the tag that
   contains the code to replace, and gives the line that tag starts on. For an
   `{% elseif %}` it is the `{% if %}` it belongs to.
4. When the quoted code spans several lines in the template, the message says
   so and shows it on one line, with each line break and its indentation as a
   single space. Match it in the template ignoring those whitespace
   differences.
5. Keep the conditions and variable names the fix gives. The conditions keep
   the query from running when it did not before. The new variable names
   start with `queried` and are not used anywhere in the template.
6. Some code cannot be rewritten mechanically. Then the message says "rewrite
   this one by hand" and why, for the same reasons as for `??`: a query inside
   an arrow function (`=>`), in a `{% case %}`, under a condition that calls a
   function, method or filter or runs a query itself, in a tag whose syntax the
   rule does not know (such as `{% cache %}`), and so on. Rewrite it so the
   query runs once, and only when it ran before, then run PHPStan again.
7. Repeat until no `craftcms.twigElvisQuery` errors remain.

The rule cannot see what a variable holds. A field eager-loaded with `.with()`
returns a collection, and `.one()` on it runs no query. Applying the fix there
is still harmless. To turn the `?:` errors off while keeping the `??` ones,
ignore the identifier:

```neon
parameters:
    ignoreErrors:
        - identifier: craftcms.twigElvisQuery
```
