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
It reads templates with Twig's own lexer; the extension requires Twig 3.31.1
or newer.

## The fix

Run the query once, store the result in a variable, and use the variable with
`??`. A plain variable on the left of `??` is evaluated once.

`??` also guards everything before the query: an undefined variable, a `null`
attribute or a missing key there gives the fallback instead of an error with
`strict_variables` (devMode). To keep that, the fix only runs the query when
the chain before it is set, with a `(chain ?? null) ?` check. `??` on a chain
without a query is cheap.

```twig
{# Before #}
{% set image = block.image.one() ?? fallbackImage %}
{# After #}
{% set image = (block.image ?? null) ? block.image.one() : null %}
{% set image = image ?? fallbackImage %}
```

`one()` and `nth()` already return `null` when nothing matches, and `all()`
returns an empty array, so a `?? null` or `?? []` after them only needs the
check:

```twig
{# Before #}
{% set image = block.image.one() ?? null %}
{# After #}
{% set image = (block.image ?? null) ? block.image.one() : null %}
```

Elsewhere, the query result gets a new variable in a `{% set %}` before the
tag, under the conditions the expression runs under:

```twig
{# Before #}
{{ show ? block.image.one().url ?? 'none' }}
{# After #}
{% set queriedImage = show and (block.image ?? null) ? block.image.one() : null %}
{{ show ? queriedImage.url ?? 'none' }}
```

Each error message ends with the exact rewrite for that line, quoted from the
template as written.

## Instructions for coding agents

If you are an agent that got this error, for example from a pre-commit check:

1. Take the errors with the identifier `craftcms.twigNullCoalesceQuery`. Each
   message gives the file, the line, and after "Fix:" the exact text to
   replace, quoted as written in the template, and what to replace it with.
   Apply it literally. When the line has that text more than once, the
   message says which occurrence, counting from the left.
2. Apply at most one fix per tag (`{{ … }}` or `{% … %}`), then run PHPStan
   again. When a tag has several errors, their fixes overlap, and the message
   says so: after the first fix the next error shows the rewritten tag. When a
   message says to fix another error first, do that and run PHPStan again.
   Fixes for different tags can be applied together: each new variable gets
   a name of its own.
3. Where a fix says to add a `{% set %}` before a tag, it means the tag that
   contains the code to replace, and gives the line that tag starts on, which
   can be earlier than the reported line. For an `{% elseif %}` it is the
   `{% if %}` it belongs to.
4. When the quoted code spans several lines in the template, the message says
   so and shows it on one line, with each line break and its indentation as a
   single space. Match it in the template ignoring those whitespace
   differences. The replacement can be on one line.
5. Keep what the template renders, and which queries run, the same:
   - Keep the `(… ?? null) ?` checks: they keep the protection `??` gave
     against `null`, undefined and missing values before the query, also with
     `strict_variables` (devMode). The check repeats the chain before the
     query, so the rule gives no fix when that chain calls a function, method
     or filter, such as `getEntryById(12)`: the call would run again for each
     check. Element query criteria methods such as `eagerly()`, `section()`,
     `with()` or `limit()` only build the query, so they may be repeated, as
     long as their arguments call nothing.
   - When the expression only runs under a condition (`? :`, `and`, `or`,
     the right of another `??`, or an `{% elseif %}` after earlier
     branches), the fix puts all of those conditions in the new `{% set %}`
     (`{% set queriedImage = cond and (…) ? query : null %}`), so the query
     still only runs when it did before. Keep them. The conditions are copied,
     so they run once more in the `{% set %}`: the rule only copies a
     condition without function, method or filter calls and without query
     method names such as `.count` or `.exists` (`show`,
     `item.type.handle == 'partner'`), which gives the same result when it
     runs again.
   - Use the variable names the fix gives. They start with `queried` and are
     not used anywhere in the template. A `{% set %}` is also visible to
     templates that share the context, such as an `{% include %}` without
     `only`, an `{% embed %}` or a parent template's blocks, so a new variable
     could change what they read if they use the same name; the `queried`
     names make that unlikely.
6. Some code cannot be rewritten mechanically. Then the message says "rewrite
   this one by hand" and why: a query inside an arrow function (`=>`), in a
   `{% case %}`, in a condition that runs a query itself, calls a function,
   method or filter (`random()`, `items|length`), names a query method
   (`entry.gallery.count`, `entry.images.exists`), or uses `?:` or `xor`,
   after a function, method or filter call that the check would repeat
   (`craft.app.entries.getEntryById(12).image.one()`; criteria methods such as
   `eagerly()` or `section('news')` are fine),
   inside a subscript or method argument that the `??` also guards
   (`labels[entry.type.one().slug] ?? x`), inside a subscript key that needs
   a new variable (`labels[entry.image.one().id ?? 0]`), in the arguments or
   subscript after a `?.` (`category?.getLink(entry.image.one().title ?? 'x')`),
   in an `{% include %}` or `{% embed %}` with `ignore missing` that needs a
   new variable, after another `??` with `not`, `-` or `+` in between, after
   parentheses or `attribute()` that the `??` also guards
   (`(entry.image).one()`), after a second `in` in a `{% for %}` or a second
   `=` in a tag (`{% for i in k in ks ? … %}`, `{% do c ? x = … %}`), in a tag
   that a `{% set %}` cannot go before, in a tag whose syntax the rule does
   not know (such as `{% cache %}` or `{% redirect %}`), or code the rule
   cannot quote exactly, such as a template that is not valid UTF-8. Rewrite
   it so the query runs once, and only when it ran before,
   for example with a `{% for %}` loop instead of `map`/`filter`, or
   `{% if %}`/`{% elseif %}` instead of `{% switch %}`, then run PHPStan again.
7. Repeat until no `craftcms.twigNullCoalesceQuery` errors remain. Do not add
   these errors to an ignore list or the baseline.

The `(… ?? null) ?` check tests that the chain before the query is set and
not empty, not that it has the query method or key: where `??` gave the
fallback because, say, `counts` has no `all` key or `image` is a string, the
fixed code calls the method and, with `strict_variables` (devMode), throws.
In a Craft template the chain before `.one()` is normally an element query or
`null`, so this does not come up there.

The rule cannot see what a variable holds. A field eager-loaded with `.with()`
returns a collection, and `.one()` on it runs no query. Applying the fix there
is still harmless, so apply it rather than ignoring the error.
