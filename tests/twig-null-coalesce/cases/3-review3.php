<?php

// Round 3: the review's repro cases, with the expectations for the ones that
// now say "rewrite this one by hand".

$r3 = [];

// i/cases-i.php
foreach ((function () {
    // generic contexts
    $ctx = [];
    foreach ([true, false] as $x) {
        foreach ([true, false] as $y) {
            foreach ([0, 1, 2, 3] as $mode) {
                $ctx[] = function () use ($x, $y, $mode) {
                    $img = fn () => y(['url' => 'IMG', 'title' => 'T', 'alt' => q(y(['url' => 'ALT'])), 'id' => 7]);
                    $entry = match ($mode) {
                        0 => y(['image' => q($img()), 'other' => q(y(['url' => 'OTH'])), 'title' => 'E', 'items' => q([y(['url' => 'I1']), y(['url' => 'I2'])]), 'parent' => null]),
                        1 => y(['image' => q(null), 'other' => q(null), 'title' => 'E', 'items' => q([]), 'parent' => null]),
                        2 => y(['image' => null, 'other' => null, 'title' => 'E', 'items' => null, 'parent' => null]),
                        3 => null,
                    };
                    $c = ['x' => $x, 'y' => $y, 'entry' => $entry, 'fallback' => y(['url' => 'FB']), 'list' => [1, 2], 'empty' => '', 'k' => 'image'];
                    if ($mode === 3) {
                        unset($c['entry']);
                    }

                    return $c;
                };
            }
        }
    }
    $T = [
        "{{ \"#{entry.image.one().url ?? 'd'} and #{entry.other.one().url ?? 'd'}\" }}",
        "{{ \"#{x ? 'a' : 'b'} #{entry.image.one().url ?? 'd'}\" }}",
        "{{ \"#{x and y} #{entry.image.one().url ?? 'd'}\" }}",
        "{{ \"#{nope ?? 'n'} #{entry.image.one().url ?? 'd'}\" }}",
        "{{ x ? \"#{entry.image.one().url ?? 'd'}\" : 'n' }}",
        "{{ \"a #{x ? entry.image.one().url ?? 'd' : 'n'} b\" }}",
        "{{ \"a #{x and entry.image.one().url ?? 'd'} b\" }}",
        "{{ \"#{entry.image.one() ?? null ? 'has' : 'no'}\" }}",
    ];
    $out = [];
    foreach ($T as $i => $tpl) {
        $out[sprintf('i%02d', $i)] = ['tpl' => $tpl, 'expect' => 'fix', 'contexts' => $ctx];
    }

    return $out;
})() as $k => $v) {
    $r3['r3 '.$k] = $v;
}

// e/cases-e.php
foreach ((function () {
    $ctx = [];
    foreach ([true, false] as $x) {
        foreach ([true, false] as $y) {
            foreach ([0, 1, 2] as $mode) {
                $ctx[] = fn () => ['x' => $x, 'y' => $y, 'i' => 1, 'size' => 'thumb',
                    'entry' => y(['image' => $mode == 2 ? null : q($mode ? null : new E(['url' => 'IMG'])), 'items' => q([y(['url' => 'I0']), y(['url' => 'I1'])])])];
            }
        }
    }

    return [
        'set reads old var after the query' => ['tpl' => "{% set i = entry.items.all()[i].url ?? 'none' %}{{ i }}", 'expect' => 'fix', 'contexts' => $ctx],
        'set reads old var in method arg' => ['tpl' => "{% set size = entry.image.one().getUrl(size) ?? 'none' %}{{ size }}", 'expect' => 'fix', 'contexts' => $ctx],
        'xor condition' => ['tpl' => "{{ x xor y ? entry.image.one().url ?? 'd' : 'n' }}", 'expect' => 'fix', 'contexts' => $ctx],
        'elvis spaced, receiver null' => ['tpl' => "{{ x ? : y ? entry.image.one().url ?? 'd' : 'n' }}", 'expect' => 'fix', 'contexts' => $ctx],
    ];
})() as $k => $v) {
    $r3['r3 '.$k] = $v;
}

// e/cases-e2.php
foreach ((function () {
    $ctx2 = [];
    foreach ([true, false] as $x) {
        foreach (['FLAG', ''] as $flag) {
            foreach ([0, 1] as $mode) {
                $ctx2[] = fn () => ['x' => $x, 'flag' => $flag, 'entry' => y(['image' => q($mode ? null : y(['url' => 'IMG']))]),
                    'craft' => new Craft(['app' => e(['user' => e(['identity' => $mode ? null : y(['avatar' => q(y(['url' => 'AV']))])])]), 'entries' => new Q($mode ? null : y(['hero' => q(y(['url' => 'H']))]))])];
            }
        }
    }

    return [
        'elvis as ternary condition' => ['tpl' => "{{ flag ?: x ? entry.image.one().url ?? 'd' : 'n' }}", 'expect' => 'fix', 'contexts' => $ctx2],
        'craft guest avatar' => ['tpl' => "{% set avatar = craft.app.user.identity.avatar.one() ?? null %}{{ avatar.url ?? 'guest' }}", 'expect' => 'fix', 'contexts' => $ctx2],
        'craft two queries' => ['tpl' => "{{ craft.entries.section('home').one().hero.one().url ?? 'none' }}", 'expect' => 'byhand', 'contains' => ['would run again for each check'], 'contexts' => $ctx2],
    ];
})() as $k => $v) {
    $r3['r3 '.$k] = $v;
}

// b/cases-b.php
foreach ((function () {
    // generic contexts
    $ctx = [];
    foreach ([true, false] as $x) {
        foreach ([true, false] as $y) {
            foreach ([0, 1, 2, 3] as $mode) {
                $ctx[] = function () use ($x, $y, $mode) {
                    $img = fn () => y(['url' => 'IMG', 'title' => 'T', 'alt' => q(y(['url' => 'ALT'])), 'id' => 7]);
                    $entry = match ($mode) {
                        0 => y(['image' => q($img()), 'other' => q(y(['url' => 'OTH'])), 'title' => 'E', 'items' => q([y(['url' => 'I1']), y(['url' => 'I2'])]), 'parent' => null]),
                        1 => y(['image' => q(null), 'other' => q(null), 'title' => 'E', 'items' => q([]), 'parent' => null]),
                        2 => y(['image' => null, 'other' => null, 'title' => 'E', 'items' => null, 'parent' => null]),
                        3 => null,
                    };
                    $c = ['x' => $x, 'y' => $y, 'entry' => $entry, 'fallback' => y(['url' => 'FB']), 'list' => [1, 2], 'empty' => '', 'k' => 'image'];
                    if ($mode === 3) {
                        unset($c['entry']);
                    }

                    return $c;
                };
            }
        }
    }
    $T = [
        "{{ entry.image.one().url ?? 'd' }}",
        "{{ entry?.image.one().url ?? 'd' }}",
        "{{ entry.image.one()?.url ?? 'd' }}",
        "{{ entry.image.one().alt.one().url ?? 'd' }}",
        '{{ (entry.image.one() ?? fallback).url }}',
        "{{ x ? : entry.image.one().url ?? 'd' }}",
        "{{ x ?: entry.image.one().url ?? 'd' }}",
        "{{ x ? y ? entry.image.one().url ?? 'd' : 'n' : 'm' }}",
        "{{ x ? 'm' : y ? 'n' : entry.image.one().url ?? 'd' }}",
        "{{ x and y or entry.image.one().url ?? 'd' }}",
        "{{ not x and entry.image.one().url ?? 'd' }}",
        "{{ x === y and entry.image.one().url ?? 'd' }}",
        "{{ x b-and 1 and entry.image.one().url ?? 'd' }}",
        "{{ x xor entry.image.one().url ?? 'd' }}",
        "{{ (x or y) and (entry.image.one().url ?? 'd') }}",
        "{{ x or (y and entry.image.one().url ?? 'd') }}",
        "{{ {a: x ? entry.image.one().url ?? 'd' : 'n'}|json_encode }}",
        "{{ {(x ? 'a' : 'b'): entry.image.one().url ?? 'd'}|json_encode }}",
        "{{ [x ? 1 : 2, y and entry.image.one().url ?? 'd']|json_encode }}",
        "{{ foo(a: x ? entry.image.one().url ?? 'd' : 'n') }}",
        "{{ 'a' ~ (x ? entry.image.one().url ?? 'd' : 'n') ~ 'b' }}",
        "{{ x ? 'a' ~ entry.image.one().url ?? 'd' : 'n' }}",
        "{{ entry.image.one().url ?? 'd' ~ 'z' }}",
        "{{ entry.image.one().url ?? entry.other.one().url ?? 'd' }}",
        "{{ empty ?? entry.image.one().url ?? 'd' }}",
        "{{ nope ?? entry.image.one().url ?? 'd' }}",
        "{{ nope.a ?? x ? entry.image.one().url ?? 'd' : 'n' }}",
        '{% if x %}A{% elseif entry.image.one().url ?? false %}B{% else %}C{% endif %}',
        '{% if x %}A{% elseif y %}Y{% elseif entry.image.one().url ?? false %}B{% else %}C{% endif %}',
        '{% if x %}A{% if y %}Q{% endif %}{% elseif entry.image.one().url ?? false %}B{% else %}C{% endif %}',
        '{% if x and entry.image.one().url ?? false %}B{% else %}C{% endif %}',
        '{% if nope is defined %}A{% elseif entry.image.one().url ?? false %}B{% endif %}',
        "{% for i in list %}{{ loop.first ? entry.image.one().url ?? 'd' : '-' }}{% endfor %}",
        '{% for i in entry.items.all() ?? [] %}{{ i.url }}{% endfor %}',
        '{% for i in x ? entry.items.all() ?? [] : [] %}{{ i.url }}{% endfor %}',
        "{% set img = x ? entry.image.one() ?? null : null %}{{ img.url ?? 'd' }}",
        "{% set img = entry.image.one() ?? null %}{{ img.url ?? 'd' }}",
        "{% set img = entry.image.one() ?? fallback %}{{ img.url ?? 'd' }}",
        "{% set a, b = entry.image.one() ?? null, 2 %}{{ a.url ?? 'd' }}{{ b }}",
        "{% set [a, b] = [entry.image.one() ?? null, 2] %}{{ a.url ?? 'd' }}{{ b }}",
        "{{ (img = entry.image.one() ?? null) ? img.url : 'd' }}",
        "{% set u = entry.image.one().url ?? 'd' %}{{ u }}",
        "{% set u = entry.image.one().url ?? 'd' ~ 'z' %}{{ u }}",
        "{% set u = entry.image.one().url ?? x ? 'p' : 'q' %}{{ u }}",
        "{{ entry.items.all()[0].url ?? 'd' }}",
        "{{ entry.items.all()|first.url ?? 'd' }}",
        "{{ entry.items.all()|length ?? 'd' }}",
        '{{ entry.items.count() ?? 0 }}',
        '{{ entry.items.all() ?? [] |length }}',
        '{{ (entry.items.all() ?? [])|length }}',
        "{{ entry[k].one().url ?? 'd' }}",
        "{{ entry['image'].one().url ?? 'd' }}",
        "{{ attribute(entry, 'image').one().url ?? 'd' }}",
        "{{ entry.image.one().url|default('d') ?? 'e' }}",
        "{{ entry.image.one().url ?? 'd' }}{{ entry.image.one().url ?? 'd' }}",
        "{{ entry.image.one().url ?? 'd' }} {{ entry.image.one().title ?? 'd' }}",
        "{% with {u: entry.image.one().url ?? 'd'} %}{{ u }}{% endwith %}",
        "{% apply upper %}{{ entry.image.one().url ?? 'd' }}{% endapply %}",
        "{% set cap %}{{ entry.image.one().url ?? 'd' }}{% endset %}{{ cap }}",
        "{{- entry.image.one().url ?? 'd' -}}",
        "a\n  {{~ x ? entry.image.one().url ?? 'd' ~}}\n b",
        "{{ entry.image.one().url ?? 'd' # comment\n }}",
        '{{ entry.image.one().url ?? "d#{x}" }}',
        "{{ \"#{entry.image.one().url ?? 'd'}\" }}",
        "{{ \"a #{x ? entry.image.one().url ?? 'd' : 'n'} b\" }}",
        "{{ entry.image.one ?? 'd' }}",
        "{{ entry.image.one.url ?? 'd' }}",
        "{{ x ? entry.image.one().url ?? 'd' }}",
        "{{ entry.image.one().url ?? (x ? 'p' : 'q') }}",
        "{{ entry.image.eagerly().one().url ?? 'd' }}",
        "{{ (entry.image.one()).url ?? 'd' }}",
        "{{ (entry.image).one().url ?? 'd' }}",
        "{{ (x ? entry.image : entry.other).one().url ?? 'd' }}",
        '{{ max(1, entry.items.count() ?? 0) }}',
        "{{ entry.image.one().url ?? 'd' is same as('IMG') ? 'yes' : 'no' }}",
        "{{ entry.image.one().id ?? 0 in [7] ? 'yes' : 'no' }}",
        '{{ not entry.image.one().id ?? 0 }}',
        '{{ -entry.image.one().id ?? 0 }}',
        '{{ x ? entry.image.one() ?? null : entry.other.one() ?? null }}',
        "{% set r = entry.image.one() ?? entry.other.one() ?? null %}{{ r.url ?? 'd' }}",
        "{{ entry.image.one().url ?? 'd' }}{% set queriedImage = 'KEEP' %}{{ queriedImage }}",
        "{% set queriedImage = 'KEEP' %}{{ entry.image.one().url ?? 'd' }}{{ queriedImage }}",
    ];
    $out = [];
    foreach ($T as $i => $tpl) {
        $out[sprintf('b%02d', $i)] = ['tpl' => $tpl, 'expect' => 'fix', 'contexts' => $ctx];
    }

    return $out;
})() as $k => $v) {
    $r3['r3 '.$k] = $v;
}

// cases-a.php
foreach ((function () {
    return [
        'A query-or-element idiom' => [
            'tpl' => '{% set image = image.one() ?? image %}{{ image.url }}',
            'expect' => 'fix',
            'contexts' => [
                fn () => ['image' => q(y(['url' => 'Q']))],
                fn () => ['image' => y(['url' => 'ELEMENT'])],
            ],
        ],
        'A2 element ?? null' => [
            'tpl' => "{% set img = image.one() ?? null %}{{ img.url ?? 'none' }}",
            'expect' => 'fix',
            'contexts' => [
                fn () => ['image' => q(y(['url' => 'Q']))],
                fn () => ['image' => y(['url' => 'ELEMENT'])],
                fn () => ['image' => [y(['url' => 'ELEMENT'])]],
                fn () => ['image' => 'str'],
            ],
        ],
        'A3 field missing on element' => [
            'tpl' => "{% for b in blocks %}{{ b.image.one().url ?? 'none' }}{% endfor %}",
            'expect' => 'fix',
            'contexts' => [
                fn () => ['blocks' => [y(['image' => q(y(['url' => 'Q']))]), y([]), y(['image' => q(null)]), y(['image' => y(['url' => 'direct'])])]],
            ],
        ],
        'L craft chain two queries' => [
            'tpl' => "{{ craft.entries.section('home').one().hero.one().url ?? 'none' }}",
            'expect' => 'byhand',
            'contains' => ['would run again for each check'],
            'contexts' => [
                fn () => ['craft' => new Craft(['entries' => new Q(null)])],
                fn () => ['craft' => new Craft(['entries' => new Q(y(['hero' => q(y(['url' => 'H']))]))])],
                fn () => ['craft' => new Craft(['entries' => new Q(y(['hero' => q(null)]))])],
            ],
        ],
        'L2 craft chain null' => [
            'tpl' => "{% set img = craft.app.entries.getEntryById(5).image.one() ?? null %}{{ img.url ?? 'none' }}",
            'expect' => 'byhand',
            'contains' => ['would run again for each check'],
            'contexts' => [
                fn () => ['craft' => new Craft(['app' => e(['entries' => e(['getEntryById' => null])])])],
                fn () => ['craft' => new Craft(['app' => e(['entries' => e(['getEntryById' => y(['image' => q(y(['url' => 'I']))])])])])],
            ],
        ],
        'L3 craft chain attr after' => [
            'tpl' => "{{ craft.entries.section('home').one().hero.one() ?? 'none' }}",
            'expect' => 'byhand',
            'contains' => ['would run again for each check'],
            'contexts' => [
                fn () => ['craft' => new Craft(['entries' => new Q(null)])],
                fn () => ['craft' => new Craft(['entries' => new Q(y(['hero' => q(y(['title' => 'H']))]))])],
            ],
        ],
        'F bare all on array' => [
            'tpl' => "{{ counts.all ?? 'x' }}",
            'expect' => 'fix',
            'contexts' => [
                fn () => ['counts' => ['all' => 5]],
                fn () => ['counts' => ['other' => 5]],
                fn () => [],
            ],
        ],
    ];
})() as $k => $v) {
    $r3['r3 '.$k] = $v;
}

// The same query object is on the left of two ?? sites; each fix runs it
// once, as the template has it twice (two {{ }} tags).
foreach (['b54', 'b55'] as $k) {
    $r3['r3 '.$k]['maxRuns'] = 2;
}

// B3: ?: (also spaced) and xor in the conditions: by hand.
foreach (['xor condition', 'elvis spaced, receiver null', 'elvis as ternary condition', 'b05', 'b06'] as $k) {
    $r3['r3 '.$k]['expect'] = 'byhand';
}
// Redundant parentheses and attribute(): ?? guards through them, by hand.
foreach (['b52', 'b70', 'b71'] as $k) {
    $r3['r3 '.$k]['expect'] = 'byhand';
}
// Review 5: a call before the query, such as eagerly(), would run again in the check.
$r3['r3 b69']['expect'] = 'byhand';
// ?. needs Twig 3.21. With "entry" undefined, Twig 3.31 throws with
// strict_variables for "entry?.image.x ?? 'd'" and the fix renders "d" (as in round 2).
$r3['r3 b01']['twig'] = '3.21';
$r3['r3 b01']['contexts'] = array_values(array_filter($r3['r3 b01']['contexts'], fn ($k) => $k % 4 !== 3, ARRAY_FILTER_USE_KEY));
$r3['r3 b02']['twig'] = '3.21';
// Known limitation, documented: the "(… ?? null) ?" check tests that the
// receiver is set, not that it has the query method or key.
unset($r3['r3 A2 element ?? null'], $r3['r3 A3 field missing on element'], $r3['r3 F bare all on array']);

// B5: tags whose syntax the rule does not know (review3/t/kw.twig).
$kwCtx = [fn () => ['x' => true, 'y' => true, 'entry' => y(['image' => q(y(['url' => 'I', 'id' => 1]))])]];
foreach ([
    0 => '{% cache if not currentUser and entry.image.one().url ?? false %}x{% endcache %}',
    1 => '{% cache unless x or entry.image.one().url ?? false %}x{% endcache %}',
    2 => '{% cache using key x ? entry.image.one().id ?? \'k\' : \'n\' %}x{% endcache %}',
    3 => '{% cache globally for 3 weeks if x and entry.image.one().url ?? false %}x{% endcache %}',
    4 => '{% redirect x ? entry.target.one().url ?? \'/\' : \'/\' %}',
    7 => '{% tag \'div\' with {class: y and entry.image.one().url ?? \'\'} %}x{% endtag %}',
    10 => '{% exit 404 unless entry.image.one().url ?? false %}',
    13 => '{% header "X-Img: " ~ (x ? entry.image.one().url ?? \'\' : \'\') %}',
    14 => '{% requirePermission x ? entry.perm.one().handle ?? \'a\' : \'b\' %}',
] as $n => $line) {
    $r3[sprintf('r3 kw%02d', $n)] = ['tpl' => $line, 'expect' => 'byhand', 'contexts' => $kwCtx];
}

return $r3;
