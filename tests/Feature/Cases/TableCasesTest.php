<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function tableCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes the table case', function (string $name): void {
    expect(ResourceCases::problems(new CaseApp, tableCase($name)))->toBe([]);
})->with(['scoping', 'column-hidden', 'filter-invalid-422', 'table-query-rules', 'masked-sort-blocked']);

it('catches a table fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), tableCase($name))))->toContain($problem);
})->with([
    'rows outside the scope' => ['unscoped', 'scoping', 'manager: list: body'],
    'a column without its see gate' => ['no-see', 'column-hidden', 'leak'],
    'a sensitive column in clear' => ['unmasked', 'masked-sort-blocked', 'leak'],
    'a search over a masked column' => ['searches-masked', 'masked-sort-blocked', 'manager: search: body'],
    'a sort by a masked column' => ['sorts-masked', 'masked-sort-blocked', 'manager: sort-search: body'],
    'invalid filters dropped for a JSON call' => ['drops-invalid', 'filter-invalid-422', 'bad-date: status 200, expected 422'],
    'a visit without its query errors' => ['no-query-errors', 'table-query-rules', 'bad-filter-visit: body'],
]);
