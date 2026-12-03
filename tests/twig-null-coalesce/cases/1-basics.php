<?php

// Fixtures: 'expect' is 'fix' (apply the fixes, render before/after), 'byhand' or 'none'.
// 'contexts' are factories, so each render gets fresh query objects to count.

$img = fn () => e(['url' => 'IMG', 'title' => 'Img']);
$xy = [];
foreach ([true, false] as $x) {
    foreach ([true, false] as $y) {
        foreach ([true, false] as $has) {
            $xy[] = fn () => ['x' => $x, 'y' => $y, 'q' => e(['image' => q($has ? e(['url' => 'IMG']) : null)]), 'p' => 'P', 'fallback' => 'FB', 'a' => e(['b' => 'B'])];
        }
    }
}

return [
    // 1. The set variable is read on the right of ??
    'f1 set reads itself' => [
        'tpl' => '{% set entry = entry.parent.one() ?? entry %}{{ entry.title }}',
        'expect' => 'fix',
        'contains' => ['{% set queriedParent = (entry.parent ?? null) ? entry.parent.one() : null %}{% set entry = queriedParent ?? entry %}'],
        'contexts' => [
            fn () => ['entry' => e(['title' => 'Child', 'parent' => q(null)])],
            fn () => ['entry' => e(['title' => 'Child', 'parent' => q(e(['title' => 'Parent']))])],
        ],
    ],
    'f1 set reads itself, other variable' => [
        'tpl' => '{% set image = block.image.one() ?? image %}{{ image.url }}',
        'expect' => 'fix',
        'contains' => ['{% set queriedImage = (block.image ?? null) ? block.image.one() : null %}{% set image = queriedImage ?? image %}'],
        'contexts' => [
            fn () => ['image' => e(['url' => 'OLD']), 'block' => e(['image' => q(null)])],
            fn () => ['image' => e(['url' => 'OLD']), 'block' => e(['image' => q(e(['url' => 'NEW']))])],
        ],
    ],
    'f1 set not read on the right keeps its name' => [
        'tpl' => '{% set mobilePhoto = block.mobileImage.one() ?? backgroundPhoto %}{{ mobilePhoto.url }}',
        'expect' => 'fix',
        'fixed' => '{% set mobilePhoto = (block.mobileImage ?? null) ? block.mobileImage.one() : null %}{% set mobilePhoto = mobilePhoto ?? backgroundPhoto %}{{ mobilePhoto.url }}',
        'contexts' => [
            fn () => ['backgroundPhoto' => e(['url' => 'BG']), 'block' => e(['mobileImage' => q(null)])],
            fn () => ['backgroundPhoto' => e(['url' => 'BG']), 'block' => e(['mobileImage' => q(e(['url' => 'M']))])],
        ],
    ],

    // 2. Else branch after a then-branch with brackets
    'f2 else after group' => ['tpl' => '{% set a = x ? (p) : (q.image.one() ?? fallback) %}{{ a.url ?? a }}', 'expect' => 'fix', 'contains' => ['not x and (q.image ?? null) ?'], 'contexts' => $xy],
    'f2 else after call' => ['tpl' => "{{ x ? foo(1) : q.image.one().url ?? 'f' }}", 'expect' => 'fix', 'contains' => ['not x and (q.image ?? null) ?'], 'contexts' => $xy],
    'f2 else after method' => ['tpl' => "{{ x ? a.b() : q.image.one().url ?? 'f' }}", 'expect' => 'fix', 'contains' => ['not x and (q.image ?? null) ?'], 'contexts' => $xy],
    'f2 else after array' => ['tpl' => "{{ (x ? [1] : q.image.one().url ?? 'f')|json_encode }}", 'expect' => 'fix', 'contains' => ['not x and (q.image ?? null) ?'], 'contexts' => $xy],
    'f2 else after string' => ['tpl' => "{{ x ? 'a' : q.image.one().url ?? 'f' }}", 'expect' => 'fix', 'contains' => ['not x and (q.image ?? null) ?'], 'contexts' => $xy],
    'f2 then with group condition' => ['tpl' => "{{ (x and y) ? q.image.one().url ?? 'f' : '' }}", 'expect' => 'fix', 'contains' => ['(x and y) and (q.image ?? null) ?'], 'contexts' => $xy],
    'f2 argument after ternary argument' => ['tpl' => "{{ foo(x ? 1 : 2, q.image.one().url ?? 'f') }}", 'expect' => 'fix', 'lacks' => ['condition keeps'], 'contexts' => $xy],
    'f2 inside call in then branch' => ['tpl' => "{{ x ? foo(q.image.one().url ?? 'f') : '' }}", 'expect' => 'fix', 'contains' => ['The "x" condition'], 'contexts' => $xy],

    // 3. Arrow functions
    'f3 map arrow' => ['tpl' => "{{ items|map(i => i.image.one().url ?? '')|join(',') }}", 'expect' => 'byhand', 'contains' => ['arrow function']],
    'f3 filter arrow' => ['tpl' => '{% set withImg = items|filter(i => i.image.one() ?? false) %}', 'expect' => 'byhand', 'contains' => ['arrow function']],
    'f3 arrow with condition' => ['tpl' => "{{ items|map(i => i.ok ? i.image.one().url ?? '' : '')|join }}", 'expect' => 'byhand', 'contains' => ['arrow function']],
    'f3 ?? null in arrow is fixed in place' => [
        'tpl' => '{{ items|filter(i => i.image.one() ?? null)|length }}',
        'expect' => 'fix',
        'contexts' => [fn () => ['items' => [e(['image' => q(null)]), e(['image' => q(e())])]]],
    ],

    // 4. Chained one() keeps ?? protection for the attributes after the last query
    'f4 chained one with attribute' => [
        'tpl' => "{{ item.partner.one().image.one().url ?? 'x' }}",
        'expect' => 'fix',
        'contains' => ['{% set queriedImage = (queriedPartner.image ?? null) ? queriedPartner.image.one() : null %}', 'with "queriedImage.url ?? \'x\'", and add'],
        'templates' => [],
        'contexts' => [
            fn () => ['item' => e(['partner' => q(null)]), 'image' => 1],
            fn () => ['item' => e(['partner' => q(e(['image' => q(null)]))]), 'image' => 1],
            fn () => ['item' => e(['partner' => q(e(['image' => q(e(['url' => 'IMG']))]))]), 'image' => 1],
        ],
    ],
    'f4 chained one, ?? null' => [
        'tpl' => "{% set logo = item.type == 'partner' ? (item.partner.one().image.one() ?? null) : item.logo %}{{ logo.url ?? 'none' }}",
        'expect' => 'fix',
        'contains' => ["{% set queriedPartner = item.type == 'partner' and (item.partner ?? null) ? item.partner.one() : null %}", '((queriedPartner.image ?? null) ? queriedPartner.image.one() : null)'],
        'contexts' => [
            fn () => ['item' => e(['type' => 'logo', 'logo' => e(['url' => 'LOGO']), 'partner' => q(null)])],
            fn () => ['item' => e(['type' => 'partner', 'logo' => null, 'partner' => q(null)])],
            fn () => ['item' => e(['type' => 'partner', 'logo' => null, 'partner' => q(e(['image' => q(null)]))])],
            fn () => ['item' => e(['type' => 'partner', 'logo' => null, 'partner' => q(e(['image' => q(e(['url' => 'P']))]))])],
        ],
    ],
    'f4 three chained one()' => [
        'tpl' => "{{ a.b.one().c.one().d.one().url ?? 'x' }}",
        'expect' => 'fix',
        'contexts' => [
            fn () => ['a' => e(['b' => q(null)])],
            fn () => ['a' => e(['b' => q(e(['c' => q(null)]))])],
            fn () => ['a' => e(['b' => q(e(['c' => q(e(['d' => q(null)]))]))])],
            fn () => ['a' => e(['b' => q(e(['c' => q(e(['d' => q(e(['url' => 'U']))]))]))])],
        ],
    ],

    // 5. Queries inside call arguments
    'f5 one() inside relatedTo(), set' => [
        // Round 3: only `craft` and `craft.<service>` are never null; the query
        // in the argument would run again for the check, so by hand.
        'tpl' => "{% set rel = craft.entries.relatedTo(entry.category.one()).one() ?? null %}{{ rel.title ?? '-' }}",
        'expect' => 'byhand',
        'contexts' => [
            fn () => ['craft' => e(['entries' => q(null)]), 'entry' => e(['category' => q(null)])],
            fn () => ['craft' => e(['entries' => q(e(['title' => 'R']))]), 'entry' => e(['category' => q(e())])],
        ],
    ],
    'f5 one() inside relatedTo(), attribute' => [
        'tpl' => "{{ craft.entries.relatedTo(entry.category.one()).one().title ?? '' }}",
        'expect' => 'byhand',
        'contexts' => [
            fn () => ['craft' => e(['entries' => q(null)]), 'entry' => e(['category' => q(null)])],
            fn () => ['craft' => e(['entries' => q(e(['title' => 'R']))]), 'entry' => e(['category' => q(e())])],
        ],
    ],
    'f5 query only in function argument' => [
        'tpl' => "{{ foo(x.y.one()).title ?? 'z' }}",
        'expect' => 'fix',
        'contains' => ['{% set queriedResult = foo(x.y.one()) %}', 'queriedResult.title ?? '],
        'contexts' => [fn () => ['x' => e(['y' => q(null)])], fn () => ['x' => e(['y' => q(e(['title' => 'Y']))])]],
    ],

    // 6. Chained fix keeps the fallback
    'f6 chained all() ?? []' => [
        'tpl' => "{{ (a.one().b.all() ?? [])|merge(['z'])|join(',') }}",
        'expect' => 'fix',
        'contains' => ['((queriedResult.b ?? null) ? queriedResult.b.all() : [])'],
        'contexts' => [
            fn () => ['a' => q(null)],
            fn () => ['a' => q(e(['b' => q(['p', 'q'])]))],
        ],
    ],

    // 7. Names
    'f7 block.entry does not take entry' => [
        'tpl' => "{{ block.entry.one().url ?? '' }}{% include 'seo' %}",
        'templates' => ['seo' => '{{ entry.title ?? "no entry" }}'],
        'expect' => 'fix',
        'contains' => ['{% set queriedEntry = (block.entry ?? null) ? block.entry.one() : null %}'],
        'contexts' => [
            fn () => ['entry' => e(['title' => 'Page']), 'block' => e(['entry' => q(e(['url' => 'L']))])],
            fn () => ['block' => e(['entry' => q(null)])],
        ],
    ],
    'f7 craft.entries is not a name' => [
        'tpl' => "{{ craft.entries.section('news').one().title ?? '' }}",
        // Review 5: the check would run section('news') again.
        'expect' => 'byhand',
        'contains' => ['"craft.entries.section(\'news\')" before the query', 'would run again for each check'],
        'contexts' => [fn () => ['craft' => e(['entries' => q(e(['title' => 'N']))])], fn () => ['craft' => e(['entries' => q(null)])]],
    ],
    'f7 category field' => [
        'tpl' => "{{ entry.category.one().title ?? '' }}",
        'expect' => 'fix',
        'contains' => ['{% set queriedCategory = (entry.category ?? null) ? entry.category.one() : null %}'],
        'contexts' => [fn () => ['entry' => e(['category' => q(e(['title' => 'C']))])]],
    ],

    // 8. Right operand of another ??, and nested conditions
    'f8 right of ??' => [
        'tpl' => '{% set hero = hero ?? entry.heroImage.one() ?? fallback %}{{ hero.url ?? hero }}',
        'expect' => 'fix',
        'contains' => ['{% set queriedHeroImage = (hero ?? null) is null and (entry.heroImage ?? null) ? entry.heroImage.one() : null %}'],
        'contexts' => [
            fn () => ['hero' => e(['url' => 'H']), 'entry' => e(['heroImage' => q(e(['url' => 'E']))]), 'fallback' => 'F'],
            fn () => ['hero' => null, 'entry' => e(['heroImage' => q(e(['url' => 'E']))]), 'fallback' => 'F'],
            fn () => ['entry' => e(['heroImage' => q(null)]), 'fallback' => 'F'],
        ],
    ],
    'f8 right of ?? after attribute' => [
        'tpl' => "{{ a ?? b.c.one().title ?? '' }}",
        'expect' => 'fix',
        'contains' => ['(a ?? null) is null and (b.c ?? null) ?'],
        'contexts' => [fn () => ['a' => 'A', 'b' => e(['c' => q(e(['title' => 'T']))])], fn () => ['b' => e(['c' => q(e(['title' => 'T']))])], fn () => ['a' => null, 'b' => e(['c' => q(null)])]],
    ],
    'f8 chain of queries' => [
        'tpl' => "{% set a = entry.a.one() ?? entry.b.one() ?? entry.c.one() ?? null %}{{ a ?? 'none' }}",
        'expect' => 'fix',
        'contains' => ['fix the error for "entry.a.one() ??" on this line first'],
        'contexts' => [
            fn () => ['entry' => e(['a' => q('A'), 'b' => q('B'), 'c' => q('C')])],
            fn () => ['entry' => e(['a' => q(null), 'b' => q('B'), 'c' => q('C')])],
            fn () => ['entry' => e(['a' => q(null), 'b' => q(null), 'c' => q('C')])],
            fn () => ['entry' => e(['a' => q(null), 'b' => q(null), 'c' => q(null)])],
        ],
    ],
    'f8 two queries, both reported' => [
        'tpl' => '{{ entry.heroImage.one() ?? globals.fallbackImage.one() ?? null }}',
        'expect' => 'fix',
        'contexts' => [
            fn () => ['entry' => e(['heroImage' => q('H')]), 'globals' => e(['fallbackImage' => q('G')])],
            fn () => ['entry' => e(['heroImage' => q(null)]), 'globals' => e(['fallbackImage' => q('G')])],
        ],
    ],
    'f8 and inside or' => ['tpl' => "{{ x and (y or q.image.one().url ?? 'f') }}", 'expect' => 'fix', 'contains' => ['x and not y and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 or after and' => ['tpl' => "{{ x and y or q.image.one().url ?? 'f' }}", 'expect' => 'fix', 'contains' => ['not (x and y) and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 and after or' => ['tpl' => "{{ x or y and q.image.one().url ?? 'f' }}", 'expect' => 'fix', 'contains' => ['not x and y and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 nested ternary then' => ['tpl' => "{{ x ? y ? q.image.one().url ?? 'f' : 1 : 2 }}", 'expect' => 'fix', 'contains' => ['x and y and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 nested ternary else' => ['tpl' => "{{ x ? 1 : y ? q.image.one().url ?? 'f' : 2 }}", 'expect' => 'fix', 'contains' => ['not x and y and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 else of nested ternary' => ['tpl' => "{{ x ? y ? 1 : q.image.one().url ?? 'f' : 2 }}", 'expect' => 'fix', 'contains' => ['x and not y and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 or condition joined' => ['tpl' => "{{ x or y ? (p and q.image.one().url ?? 'f') : 2 }}", 'expect' => 'fix', 'contains' => ['(x or y) and p and (q.image ?? null) ?'], 'contexts' => $xy],
    'f8 condition with a query' => ['tpl' => '{% if a.b.all()|length and a.b.one().url ?? false %}y{% endif %}', 'expect' => 'byhand', 'contains' => ['runs a query itself']],

    // 9. Property-style names that are fields, not queries
    'f9 min max count' => ['tpl' => '{{ field.min ?? 0 }} {{ settings.max ?? 10 }} {{ block.count ?? 3 }} {{ a.sum ?? 1 }} {{ a.nth ?? 1 }} {{ a.exists ?? 1 }} {{ a.column ?? 1 }} {{ a.scalar ?? 1 }} {{ a.average ?? 1 }}', 'expect' => 'none'],
    'f9 hash value' => ['tpl' => '{% set opts = { limit: entry.max ?? 10 } %}', 'expect' => 'none'],
    'f9 count() is a query' => [
        'tpl' => '{{ entry.relatedThing.count() ?? 0 }}',
        'expect' => 'fix',
        'contexts' => [fn () => ['entry' => e(['relatedThing' => q([1, 2])])]],
    ],
    'f9 bare one and all are queries' => [
        'tpl' => "{% set slides = block.slides.all ?? [] %}{{ slides|length }}{{ block.image.one ?? 'none' }}",
        'expect' => 'fix',
        'contexts' => [fn () => ['block' => e(['slides' => q([1, 2]), 'image' => q(null)])], fn () => ['block' => e(['slides' => q(null), 'image' => q('I')])]],
    ],

    // 10. Tags in the middle of a structure
    'f10 case' => ['tpl' => "{% switch x %}{% case a.b.one().t ?? 'y' %}1{% endswitch %}", 'expect' => 'byhand', 'contains' => ['{% case %}']],
    'f10 elseif' => [
        'tpl' => '{% if a %}A{% elseif b.c.one().x ?? false %}B{% else %}C{% endif %}',
        'expect' => 'fix',
        'contains' => ['{% set queriedC = not a and (b.c ?? null) ? b.c.one() : null %}', 'right before the "{% if %}" on line 1'],
        'contexts' => [
            fn () => ['a' => true, 'b' => e(['c' => q(e(['x' => true]))])],
            fn () => ['a' => false, 'b' => e(['c' => q(e(['x' => true]))])],
            fn () => ['a' => false, 'b' => e(['c' => q(e(['x' => false]))])],
            fn () => ['a' => false, 'b' => e(['c' => q(null)])],
        ],
    ],
    'f10 second elseif with nested if' => [
        'tpl' => '{% if a %}A{% if z %}Z{% endif %}{% elseif d == 1 %}D{% elseif b.c.one().x ?? false %}B{% endif %}',
        'expect' => 'fix',
        'contains' => ['{% set queriedC = not a and not (d == 1) and (b.c ?? null) ? b.c.one() : null %}'],
        'contexts' => [
            fn () => ['a' => true, 'z' => true, 'd' => 0, 'b' => e(['c' => q(e(['x' => true]))])],
            fn () => ['a' => false, 'z' => true, 'd' => 1, 'b' => e(['c' => q(e(['x' => true]))])],
            fn () => ['a' => false, 'z' => true, 'd' => 0, 'b' => e(['c' => q(e(['x' => true]))])],
        ],
    ],
    'f10 elseif after query condition' => ['tpl' => '{% if a.one() %}A{% elseif b.c.one().x ?? false %}B{% endif %}', 'expect' => 'byhand', 'contains' => ['runs a query itself']],
    'f10 whitespace control' => [
        'tpl' => "<p>\n    {%- if x -%}\n  {{- q.image.one().url ?? 'f' -}}\n  {%- endif %}</p>",
        'expect' => 'fix',
        'contains' => ['{%- set queriedImage = (q.image ?? null) ? q.image.one() : null %}'],
        'contexts' => $xy,
    ],
    'f10 for header' => [
        'tpl' => "{% for i in x ? q.image.all() ?? ['z'] : [] %}{{ i }}{% endfor %}",
        'expect' => 'fix',
        'contains' => ['{% set queriedImage = x and (q.image ?? null) ? q.image.all() : null %}'],
        'contexts' => [fn () => ['x' => true, 'q' => e(['image' => q([1, 2])])], fn () => ['x' => false, 'q' => e(['image' => q([1, 2])])]],
    ],
    'f10 block shortcut' => ['tpl' => "{% block title entry.image.one().title ?? 'x' %}", 'expect' => 'byhand', 'contains' => ['{% block %}']],
    'f10 include with' => [
        'tpl' => "{% include x ? 'p' : 'p' with { image: block.image.one() ?? default, other: 1 } %}",
        'templates' => ['p' => '{{ image.url ?? image }}'],
        'expect' => 'fix',
        'lacks' => ['condition keeps'],
        'contexts' => [fn () => ['x' => true, 'default' => 'D', 'block' => e(['image' => q(null)])], fn () => ['x' => false, 'default' => 'D', 'block' => e(['image' => q(e(['url' => 'I']))])]],
    ],

    // 11. Quoting strings
    'f11 interpolation' => [
        'tpl' => "{{ entry.image.one().getUrl(\"a#{b}\") ?? '' }}",
        'expect' => 'fix',
        'contains' => ['replace "entry.image.one().getUrl("a#{b}") ?? \'\'" with "queriedImage.getUrl("a#{b}") ?? \'\'"'],
        'contexts' => [fn () => ['b' => 'B', 'entry' => e(['image' => q(e(['url' => 'U']))])], fn () => ['b' => 'B', 'entry' => e(['image' => q(null)])]],
    ],
    'f11 nested interpolation' => [
        'tpl' => "{{ entry.image.one().getUrl(\"a#{ b ~ \"c#{b}\" }d\") ?? '' }}",
        'expect' => 'fix',
        'contexts' => [fn () => ['b' => 'B', 'entry' => e(['image' => q(e(['url' => 'U']))])]],
    ],
    'f11 escaped quote' => [
        'tpl' => "{{ entry.image.one().getUrl('it\\'s') ?? '' }}",
        'expect' => 'fix',
        'contexts' => [fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])]],
    ],
    'f11 string with line break' => ['tpl' => "{{ entry.image.one().getUrl('a\nb') ?? '' }}", 'expect' => 'byhand', 'contains' => ['cannot quote']],

    // 12. Multi-line expressions
    'f12 multi-line hash' => [
        'tpl' => "{{ {\n  a: 1,\n  b: entry.image.one().url\n     ?? 'x'\n}|json_encode }}",
        'expect' => 'fix',
        'contains' => ['shown here on one line'],
        'contexts' => [fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])], fn () => ['entry' => e(['image' => q(null)])]],
    ],
    'f12 multi-line ?? null' => [
        'tpl' => "{{ entry.rel.one()\n  ?? null }}",
        'expect' => 'fix',
        'contexts' => [fn () => ['entry' => e(['rel' => q('R')])]],
    ],
    'f12 multi-line condition' => [
        'tpl' => "{{ x\n  ? q.image.one().url ?? 'f'\n  : 2 }}",
        'expect' => 'fix',
        'contexts' => $xy,
    ],

    // 14. Three evaluations
    'f14 attribute after query' => [
        'tpl' => "{{ e.image.one().url ?? 'fb' }}",
        'expect' => 'fix',
        'contains' => ['runs more than once'],
        'contexts' => [fn () => ['e' => e(['image' => q(e(['url' => 'U']))])], fn () => ['e' => e(['image' => q(null)])]],
    ],

    // Earlier cases (scratchpad/tpl/cases.twig and cond.twig)
    'cases redundant one' => ['tpl' => "{% set beforeImage = block.beforeImage.one() ?? null %}{{ beforeImage ?? 'none' }}", 'expect' => 'fix', 'contexts' => [fn () => ['block' => e(['beforeImage' => q(null)])], fn () => ['block' => e(['beforeImage' => q('B')])]]],
    'cases craft all with' => ['tpl' => "{% set x = craft.entries.section('packages').with(['a']).all() ?? [] %}{{ x|length }}", 'expect' => 'byhand', 'contains' => ['would run again for each check'], 'contexts' => [fn () => ['craft' => e(['entries' => e(['section' => e(['with' => q([1])])])])]]],
    'cases ternary redundant' => ['tpl' => "{% set t = block.fieldLayout ? (block.hubspotTeamMember.one() ?? null) : null %}{{ t ?? 'none' }}", 'expect' => 'fix', 'contexts' => [fn () => ['block' => e(['fieldLayout' => true, 'hubspotTeamMember' => q('T')])], fn () => ['block' => e(['fieldLayout' => false, 'hubspotTeamMember' => q('T')])]]],
    'cases else chain' => [
        'tpl' => "{% set b = block.useCustomImage ? null : (teamMember.bannerImageLarge.eagerly().one() ?? teamMember.bannerImageMedium.eagerly().one() ?? alt ?? null) %}{{ b ?? 'none' }}",
        'expect' => 'byhand',
        'contains' => ['would run again for each check'],
        'contexts' => [
            fn () => ['alt' => 'ALT', 'block' => e(['useCustomImage' => true]), 'teamMember' => e(['bannerImageLarge' => q('L'), 'bannerImageMedium' => q('M')])],
            fn () => ['alt' => 'ALT', 'block' => e(['useCustomImage' => false]), 'teamMember' => e(['bannerImageLarge' => q('L'), 'bannerImageMedium' => q('M')])],
            fn () => ['alt' => 'ALT', 'block' => e(['useCustomImage' => false]), 'teamMember' => e(['bannerImageLarge' => q(null), 'bannerImageMedium' => q('M')])],
            fn () => ['alt' => 'ALT', 'block' => e(['useCustomImage' => false]), 'teamMember' => e(['bannerImageLarge' => q(null), 'bannerImageMedium' => q(null)])],
        ],
    ],
    'cases group first' => ['tpl' => "{{ (entry.things.all()|first).title ?? 'x' }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['things' => q([])])], fn () => ['entry' => e(['things' => q([e(['title' => 'T'])])])]]],
    'cases fine' => ['tpl' => '{% set ok = block.subtitle ?? null %}{% set ok2 = photo ?? fallback.one() %}{% set ok3 = block.videoSrc.value ?? null %}{% if (entry.items) ?? false %}{% endif %}', 'expect' => 'none'],
    'cases whitespace control set' => ['tpl' => "a\n  {%- set label = craft.entries.section(\"labels\").one()??   null -%}\n  {{ label ?? 'none' }}", 'expect' => 'byhand', 'contains' => ['would run again for each check'], 'contexts' => [fn () => ['craft' => e(['entries' => q('L')])]]],
    'cases include hash' => [
        'tpl' => "{% include 'p' with { image: block.image.one() ?? default, other: 1 } %}",
        'templates' => ['p' => '{{ image.url ?? image }}'],
        'expect' => 'fix',
        'contexts' => [fn () => ['default' => 'D', 'block' => e(['image' => q(null)])], fn () => ['default' => 'D', 'block' => e(['image' => q(e(['url' => 'I']))])]],
    ],
    'cond hash after ternary' => ['tpl' => '{% set h = { a: z ? 1 : 2, b: w.image.one() ?? other } %}{{ h.b.url ?? h.b }}', 'expect' => 'fix', 'lacks' => ['condition keeps'], 'contexts' => [fn () => ['z' => false, 'other' => 'O', 'w' => e(['image' => q(null)])], fn () => ['z' => true, 'other' => 'O', 'w' => e(['image' => q(e(['url' => 'W']))])]]],
    'cond and in if' => ['tpl' => '{% if show and entry.hero.one() ?? fallback %}Y{% endif %}', 'expect' => 'fix', 'contains' => ['show and (entry.hero ?? null) ?'], 'contexts' => [fn () => ['show' => false, 'fallback' => true, 'entry' => e(['hero' => q(null)])], fn () => ['show' => true, 'fallback' => false, 'entry' => e(['hero' => q(null)])], fn () => ['show' => true, 'fallback' => false, 'entry' => e(['hero' => q('H')])]]],
    'cond ?:' => ['tpl' => '{% set k = entry.flag ?: entry.hero.one() ?? fb %}{{ k }}', 'expect' => 'byhand', 'contains' => ['depending on a "?:"'], 'contexts' => [fn () => ['fb' => 'FB', 'entry' => e(['flag' => 'F', 'hero' => q('H')])], fn () => ['fb' => 'FB', 'entry' => e(['flag' => '', 'hero' => q('H')])], fn () => ['fb' => 'FB', 'entry' => e(['flag' => '', 'hero' => q(null)])]]],
    'other subscript after all()' => ['tpl' => "{{ entry.images.all()[0] ?? 'none' }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['images' => q([])])], fn () => ['entry' => e(['images' => q(['I'])])]]],
    'other filter after all()' => ['tpl' => "{{ entry.things.all()|first ?? 'none' }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['things' => q([])])], fn () => ['entry' => e(['things' => q(['T'])])]]],
    'other in for loop' => ['tpl' => "{% for b in blocks %}{{ b.image.one().url ?? '-' }}{% endfor %}", 'expect' => 'fix', 'contexts' => [fn () => ['blocks' => [e(['image' => q(null)]), e(['image' => q(e(['url' => 'U']))])]]]],
    'other set with ~' => ['tpl' => "{% set x = entry.image.one() ?? null ~ 'a' %}{{ x }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q('I')])]]],
    'other unary minus' => ['tpl' => '{{ -a.things.count() ?? 0 }}', 'expect' => 'fix', 'contexts' => [fn () => ['a' => e(['things' => q([1, 2])])]]],
    'other macro body' => ['tpl' => "{% macro card(item) %}{{ item.image.one().url ?? '' }}{% endmacro %}{{ _self.card(i) }}", 'expect' => 'fix', 'contexts' => [fn () => ['i' => e(['image' => q(e(['url' => 'U']))])]]],
    'other set in middle of chain' => ['tpl' => "{% set u = entry.image.one().url ?? 'none' %}{{ u }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'other multi-target set' => ['tpl' => "{% set a, b = x.y.one() ?? 'n', 2 %}{{ a }}{{ b }}", 'expect' => 'fix', 'contexts' => [fn () => ['x' => e(['y' => q(null)])]]],
];
