<?php

// Hand-written rewrites the messages suggest as alternatives, checked against the original.

return [
    // 13. The root-variable hint must be safe for an undefined root under strict_variables.
    'f13 hint, ?? null' => [
        "{% set image = block.image.one() ?? null %}{{ image ?? 'none' }}",
        "{% set image = (block ?? null) ? block.image.one() : null %}{{ image ?? 'none' }}",
        [fn () => [], fn () => ['block' => null], fn () => ['block' => e(['image' => q('I')])]],
    ],
    'f13 hint, set' => [
        '{% set image = block.image.one() ?? fb %}{{ image }}',
        '{% set image = (block ?? null) ? block.image.one() : null %}{% set image = image ?? fb %}{{ image }}',
        [fn () => ['fb' => 'F'], fn () => ['fb' => 'F', 'block' => null], fn () => ['fb' => 'F', 'block' => e(['image' => q('I')])]],
    ],
    'f13 hint, hoisted' => [
        "{{ block.image.one().url ?? 'fb' }}",
        "{% set image = (block ?? null) ? block.image.one() : null %}{{ image.url ?? 'fb' }}",
        [fn () => [], fn () => ['block' => null], fn () => ['block' => e(['image' => q(e(['url' => 'U']))])], fn () => ['block' => e(['image' => q(null)])]],
    ],
];
