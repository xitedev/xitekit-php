<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\MalformedCase;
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
})->with(['detail-activity', 'detail-blocks', 'detail-sections', 'detail-widget-reorder']);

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
    'an ability checked after the record' => ['ability-after-record', 'detail-activity', 'outsider: out-of-scope: status 404, expected 403'],
    'activity entries without their see' => ['no-see', 'detail-activity', 'manager: more: leak: the body leaks `AC-000`'],
    'unmasked activity values' => ['unmasked', 'detail-activity', 'manager: page: leak: the body leaks `+380501234500`'],
    'a cursor of any record' => ['cursor-any-record', 'detail-activity', 'admin: other-record: body'],
    'a cursor of any block' => ['cursor-any-block', 'detail-activity', 'admin: history-cross: body'],
    'a cursor without expiry' => ['cursor-no-expiry', 'detail-activity', 'manager: expired-more: body'],
    'an unseen block served by its cursor' => ['trusts-block-cursor', 'detail-activity', 'admin: notes-unseen: status 200, expected 404'],
    'an unseen block unlike an unknown one' => ['unseen-block-tells', 'detail-activity', 'admin: unknown-unseen: answers unlike its twin notes-unseen: header x-block'],
    'an unknown block with a body' => ['unknown-block-not-found', 'detail-activity', 'admin: unknown-block: a refusal is not bare: body'],
    'an unseen block refused with a body' => ['refusal-with-body', 'detail-activity', 'admin: notes-unseen: a refusal is not bare: body'],
    'every block for every actor' => ['every-block', 'detail-activity', 'admin: notes-unseen: status 200, expected 404'],
    'activity outside the scope' => ['unscoped', 'detail-activity', 'manager: out-of-scope: status 200, expected 404'],
    'widget rows of any record' => ['rows-any-record', 'detail-widget-reorder', 'manager: other-record-row: status 204, expected 404'],
    'widget rows outside the scope' => ['unscoped', 'detail-widget-reorder', 'manager: foreign-team-row: status 204, expected 404'],
    'a widget reorder without the record check' => ['record-unchecked', 'detail-widget-reorder', 'manager: record-outside: status 204, expected 404'],
    'moves among other records\' rows' => ['moves-across-records', 'detail-widget-reorder', 'manager: effects: items row 14: position 21, expected 14'],
    'a widget reorder checking the ability first' => ['ability-first', 'detail-widget-reorder', 'readonly: other-record-row: status 403, expected 404'],
    'a widget reorder without its see' => ['no-see', 'detail-widget-reorder', 'outsider: order-own: status 204, expected 403'],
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

it('pairs `sameAs` steps only in detail cases', function (): void {
    $dir = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[1]->sameAs = $request->steps[0]->id;
    }));
    expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class, 'detail and notifications cases only');
});
