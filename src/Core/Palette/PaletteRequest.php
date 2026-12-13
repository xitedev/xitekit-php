<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Palette;

use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * A palette search (D79, D148): `q` trimmed, 1 to 200 characters without control characters and
 * at least the palette's `minLength`; a next page names its `module` and `cursor` together.
 * Anything else is not a palette request (null): answer 400.
 */
final readonly class PaletteRequest
{
    public const int MAX_TERM = 200;

    private function __construct(public string $q, public ?string $module, public ?string $cursor) {}

    public static function parse(string $query, int $minLength = PaletteSettings::DEFAULT_MIN_LENGTH): ?self
    {
        $q = $module = $cursor = null;
        foreach (QueryString::pairs($query, TableQuery::MAX_QUERY_PAIRS) as [$name, $value]) {
            match ($name) {
                'q' => $q ??= $value,
                'module' => $module ??= $value,
                'cursor' => $cursor ??= $value,
                default => null,
            };
        }
        if ($q === null || ! Text::isUtf8($q)) {
            return null;
        }
        $q = Text::trim($q);
        if (preg_match('/\p{Cc}/u', $q) === 1) {
            return null;
        }
        $length = Text::length($q);
        if ($length < max($minLength, 1) || $length > self::MAX_TERM) {
            return null;
        }
        if (($module === null) !== ($cursor === null)) {
            return null;
        }
        if ($module !== null && $cursor !== null && (! Validate::identifier($module) || ! self::isCursor($cursor))) {
            return null;
        }

        return new self($q, $module, $cursor);
    }

    public function isNextPage(): bool
    {
        return $this->module !== null;
    }

    /** `^[A-Za-z0-9._~-]{1,512}$` */
    public static function isCursor(string $cursor): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{1,512}$/D', $cursor) === 1;
    }
}
