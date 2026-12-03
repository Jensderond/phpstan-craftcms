# phpstan-craftcms

![Packagist Version](https://img.shields.io/packagist/v/jensderond/phpstan-craftcms)

Extension for PHPStan for better support for Craft CMS. The following features are provided:

- Configure autoload of Craft CMS for analysis
- Stubs for `Entry` and `ElementQuery`, narrowing `EntryQuery::one()`, `nth()` and `all()` to return `Entry`
- Dependency injection container support for `Craft::$container->get()`
- Recognises custom field handles as properties on `Element` and `ElementQuery`, including handle overrides from entry-type field layouts (read from your project config)
- Validates the `action` value of Twig `actionInput()` calls against discovered controller routes (including shorthand routes for controller default actions)
- Reports element queries on the left side of `??` in Twig templates, such as `block.image.one() ?? null`, which run their query more than once
- Reports element queries on the left side of `?:` in Twig templates, such as `block.mobileImage.one() ?: block.image.one()`, which run their query twice when it finds something

## Install

Via Composer

``` bash
$ composer require --dev jensderond/phpstan-craftcms
```

It needs PHPStan 2.1 and Twig 3.31.1 or newer, so Craft CMS 5.12.4 or newer.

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
- `craftActionInput.templatePaths` — directories scanned for Twig templates, both for `actionInput()` calls and for element queries before `??` and `?:`.
- `craftActionInput.handleMap` — optional map of additional handle aliases used when resolving `actionInput()` values to controllers.

## Element queries before `??` in Twig

Twig compiles `a ?? b` to `(a is defined and a is not null) ? a : b` unless `a`
is a plain variable, so an element query on the left of `??`, such as
`block.image.one() ?? null`, runs more than once. The rule reports these with the
identifier `craftcms.twigNullCoalesceQuery`, and every message ends with the
exact rewrite for that line and a link to the instructions for coding agents:

```text
templates/_blocks/logo-slider.twig:30:Element query "item.partner.one().image.one()" runs more than once: Twig evaluates the left side of ?? for its checks and again for its value. Fix: replace "item.partner.one().image.one() ?? null" with "((queriedPartner.image ?? null) ? queriedPartner.image.one() : null)", and add "{% set queriedPartner = item.type.handle == 'partner' and (item.partner ?? null) ? item.partner.one() : null %}" right before the "{% set %}" tag that contains it, which starts on line 30. one() already returns null when nothing matches. The "(… ?? null) ?" check keeps what ?? did when something before the query is null, undefined or missing: no query and no error, also with strict_variables (devMode). The "item.type.handle == 'partner'" condition keeps the query from running when it did not before. Instructions: https://github.com/jensderond/phpstan-craftcms/blob/master/docs/rules/twig-null-coalesce-query.md
```

See [docs/rules/twig-null-coalesce-query.md](docs/rules/twig-null-coalesce-query.md)
for the details and the agent instructions.

## Element queries before `?:` in Twig

Twig compiles `a ?: b` to `a ? a : b`, so an element query on the left of `?:`
runs a second time for the value whenever it finds something:

```twig
{# The mobileImage query runs twice when a mobile image is set #}
{% set image = review.mobileImage.eagerly().one() ?: review.image.one() %}
```

The rule reports these with their own identifier, `craftcms.twigElvisQuery`,
so a project can ignore them separately from the `??` errors. It uses the same
check for what runs a query as the `??` errors, and the message ends with the
exact rewrite:

```text
templates/_blocks/employee-reviews-slider.twig:72:Element query "item.mobileImage.eagerly().one()" runs more than once: Twig evaluates the left side of ?: to test it and, when it is truthy, again for its value. Fix: replace "{% set mobileImage = item.mobileImage.eagerly().one() ?: image %}" with "{% set mobileImage = item.mobileImage.eagerly().one() %}{% set mobileImage = mobileImage ?: image %}". Instructions: https://github.com/jensderond/phpstan-craftcms/blob/master/docs/rules/twig-elvis-query.md
```

See [docs/rules/twig-elvis-query.md](docs/rules/twig-elvis-query.md) for the
details and the agent instructions.

## Development

``` bash
$ composer install
$ composer test
```

`composer test` runs the regression suite of the Twig `??` and `?:` errors in
`tests/twig-null-coalesce`: it applies each fix literally, renders the template
before and after with `strict_variables` off and on, and checks that the output
is the same and that no query runs more often than before. To run it against
another install, such as an older Twig, pass `--vendor=<dir>` with a directory
whose autoloader loads this package:
`php tests/twig-null-coalesce/run.php --vendor=../other-project`.

## Credits

- [studio-stomp/phpstan-craftcms](https://github.com/studio-stomp/phpstan-craftcms)
- [marcusgaius/phpstan](https://github.com/marcusgaius/phpstan)
- [erickskrauch/phpstan-yii2](https://github.com/erickskrauch/phpstan-yii2)
