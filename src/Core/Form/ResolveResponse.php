<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * The answer of a resolve call (`form.schema.json#/$defs/resolveResponse`): the changed fields as
 * the form sends them, and value patches of fields the actor sees.
 */
final readonly class ResolveResponse implements JsonSerializable
{
    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $values
     */
    private function __construct(public array $fields, public array $values) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * The fields named in `$changed` as `$form` sends them to this actor, and the `$values` of
     * fields the actor sees in clear; a non-geographic phone the field does not accept goes out
     * as null (D114).
     *
     * @param  list<string>  $changed
     * @param  array<string, mixed>  $values
     *
     * @throws UnresolvedPermission
     */
    public static function forForm(Form $form, array $changed, array $values): self
    {
        $sent = [];
        foreach ($values as $name => $value) {
            $field = $form->fieldNamed((string) $name);
            if ($field === null || ! Values::seen($field)) {
                continue;
            }
            $visible = Nested::visibleValue($field, $field->sendablePhoneValue($value));
            // D69 item 7: an upload patch other than kept media or upload tokens is left out.
            if ($visible !== null && $field->isUpload() && Upload::valueProblem($field, self::decoded($visible[0])) !== null) {
                continue;
            }
            if ($visible !== null) {
                $sent[(string) $name] = $visible[0];
            }
        }

        return new self($form->sentFieldsNamed($changed), $sent);
    }

    /** Why the answer breaks the spec, if it does. */
    public function problem(): ?string
    {
        foreach ($this->fields as $field) {
            if (array_key_exists($field->name, $this->values) && $field->isUpload()) {
                $upload = Upload::valueProblem($field, self::decoded($this->values[$field->name]));
                if ($upload !== null) {
                    return "resolve patch of upload field `{$field->name}` {$upload} (D69)";
                }
            }
        }
        foreach ($this->fields as $field) {
            if (array_key_exists($field->name, $this->values) && $field->strayNonGeographic($this->values[$field->name])) {
                return "resolve patch of phone input `{$field->name}` carries a non-geographic value without `nonGeographic` (D114)";
            }
        }

        return null;
    }

    /** `$value` as the client reads it (objects as `stdClass`). */
    private static function decoded(mixed $value): mixed
    {
        return CanonicalJson::decode(CanonicalJson::encode($value));
    }

    /**
     * @return array{fields: list<array<string, mixed>>, values: stdClass}
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        $payload = [
            'fields' => array_map(static fn (Field $field): array => $field->wire(), $this->fields),
            'values' => (object) $this->values,
        ];
        $lint = Lint::problems('form#/$defs/resolveResponse', self::decoded($payload));
        if ($lint !== []) {
            throw new InvalidPayload("resolve answer: {$lint[0]}");
        }

        return $payload;
    }

    /** @return array{fields: list<array<string, mixed>>, values: stdClass} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
