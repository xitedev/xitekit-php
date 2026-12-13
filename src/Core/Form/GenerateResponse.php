<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Text;

/** The answer of a generate call (`form.schema.json#/$defs/generateResponse`, D81). */
final readonly class GenerateResponse implements JsonSerializable
{
    public const int MAX_VALUE = 10_000;

    private function __construct(public string $value) {}

    /**
     * The generated value for `$field`, at most its `maxLength` and 10 000 characters.
     *
     * @throws InvalidArgumentException for a longer value or ill-formed UTF-8
     */
    public static function forField(Field $field, string $value): self
    {
        $max = $field->get('maxLength');
        $limit = is_int($max) ? min($max, self::MAX_VALUE) : self::MAX_VALUE;
        if (! Text::isUtf8($value)) {
            throw new InvalidArgumentException('a generated value is UTF-8 text');
        }
        $length = Text::length($value);
        if ($length > $limit) {
            throw new InvalidArgumentException("generated value has {$length} characters, at most {$limit} (D81)");
        }

        return new self($value);
    }

    /** @return array{value: string} */
    public function toArray(): array
    {
        return ['value' => $this->value];
    }

    /** @return array{value: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @return array{value: string} */
    public function __debugInfo(): array
    {
        return ['value' => '<redacted>'];
    }
}
