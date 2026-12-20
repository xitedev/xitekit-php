<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Text;

/**
 * A table's export (`table.schema.json#/$defs/export`, D245).
 *
 * Gate it with the table's export ability, which the application grants on its own
 * (`TableExport::of(ExportFormat::Csv)->can('items.export')`); it is never implied by the
 * table's `see`. An actor without it gets no `export` key at all, and the export endpoint
 * answers `403`. An export with neither `can()`/`visibleIf()` nor
 * {@see self::openToTableViewers()} fails to render and builds no file, so a forgotten gate is
 * never an open export.
 */
final class TableExport
{
    use Gated;

    /** Rows one export holds unless the table sets {@see self::maxRows()}. */
    public const int DEFAULT_MAX_ROWS = 10_000;

    /** The largest `maxRows` a table may declare. */
    public const int MAX_ROWS = 100_000;

    /** The English text of `ui.table.export.too_many`; `{max}` stands for `maxRows`. */
    public const string TOO_MANY_MESSAGE = 'The export has more than {max} rows. Narrow it with filters or search.';

    private ?int $maxRows = null;

    private ?ExportDelimiter $delimiter = null;

    private ?string $filename = null;

    private bool $open = false;

    /** @param list<ExportFormat> $formats */
    private function __construct(public readonly array $formats) {}

    /** An export in `$formats`, in the order the renderer lists them (one or both, no repeats). */
    public static function of(ExportFormat ...$formats): self
    {
        $formats = array_values($formats);
        if ($formats === [] || count($formats) > 2 || (count($formats) === 2 && $formats[0] === $formats[1])) {
            throw new InvalidArgumentException('`export.formats` needs one or two different formats');
        }

        return new self($formats);
    }

    /**
     * Offer the export to every actor who sees the table, with no export ability of its own.
     * D245 keeps the export off unless granted: use this only when the table's rows are meant
     * to leave the application for everyone who may list them.
     */
    public function openToTableViewers(): self
    {
        $this->open = true;

        return $this;
    }

    /** Most rows one export holds (1 to 100000). */
    public function maxRows(int $maxRows): self
    {
        if ($maxRows < 1 || $maxRows > self::MAX_ROWS) {
            throw new InvalidArgumentException("`export.maxRows` {$maxRows} is not 1 to ".self::MAX_ROWS);
        }
        $this->maxRows = $maxRows;

        return $this;
    }

    public function delimiter(ExportDelimiter $delimiter): self
    {
        $this->delimiter = $delimiter;

        return $this;
    }

    /** The base of the file name: plain text of 1 to 80 code points (default: the table id). */
    public function filename(string $filename): self
    {
        if (! self::isFilename($filename)) {
            throw new InvalidArgumentException('`export.filename` is not a plain file name base');
        }
        $this->filename = $filename;

        return $this;
    }

    /**
     * Whether the actor is sent the export.
     *
     * @throws InvalidPayload when the export names no gate at all
     */
    public function isSent(): bool
    {
        if (! $this->open && ! $this->gate()->isConditional()) {
            throw new InvalidPayload('`export` needs its own ability (`can()`) or `openToTableViewers()` (D245)');
        }

        return $this->gate()->check();
    }

    public function rowLimit(): int
    {
        return $this->maxRows ?? self::DEFAULT_MAX_ROWS;
    }

    public function separator(): ExportDelimiter
    {
        return $this->delimiter ?? ExportDelimiter::Comma;
    }

    public function filenameBase(): ?string
    {
        return $this->filename;
    }

    public function offers(ExportFormat $format): bool
    {
        return in_array($format, $this->formats, true);
    }

    /** The message of a refused export over the limit (`ui.table.export.too_many`). */
    public function tooManyMessage(): string
    {
        return str_replace('{max}', (string) $this->rowLimit(), self::TOO_MANY_MESSAGE);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'formats' => array_map(static fn (ExportFormat $format): string => $format->value, $this->formats),
            'maxRows' => $this->maxRows,
            'delimiter' => $this->delimiter?->value,
            'filename' => $this->filename,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    /** The `export.filename` rule: 1 to 80 code points, no control character, none of `/ \ : * ? " < > |`, not starting with `.`. */
    private static function isFilename(string $name): bool
    {
        if (! Text::isUtf8($name)) {
            return false;
        }
        $length = Text::length($name);

        return $length >= 1 && $length <= 80 && ! str_starts_with($name, '.')
            && preg_match('/[\p{Cc}\/\\\\:*?"<>|]/u', $name) !== 1;
    }
}
