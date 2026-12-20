<?php

declare(strict_types=1);

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\ExportFormat;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableExport;
use Xite\Xitekit\Laravel\Export;
use Xite\Xitekit\Testing\Cases\ExportFiles;
use Xite\Xitekit\Tests\Support\AdapterApp;

/** @param list<string> $abilities */
function exportNotes(array $abilities, TableExport|false|null $export = null): Table
{
    $table = Table::make('notes')
        ->endpoint('/_xk/table/notes')
        ->column(Column::text('title')->sortable()->filterable())
        ->filter(Filter::select('title')->option('One', 'One')->option('Two', 'Two'))
        ->sort(null, 'title');
    if ($export !== false) {
        $table->export($export ?? TableExport::of(ExportFormat::Csv)->maxRows(2)->can('notes.export'));
    }

    return $table->authorize($abilities);
}

beforeEach(function (): void {
    AdapterApp::install();
    $this->abilities = ['notes.export'];
    $this->export = null;
    $this->rows = 2;
    Route::get('/_xk/table/notes/export', function (Request $request): Response {
        $table = exportNotes($this->abilities, $this->export);
        $export = Export::request($request, $table, 'user:1', 3);
        $export->checkCount($table, $this->rows);
        $file = $export->file($table);
        $rows = array_map(static fn (int $key): Row => Row::of($key)->cell('title', Cell::of("=note {$key}")), range(1, $this->rows));
        $file->push(TableData::of($rows, $export->query->meta($this->rows)));

        return $export->answer($file);
    });
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
});

it('answers the file with its headers, guarded, page and perPage ignored', function (): void {
    $response = $this->get('/_xk/table/notes/export?format=csv&page=2&perPage=1&sort=title', $this->json);
    $response->assertOk()
        ->assertHeader('Cache-Control', 'no-store')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Type', 'text/csv; charset=utf-8');
    expect($response->headers->get('Content-Disposition'))->toMatch('/^attachment; filename="notes-\d{4}-\d{2}-\d{2}\.csv"; filename\*=UTF-8\'\'notes-/')
        ->and(ExportFiles::csv((string) $response->getContent(), ',')['rows'] ?? null)->toBe([['title'], ["'=note 1"], ["'=note 2"]]);
});

it('refuses in the order of D245, every refusal no-store', function (array $query, int $status, ?Closure $arrange = null): void {
    $arrange?->call($this);
    $response = $this->get('/_xk/table/notes/export?'.http_build_query($query), $this->json);
    $response->assertStatus($status)->assertHeader('Cache-Control', 'no-store');
    expect($response->headers->get('Content-Disposition'))->toBeNull();
})->with([
    'no export declared' => [['format' => 'csv'], 404, function (): void {
        $this->export = false;
    }],
    'no export ability' => [['format' => 'csv'], 403, function (): void {
        $this->abilities = [];
    }],
    'unknown format before the ability' => [['format' => 'pdf'], 403, function (): void {
        $this->abilities = [];
    }],
    'unoffered format' => [['format' => 'xlsx'], 400],
    'no format' => [[], 400],
    'selection other than 1' => [['format' => 'csv', 'selection' => '2'], 400],
    'invalid filter' => [['format' => 'csv', 'filter' => ['title' => 'Nope']], 422],
    'over maxRows' => [['format' => 'csv'], 422, function (): void {
        $this->rows = 3;
    }],
]);

it('refuses a repeated format or selection', function (string $query): void {
    $this->get('/_xk/table/notes/export?'.$query, $this->json)->assertStatus(400)->assertHeader('Cache-Control', 'no-store');
})->with(['format=csv&format=csv', 'format=csv&selection=1&selection=1']);

it('names the maxRows refusal under export', function (): void {
    $this->rows = 3;
    $this->get('/_xk/table/notes/export?format=csv', $this->json)->assertStatus(422)->assertExactJson(['message' => 'Unprocessable Content', 'errors' => ['export' => ['The export has more than 2 rows. Narrow it with filters or search.']]]);
});

it('limits the exports an actor may start a minute', function (): void {
    foreach (range(1, 3) as $ignored) {
        $this->get('/_xk/table/notes/export?format=csv', $this->json)->assertOk();
    }
    $refused = $this->get('/_xk/table/notes/export?format=csv', $this->json);
    $refused->assertStatus(429)->assertHeader('Cache-Control', 'no-store');
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('needs the protocol header even when called directly', function (): void {
    expect(fn () => Export::request(Request::create('/_xk/table/notes/export?format=csv'), exportNotes(['notes.export']), 'user:1'))
        ->toThrow(fn (HttpResponseException $error) => expect($error->getResponse()->getStatusCode())->toBe(400));
});

it('answers a call without the protocol header with a no-store 400 before the route', function (): void {
    $this->get('/_xk/table/notes/export?format=csv', ['Accept' => 'text/csv'])->assertStatus(400)->assertHeader('Cache-Control', 'no-store');
});

it('yields no file for an export the table opens to nobody', function (): void {
    $this->export = TableExport::of(ExportFormat::Csv);
    $response = $this->get('/_xk/table/notes/export?format=csv', $this->json);
    expect($response->getStatusCode())->toBe(500)
        ->and($response->headers->get('Content-Disposition'))->toBeNull();
});

it('keeps one budget per actor and spends none on refusals before the query', function (): void {
    $this->abilities = [];
    foreach (range(1, 5) as $ignored) {
        $this->get('/_xk/table/notes/export?format=csv', $this->json)->assertStatus(403);
    }
    $this->abilities = ['notes.export'];
    foreach (range(1, 5) as $ignored) {
        $this->get('/_xk/table/notes/export?format=xlsx', $this->json)->assertStatus(400);
    }
    foreach (range(1, 3) as $ignored) {
        $this->get('/_xk/table/notes/export?format=csv', $this->json)->assertOk();
    }
    $this->get('/_xk/table/notes/export?format=csv', $this->json)->assertStatus(429);
    $other = Export::request(Request::create('/_xk/table/notes/export?format=csv', server: ['HTTP_X_XITEKIT' => '1']), exportNotes(['notes.export']), 'user:2', 3);
    expect($other->format)->toBe(ExportFormat::Csv)
        ->and(fn () => Export::request(Request::create('/x?format=csv', server: ['HTTP_X_XITEKIT' => '1']), exportNotes(['notes.export']), ''))->toThrow(InvalidArgumentException::class);
});

it('audits the applied query only, never an ignored or masked key', function (): void {
    $request = Request::create('/_xk/table/notes/export?format=csv&filter[title]=One&filter[secret]=x&sort=-title', server: ['HTTP_X_XITEKIT' => '1']);
    $table = exportNotes(['notes.export']);
    $audit = Export::request($request, $table, 'user:9')->audit($table, 'user:9', 'acme', 1);
    expect($audit)->toMatchArray(['actor' => 'user:9', 'tenant' => 'acme', 'table' => 'notes', 'format' => 'csv', 'rows' => 1, 'filters' => ['title' => 'One'], 'sort' => '-title', 'selection' => false])
        ->and(json_encode($audit))->not->toContain('secret');
});
