<?php

// Round 2: the review's cases (review2/cases.php, b2/, b3/) and more for each finding.

$img = fn () => e(['url' => 'IMG', 'title' => 'Img']);

$im = fn ($u = 'U') => q(e(['url' => $u]));

$ctx = [
    fn () => ['testimonial' => e(['caseOrPartner' => q(e(['backgroundImage' => q('BG')])), 'image' => q('IMG')])],
    fn () => ['testimonial' => e(['caseOrPartner' => q(e(['backgroundImage' => q('BG')])), 'image' => q(null)])],
    fn () => ['testimonial' => e(['caseOrPartner' => q(null), 'image' => q('IMG')])],
    fn () => ['testimonial' => e(['caseOrPartner' => q(null), 'image' => q(null)])],
    fn () => ['testimonial' => e(['caseOrPartner' => q(null)])],
    fn () => ['testimonial' => e(['caseOrPartner' => q(e([])), 'image' => q(null)])],
];

return [
    'prec redundant chain and' => ['tpl' => '{% if a.b.one().c.one() ?? null and y %}Y{% else %}N{% endif %}', 'expect' => 'fix', 'contexts' => [
        fn () => ['y' => false, 'a' => e(['b' => q(e(['c' => q('C')]))])],
        fn () => ['y' => true, 'a' => e(['b' => q(e(['c' => q('C')]))])],
        fn () => ['y' => true, 'a' => e(['b' => q(null)])],
    ]],
    'prec redundant chain concat' => ['tpl' => "{{ 'x' ~ a.b.one().c.one() ?? null }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['a' => e(['b' => q(e(['c' => q('C')]))])],
        fn () => ['a' => e(['b' => q(null)])],
    ]],
    'prec redundant chain ternary' => ['tpl' => "{{ a.b.one().c.one() ?? null ? 'yes' : 'no' }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['a' => e(['b' => q(e(['c' => q('C')]))])],
        fn () => ['a' => e(['b' => q(null)])],
    ]],
    'prec all chain' => ['tpl' => '{{ a.b.one().c.all() ?? []|length }}', 'expect' => 'fix', 'contexts' => [
        fn () => ['a' => e(['b' => q(e(['c' => q([1, 2])]))])],
    ]],
    'subscript key' => ['tpl' => "{% set label = labels[entry.type.one().slug] ?? 'Default' %}{{ label }}", 'expect' => 'byhand', 'contains' => ['inside "[entry.type.one().slug]"'], 'contexts' => [
        fn () => ['labels' => ['a' => 'A'], 'entry' => e(['type' => q(e(['slug' => 'a']))])],
        fn () => ['labels' => ['a' => 'A'], 'entry' => e(['type' => q(e(['slug' => 'zz']))])],
    ]],
    'subscript key print' => ['tpl' => "{{ labels[entry.type.one().slug].x ?? 'Default' }}", 'expect' => 'byhand', 'contexts' => [
        fn () => ['labels' => ['a' => ['x' => 'A']], 'entry' => e(['type' => q(e(['slug' => 'a']))])],
        fn () => ['labels' => ['a' => 'A'], 'entry' => e(['type' => q(e(['slug' => 'zz']))])],
    ]],
    'intermediate null' => ['tpl' => "{{ entry.author.photo.one().url ?? 'none' }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['entry' => e(['author' => e(['photo' => q(e(['url' => 'U']))])])],
        fn () => ['entry' => e(['author' => null])],
    ]],
    'missing field on block' => ['tpl' => "{% for block in blocks %}{% set image = block.image.one() ?? null %}{{ image.url ?? '-' }}{% endfor %}", 'expect' => 'fix', 'contexts' => [
        fn () => ['blocks' => [e(['image' => q(e(['url' => 'U']))]), e([])]],
    ]],
    'missing field on block hoist' => ['tpl' => "{% for block in blocks %}{{ block.image.one().url ?? '-' }}{% endfor %}", 'expect' => 'fix', 'contexts' => [
        fn () => ['blocks' => [e(['image' => q(e(['url' => 'U']))]), e([])]],
    ]],
    'all first then one' => ['tpl' => "{{ entry.blocks.all()|first.image.one().url ?? '-' }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['entry' => e(['blocks' => q([e(['image' => q(e(['url' => 'U']))])])])],
        fn () => ['entry' => e(['blocks' => q([])])],
    ]],
    'same name two errors one tag' => ['batchAll' => true, 'contains' => ['queriedImage2'], 'tpl' => "{% include 'p' with {\n a: x.image.one().url ?? 'n',\n b: y.image.one().url ?? 'n'\n} %}", 'templates' => ['p' => '{{a}}{{b}}'], 'expect' => 'fix', 'contexts' => [
        fn () => ['x' => e(['image' => q(e(['url' => 'X']))]), 'y' => e(['image' => q(e(['url' => 'Y']))])],
    ]],
    'same name if elseif' => ['contains' => ['fix the error for the query in "x.image.one().url ?? false" first'], 'tpl' => '{% if x.image.one().url ?? false %}X{% elseif y.image.one().url ?? false %}Y{% endif %}', 'expect' => 'fix', 'contexts' => [
        fn () => ['x' => e(['image' => q(null)]), 'y' => e(['image' => q(e(['url' => 'Y']))])],
    ]],

    'nested group' => ['tpl' => "{{ (a.x.one() ?? b).url ?? 'c' }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['a' => e(['x' => q(e(['url' => 'U']))]), 'b' => e(['url' => 'B'])], fn () => ['a' => e(['x' => q(null)]), 'b' => e(['url' => 'B'])], fn () => ['a' => e(['x' => q(null)]), 'b' => null]]],
    'right chain ternary' => ['tpl' => "{{ a ? b : c ?? d.x.one().url ?? 'e' }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['a' => true, 'b' => 'B', 'd' => e(['x' => q(e(['url' => 'U']))])], fn () => ['a' => false, 'b' => 'B', 'c' => 'C', 'd' => e(['x' => q(e(['url' => 'U']))])], fn () => ['a' => false, 'b' => 'B', 'd' => e(['x' => q(e(['url' => 'U']))])]]],
    'not prefix' => ['tpl' => '{% if not entry.image.one() ?? false %}N{% endif %}', 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q('I')])]]],
    'is test' => ['tpl' => "{{ entry.image.one() ?? x is same as(1) ? 'a' : 'b' }}", 'expect' => 'fix', 'contexts' => [fn () => ['x' => 1, 'entry' => e(['image' => q(null)])], fn () => ['x' => 1, 'entry' => e(['image' => q('I')])]]],
    'elseif with is defined' => ['tpl' => '{% if hero is defined and hero %}H{% elseif entry.image.one().url ?? false %}I{% endif %}', 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['hero' => 1, 'entry' => e(['image' => q('I')])], fn () => ['entry' => e(['image' => q(e(['url' => 'u']))])]]],
    'elseif in for with ws' => ['tpl' => "{% for b in bs %}\n  {%- if b.t == 'a' -%}\n A\n  {%- elseif b.image.one().url ?? false -%}\n I\n  {%- endif -%}\n{% endfor %}", 'expect' => 'fix', 'contexts' => [fn () => ['bs' => [e(['t' => 'a', 'image' => q(null)]), e(['t' => 'b', 'image' => q(e(['url' => 'u']))]), e(['t' => 'b', 'image' => q(null)])]]]],
    'filter arg' => ['tpl' => "{{ entry.image.one()|default(fb) ?? 'x' }}", 'expect' => 'fix', 'contexts' => [fn () => ['fb' => 'F', 'entry' => e(['image' => q(null)])], fn () => ['fb' => 'F', 'entry' => e(['image' => q('I')])]]],
    'method after' => ['tpl' => "{{ entry.image.one().getUrl('t') ?? 'x' }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'macro call arg' => ['tpl' => '{% macro card(i) %}[{{ i }}]{% endmacro %}{{ _self.card(entry.image.one() ?? fb) }}', 'expect' => 'fix', 'contexts' => [fn () => ['fb' => 'F', 'entry' => e(['image' => q(null)])], fn () => ['fb' => 'F', 'entry' => e(['image' => q('I')])]]],
    'interp string' => ['tpl' => "{{ \"a #{entry.image.one().url ?? 'n'} b\" }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'with tag' => ['tpl' => '{% with { i: entry.image.one() ?? fb } only %}{{ i }}{% endwith %}', 'expect' => 'fix', 'contexts' => [fn () => ['fb' => 'F', 'entry' => e(['image' => q(null)])], fn () => ['fb' => 'F', 'entry' => e(['image' => q('I')])]]],
    'set capture' => ['tpl' => "{% set h %}{{ entry.image.one().url ?? 'n' }}{% endset %}{{ h }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'child template set' => ['maxRuns' => 2, 'why' => 'the same query object is on the left of two ?? sites; each fix runs it once, as the template has it twice', 'tpl' => "{% extends 'base' %}{% set u = c ? entry.image.one().url ?? 'n' : 'z' %}{% block b %}{{ u }}{{ entry.image.one().url ?? 'n' }}{% endblock %}", 'templates' => ['base' => '<{% block b %}{% endblock %}>'], 'expect' => 'fix', 'contexts' => [fn () => ['c' => true, 'entry' => e(['image' => q(null)])], fn () => ['c' => false, 'entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'for in if' => ['tpl' => '{% for i in entry.items.all() ?? fb %}{{ i }}{% else %}E{% endfor %}', 'expect' => 'fix', 'contexts' => [fn () => ['fb' => [9], 'entry' => e(['items' => q([1, 2])])], fn () => ['fb' => [9], 'entry' => e(['items' => q(null)])]]],
    'property one ?? null in if and' => ['tpl' => '{% if block.image.one() ?? null and y %}Y{% else %}N{% endif %}', 'expect' => 'fix', 'contexts' => [fn () => ['y' => false, 'block' => e(['image' => q('I')])], fn () => ['y' => true, 'block' => e(['image' => q('I')])]]],
    'ternary same line dup text' => ['contains' => ['(occurrence 2 of 2 of that text on line 1'], 'tpl' => "{{ data.a.b.one().url ?? '' }}|{{ a.b.one().url ?? '' }}", 'expect' => 'fix', 'contexts' => [fn () => ['data' => e(['a' => e(['b' => q(e(['url' => 'D']))])]), 'a' => e(['b' => q(e(['url' => 'A']))])]]],
    'hash expr key' => ['tpl' => "{{ {(k): x ? entry.image.one().url ?? 'n' : 'z'}|json_encode }}", 'expect' => 'fix', 'contexts' => [fn () => ['k' => 'k', 'x' => true, 'entry' => e(['image' => q(null)])], fn () => ['k' => 'k', 'x' => false, 'entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'named arg' => ['tpl' => "{{ foo(x: entry.image.one().url ?? 'n') }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])]]],
    'short ternary no else' => ['tpl' => "{{ x ? entry.image.one().url ?? 'n' }}", 'expect' => 'fix', 'contexts' => [fn () => ['x' => true, 'entry' => e(['image' => q(null)])], fn () => ['x' => false, 'entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'in operator' => ['tpl' => "{{ k in ['a'] and entry.image.one().url ?? 'n' ? 1 : 0 }}", 'expect' => 'fix', 'contexts' => [fn () => ['k' => 'a', 'entry' => e(['image' => q(null)])], fn () => ['k' => 'b', 'entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'compare then and' => ['tpl' => '{% if a == 1 and b != 2 or entry.image.one().url ?? false %}Y{% endif %}', 'expect' => 'fix', 'contexts' => [fn () => ['a' => 1, 'b' => 1, 'entry' => e(['image' => q(null)])], fn () => ['a' => 1, 'b' => 2, 'entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'set in loop reused name' => ['tpl' => '{% for b in bs %}{% set image = b.image.one() ?? fb %}{{ image }}{% endfor %}', 'expect' => 'fix', 'contexts' => [fn () => ['fb' => 'F', 'bs' => [e(['image' => q('A')]), e(['image' => q(null)])]]]],
    'hoist in loop leak' => ['tpl' => "{% for b in bs %}{% if b.show %}{{ b.image.one().url ?? '-' }}{% endif %}{% endfor %}", 'expect' => 'fix', 'contexts' => [fn () => ['bs' => [e(['show' => true, 'image' => q(e(['url' => 'A']))]), e(['show' => true, 'image' => q(null)])]]]],
    'include inherits ctx' => ['contains' => ['queriedImage'], 'tpl' => "{{ entry.image.one().url ?? '-' }}{% include 'p' %}", 'templates' => ['p' => '{{ image ?? "noimg" }}'], 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(e(['url' => 'A']))])], fn () => ['image' => 'OUTER', 'entry' => e(['image' => q(e(['url' => 'A']))])]]],
    'block reads ctx' => ['tpl' => "{% extends 'base' %}{% block b %}{{ entry.heading.one().title ?? '-' }}{% endblock %}", 'templates' => ['base' => '{% block b %}{% endblock %}{{ heading ?? "nohead" }}'], 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['heading' => q(e(['title' => 'A']))])]]],
    'apply both' => ['tpl' => "{{ a.b.one().url ?? '' }}", 'expect' => 'fix', 'contexts' => [fn () => ['a' => e(['b' => q(e(['url' => 'A']))])]]],
    'null safe' => ['twig' => '3.21', 'tpl' => "{{ entry.image.one()?.url ?? 'n' }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])]]],
    'spread' => ['tpl' => "{{ foo(...[entry.image.one().url ?? 'n']) }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => e(['image' => q(null)])]]],

    'site testimonials' => ['tpl' => "{% set caseOrPartner = testimonial.caseOrPartner.eagerly().one %}\n{% set image = testimonial.image.eagerly().one ?? caseOrPartner.backgroundImage.eagerly().one ?? null %}[{{ image }}]", 'expect' => 'byhand', 'contains' => ['would run again for each check'], 'contexts' => $ctx],

    // Round 2, own cases
    'r2 guard: every way the chain before the query can fail' => ['tpl' => "{{ entry.author.photo.one().url ?? 'none' }}", 'expect' => 'fix', 'contexts' => [
        fn () => [], fn () => ['entry' => null], fn () => ['entry' => e([])], fn () => ['entry' => e(['author' => null])], fn () => ['entry' => e(['author' => e([])])],
        fn () => ['entry' => e(['author' => e(['photo' => null])])], fn () => ['entry' => e(['author' => e(['photo' => q(null)])])], fn () => ['entry' => e(['author' => e(['photo' => q(e(['url' => 'U']))])])],
        fn () => ['entry' => e(['author' => e(['photo' => q(e([]))])])],
    ]],
    'r2 guard: subscript in the receiver' => ['tpl' => "{{ entry.images[k].one().url ?? '-' }}", 'expect' => 'fix', 'contexts' => [
        fn () => ['k' => 'a'], fn () => ['k' => 'a', 'entry' => e(['images' => []])], fn () => ['k' => 'a', 'entry' => e(['images' => ['a' => q(e(['url' => 'U']))]])], fn () => ['entry' => e(['images' => ['a' => q(null)]])],
    ]],
    'r2 guard: ?? null in set' => ['tpl' => "{% set image = block.image.one() ?? null %}{{ image ?? 'none' }}", 'expect' => 'fix',
        'fixed' => "{% set image = (block.image ?? null) ? block.image.one() : null %}{{ image ?? 'none' }}",
        'contexts' => [fn () => [], fn () => ['block' => null], fn () => ['block' => e([])], fn () => ['block' => e(['image' => q('I')])], fn () => ['block' => e(['image' => q(null)])]]],
    'r2 guard: ?? [] after all()' => ['tpl' => '{{ (block.items.all() ?? [])|length }}', 'expect' => 'fix', 'contains' => ['((block.items ?? null) ? block.items.all() : [])'],
        'contexts' => [fn () => [], fn () => ['block' => e([])], fn () => ['block' => e(['items' => q([1, 2])])]]],
    'r2 guard: eagerly() in the receiver' => ['tpl' => "{% set image = block.image.eagerly().one ?? null %}{{ image ?? 'none' }}", 'expect' => 'byhand', 'contains' => ['would run again for each check'],
        'contexts' => [fn () => [], fn () => ['block' => e([])], fn () => ['block' => e(['image' => q('I')])]]],
    'r2 craft root needs no check' => ['tpl' => "{% set l = craft.entries.section('x').one() ?? null %}{{ l ?? 'none' }}", 'expect' => 'byhand',
        // Review 5: the check would run section('x') again.
        'contains' => ['would run again for each check'],
        'contexts' => [fn () => ['craft' => e(['entries' => q('L')])], fn () => ['craft' => e(['entries' => q(null)])]]],
    'r2 chained ?? null in set' => ['tpl' => "{% set img = a.b.one().c.one() ?? null %}{{ img ?? 'n' }}", 'expect' => 'fix', 'contexts' => [
        fn () => [], fn () => ['a' => e([])], fn () => ['a' => e(['b' => q(null)])], fn () => ['a' => e(['b' => q(e([]))])], fn () => ['a' => e(['b' => q(e(['c' => q('C')]))])],
    ]],
    'r2 hoisted query in a loop over blocks without the field' => ['tpl' => "{% for block in blocks %}{% if block.show ?? true %}{{ block.image.one().url ?? '-' }}{% endif %}{% endfor %}", 'expect' => 'fix', 'contexts' => [
        fn () => ['blocks' => [e(['image' => q(e(['url' => 'U']))]), e([]), e(['show' => false, 'image' => q(e(['url' => 'V']))]), e(['image' => null])]],
    ]],
    'r2 two tags with the same field on one line' => ['tpl' => "{{ x.image.one().url ?? 'n' }}{{ y.image.one().url ?? 'n' }}", 'expect' => 'fix', 'batchAll' => true, 'contains' => ['queriedImage2'], 'contexts' => [
        fn () => ['x' => e(['image' => q(e(['url' => 'X']))]), 'y' => e(['image' => q(e(['url' => 'Y']))])], fn () => ['y' => e(['image' => q(null)])],
    ]],
    'r2 two tags with the same field on two lines' => ['tpl' => "{{ x.image.one().url ?? 'n' }}\n{% set i = y.image.one() ?? null %}{{ i.url ?? 'm' }}", 'expect' => 'fix', 'batchAll' => true, 'contexts' => [
        fn () => ['x' => e(['image' => q(e(['url' => 'X']))]), 'y' => e(['image' => q(e(['url' => 'Y']))])],
    ]],
    'r2 same text twice in one tag' => ['maxRuns' => 2, 'why' => 'the same query object is on the left of two ?? sites; each fix runs it once, as the template has it twice', 'tpl' => "{{ foo(a.b.one().url ?? '') ~ foo(a.b.one().url ?? '') }}", 'expect' => 'fix', 'contains' => ['occurrence 1 of 2', 'occurrence 2 of 2'], 'contexts' => [
        fn () => ['a' => e(['b' => q(e(['url' => 'A']))])], fn () => ['a' => e(['b' => q(null)])],
    ]],
    'r2 hoisted name does not reach an include' => ['tpl' => "{{ entry.link.one().url ?? '-' }}{% include 'p' %}", 'templates' => ['p' => '{{ link ?? "nolink" }}'], 'expect' => 'fix', 'contexts' => [
        fn () => ['entry' => e(['link' => q(e(['url' => 'A']))])], fn () => ['link' => 'OUTER', 'entry' => e(['link' => q(null)])],
    ]],
    'r2 named argument after a positional one' => ['tpl' => "{{ foo(x: x ? entry.image.one().url ?? 'n' : 'z') }}", 'expect' => 'fix', 'contains' => ['x and (entry.image ?? null) ?'], 'contexts' => [
        fn () => ['x' => true, 'entry' => e(['image' => q(null)])], fn () => ['x' => false, 'entry' => e(['image' => q(e(['url' => 'U']))])],
    ]],
    // Not with "entry" undefined: Twig 3.31 then throws with strict_variables
    // for "entry?.image.x ?? 'n'" (but not for "entry?.image ?? 'n'"); the fix renders "n".
    'r2 null-safe before the query' => ['twig' => '3.21', 'tpl' => "{{ entry?.image.one().url ?? 'n' }}", 'expect' => 'fix', 'contexts' => [fn () => ['entry' => null], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])],
    ]],
    'r2 null-safe after the query' => ['twig' => '3.21', 'tpl' => "{% set u = entry.image.one()?.url ?? 'n' %}{{ u }}", 'expect' => 'fix', 'contexts' => [
        fn () => [], fn () => ['entry' => e(['image' => q(null)])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])],
    ]],
    'r2 function call before the query runs once' => ['tpl' => "{{ foo(entry).image.one().url ?? '-' }}", 'expect' => 'fix', 'contains' => ['{% set queriedResult = foo(entry) %}', '(queriedResult.image ?? null) ?'], 'contexts' => [
        fn () => ['entry' => null], fn () => ['entry' => e([])], fn () => ['entry' => e(['image' => q(e(['url' => 'U']))])],
    ]],
];
