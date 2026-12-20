<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Phone;

/**
 * An export file being written (D245): the row of titles, then the rows pushed.
 *
 * {@see self::push()} takes the {@see TableData} the table's data call would answer for the same
 * query (every row, no paging), runs it through {@see Table::visibleData()} and writes each cell
 * as item 5 says: the columns the actor's table has but `actions`, `checkbox`, `drag_handle`,
 * `component` and `media`; a `stack` as each child it sends (`<stack title> · <child title>`);
 * a masked or `sensitive` column only as its mask. Push the rows in chunks to keep only the
 * file in memory, never the whole result set.
 *
 * ```php
 * $file = ExportFile::of($table->authorize($abilities), ExportFormat::Csv);
 * $file->push($data);
 * $bytes = $file->finish();
 * ```
 */
final class ExportFile
{
    private const array SKIPPED = [ColumnType::Actions, ColumnType::Checkbox, ColumnType::DragHandle, ColumnType::Component, ColumnType::Media];

    private string $out = '';

    private int $rows = 0;

    private int $sheetRows = 0;

    /** @param list<array{name: string, title: string, number: bool, date: bool, mask: ?Mask}> $columns */
    private function __construct(private readonly Table $table, public readonly ExportFormat $format, private readonly ExportDelimiter $delimiter, private readonly array $columns, private readonly int $limit) {}

    /**
     * A file of `$table` (authorized for the actor) in `$format`.
     *
     * @throws InvalidPayload when the actor is not sent the table's `export`, `$format` is not
     *                        offered, or a `sensitive` column has no {@see Column::sensitiveMask()}
     */
    public static function of(Table $table, ExportFormat $format): self
    {
        $export = $table->sentExport();
        if ($export === null) {
            throw new InvalidPayload("table `{$table->id}` sends no export to the actor");
        }
        if (! $export->offers($format)) {
            throw new InvalidPayload("table `{$table->id}` does not offer `{$format->value}`");
        }
        $columns = self::columns($table);
        $file = new self(clone $table, $format, $export->separator(), $columns, $export->rowLimit());
        $titles = array_map(static fn (array $column): array => ['text', $column['title']], $columns);
        if ($format === ExportFormat::Csv) {
            $file->out = "\u{FEFF}";
        }
        $file->write($titles);

        return $file;
    }

    /**
     * The exported columns of `$table` as authorized: what {@see Table::toArray()} checks before
     * it offers `export`, so a sensitive column without its export mask fails the render, not
     * the download. A column that derives from a sensitive one (`dependsOnSensitive`) carries
     * its own {@see Column::sensitiveMask()} or stays out of the file: a file has no unmask.
     *
     * @return list<array{name: string, title: string, number: bool, date: bool, mask: ?Mask}>
     *
     * @throws InvalidPayload
     */
    public static function columns(Table $table): array
    {
        $sensitive = [];
        foreach ($table->columns() as $column) {
            foreach ($column->type === ColumnType::Stack ? $column->children() : [$column] as $one) {
                if ($one->isSensitive() || $one->isMasked()) {
                    $sensitive[$one->name] = true;
                }
            }
        }
        $columns = [];
        foreach ($table->columns() as $column) {
            if (! $column->isSent() || in_array($column->type, self::SKIPPED, true)) {
                continue;
            }
            if ($column->type !== ColumnType::Stack) {
                $columns[] = self::column($column, $column->titleText() ?? $column->name, $sensitive);

                continue;
            }
            foreach ($column->children() as $child) {
                if ($child->isSent() && ! in_array($child->type, self::SKIPPED, true)) {
                    $columns[] = self::column($child, ($column->titleText() ?? $column->name).' · '.($child->titleText() ?? $child->name), $sensitive);
                }
            }
        }

        return array_values(array_filter($columns));
    }

    /**
     * Writes the rows of `$data`, in order.
     *
     * @throws InvalidPayload as {@see Table::visibleData()}: data that would reveal a masked column
     */
    public function push(TableData $data): void
    {
        foreach ($this->table->visibleData($data)->rows as $row) {
            if ($this->rows >= $this->limit) {
                throw new InvalidPayload("more than {$this->limit} rows pushed into the export of `{$this->table->id}`: check ExportRequest::checkCount() first");
            }
            $this->write(array_map(static fn (array $column): array => self::value($column, $row->cells[$column['name']] ?? null), $this->columns));
            $this->rows++;
        }
    }

    /** The data rows written so far (the row of titles not counted). */
    public function rows(): int
    {
        return $this->rows;
    }

    /** The whole file. */
    public function finish(): string
    {
        return $this->format === ExportFormat::Csv ? $this->out : self::workbook($this->out);
    }

    /**
     * @param  array<string, true>  $sensitive
     * @return array{name: string, title: string, number: bool, date: bool, mask: ?Mask}|null
     */
    private static function column(Column $column, string $title, array $sensitive): ?array
    {
        $mask = $column->isMasked() ? $column->mask() : null;
        if (! $column->isMasked() && ! $column->isSensitive() && array_any($column->sensitiveSources(), static fn (string $source): bool => isset($sensitive[$source]))) {
            $mask = $column->exportMask();
            if ($mask === null) {
                return null;
            }
        }
        if (! $column->isMasked() && $column->isSensitive()) {
            $mask = $column->exportMask() ?? throw new InvalidPayload("column `{$column->name}` is sensitive without a mask for export files (`Column::sensitiveMask()`)");
        }
        if ($column->isMasked() && $mask === null) {
            throw new InvalidPayload("masked column `{$column->name}` has no mask");
        }
        $format = $column->textFormat();

        return ['name' => $column->name, 'title' => $title, 'number' => $format === TextFormat::Number || $format === TextFormat::Money,
            'date' => $format === TextFormat::Date, 'mask' => $mask];
    }

    /**
     * One exported value: `['empty']`, `['text', t]`, `['number', decimal]`, `['money', amount,
     * formatted]` or `['date', YYYY-MM-DD]`.
     *
     * @param  array{name: string, title: string, number: bool, date: bool, mask: ?Mask}  $column
     * @return array{0: string, 1?: string, 2?: string}
     */
    private static function value(array $column, ?Cell $cell): array
    {
        if ($cell === null) {
            return ['empty'];
        }
        $wire = $cell->members();
        $v = $wire['v'] ?? null;
        if ($column['mask'] !== null) {
            // A masked cell already holds its mask; a `sensitive` cell sent in clear to an actor
            // who may unmask it is masked here from its raw value, never from a display text that
            // could hold the clear value.
            if ($cell->isMasked()) {
                return is_string($v) ? ['text', $v] : ['empty'];
            }
            $masked = $column['mask']->apply($v instanceof Phone ? $v->number : $v);

            return $masked === null ? ['empty'] : ['text', $masked];
        }
        if ($v instanceof Money) {
            $formatted = $wire['formatted'] ?? null;

            return ['money', $v->amountString(), is_string($formatted) ? $formatted : $v->amountString()];
        }
        if (is_int($v)) {
            return ['number', (string) $v];
        }
        if ($column['number'] && is_string($v)) {
            return ExportCodec::isPlainDecimal($v) ? ['number', $v] : ['text', $v];
        }
        if ($column['date'] && is_string($v) && ExportCodec::excelSerial($v) !== null) {
            return ['date', $v];
        }
        $text = $wire['formatted'] ?? $wire['text'] ?? null;
        if (is_string($text)) {
            return ['text', $text];
        }

        return match (true) {
            $v === null => ['empty'],
            is_bool($v) => ['text', $v ? 'true' : 'false'],
            is_string($v) => ['text', $v],
            $v instanceof Phone => ['text', $v->number],
            is_array($v) => ['text', implode(', ', array_map(static fn (mixed $item): string => is_bool($item) ? ($item ? 'true' : 'false') : (is_scalar($item) ? (string) $item : ''), $v))],
            default => ['empty'],
        };
    }

    /** @param list<array{0: string, 1?: string, 2?: string}> $values */
    private function write(array $values): void
    {
        if ($this->format === ExportFormat::Csv) {
            $fields = array_map(fn (array $value): string => match ($value[0]) {
                'empty' => '',
                'number' => ExportCodec::csvField($value[1] ?? '', true, $this->delimiter),
                'money' => ExportCodec::csvField($value[2] ?? '', true, $this->delimiter),
                default => ExportCodec::csvField($value[1] ?? '', false, $this->delimiter),
            }, $values);
            $this->out .= implode($this->delimiter->value, $fields)."\r\n";

            return;
        }
        $line = ++$this->sheetRows;
        $this->out .= "<row r=\"{$line}\">";
        foreach ($values as $index => $value) {
            $at = self::letters($index).$line;
            $text = $value[1] ?? '';
            $string = static fn (string $text): string => "<c r=\"{$at}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">".ExportCodec::xlsxText($text).'</t></is></c>';
            $this->out .= match ($value[0]) {
                'empty' => '',
                'number', 'money' => ExportCodec::exactNumber($text) ? "<c r=\"{$at}\"><v>{$text}</v></c>" : $string($text),
                'date' => ($serial = ExportCodec::excelSerial($text)) !== null ? "<c r=\"{$at}\" s=\"1\"><v>{$serial}</v></c>" : $string($text),
                default => $string($text),
            };
        }
        $this->out .= '</row>';
    }

    private static function letters(int $index): string
    {
        $letters = '';
        while (true) {
            $letters = chr(65 + $index % 26).$letters;
            if ($index < 26) {
                return $letters;
            }
            $index = intdiv($index, 26) - 1;
        }
    }

    private static function workbook(string $rows): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>\n";
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $zip = new StoredZip;
        $zip->file('[Content_Types].xml', $xml.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');
        $zip->file('_rels/.rels', "{$xml}<Relationships xmlns=\"{$pkg}\"><Relationship Id=\"rId1\" Type=\"{$rel}/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
        $zip->file('xl/workbook.xml', "{$xml}<workbook xmlns=\"{$main}\" xmlns:r=\"{$rel}\"><sheets><sheet name=\"Sheet1\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->file('xl/_rels/workbook.xml.rels', "{$xml}<Relationships xmlns=\"{$pkg}\">"
            ."<Relationship Id=\"rId1\" Type=\"{$rel}/worksheet\" Target=\"worksheets/sheet1.xml\"/>"
            ."<Relationship Id=\"rId2\" Type=\"{$rel}/styles\" Target=\"styles.xml\"/></Relationships>");
        $zip->file('xl/styles.xml', "{$xml}<styleSheet xmlns=\"{$main}\">"
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/></numFmts>'
            .'<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $zip->file('xl/worksheets/sheet1.xml', "{$xml}<worksheet xmlns=\"{$main}\"><sheetData>{$rows}</sheetData></worksheet>");

        return $zip->finish();
    }
}
