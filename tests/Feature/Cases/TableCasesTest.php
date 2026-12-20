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
})->with(['scoping', 'column-hidden', 'column-hidden-stack-child', 'filter-invalid-422', 'table-query-rules', 'masked-sort-blocked', 'reveal-audit', 'relation-counts', 'include-scope', 'reorder-invalid', 'reorder-policy', 'locked-selection', 'action-per-row-policy', 'search-engine-scope', 'table-export', 'table-views']);

it('drops a hidden stack child the app writes into the cells', function (): void {
    expect(ResourceCases::problems(new CaseApp('stack-cells-unfiltered'), tableCase('column-hidden-stack-child')))->toBe([]);
});

it('catches a table fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), tableCase($name))))->toContain($problem);
})->with([
    'rows outside the scope' => ['unscoped', 'scoping', 'manager: list: body'],
    'a column without its see gate' => ['no-see', 'column-hidden', 'leak'],
    'a stack child without its see gate' => ['no-see', 'column-hidden-stack-child', 'manager: list: leak'],
    'a sensitive column in clear' => ['unmasked', 'masked-sort-blocked', 'leak'],
    'views shared by a team' => ['views-shared', 'table-views', 'manager: list-empty: body'],
    'a view that keeps a hidden column' => ['no-see', 'table-views', 'admin: list-after-change: body'],
    'an export without its own ability' => ['export-open', 'table-export', 'readonly: csv: status 200, expected 403'],
    'an export outside the scope' => ['export-unscoped', 'table-export', 'manager: xlsx: leak: the export file leaks `Gamma Tool`'],
    'an export over maxRows' => ['export-unlimited', 'table-export', 'admin: csv: status 500, expected 422'],
    'a search over a masked column' => ['searches-masked', 'masked-sort-blocked', 'manager: search: body'],
    'a sort by a masked column' => ['sorts-masked', 'masked-sort-blocked', 'manager: sort-search: body'],
    'invalid filters dropped for a JSON call' => ['drops-invalid', 'filter-invalid-422', 'bad-date: status 200, expected 422'],
    'a visit without its query errors' => ['no-query-errors', 'table-query-rules', 'bad-filter-visit: body'],
    'a reveal without its audit entry' => ['reveals-unaudited', 'reveal-audit', 'manager: effects: the audit log holds []'],
    'a reveal without the right' => ['reveals-without-right', 'reveal-audit', 'readonly: own-row: status 200, expected 403'],
    'related rows outside their scope' => ['unscoped', 'relation-counts', 'manager: teams: leak: the body leaks `/items/4`'],
    'a many relation counting past its scope' => ['relation-more-unscoped', 'relation-counts', '"more":4'],
    'a related link without its blank filters' => ['relation-link-no-blank', 'relation-counts', '"href":"/items?filter%5Bteam%5D%5B%5D=10"'],
    'a list filter linked in scalar form' => ['relation-link-scalar', 'relation-counts', '"href":"/items?filter%5Bteam%5D=10&filter%5Bstatus%5D="'],
    'a neutral cell for a hidden relation' => ['relation-neutral-cell', 'relation-counts', '"v":"Not available"'],
    'related links without their see' => ['no-see', 'relation-counts', 'readonly: teams: body'],
    'included rows outside their scope' => ['unscoped', 'include-scope', 'manager: include: leak: the body leaks `Beta Gadget`'],
    'the include cap before the scope' => ['include-cap-before-scope', 'include-scope', 'manager: include: body'],
    'a to-one include outside its scope' => ['to-one-unscoped', 'include-scope', 'manager: to-one: leak: the body leaks `Delta Part`'],
    'an included column without its see' => ['no-see', 'include-scope', 'manager: include: leak: the body leaks `AC-00`'],
    'an included sensitive column in clear' => ['unmasked', 'include-scope', 'manager: include: leak: the body leaks `+380501234567`'],
    'an Inertia visit reading include=' => ['visit-reads-include', 'include-scope', 'manager: inertia: body'],
    'a reorder without the right' => ['reorders-without-right', 'reorder-policy', 'readonly: down-own: status 204, expected 403'],
    'a reorder past the scope' => ['reorders-unscoped', 'reorder-policy', 'manager: effects: items row 3'],
    'a run without the right' => ['runs-without-right', 'locked-selection', 'readonly: run-forged: status 200, expected 403'],
    'a run over keys the body names' => ['runs-sent-keys', 'locked-selection', 'admin: effects: items row 3'],
    'a row command outside the scope' => ['buttons-unscoped', 'action-per-row-policy', 'manager: publish-foreign: status 204, expected 404'],
    'a row command without its row policy' => ['buttons-row-unchecked', 'action-per-row-policy', 'manager: publish-published: status 204, expected 403'],
    'a run poll of another actor or session' => ['runs-unbound', 'action-per-row-policy', 'manager: run-poll-peer: status 200, expected 404'],
    'a run channel of another actor or session' => ['channels-unbound', 'action-per-row-policy', 'manager: run-channel-peer: status 200, expected 403'],
    'a reveal outside the scope' => ['unscoped', 'reveal-audit', 'manager: foreign-row: status 200, expected 404'],
    'an engine query without the scope' => ['engine-unscoped', 'search-engine-scope', 'manager: options-epsilon: body'],
    'an engine indexing gated and sensitive fields' => ['engine-indexes-all', 'search-engine-scope', 'manager: see-only: body'],
    'engine candidates without the SQL re-check' => ['engine-trusted', 'search-engine-scope', 'manager: stale-scope: leak: the body leaks `Delta Part`'],
    'cells from the index' => ['engine-cells', 'search-engine-scope', 'manager: stale-value: leak: the body leaks `Beta Gizmo`'],
    'a total counted before the re-check' => ['engine-counts-early', 'search-engine-scope', 'manager: deleted: body'],
    'engine options without the re-check' => ['options-engine-unchecked', 'search-engine-scope', 'manager: options-part: leak: the body leaks `Delta Part`'],
    'an engine picker matching beyond its label' => ['options-engine-any-field', 'search-engine-scope', 'manager: options-code: body'],
]);
