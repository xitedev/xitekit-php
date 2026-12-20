<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Text;

/** The file name of an export (D245 item 4): `<base>-<date>.<format>`. */
final readonly class ExportName
{
    private function __construct(public string $name) {}

    /**
     * The name for `$base` (the table's `filename`, else its id) on `$date` (`YYYY-MM-DD`, the
     * UTC date of the request): every White_Space character becomes a space, `/ \ : * ? " < >
     * |`, control and format characters (Cc, Cf) go, runs of spaces become one, leading dots and
     * spaces and trailing spaces go, the base is cut to 120 code points, and an empty base is
     * `export`.
     */
    public static function of(string $base, string $date, ExportFormat $format): self
    {
        $base = (string) preg_replace('/['.Text::WHITE_SPACE.']/u', ' ', $base);
        $base = (string) preg_replace('/[\/\\\\:*?"<>|\p{Cc}\p{Cf}]/u', '', $base);
        $base = (string) preg_replace('/ +/', ' ', $base);
        $base = ltrim($base, '. ');
        $base = rtrim(mb_substr($base, 0, 120), ' ');

        return new self(($base === '' ? 'export' : $base)."-{$date}.{$format->value}");
    }

    /** The quoted ASCII `filename`: every character outside printable ASCII becomes `_`. */
    public function ascii(): string
    {
        return (string) preg_replace('/[^\x20-\x7E]/u', '_', $this->name);
    }

    /** `filename*` per RFC 8187: the UTF-8 name, `attr-char` kept and every other byte `%XX`. */
    public function encoded(): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9!#$&+\-.^_`|~]/', static fn (array $byte): string => sprintf('%%%02X', ord($byte[0])), $this->name);
    }

    /** The `Content-Disposition` value: `attachment; filename="…"; filename*=UTF-8''…`. */
    public function contentDisposition(): string
    {
        return "attachment; filename=\"{$this->ascii()}\"; filename*=UTF-8''{$this->encoded()}";
    }
}
