<?php

// Review 5: shapes where a hoisted {% set %} would run a query that did not
// run before, or copies a condition that is cut short or runs a query itself.
// Each gets "by hand"; the nearby shapes that keep their fix are checked too.

// In a closure, so that its variables do not overwrite those of the runner.
return (function (): array {
    $img = fn ($ret = 'X') => q($ret === null ? null : y(['url' => 'U', 'id' => 1, 'items' => [1, 2]]));
    $fix = fn (string $tpl, array $contexts, array $more = []) => ['tpl' => $tpl, 'expect' => 'fix', 'contexts' => $contexts, 'templates' => ['inc' => '[{{ image.url ?? image }}]']] + $more;
    $byHand = fn (string $tpl, array $contexts, array $contains, array $more = []) => ['tpl' => $tpl, 'expect' => 'byhand', 'contexts' => $contexts, 'contains' => $contains, 'templates' => ['inc' => '[{{ image.url ?? image }}]']] + $more;

    $labels = [
        fn () => ['entry' => y(['image' => $img()]), 'labels' => [1 => 'one']],
        fn () => ['entry' => y(['image' => $img()]), 'labels' => []],
        fn () => ['entry' => y(['image' => $img()]), 'labels' => null],
        fn () => ['entry' => y(['image' => $img(null)]), 'labels' => [0 => 'zero']],
    ];
    $include = [
        fn () => ['entry' => y(['image' => $img()]), 'type' => 'inc', 'fb' => 'F'],
        fn () => ['entry' => y(['image' => $img()]), 'type' => 'no-such-template', 'fb' => 'F'],
        fn () => ['entry' => y(['image' => $img(null)]), 'type' => 'inc', 'fb' => 'F'],
    ];
    $keys = [
        fn () => ['entry' => y(['image' => $img()]), 'k' => 'a', 'ks' => ['a'], 'c' => true],
        fn () => ['entry' => y(['image' => $img()]), 'k' => 'a', 'ks' => ['b'], 'c' => false],
        fn () => ['entry' => y(['image' => $img(null)]), 'k' => 'a', 'ks' => ['a'], 'c' => true],
    ];
    $gallery = [
        fn () => ['entry' => e(['gallery' => q(y(['url' => 'G'])), 'images' => q(null)])],
        fn () => ['entry' => e(['gallery' => q(null), 'images' => q(y(['url' => 'I']))])],
        fn () => ['entry' => e(['gallery' => q(y(['url' => 'G'])), 'images' => q(y(['url' => 'I']))])],
    ];
    $craft = [
        fn () => ['craft' => new Craft(['app' => e(['entries' => e(['getEntryById' => y(['heroImage' => q(y(['url' => 'H']))])])])])],
        fn () => ['craft' => new Craft(['app' => e(['entries' => e(['getEntryById' => null])])])],
    ];

    $cases = [
        // 1. A query in a subscript key: with strict_variables off, Twig skips the
        // subscript when the value before it is null, empty or not an array.
        'subscript key, labels empty' => $byHand('{{ labels[entry.image.one().id ?? 0] }}', $labels, ['subscript of "labels[…]"']),
        'subscript key, in a ternary' => $byHand("{{ show ? labels[entry.image.one().id ?? 0] : '-' }}", [fn () => ['show' => true, 'labels' => [], 'entry' => y(['image' => $img()])]], ['subscript of']),
        'subscript key, second argument of a slice' => $byHand('{{ labels[0:entry.image.one().id ?? 1]|join }}', [fn () => ['labels' => [1, 2], 'entry' => y(['image' => $img()])]], ['by hand']),
        'subscript key, after a call' => $byHand('{{ items()[entry.image.one().id ?? 0] }}', [fn () => ['items' => fn () => [1 => 'one'], 'entry' => y(['image' => $img()])]], ['subscript of']),
        'subscript key, ?? null in place' => $fix('{{ labels[entry.image.one() ?? null] }}', [
            fn () => ['entry' => y(['image' => q(null)]), 'labels' => ['' => 'empty']],
            fn () => ['entry' => y(['image' => q(null)]), 'labels' => null],
        ], ['fixed' => '{{ labels[((entry.image ?? null) ? entry.image.one() : null)] }}']),
        'array literal is no subscript' => $fix("{{ [entry.image.one().id ?? 0, 2]|join(',') }}", $labels),

        // 2. include/embed with ignore missing: the with values are only evaluated
        // when the template exists.
        'include ignore missing with' => $byHand('{% include type ignore missing with {image: entry.image.one() ?? fb} %}', $include, ['"ignore missing"']),
        'include ignore missing with only' => $byHand('{% include type ignore missing with {image: entry.image.one().url ?? fb} only %}', $include, ['"ignore missing"']),
        'embed ignore missing with' => $byHand('{% embed type ignore missing with {image: entry.image.one().url ?? fb} %}{% endembed %}', $include, ['"ignore missing"']),
        'include ignore missing, ?? null in place' => $fix('{% include type ignore missing with {image: entry.image.one() ?? null} %}', $include),
        'include without ignore missing' => $fix("{% include 'inc' with {image: entry.image.one() ?? fb} %}", $include),

        // 3. Only the tag's own `in` or `=` starts the expression.
        'for in in' => $byHand('{% for i in k in ks ? entry.image.one().items ?? [] : [] %}{{ i }}{% endfor %}', $keys, ['another "in"']),
        'for in, in in the condition' => $fix('{% for i in (k in ks) ? entry.image.one().items ?? [] : [] %}{{ i }}{% endfor %}', $keys, ['contains' => ['(k in ks) and (entry.image ?? null)']]),
        'for key value in' => $fix('{% for k2, i in c ? entry.image.one().items ?? [] : [] %}{{ k2 }}{{ i }}{% endfor %}', $keys, ['contains' => ['c and (entry.image ?? null)']]),
        'set with in in the condition' => $fix("{% set u = k in ks ? entry.image.one().url ?? 'd' : 'n' %}{{ u }}", $keys, ['contains' => ['k in ks and (entry.image ?? null)']]),
        'do with its own assignment' => $fix("{% do x = entry.image.one().url ?? 'd' %}{{ x }}", $keys, ['twig' => '3.23']),
        'do assignment in a ternary' => $byHand("{% do c ? x = entry.image.one().url ?? 'd' : 0 %}{{ x ?? 'none' }}", $keys, ['another "="'], ['twig' => '3.23']),

        // 4. A bare query method name in a copied condition runs the query again.
        'count condition' => $byHand("{{ entry.gallery.count ? entry.gallery.one().url ?? 'd' : 'n' }}", $gallery, ['"entry.gallery.count" is true, and ".count" there may run a query']),
        'exists elseif' => $byHand('{% if entry.images.exists %}a{% elseif entry.gallery.one().url ?? false %}x{% endif %}', $gallery, ['".exists"']),
        'count in an and' => $byHand("{{ entry.gallery.count and entry.gallery.one().url ?? 'd' }}", $gallery, ['".count"']),
        'bare count on the left is not reported' => ['tpl' => '{{ entry.gallery.count ?? 0 }}{{ entry.gallery.exists ?? false }}', 'expect' => 'none', 'contexts' => $gallery],

        // 5. A call in the receiver would run again in the `(receiver ?? null) ?` check.
        'getEntryById in the receiver' => $byHand("{{ craft.app.entries.getEntryById(12).heroImage.one().url ?? '' }}", $craft, ['"craft.app.entries.getEntryById(12).heroImage" before the query', 'would run again for each check']),
        // A filter before the query runs unguarded and gets a variable of its own,
        // so the check copies only that variable.
        'filter before the receiver' => $fix("{{ entry.images|first.one().url ?? '' }}", [fn () => ['entry' => e(['images' => [q(y(['url' => 'F']))]])]], ['contains' => ['(queriedImages ?? null) ? queriedImages.one()']]),
        'no call in the receiver' => $fix("{% set img = entry.next.heroImage.one() ?? null %}{{ img.url ?? '-' }}", [
            fn () => ['entry' => e(['next' => e(['heroImage' => q(y(['url' => 'H']))])])],
            fn () => ['entry' => e(['next' => null])],
        ], ['fixed' => "{% set img = (entry.next.heroImage ?? null) ? entry.next.heroImage.one() : null %}{{ img.url ?? '-' }}"]),
        // Element query criteria methods only build the query, so the check may repeat them.
        'criteria methods in the receiver' => $fix("{% set n = craft.entries.section('news').limit(1).one() ?? null %}{{ n ?? 'none' }}", [
            fn () => ['craft' => e(['entries' => q('N')])],
            fn () => ['craft' => e(['entries' => q(null)])],
        ], ['fixed' => "{% set n = (craft.entries.section('news').limit(1) ?? null) ? craft.entries.section('news').limit(1).one() : null %}{{ n ?? 'none' }}"]),
        'eagerly() in the receiver' => $fix("{% set image = block.image.eagerly().one ?? null %}{{ image ?? 'none' }}", [
            fn () => [], fn () => ['block' => e([])], fn () => ['block' => e(['image' => q('I')])],
        ]),
        // ...but not when their arguments call something.
        'criteria argument with a filter' => $byHand("{% set n = craft.entries.section(entry.handle|lower).one() ?? null %}{{ n ?? 'none' }}", [
            fn () => ['entry' => e(['handle' => 'News']), 'craft' => e(['entries' => q('N')])],
        ], ['would run again for each check']),
        'unknown method in the receiver' => $byHand("{% set n = entry.related.featured(true).one() ?? null %}{{ n ?? 'none' }}", [
            fn () => ['entry' => e(['related' => q('R')])],
        ], ['would run again for each check']),
    ];

    $out = [];
    foreach ($cases as $k => $v) {
        $out['r5 '.$k] = $v;
    }

    return $out;
})();
