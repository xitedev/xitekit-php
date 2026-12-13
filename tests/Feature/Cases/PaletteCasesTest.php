<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

function paletteCase(): string
{
    return Spec::dir().'/fixtures/access/palette-scope';
}

it('passes the palette case', function (): void {
    expect(ResourceCases::problems(new CaseApp, paletteCase()))->toBe([]);
});

it('catches a palette fault', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), paletteCase())))->toContain($problem);
})->with([
    'rows outside the scope' => ['unscoped', 'manager: gamma: leak: the body leaks `Gamma Tool`'],
    'a module the actor may not see' => ['no-see', 'manager: internal: leak: the body leaks `internal-codes`'],
    'matching masked values' => ['unmasked', 'manager: phone: leak: the body leaks `Alpha Widget`'],
    'the term as a LIKE pattern' => ['wildcards', 'admin: underscore: body'],
    'a palette without its ability' => ['no-palette-ability', 'readonly: alpha: status 200, expected 403'],
    'pages ignoring their size' => ['page-size-ignored', 'admin: internal: /modules/0/cursor is missing'],
    'a cursor after the last page in scope' => ['more-unscoped', 'manager: bolt-page3: body'],
    'a next page matching masked values' => ['next-unmasked', 'manager: pin-next: leak: the body leaks `Nut Eighteen`'],
    'a next page not scoped again' => ['next-unscoped', 'manager: bolt-next: leak: the body leaks `Bolt Ten`'],
    'a cacheable answer' => ['cacheable', 'admin: alpha: header Cache-Control "max-age=60, private", expected "no-store"'],
    'a handler reading its own term' => ['own-term', 'admin: short: body'],
    'a cursor without expiry' => ['cursor-no-expiry', 'admin: bolt-expired: body'],
]);
