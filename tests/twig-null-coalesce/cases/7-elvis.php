<?php

// The Elvis operator: Twig compiles `a ?: b` to `a ? a : b`, so a query on
// the left runs again for the value whenever it is truthy. These errors have
// the identifier craftcms.twigElvisQuery; the ?? ones craftcms.twigNullCoalesceQuery.

return (function (): array {
    $elvis = 'craftcms.twigElvisQuery';
    $nullCoalesce = 'craftcms.twigNullCoalesceQuery';

    // x: true or false; entry: an element whose queries find something, find
    // nothing, whose fields are null, or no entry at all.
    $ctx = [];
    foreach ([true, false] as $x) {
        foreach ([0, 1, 2, 3] as $mode) {
            $ctx[] = function () use ($x, $mode) {
                $found = $mode === 0;
                $entry = match ($mode) {
                    0, 1 => y([
                        'title' => $found ? 'T' : '',
                        'image' => q($found ? y(['url' => 'IMG', 'title' => 'Img']) : null),
                        'mobileImage' => q($found ? y(['url' => 'MOB']) : null),
                        'a' => q($found ? y(['url' => 'A']) : null),
                        'b' => q(y(['url' => 'B'])),
                        'items' => q($found ? [y(['url' => 'I1']), y(['url' => 'I2'])] : []),
                        'relatedEntries' => q($found ? ['R1', 'R2'] : []),
                        'gallery' => q($found ? ['G'] : []),
                        'parent' => q($found ? y(['title' => 'Parent']) : null),
                    ]),
                    2 => y(['title' => '', 'image' => null, 'mobileImage' => null, 'a' => null, 'b' => null, 'items' => null, 'relatedEntries' => null, 'gallery' => null, 'parent' => null]),
                    3 => null,
                };
                $c = ['x' => $x, 'show' => ! $x, 'entry' => $entry, 'fallback' => y(['url' => 'FB']), 'img' => $mode === 1 ? y(['url' => 'OLD']) : null, 'items' => $entry === null ? [] : [$entry, $entry]];
                if ($mode === 3) {
                    unset($c['entry']);
                }

                return $c;
            };
        }
    }

    // The reviews of redkiwi-website's _blocks/employee-reviews-slider.twig: one
    // with a mobile image, one without, one without either.
    $reviews = [
        fn () => ['reviews' => [
            y(['mobileImage' => q(y(['url' => 'M1'])), 'image' => q(y(['url' => 'D1']))]),
            y(['mobileImage' => q(null), 'image' => q(y(['url' => 'D2']))]),
            y(['mobileImage' => q(null), 'image' => q(null)]),
        ]],
        fn () => ['reviews' => []],
    ];

    $craft = [];
    foreach ([true, false] as $found) {
        $craft[] = fn () => ['craft' => new Craft(['entries' => q($found ? y(['title' => 'News']) : null)])];
    }

    $cases = [
        // The example from the issue, and the fix it suggests.
        'elvis set, mobile image or image' => [
            'tpl' => "{% set image = review.mobileImage.eagerly().one() ?: review.image.one() %}{{ image.url ?? 'none' }}",
            'expect' => 'fix',
            'identifiers' => [$elvis],
            'contains' => ['Element query "review.mobileImage.eagerly().one()" runs more than once: Twig evaluates the left side of ?: to test it', 'twig-elvis-query.md'],
            'fixed' => "{% set image = review.mobileImage.eagerly().one() %}{% set image = image ?: review.image.one() %}{{ image.url ?? 'none' }}",
            'contexts' => [
                fn () => ['review' => y(['mobileImage' => q(y(['url' => 'M'])), 'image' => q(y(['url' => 'D']))])],
                fn () => ['review' => y(['mobileImage' => q(null), 'image' => q(y(['url' => 'D']))])],
                fn () => ['review' => y(['mobileImage' => q(null), 'image' => q(null)])],
            ],
        ],
        'elvis set in a for loop' => [
            'tpl' => "{% for review in reviews %}\n  {% set image = review.mobileImage.eagerly().one() ?: review.image.one() %}\n  {{ image.url ?? 'none' }}\n{% endfor %}",
            'expect' => 'fix',
            'identifiers' => [$elvis],
            'fixed' => "{% for review in reviews %}\n  {% set image = review.mobileImage.eagerly().one() %}{% set image = image ?: review.image.one() %}\n  {{ image.url ?? 'none' }}\n{% endfor %}",
            'contexts' => $reviews,
        ],
        'elvis print in a for loop' => [
            'tpl' => "{% for review in reviews %}{{ review.mobileImage.eagerly().one().url ?: 'none' }},{% endfor %}",
            'expect' => 'fix',
            'fixed' => "{% for review in reviews %}{% set queriedUrl = review.mobileImage.eagerly().one().url %}{{ queriedUrl ?: 'none' }},{% endfor %}",
            'contexts' => $reviews,
        ],
        'elvis in nested loops' => [
            'tpl' => "{% for e in items %}{% for i in 1..2 %}{{ e.image.one().url ?: 'none' }}{% endfor %}{% endfor %}",
            'expect' => 'fix',
            'contains' => ['right before the "{{ … }}" tag that contains it'],
            // The template runs the query in each inner iteration, twice per entry, and so does the fix.
            'maxRuns' => 4,
            'contexts' => $ctx,
        ],
        'elvis set reads itself' => [
            'tpl' => "{% set entry = entry.parent.one() ?: entry %}{{ entry.title ?? '' }}",
            'expect' => 'fix',
            'contains' => ['{% set queriedParent = entry.parent.one() %}{% set entry = queriedParent ?: entry %}', 'reads the old "entry"'],
            'contexts' => $ctx,
        ],
        'elvis set, whitespace control' => [
            'tpl' => "<p>\n  {%- set image = entry.mobileImage.one() ?: entry.image.one() -%}\n</p>{{ image.url ?? '-' }}",
            'expect' => 'fix',
            'contains' => ['{%- set image = entry.mobileImage.one() -%}{%- set image = image ?: entry.image.one() -%}'],
            'contexts' => $ctx,
        ],
        'elvis spaced' => ['tpl' => "{{ entry.image.one().url ? : 'none' }}", 'expect' => 'fix', 'identifiers' => [$elvis], 'contexts' => $ctx],
        'elvis multi-line' => ['tpl' => "{{ entry.image\n    .one().url\n  ?: 'none' }}", 'expect' => 'fix', 'contains' => ['spans several lines'], 'contexts' => $ctx],

        // What runs a query: one(), all(), collect(), exists(), count(), ids(), nth(), with or without eagerly() and criteria.
        'elvis all() length' => [
            'tpl' => "{{ entry.relatedEntries.all()|length ?: 'none' }}",
            'expect' => 'fix',
            'fixed' => "{% set queriedRelatedEntries = entry.relatedEntries.all()|length %}{{ queriedRelatedEntries ?: 'none' }}",
            'contexts' => $ctx,
        ],
        'elvis all() bare property' => ['tpl' => '{{ (entry.items.all ?: [fallback])|length }}', 'expect' => 'fix', 'contexts' => $ctx],
        'elvis collect()' => ['tpl' => "{{ entry.items.collect()|length ?: 'none' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis exists() in if' => [
            'tpl' => '{% if entry.gallery.exists() ?: x %}yes{% else %}no{% endif %}',
            'expect' => 'fix',
            'fixed' => '{% set queriedGallery = entry.gallery.exists() %}{% if queriedGallery ?: x %}yes{% else %}no{% endif %}',
            'contexts' => $ctx,
        ],
        'elvis count()' => ['tpl' => "{{ entry.items.count() ?: 'none' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis ids()' => ['tpl' => "{{ entry.items.ids()|join(',') ?: '-' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis nth()' => ['tpl' => "{{ entry.items.nth(0).url ?: '-' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis eagerly() one()' => ['tpl' => "{{ entry.image.eagerly().one().url ?: '-' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis craft.entries query' => [
            'tpl' => "{{ craft.entries.section('news').one().title ?: 'none' }}",
            'expect' => 'fix',
            'fixed' => "{% set queriedTitle = craft.entries.section('news').one().title %}{{ queriedTitle ?: 'none' }}",
            'contexts' => $craft,
        ],

        // `?: null` after one(), `?: []` after all(): the query returns that when nothing matches.
        'elvis one() ?: null' => [
            'tpl' => "{% set image = entry.image.one() ?: null %}{{ image.url ?? '-' }}",
            'expect' => 'fix',
            'fixed' => "{% set image = entry.image.one() %}{{ image.url ?? '-' }}",
            'contains' => ['one() returns null when nothing matches'],
            'contexts' => $ctx,
        ],
        'elvis all() ?: [] in for' => [
            'tpl' => '{% for i in entry.items.all() ?: [] %}{{ i.url }},{% endfor %}',
            'expect' => 'fix',
            'fixed' => '{% for i in entry.items.all() %}{{ i.url }},{% endfor %}',
            'contexts' => $ctx,
        ],
        'elvis one() ?: null before more' => ['tpl' => "{{ (entry.image.one() ?: null ~ 'x') }}", 'expect' => 'fix', 'lacks' => ['changes nothing'], 'contexts' => $ctx],

        // Conditions: the query only runs in some branches.
        'elvis in then branch' => [
            'tpl' => "{{ show ? (entry.image.one().url ?: 'none') : 'hidden' }}",
            'expect' => 'fix',
            'contains' => ['{% set queriedUrl = show ? entry.image.one().url : null %}'],
            'contexts' => $ctx,
        ],
        'elvis in else branch' => ['tpl' => "{{ x ? 'n' : entry.image.one().url ?: 'none' }}", 'expect' => 'fix', 'contains' => ['not x ?'], 'contexts' => $ctx],
        'elvis after and' => ['tpl' => "{{ x and entry.gallery.exists() ?: 'no' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis in elseif' => [
            'tpl' => '{% if x %}x{% elseif entry.image.one().url ?: show %}y{% else %}z{% endif %}',
            'expect' => 'fix',
            'contains' => ['right before the "{% if %}" on line 1', 'not x ?'],
            'contexts' => $ctx,
        ],
        'elvis in function argument' => ['tpl' => "{{ foo(entry.image.one().url ?: 'none') }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis in hash' => ['tpl' => "{{ {u: entry.image.one().url ?: 'none'}|json_encode }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis as ternary condition' => ['tpl' => "{{ entry.image.one() ?: x ? 'y' : 'n' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis in arrow function' => ['tpl' => "{{ items|map(i => i.image.one().url ?: '-')|join(',') }}", 'expect' => 'byhand', 'contains' => ['arrow function', 'uses that variable with ?:']],
        'elvis in unknown tag' => ['tpl' => "{% cache using key entry.image.one().url ?: 'k' %}x{% endcache %}", 'expect' => 'byhand', 'contains' => ['use that variable with ?:']],

        // Chains of ?:
        'elvis chain in print' => ['tpl' => "{{ entry.a.one().url ?: entry.b.one().url ?: 'none' }}", 'expect' => 'fix', 'identifiers' => [$elvis], 'contexts' => $ctx],
        'elvis chain after variable' => [
            'tpl' => '{{ img ?: entry.image.one() ?: fallback }}',
            'expect' => 'fix',
            'fixed' => '{% set queriedImage = not img ? entry.image.one() : null %}{{ img ?: queriedImage ?: fallback }}',
            'contexts' => $ctx,
        ],
        'elvis chain in set' => [
            'tpl' => '{% set image = entry.mobileImage.one() ?: entry.image.one() ?: fallback %}{{ image.url }}',
            'expect' => 'fix',
            'fixed' => '{% set image = entry.mobileImage.one() %}{% set image = image ?: entry.image.one() %}{% set image = image ?: fallback %}{{ image.url }}',
            'contexts' => $ctx,
        ],
        'elvis chain after a call' => ['tpl' => '{{ foo(img) ?: entry.image.one() ?: fallback }}', 'expect' => 'byhand', 'contains' => ['is false']],

        // With ??: `a ?? b ?: c` is `(a ?? b) ?: c`.
        'elvis after ?? with query on its left' => [
            'tpl' => "{{ entry.image.one() ?? fallback ?: 'none' }}",
            'expect' => 'fix',
            'identifiers' => [$nullCoalesce, $elvis],
            'contains' => ['fix the error for "entry.image.one() ??" on this line first'],
            'contexts' => $ctx,
        ],
        'elvis after ?? with query on its right' => [
            'tpl' => '{{ img ?? entry.image.one() ?: fallback }}',
            'expect' => 'fix',
            'identifiers' => [$elvis],
            'fixed' => '{% set queriedResult = img ?? entry.image.one() %}{{ queriedResult ?: fallback }}',
            'contexts' => $ctx,
        ],
        'elvis grouped ?? with query on its left' => [
            'tpl' => "{{ (entry.image.one() ?? fallback) ?: 'none' }}",
            'expect' => 'fix',
            'identifiers' => [$nullCoalesce, $elvis],
            'contexts' => $ctx,
        ],
        'elvis grouped ?? with query on its right' => [
            'tpl' => '{% set image = (img ?? entry.image.one()) ?: fallback %}{{ image.url }}',
            'expect' => 'fix',
            'identifiers' => [$elvis],
            'fixed' => '{% set image = (img ?? entry.image.one()) %}{% set image = image ?: fallback %}{{ image.url }}',
            'contexts' => $ctx,
        ],
        'elvis on the right of ??' => [
            'tpl' => '{{ img ?? (entry.image.one() ?: fallback) }}',
            'expect' => 'fix',
            'contains' => ['(img ?? null) is null ?'],
            'contexts' => $ctx,
        ],
        'elvis inside the left of ??' => [
            'tpl' => "{{ (entry.image.one() ?: fallback).url ?? 'none' }}",
            'expect' => 'fix',
            'identifiers' => [$elvis, $nullCoalesce],
            'contexts' => $ctx,
        ],
        '?? query, then elvis with a query' => [
            'tpl' => "{{ entry.image.one().url ?? entry.a.one().url ?: 'none' }}",
            'expect' => 'fix',
            'contexts' => $ctx,
        ],

        // Not reported: nothing on the left runs a query.
        'elvis variable' => ['tpl' => "{% set image = img ?: fallback %}{{ image.url ?: 'none' }}", 'expect' => 'none'],
        'elvis literal' => ['tpl' => "{{ '' ?: 'none' }}{{ 0 ?: 1 }}{{ [] ?: [1] }}", 'expect' => 'none'],
        'elvis property of loaded value' => ['tpl' => "{% set image = entry.image.one() %}{{ image.url ?: 'none' }}{{ entry.title ?: 'untitled' }}{{ image.title|upper ?: '-' }}", 'expect' => 'none'],
        'elvis query on the right' => ['tpl' => '{{ img ?: entry.image.one() }}{% set i = img ?: entry.items.all() %}', 'expect' => 'none'],
        'elvis query builder only' => ['tpl' => "{% set q = craft.entries.section('news') ?: null %}{{ entry.image.eagerly() ?: 'x' }}", 'expect' => 'none'],
        'elvis field named like a query method' => ['tpl' => '{{ entry.items.count ?: 0 }}{{ settings.max ?: 10 }}', 'expect' => 'none'],
        'full ternary' => ['tpl' => "{{ x ? entry.image.one() : 'n' }}{{ entry.image.one() ? 'y' : 'n' }}", 'expect' => 'none'],
        'full ternary repeating the query' => ['tpl' => "{{ entry.image.one() ? entry.image.one().url : 'n' }}", 'expect' => 'none'],
        'elvis in a string' => ['tpl' => "{{ 'entry.image.one() ?: x' }}{# entry.image.one() ?: x #}entry.image.one() ?: x", 'expect' => 'none'],
    ];

    $out = [];
    foreach ($cases as $name => $case) {
        $out['e '.$name] = $case;
    }

    return $out;
})();
