<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Secret;

/**
 * A secret shown once in a save answer (D160): an API key the server just created. The value
 * travels only in that answer (`no-store`), never in a page, a list or a log; it is held as a
 * `Secret` so a dump or a log line shows `[redacted]`.
 */
final class CreatedSecret
{
    /** @param Secret<non-empty-string> $value */
    private function __construct(public readonly string $label, private readonly Secret $value) {}

    /** `$value`: 1 to 4096 printable ASCII characters without spaces. */
    public static function of(string $label, #[\SensitiveParameter] string $value): self
    {
        if (strlen($value) < 1 || strlen($value) > 4096 || preg_match('/^[\x21-\x7e]+$/D', $value) !== 1) {
            throw new InvalidArgumentException("a created secret's `value` has 1 to 4096 printable ASCII characters without spaces");
        }

        return new self(Check::plainText($label, 'secret label'), new Secret((string) $value));
    }

    /** @return array{label: string, value: string} */
    public function toArray(): array
    {
        return ['label' => $this->label, 'value' => $this->value->expose()];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['label' => $this->label, 'value' => '[redacted]'];
    }
}
