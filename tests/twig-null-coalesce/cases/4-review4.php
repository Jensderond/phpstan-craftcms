<?php

// Round 4: the review's cases (review4/a), the repros of its blocking
// findings B1-B5, and z0052 from its fuzzing (review4/fz/keep-104.php).

$r4 = [];

// review4/a/cases-a.php
foreach ((function () {
    $img = fn () => y(['url' => 'I<MG', 'title' => 'T', 'id' => 7]);
    $ctx = [];
    foreach ([0, 1, 2, 3] as $mode) {
        foreach ([0, 1, 2] as $om) {
            $ctx[] = function () use ($mode, $om, $img) {
                $entry = match ($mode) {
                    0 => y(['image' => q($img()), 'title' => 'E', 'items' => q([y(['url' => 'I1'])]), 'html' => new Twig\Markup('<p>', 'UTF-8')]),
                    1 => y(['image' => q(null), 'title' => 'E', 'items' => q([]), 'html' => null]),
                    2 => y(['image' => null, 'title' => 'E', 'items' => null, 'html' => null]),
                    3 => null,
                };
                $other = match ($om) {
                    0 => y(['image' => q($img())]), 1 => y(['image' => q(null)]), 2 => null
                };

                return ['entry' => $entry, 'other' => $other, 'x' => true, 'list' => [1, 2]];
            };
        }
    }
    $t = ['base' => 'BASE[{% block b %}{% endblock %}]', 'emb' => 'EMB[{% block b %}{% endblock %}]', 'inc' => 'INC'];
    $c = fn ($tpl) => ['tpl' => $tpl, 'expect' => 'fix', 'contexts' => $ctx, 'templates' => $t];

    return [
        'a01 nullsafe arg' => $c("{{ entry?.foo(other.image.one().url ?? 'd') }}"),
        'a02 nullsafe sub' => $c("{{ entry?.title[other.image.one().id ?? 0] ?? 'z' }}"),
        'a03 left arg' => $c("{{ entry.foo(other.image.one().url ?? 'd') ?? 'z' }}"),
        'a04 child top-level print' => $c("{% extends 'base' %}{{ other.image.one().url ?? 'd' }}{% block b %}B{% endblock %}"),
        'a05 child top-level include' => $c("{% extends 'base' %}{% include 'inc' with {a: other.image.one().url ?? 'd'} %}{% block b %}B{% endblock %}"),
        'a06 embed top-level print' => $c("{% embed 'emb' %}{{ other.image.one().url ?? 'd' }}{% block b %}B{% endblock %}{% endembed %}"),
        'a07 child top-level if' => $c("{% extends 'base' %}{% if other.image.one().url ?? false %}{% set z = 1 %}{% endif %}{% block b %}B{{ z ?? 0 }}{% endblock %}"),
        'a08 esc' => $c("{{ other.image.one().url ?? '<d>' }}"),
        'a09 esc inline' => $c("{{ other.image.one() ?? null }}|{{ entry.html ?? '<x>' }}"),
        'a10 esc tern' => $c("{{ x ? other.image.one().url ?? '<d>' : '<e>' }}"),
        'a11 esc raw' => $c("{{ other.image.one().url ?? '<d>'|raw }}"),
        'a12 esc set' => $c("{% set v = other.image.one().url ?? '<d>' %}{{ v }}"),
        'a13 nullsafe chain arg' => $c("{{ entry?.image.one().getUrl(other.image.one().url ?? 'd') ?? 'z' }}"),
        'a14 neg' => $c('{{ -entry.items.count() ?? 5 }}'),
        'a15 spread' => $c('{{ foo(...entry.items.all() ?? [])|length }}'),
        'a16 length cond' => $c("{{ entry.items|length ? entry.items.one().url ?? 'd' : 'n' }}"),
        'a17 nullsafe arg2' => $c("{{ other?.image.relatedTo(entry.image.one().id ?? 0).one().url ?? 'z' }}"),
    ];
})() as $k => $v) {
    $r4['r4 '.$k] = $v;
}

// B3: ?. skips the arguments and subscripts after it when the receiver is
// null, but a {% set %} before the tag would not: by hand.
foreach (['a01 nullsafe arg', 'a02 nullsafe sub', 'a13 nullsafe chain arg', 'a17 nullsafe arg2'] as $k) {
    $r4['r4 '.$k]['expect'] = 'byhand';
    $r4['r4 '.$k]['contains'] = ['?. is null'];
    $r4['r4 '.$k]['twig'] = '3.21';
}
// B5: the condition has a filter, which the {% set %} would run again
// (`entry.items|length` counts the query).
$r4['r4 a16 length cond']['expect'] = 'byhand';

// z0052 (review4/fz/keep-104.php): `empty ?? not not nope ?? entry.items.all()…`
$r4 += (function () {
    $ctx = [];
    foreach ([true, false] as $x) {
        foreach ([true, false] as $y) {
            foreach ([0, 1, 2, 3] as $mode) {
                $ctx[] = function () use ($x, $y, $mode) {
                    $img = fn () => y(['url' => 'IMG', 'title' => 'T', 'alt' => q(y(['url' => 'ALT', 'alt' => q(null)])), 'id' => 7, 'getUrl' => 'GU']);
                    $entry = match ($mode) {
                        0 => y(['image' => q($img()), 'other' => q(y(['url' => 'OTH', 'alt' => q(null)])), 'title' => 'E', 'items' => q([y(['url' => 'I1']), y(['url' => 'I2'])])]),
                        1 => y(['image' => q(null), 'other' => q(null), 'title' => 'E', 'items' => q([])]),
                        2 => y(['image' => null, 'other' => null, 'title' => 'E', 'items' => null]),
                        3 => null,
                    };
                    $c = ['x' => $x, 'y' => $y, 'entry' => $entry, 'fallback' => y(['url' => 'FB', 'alt' => q($mode ? null : y(['url' => 'FALT', 'alt' => q(null)]))]), 'list' => [1, 2], 'empty' => '', 'k' => 'image'];
                    if ($mode === 3) {
                        unset($c['entry']);
                    }

                    return $c;
                };
            }
        }
    }

    return [
        'z0052' => ['tpl' => '{% for i in list %}{% if loop.last and x and y %}{{ empty ?? not not nope ?? entry.items.all()|first.url ?? x }}{% elseif (foo({a: x == y ? entry.items.count() ?? fallback.url : entry.image.one().url ?? \'d\'}.a)) %}E{% endif %}{% endfor %}', 'expect' => 'fix', 'batchAll' => false, 'templates' => ['inc' => '{{ v.url ?? v }}'], 'contexts' => $ctx],
    ];
})();
// B4: `not not` after `empty ??`: by hand.
$r4['z0052']['expect'] = 'byhand';

return $r4;
