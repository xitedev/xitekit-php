<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** An export file format (`table.schema.json#/$defs/export/properties/formats`, D245). */
enum ExportFormat: string
{
    /** RFC 4180 CSV, UTF-8 with BOM. */
    case Csv = 'csv';
    /** Office Open XML workbook. */
    case Xlsx = 'xlsx';

    /** The `Content-Type` of the answer. */
    public function contentType(): string
    {
        return match ($this) {
            self::Csv => 'text/csv; charset=utf-8',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }
}
