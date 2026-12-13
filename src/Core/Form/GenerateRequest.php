<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\ValidationError;

/**
 * A generate call (`form.schema.json#/$defs/generateRequest`, D81): the form's values and, on an
 * edit form, the record key. The generator reads only what the actor sees in clear.
 */
final readonly class GenerateRequest
{
    /** @param array<string, mixed> $values */
    private function __construct(public array $values, public ?Key $key) {}

    /** @param array<string, mixed> $values */
    public static function of(array $values, ?Key $key = null): self
    {
        return new self($values, $key);
    }

    /** The request in `$body`, or why it is refused (a bad `key` is an unknown record). */
    public static function read(string $body): self|ValidateRefusal
    {
        $read = RequestBody::read($body, []);

        return $read instanceof RequestBody ? new self($read->values, $read->key) : $read;
    }

    /**
     * The text input `$name` with a generator, when a save would write it and it is not hidden,
     * on a form that is not an `auth.*` preset (guest forms never generate, D81 item 1); null
     * answers 404.
     */
    public function target(Form $form, string $name): ?Field
    {
        if ($form->isAuthPreset()) {
            return null;
        }
        $field = $form->fieldNamed($name);

        return $field !== null
            && $field->isWritten()
            && $field->type === FieldType::Text
            && $field->get('generator') !== null
            && ! $field->inputTypeIs(InputType::Hidden)
            ? $field : null;
    }

    /**
     * The values a generator may read: what a save would keep, without fields the actor does not
     * see in clear (hidden, masked, sensitive, passwords and hidden inputs).
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function valuesForGenerator(Form $form, array $stored = []): array
    {
        $values = Values::asSaved($this->values, $form, $stored);
        foreach ($form->fields() as $field) {
            if (! self::seenInClear($field)) {
                unset($values[$field->name], $values["{$field->name}_confirmation"]);
            }
        }

        return $values;
    }

    /**
     * The non-blank text the generator builds from (`generator.from`): the sent value when the
     * save writes that input, else its value in `$values`.
     *
     * @param  array<string, mixed>  $values  from {@see valuesForGenerator()}
     *
     * @throws ValidationError `{from: "<label> is required."}` when there is no such text
     */
    public function input(Form $form, array $values, string $from): string
    {
        $field = $form->fieldNamed($from);
        $value = match (true) {
            $field !== null && self::seenInClear($field) && $field->isWritten() => $this->values[$from] ?? null,
            $field !== null && self::seenInClear($field) => $values[$from] ?? null,
            default => null,
        };
        if (is_string($value) && Text::trim($value) !== '') {
            return $value;
        }
        $label = $field?->get('label');

        throw ValidationError::of($from, (is_string($label) ? $label : $from).' is required.');
    }

    /**
     * `$base`, else `$base-2`, `$base-3` … whichever is not taken.
     *
     * @param  iterable<string|int>  $taken
     */
    public static function uniqueValue(string $base, iterable $taken): string
    {
        $set = [];
        foreach ($taken as $value) {
            $set[(string) $value] = true;
        }
        if (! isset($set[$base])) {
            return $base;
        }
        for ($suffix = 2; ; $suffix++) {
            if (! isset($set["{$base}-{$suffix}"])) {
                return "{$base}-{$suffix}";
            }
        }
    }

    /** @return array{values: list<string>, key: Key|null} */
    public function __debugInfo(): array
    {
        return ['values' => array_keys($this->values), 'key' => $this->key];
    }

    private static function seenInClear(Field $field): bool
    {
        return $field->isVisible()
            && $field->get('visible') !== false
            && ! $field->isMasked()
            && ! $field->flag('sensitive')
            && ! $field->inputTypeIs(InputType::Hidden)
            && ! $field->inputTypeIs(InputType::Password);
    }
}
