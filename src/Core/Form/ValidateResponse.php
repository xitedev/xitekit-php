<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\ValidationError;

/** The answer of a live validation call (`form.schema.json#/$defs/validateResponse`). */
final readonly class ValidateResponse implements JsonSerializable
{
    /** @param array<string, list<string>> $errors */
    private function __construct(public array $errors) {}

    public static function valid(): self
    {
        return new self([]);
    }

    /**
     * The errors of `$field` and its nested keys only, without the keys of children the save
     * does not write (D121).
     */
    public static function forTarget(Field $field, ValidationError $error): self
    {
        $errors = [];
        foreach (self::forField($field->name, $error)->errors as $key => $messages) {
            if (self::writes($field, $key)) {
                $errors[$key] = $messages;
            }
        }

        return new self($errors);
    }

    /** The errors of the input `$field` and its nested keys only. */
    public static function forField(string $field, ValidationError $error): self
    {
        $errors = array_filter(
            $error->errors(),
            static fn (int|string $key): bool => (string) $key === $field || str_starts_with((string) $key, "{$field}."),
            ARRAY_FILTER_USE_KEY,
        );
        ksort($errors, SORT_STRING);

        return new self($errors);
    }

    /** @return array{errors: stdClass} */
    public function toArray(): array
    {
        return ['errors' => (object) $this->errors];
    }

    /** @return array{errors: stdClass} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function writes(Field $field, string $key): bool
    {
        if (! str_starts_with($key, "{$field->name}.")) {
            return true;
        }
        $current = $field;
        foreach (explode('.', substr($key, strlen($field->name) + 1)) as $segment) {
            if ($current->type === FieldType::Repeater && $segment !== '' && ctype_digit($segment)) {
                continue;
            }
            $child = null;
            foreach ($current->children() as $candidate) {
                if ($candidate->name === $segment) {
                    $child = $candidate;

                    break;
                }
            }
            if ($child === null) {
                return $current->children() === [];
            }
            if (! $child->isWritten()) {
                return false;
            }
            $current = $child;
        }

        return true;
    }
}
