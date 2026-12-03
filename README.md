# phpstan-craftcms

![Packagist Version](https://img.shields.io/packagist/v/jensderond/phpstan-craftcms)

Extension for PHPStan for better support for Craft CMS. The following features are provided:

- Configure autoload of Craft CMS for analysis
- Stubs for `Entry` and `ElementQuery`, narrowing `EntryQuery::one()`, `nth()` and `all()` to return `Entry`
- Dependency injection container support for `Craft::$container->get()`
- Recognises custom field handles as properties on `Element` and `ElementQuery`, including handle overrides from entry-type field layouts (read from your project config)
- Validates the `action` value of Twig `actionInput()` calls against discovered controller routes (including shorthand routes for controller default actions)
- Reports element queries on the left side of `??` in Twig templates, such as `block.image.one() ?? null`, which run their query twice

## Install

Via Composer

``` bash
$ composer require --dev jensderond/phpstan-craftcms
```

## Usage

Add `phpstan-craftcms` to the project `phpstan.neon` / `phpstan.neon.dist`:
```neon
includes:
    - vendor/jensderond/phpstan-craftcms/extension.neon
```

## Configuration

The extension exposes the following parameters with sensible defaults:

```neon
parameters:
    yii2:
        config_path: %rootDir%/../../../config/app.php
    craftcms:
        projectConfigPath: %currentWorkingDirectory%/config/project
    craftActionInput:
        templatePaths:
            - %currentWorkingDirectory%/templates
            - %currentWorkingDirectory%/modules
            - %currentWorkingDirectory%/plugins
        handleMap: []
```

- `yii2.config_path` — path to your Yii/Craft application config used to build the service and route maps.
- `craftcms.projectConfigPath` — path to the Craft project config directory; used to collect custom field handles and entry-type handle overrides.
- `craftActionInput.templatePaths` — directories scanned for Twig templates, both for `actionInput()` calls and for element queries before `??`.
- `craftActionInput.handleMap` — optional map of additional handle aliases used when resolving `actionInput()` values to controllers.

## Element queries before `??` in Twig

Twig compiles `a ?? b` to `(a is defined and a is not null) ? a : b` unless `a`
is a plain variable, so it evaluates the left side twice when it is not null.
An element query there runs twice:

```twig
{# Two identical queries when the block has an image #}
{% set image = block.image.one() ?? fallbackImage %}
```

The rule reports a `??` whose left side calls `all`, `one`, `nth`, `ids`,
`count`, `exists`, `collect`, `column`, `scalar`, `sum`, `average`, `min` or
`max` (with or without parentheses), with the identifier
`craftcms.twigNullCoalesceQuery`. Its tip spells out the rewrite for that
line, using the variable of a `{% set %}` or one named after the field:

```text
Element query "block.mobileImage.one()" runs twice: Twig evaluates the left
side of ?? once to compare it with null and again for its value.
💡 Run the query once: {% set mobilePhoto = block.mobileImage.one() %}{% set
mobilePhoto = mobilePhoto ?? backgroundPhoto %}
```

In general, set the result to a variable first:

```twig
{% set image = block.image.one() %}
{% set image = image ?? fallbackImage %}
```

`one()` and `nth()` already return `null` when nothing matches, and `all()`
returns an empty array, so a `?? null` or `?? []` after them can go.

The rule reads templates without knowing what each variable holds, so it also
reports a `??` after a field that was eager-loaded with `.with()`, where `.one()`
reads from a collection and runs no query. Ignore those with the identifier.

### Fixing them with an agent

Paste this prompt into Claude Code, or another coding agent, in the project:

```text
Fix every PHPStan error with the identifier craftcms.twigNullCoalesceQuery in
the Twig templates. Each one is an element query on the left side of ?? that
runs twice, because Twig evaluates the left side of ?? once for the null check
and again for its value.

1. Run: vendor/bin/phpstan analyse --error-format=json --no-progress
   and take the errors whose identifier is craftcms.twigNullCoalesceQuery.
   Each has the file, the line, and a tip with the rewrite for that line.
2. Apply the tip: set the query result to a variable first, then use the
   variable with ??. Drop a "?? null" after one()/nth() or a "?? []" after
   all(), since those already return null or an empty array.
3. Keep what the template renders the same:
   - Keep the fallback where the left side may be undefined, such as a
     variable that is not always passed in, or a field that is not in every
     field layout.
   - Pick a variable name that is not already used in that template, and do
     not overwrite a variable that is read again later.
   - Where one line has several ?? with queries, give each query its own
     {% set %}.
4. Run PHPStan again and repeat until no craftcms.twigNullCoalesceQuery
   errors remain. Do not add these errors to an ignore list or the baseline.
5. List the changed lines per template, with a note on any you were unsure
   about.
```

## Credits

- [studio-stomp/phpstan-craftcms](https://github.com/studio-stomp/phpstan-craftcms)
- [marcusgaius/phpstan](https://github.com/marcusgaius/phpstan)
- [erickskrauch/phpstan-yii2](https://github.com/erickskrauch/phpstan-yii2)
