<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;

/**
 * A resolve call (`form.schema.json#/$defs/resolveRequest`, D25): the form's values after the
 * input `changed` changed and, on an edit form, the record key.
 */
final readonly class ResolveRequest
{
    /** @param array<string, mixed> $values */
    private function __construct(public array $values, public string $changed, public ?Key $key) {}

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException when `$changed` is not a field name
     */
    public static function of(array $values, string $changed, ?Key $key = null): self
    {
        if (! Validate::name($changed)) {
            throw new InvalidArgumentException('resolve `changed` is not a name');
        }

        return new self($values, $changed, $key);
    }

    /** The request in `$body`, or why it is refused (a bad `key` is an unknown record). */
    public static function read(string $body): self|ValidateRefusal
    {
        $read = RequestBody::read($body, ['changed']);

        return $read instanceof RequestBody ? new self($read->values, $read->names['changed'], $read->key) : $read;
    }

    /** As {@see read()}, for a create form: a sent `key` is dropped unread. */
    public static function readIgnoringKey(string $body): self|ValidateRefusal
    {
        $read = RequestBody::read($body, ['changed'], false);

        return $read instanceof RequestBody ? new self($read->values, $read->names['changed'], null) : $read;
    }

    /** The changed input when the actor sees and may change it; null answers an empty resolve. */
    public function changedField(Form $form): ?Field
    {
        $field = $form->fieldNamed($this->changed);

        return $field !== null && Values::editable($field) ? $field : null;
    }

    /**
     * The values resolve logic may read: for every field the actor sees, the sent value when
     * the actor may change it, else the stored one; a group or repeater only with the children
     * it is sent (D121).
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     *
     * @throws UnresolvedPermission
     */
    public function valuesForRules(Form $form, array $stored = []): array
    {
        $values = [];
        foreach ($form->fields() as $field) {
            if (! Values::seen($field)) {
                continue;
            }
            $editable = Values::editable($field);
            $value = $editable
                ? Values::merged($field, Values::pick($this->values, $field->name), Values::pick($stored, $field->name))
                : Values::pick($stored, $field->name);
            $value = $value === null ? null : Nested::visibleValue($field, $value[0]);
            if ($value !== null) {
                $values[$field->name] = $value[0];
            }
            $confirmation = "{$field->name}_confirmation";
            if ($editable && $field->flag('confirmation') && $form->fieldNamed($confirmation) === null
                && array_key_exists($confirmation, $this->values)) {
                $values[$confirmation] = $this->values[$confirmation];
            }
        }

        return $values;
    }

    /** Whether resolve logic may read the input `$name`: the actor sees it and it is shown. */
    public static function reads(Form $form, string $name): bool
    {
        $field = $form->fieldNamed($name);

        return $field !== null && Values::seen($field) && $field->get('visible') !== false;
    }

    /**
     * The answer for `$dependents`: each one that depends on the changed input (or is shown by
     * it) and reads only inputs the actor sees, as the form sends it, with its patch. A field
     * named twice, hidden from the actor or the changed input itself is left out.
     *
     * @param  iterable<ResolveDependent>  $dependents
     *
     * @throws UnresolvedPermission
     */
    public function answer(Form $form, iterable $dependents): ResolveResponse
    {
        if ($this->changedField($form) === null) {
            return ResolveResponse::empty();
        }
        $changed = $this->changed;
        $names = [];
        $values = [];
        foreach ($dependents as $dependent) {
            $field = $form->fieldNamed($dependent->name);
            if ($field === null) {
                continue;
            }
            $inputs = $field->dependencies();
            $depends = in_array($changed, $inputs, true);
            $inputsRead = array_all($inputs, static fn (string $input): bool => $input === $changed || self::reads($form, $input));
            if ($dependent->name === $changed || ! $field->isVisible() || ! $inputsRead || in_array($dependent->name, $names, true)) {
                continue;
            }
            $rule = $dependent->displayIfRule();
            $patch = $dependent->patchValue();
            if ($rule !== null && $rule[0] === $changed) {
                [$visible, $value] = [$rule[1], $patch === null ? null : [null]];
            } elseif ($rule !== null && $depends && self::reads($form, $rule[0])) {
                [$visible, $value] = [null, $patch];
            } elseif ($rule === null && $depends && $field->get('visible') !== false) {
                [$visible, $value] = [null, $patch];
            } else {
                continue;
            }
            $form = $form->withFieldReplaced($visible === false ? $field->with('visible', false) : $field->without('visible'));
            if ($value !== null) {
                $values[$dependent->name] = $value[0];
            }
            $names[] = $dependent->name;
        }

        return ResolveResponse::forForm($form, $names, $values);
    }
}
