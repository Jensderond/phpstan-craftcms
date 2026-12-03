<?php

// Final review before v1.4.0: the repros of blocking findings B1-B5, the
// review's crash templates (review4/crash/t, t2), and the conditions of the
// real-site fixes that must keep their fix.

// `a.b.one().c`, `entry.image.one().url` and friends: found, not found, no receiver, undefined
$abc = [
    fn () => ['a' => e(['b' => q(e(['c' => 'C']))]), 'entry' => y(['image' => q(y(['url' => 'U', 'title' => 'T', 'id' => 1]))]), 'b' => 'B', 'f' => 'F'],
    fn () => ['a' => e(['b' => q(null)]), 'entry' => y(['image' => q(null)]), 'b' => 'B', 'f' => 'F'],
    fn () => ['a' => e(['b' => null]), 'entry' => y(['image' => null]), 'b' => 'B', 'f' => 'F'],
    fn () => ['b' => 'B', 'f' => 'F'],
];
$fix = fn (string $tpl, array $more = []) => ['tpl' => $tpl, 'expect' => 'fix', 'contexts' => $abc] + $more;
$byHand = fn (string $tpl, array $more = []) => ['tpl' => $tpl, 'expect' => 'byhand', 'contexts' => $abc] + $more;

return [
    // B1: invalid UTF-8 (Latin-1) must never reach a message: PHPStan's
    // formatters fail on it and print nothing at all.
    'b1 latin1 in the fallback' => $byHand("<p>{{ entry.image.one().title ?? 'Geen afbeelding voor caf\xe9' }}</p>", ['contains' => ['not valid UTF-8']]),
    'b1 latin1 in the query' => $byHand("{{ entry['caf\xe9'].one().title ?? 'x' }}", ['contains' => ['not valid UTF-8']]),
    'b1 latin1 elsewhere in the template' => $fix("<p>caf\xe9</p>{{ entry.image.one().title ?? 'x' }}"),
    'b1 binary' => $byHand("{{ a.one() ?? b }}\xff\xfe{{ c.d.one().e ?? \"\xff\" }}"),

    // B2: text before a tag that also occurs in a comment before it
    'b2 comment before, multi-line' => $fix("{#\n<img src=\"{{- entry.image.one().url ?? '/old.png' }}\">\n#}\n<img src=\"{{ entry.image.one().url ?? '/new.png' }}\">", [
        'contains' => ["'/new.png'"],
        'lacks' => ['/old.png', '{{-'],
        'fixed' => "{#\n<img src=\"{{- entry.image.one().url ?? '/old.png' }}\">\n#}\n<img src=\"{% set queriedImage = (entry.image ?? null) ? entry.image.one() : null %}{{ queriedImage.url ?? '/new.png' }}\">",
    ]),
    'b2 comment before, indented' => $fix("<div>\n  {# old:\n  {{- entry.image.one().url ?? 1 -}}\n  #}\n  {{ entry.image.one().url ?? 2 }}\n</div>", ['lacks' => ['?? 1', '{{-', '-}}']]),
    'b2 comment before, same line' => $fix('{# {{ a.b.one().c ?? 1 }} #} {{ a.b.one().c ?? 1 }}', ['contains' => ['occurrence 2 of 2']]),
    'b2 comment before, next line' => $fix("{# TODO\n  {{- a.b.one().c ?? 1 }}\n#}\n  {{ a.b.one().c ?? 1 }}\n"),
    'b2 comment with whitespace control' => $fix('x {#- {{ a.b.one().c ?? 1 }} -#} x {{ a.b.one().c ?? 1 }}'),
    'b2 verbatim before' => $fix('{% verbatim %}{{ a.b.one().c ?? 1 }}{% endverbatim %} {{ a.b.one().c ?? 1 }}', ['contains' => ['occurrence 2 of 2']]),
    'b2 crlf' => $fix("<div>\r\n  {{ entry.image.one().url ?? \"x\" }}\r\n</div>\r\n{{ a.b.one() ?? null }}\r\n", ['lacks' => ['by hand']]),
    'b2 crlf, comment and multi-line tag' => $fix("{# a\r\n#}\r\n<p>\r\n{{ a.b.one().c\r\n  ?? 1 }}</p>\r\n{{ entry.image.one().url ?? 'x' }}", ['lacks' => ['by hand']]),
    'b2 bom' => $fix("\xef\xbb\xbf{{ entry.image.one().url ?? \"x\" }}\n"),

    // B3: ?. skips the arguments and subscripts after it when its receiver is null
    'b3 nullsafe method argument' => $byHand("{{ category?.getLink(entry.image.one().title ?? 'd') }}", ['twig' => '3.21', 'contains' => ['?. is null']]),
    'b3 nullsafe filter in argument' => $byHand("{{ hero?.getUrl(transforms.all()|first.handle ?? 'small') }}", ['twig' => '3.21', 'contains' => ['?. is null']]),
    'b3 nullsafe subscript' => $byHand('{{ entry?.title[q.one().id ?? 0] }}', ['twig' => '3.21', 'contains' => ['?. is null']]),
    'b3 nullsafe earlier in the chain' => $byHand("{{ entry?.image.one().getUrl(other.image.one().url ?? 'd') ?? 'z' }}", ['twig' => '3.21', 'contains' => ['?. is null']]),
    'b3 nullsafe argument in a ternary' => $byHand("{{ b ? category?.getLink(entry.image.one().title ?? 'd') : '' }}", ['twig' => '3.21', 'contains' => ['?. is null']]),
    'b3 dot before the call still fixed' => $fix("{{ b.foo(entry.image.one().title ?? 'd') ?? 'z' }}", ['contexts' => [
        fn () => ['b' => y(['foo' => 'FOO']), 'entry' => y(['image' => q(y(['title' => 'T']))])],
        fn () => ['b' => y(['foo' => 'FOO']), 'entry' => y(['image' => q(null)])],
    ]]),

    // B4: `not` takes more than the next operand
    'b4 not with product' => $byHand('{{ label ?? not 2 * entry.image.one().ratio ?? 1 }}'),
    'b4 not not' => $byHand('{{ label ?? not not entry.items.all()|first.hidden ?? false }}'),
    'b4 not' => $byHand('{{ label ?? not entry.items.all()|first.hidden ?? false }}'),
    'b4 minus' => $byHand('{{ label ?? -entry.image.one().ratio ?? 1 }}'),
    'b4 not in the left operand of a ternary' => $fix("{{ not b ? entry.image.one().url ?? 'd' : 'n' }}"),
    'b4 ?? without unary keeps its condition' => $fix("{{ f ?? entry.image.one().url ?? 'd' }}", ['contains' => ['(f ?? null) is null']]),

    // B5: conditions are copied into the {% set %}, so they must have no calls
    'b5 random condition' => $byHand("{{ random(1) ? entry.image.one().title ?? 'A' : 'B' }}"),
    'b5 method condition' => $byHand("{{ craft.app.session.getFlash('notice') ? entry.image.one().title ?? 'A' : 'B' }}"),
    'b5 filter condition' => $byHand("{{ entry.items|length ? entry.items.one().title ?? 'A' : 'B' }}"),
    'b5 function in and' => $byHand("{{ seq() and entry.image.one().title ?? 'A' }}"),
    'b5 function in ??' => $byHand("{{ foo(f) ?? entry.image.one().title ?? 'A' }}"),
    'b5 function in earlier if' => $byHand('{% if random(1) %}A{% elseif entry.image.one().title ?? false %}B{% endif %}'),
    'b5 test with arguments' => $byHand("{{ b is same as(f) ? entry.image.one().title ?? 'A' : 'B' }}"),
    'b5 plain conditions keep their fix' => $fix("{% if b == 'x' or not f.c is defined %}A{% elseif b is not null and entry.image.one().title ?? false %}B{% endif %}{{ (b ~ 'x') in ['Bx'] ? entry.image.one().url ?? 'd' : '' }}"),
    // The real-site cases: services-container and logo-slider
    'b5 site: target ?' => ['tpl' => "{{ target ? target.image.one().url ?? 'd' : '' }}", 'expect' => 'fix', 'contains' => ['target and (target.image ?? null) ?'], 'contexts' => [
        fn () => ['target' => y(['image' => q(y(['url' => 'U']))])],
        fn () => ['target' => y(['image' => q(null)])],
        fn () => ['target' => null],
    ]],
    'b5 site: item.type.handle ==' => ['tpl' => "{% for item in items %}{{ item.type.handle == 'partner' ? item.logo.one().url ?? 'd' : '' }}{% endfor %}", 'expect' => 'fix', 'contains' => ["item.type.handle == 'partner' and"], 'contexts' => [
        fn () => ['items' => [y(['type' => y(['handle' => 'partner']), 'logo' => q(y(['url' => 'L']))]), y(['type' => y(['handle' => 'client']), 'logo' => q(null)]), y(['type' => y(['handle' => 'partner']), 'logo' => q(null)])]],
    ]],

    // Crash templates (review4/crash/t): no crash, messages PHPStan can print
    'crash broken syntax' => ['tpl' => "{{ a.one() ?? }}\n{{ ?? b }}\n{{ .one() ?? c }}\n{{ (a.one() ?? }}\n{{ a.one()) ?? b }}\n{% set = a.one() ?? b %}\n{% elseif a.b.one().c ?? d %}\n{{ a ? : b.c.one().d ?? e }}\n{{ : a.b.one().c ?? 1 }}\n{{ ] ?? a.one() ?? b }}", 'expect' => 'none'],
    'crash unclosed' => ['tpl' => "{{ entry.image.one().url ?? \"x\" }}\n{% if %}{{ unclosed ", 'expect' => 'none'],
    'crash text only' => ['tpl' => "?? .one() plain text\n", 'expect' => 'none'],
    'crash escapes' => $fix("{{ entry.image.one().url ?? \"a\\d\" }}\n{{ \"x\\y\" ~ a.b.one() ?? null }}"),
    'crash inline comments' => $byHand("{{ a.b.one().c # inline comment\n ?? 1 }}\n{{ a.b.one().c ?? 1 # c2\n }}"),
    'crash multi-line' => $byHand("{{ a.b.one().c ?? \"multi\nline\" }}\n{{ a.b.one()\n   .c\n   ?? 1 }}\n"),
    'crash percent' => $fix("{{ a.b.one().c ?? '%s %d 100%' }}{% set x = entry.image.one().url ?? '%1\$s' %}{{ x }}"),
];
