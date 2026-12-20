<?php

declare(strict_types=1);

use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\ExportCodec;
use Xite\Xitekit\Core\Table\ExportDelimiter;
use Xite\Xitekit\Core\Table\ExportFile;
use Xite\Xitekit\Core\Table\ExportFormat;
use Xite\Xitekit\Core\Table\ExportName;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableExport;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Testing\Cases\ExportFiles;
use Xite\Xitekit\Tests\Support\Spec;

/** @return list<array{mixed, string}> */
function exportVectors(string $name): array
{
    $case = Spec::json("fixtures/export/{$name}/case.json");
    assert($case instanceof stdClass && is_array($case->vectors));

    return array_map(static fn (stdClass $vector): array => [$vector->input, $vector->expected], $case->vectors);
}

function exportTable(?TableExport $export = null): Table
{
    return Table::make('items')
        ->endpoint('/_xk/table/items')
        ->column(
            Column::text('name'),
            Column::text('note'),
            Column::text('price', TextFormat::Money),
            Column::text('phone')->sensitiveMask(Mask::phone(4)),
            Column::text('code')->can('items.code'),
            Column::stack('who', Column::text('email'), Column::text('secret')->can('items.secret')),
        )
        ->export($export ?? TableExport::of(ExportFormat::Csv, ExportFormat::Xlsx)->can('items.export'));
}

function exportRow(int $key, string $note): Row
{
    return Row::of($key)
        ->cell('name', Cell::of("Item {$key}"))
        ->cell('note', Cell::of($note))
        ->cell('price', Cell::money(Money::of('12.50', 'USD'), '$12.50'))
        ->cell('phone', Cell::masked('•••• 4567'))
        ->cell('code', Cell::of('AC-001'))
        ->cell('email', Cell::of('a@example.test'))
        ->cell('secret', Cell::of('s3'));
}

it('writes every CSV cell vector of the spec', function (stdClass $input, string $expected): void {
    $delimiter = ExportDelimiter::from($input->delimiter ?? ',');
    $v = $input->value;
    $field = match (true) {
        $v === null => '',
        is_bool($v) => ExportCodec::csvField($v ? 'true' : 'false', false, $delimiter),
        is_int($v) => ExportCodec::csvField((string) $v, true, $delimiter),
        ($input->number ?? false) && ExportCodec::isPlainDecimal($v) => ExportCodec::csvField($v, true, $delimiter),
        default => ExportCodec::csvField($v, false, $delimiter),
    };
    expect($field)->toBe($expected);
})->with(exportVectors('csv-cell'));

it('names every file as the spec does', function (stdClass $input, string $expected): void {
    expect(ExportName::of($input->base, $input->date, ExportFormat::from($input->format))->contentDisposition())->toBe($expected);
})->with(exportVectors('filename'));

it('sends the export only past its gate, with its own keys', function (): void {
    expect(exportTable()->authorize([])->sentExport())->toBeNull()
        ->and(exportTable()->authorize([])->toArray())->not->toHaveKey('export');
    $wire = CanonicalJson::decode(CanonicalJson::encode(exportTable(TableExport::of(ExportFormat::Xlsx)->maxRows(500)->delimiter(ExportDelimiter::Semicolon)->filename('Price list')->can('items.export'))->authorize(['items.export'])->toArray()));
    expect($wire->export)->toEqual((object) ['delimiter' => ';', 'filename' => 'Price list', 'formats' => ['xlsx'], 'maxRows' => 500]);
    expect(Spec::errors('table', null, $wire))->toBe([]);
});

it('refuses an export without a gate and invalid settings', function (Closure $build): void {
    expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'no format' => [fn () => TableExport::of()],
    'twice one format' => [fn () => TableExport::of(ExportFormat::Csv, ExportFormat::Csv)],
    'zero rows' => [fn () => TableExport::of(ExportFormat::Csv)->maxRows(0)],
    'too many rows' => [fn () => TableExport::of(ExportFormat::Csv)->maxRows(100001)],
    'slash in name' => [fn () => TableExport::of(ExportFormat::Csv)->filename('a/b')],
    'leading dot' => [fn () => TableExport::of(ExportFormat::Csv)->filename('.env')],
]);

it('fails closed on an export that names no gate', function (): void {
    expect(fn () => exportTable(TableExport::of(ExportFormat::Csv))->authorize([])->sentExport())->toThrow(InvalidPayload::class);
    expect(exportTable(TableExport::of(ExportFormat::Csv)->openToTableViewers())->authorize([])->sentExport())->not->toBeNull();
});

it('writes only the columns the actor sees, masked, guarded and in order', function (): void {
    $table = exportTable()->authorize(['items.export']);
    $file = ExportFile::of($table, ExportFormat::Csv);
    $file->push(TableData::of([exportRow(1, '=SUM(A1)'), exportRow(2, 'plain')], TableMeta::paginate(1, 25, 2)));
    $read = ExportFiles::csv($file->finish(), ',');
    expect($read)->toBeArray()
        ->and($read['rows'])->toBe([
            ['name', 'note', 'price', 'phone', 'who · email'],
            ['Item 1', "'=SUM(A1)", '$12.50', '•••• 4567', 'a@example.test'],
            ['Item 2', 'plain', '$12.50', '•••• 4567', 'a@example.test'],
        ])
        ->and(implode("\n", $read['texts']))->not->toContain('AC-001')->not->toContain('s3')
        ->and($file->rows())->toBe(2);
});

it('writes an XLSX the runner reads back cell by cell, formulas as text', function (): void {
    $file = ExportFile::of(exportTable()->authorize(['items.export', 'items.code']), ExportFormat::Xlsx);
    $file->push(TableData::of([exportRow(7, '=HYPERLINK("x")')], TableMeta::paginate(1, 25, 1)));
    $read = ExportFiles::xlsx($file->finish());
    expect($read)->toBeArray();
    $want = CanonicalJson::decode(CanonicalJson::encode([['s' => 'Item 7'], ['s' => '=HYPERLINK("x")'], ['n' => '12.5'], ['s' => '•••• 4567'], ['s' => 'AC-001'], ['s' => 'a@example.test']]));
    assert(is_array($want));
    expect(ExportFiles::rowProblems([$read['rows'][1]], [$want]))->toBe([]);
});

it('refuses a masked column without its mask', function (): void {
    $table = Table::make('t')->column(Column::text('phone')->sensitive())->export(TableExport::of(ExportFormat::Csv)->openToTableViewers())->authorize([]);
    expect(fn () => ExportFile::of($table, ExportFormat::Csv))->toThrow(InvalidPayload::class);
});

it('reads only well-formed CSV files', function (string $bytes, string $problem): void {
    expect(ExportFiles::csv($bytes, ','))->toBe($problem);
})->with([
    'no BOM' => ["a\r\n", 'the CSV does not start with the UTF-8 BOM'],
    'LF' => ["\u{FEFF}a\n", 'a record of the CSV ends with LF, not CRLF'],
    'unterminated' => ["\u{FEFF}\"a\r\n", 'an unterminated quoted CSV field'],
    'stray quote' => ["\u{FEFF}a\"b\r\n", 'a quote inside an unquoted CSV field'],
    'no final CRLF' => ["\u{FEFF}a", 'the last CSV record does not end with CRLF'],
]);

it('refuses an XLSX with formulas, names or external parts', function (string $part, string $problem): void {
    $file = ExportFile::of(exportTable()->authorize(['items.export']), ExportFormat::Xlsx);
    $file->push(TableData::of([exportRow(1, 'n')], TableMeta::paginate(1, 25, 1)));
    $zip = new ZipArchive;
    $path = tempnam(sys_get_temp_dir(), 'xk');
    file_put_contents($path, $file->finish());
    $zip->open($path);
    $zip->addFromString('xl/extra.xml', $part);
    $zip->close();
    $read = ExportFiles::xlsx((string) file_get_contents($path));
    unlink($path);
    expect($read)->toBeString()->toContain($problem);
})->with([
    'formula' => ['<c><f>SUM(A1)</f></c>', 'a formula'],
    'formula string' => ['<c t="str"><v>1</v></c>', 'formula-string'],
    'defined name' => ['<definedName name="x">A1</definedName>', 'defined name'],
    'external' => ['<Relationship TargetMode="External" Target="https://x"/>', 'external relationship'],
])->skip(! class_exists(ZipArchive::class), 'no zip extension');

it('compares number cells as decimals', function (): void {
    expect(ExportFiles::rowProblems([[(object) ['n' => '6.50']]], [[(object) ['n' => '6.5']]]))->toBe([])
        ->and(ExportFiles::rowProblems([[(object) ['n' => '6.51']]], [[(object) ['n' => '6.5']]]))->not->toBe([])
        ->and(ExportFiles::decimal('-0.0'))->toBe('0');
});

it('masks a clear sensitive value in every format, also for an actor who may unmask it', function (ExportFormat $format): void {
    $table = Table::make('people')
        ->column(Column::text('phone')->sensitiveMask(Mask::phone(4)))
        ->export(TableExport::of(ExportFormat::Csv, ExportFormat::Xlsx)->openToTableViewers())
        ->authorize(['people.unmask']);
    $file = ExportFile::of($table, $format);
    $file->push(TableData::of([Row::of(1)->cell('phone', Cell::of('+380501234567'))], TableMeta::paginate(1, 25, 1)));
    $read = $format === ExportFormat::Csv ? ExportFiles::csv($file->finish(), ',') : ExportFiles::xlsx($file->finish());
    expect($read)->toBeArray()
        ->and(implode("\n", $read['texts']))->not->toContain('380501234567')->toContain('4567');
})->with([ExportFormat::Csv, ExportFormat::Xlsx]);

it('leaves a column derived from a sensitive one out unless it has its own export mask', function (): void {
    $table = fn (Column $derived): Table => Table::make('people')
        ->column(Column::text('phone')->sensitiveMask(Mask::phone(4)), $derived)
        ->export(TableExport::of(ExportFormat::Csv)->openToTableViewers())
        ->authorize(['people.unmask']);
    expect(array_column(ExportFile::columns($table(Column::text('country')->dependsOnSensitive('phone'))), 'name'))->toBe(['phone'])
        ->and(array_column(ExportFile::columns($table(Column::text('country')->dependsOnSensitive('phone')->sensitiveMask(Mask::phone(2)))), 'name'))->toBe(['phone', 'country']);
});

it('fails the render of a table whose export could not mask a sensitive column', function (): void {
    $table = Table::make('t')->column(Column::text('phone')->sensitive())->export(TableExport::of(ExportFormat::Csv)->openToTableViewers())->authorize([]);
    expect(fn () => $table->toArray())->toThrow(InvalidPayload::class, 'sensitiveMask');
});

it('refuses rows past maxRows even when the count was not checked', function (): void {
    $file = ExportFile::of(exportTable(TableExport::of(ExportFormat::Csv)->maxRows(1)->can('items.export'))->authorize(['items.export']), ExportFormat::Csv);
    expect(fn () => $file->push(TableData::of([exportRow(1, 'a'), exportRow(2, 'b')], TableMeta::paginate(1, 25, 2))))->toThrow(InvalidPayload::class, 'checkCount');
});

it('writes hostile text into XLSX as inert escaped strings', function (): void {
    $text = "<b>&\"x\"</b> _x0041_ \u{1}bell";
    $file = ExportFile::of(exportTable()->authorize(['items.export']), ExportFormat::Xlsx);
    $file->push(TableData::of([exportRow(1, $text)], TableMeta::paginate(1, 25, 1)));
    $bytes = $file->finish();
    $read = ExportFiles::xlsx($bytes);
    expect($read)->toBeArray()
        ->and($read['rows'][1][1])->toEqual((object) ['s' => $text])
        ->and($bytes)->not->toContain('<b>')->toContain('_x005F_x0041_');
});

it('guards a CSV formula even in text the regex cannot read', function (): void {
    expect(ExportCodec::needsFormulaGuard("=cmd\xFF"))->toBeTrue();
});
