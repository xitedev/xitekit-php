<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function detailCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes the detail case', function (string $name): void {
    expect(ResourceCases::problems(new CaseApp, detailCase($name)))->toBe([]);
})->with(['detail-blocks', 'detail-sections']);

it('catches a detail fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), detailCase($name))))->toContain($problem);
})->with([
    'blocks from every column' => ['blocks-unfiltered', 'detail-blocks', 'manager: page: leak: the body leaks `AC-001`'],
    'a header status without its see' => ['header-unfiltered', 'detail-blocks', 'readonly: page: body'],
    'a header status over a masked column' => ['header-masked-status', 'detail-blocks', 'manager: page: leak: the body leaks `draft`'],
    'an enum value as its label' => ['enum-value-as-label', 'detail-blocks', 'admin: page: body'],
    'a masked enum with its label' => ['enum-masked-with-label', 'detail-blocks', 'readonly: page: status 500, expected 200'],
    'a percent as a fraction' => ['percent-as-fraction', 'detail-blocks', 'admin: page: body'],
    'formatted items as plain text' => ['cells-plain', 'detail-blocks', 'admin: page: body'],
    'a record outside the scope' => ['unscoped', 'detail-blocks', 'manager: page-outside: status 200, expected 404'],
    'sections from every column' => ['blocks-unfiltered', 'detail-sections', 'readonly: page: leak: the body leaks `AC-001`'],
    'a sections header status without its see' => ['header-unfiltered', 'detail-sections', 'readonly: page: body'],
    'a sections header status over a masked column' => ['header-masked-status', 'detail-sections', 'manager: page: leak: the body leaks `draft`'],
]);

it('requires bare refusals of a detail page with a page ability (D157)', function (): void {
    $dir = editedCase('detail-blocks', fn (string $dir) => editJson("{$dir}/input.json", function (stdClass $input): void {
        $input->detail->ability = 'items.view';
    }));
    expect(ResourceCases::problems(new CaseApp, $dir))->toBe([])
        ->and(implode("\n", ResourceCases::problems(new CaseApp('refusal-with-body'), $dir)))
        ->toContain('manager: page-outside: a refusal is not bare: body "{\"message\":\"Refused\"}"')
        ->toContain('Content-Type application/json');
});
