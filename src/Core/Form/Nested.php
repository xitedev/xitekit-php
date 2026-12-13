<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use stdClass;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\ValidationError;

/**
 * Groups (D121) and repeaters (D122): the rules of their children, what this actor gets of them,
 * and their values. A group value is an object keyed by child names, a repeater value a list of
 * such objects. Values are PHP arrays or decoded JSON (`stdClass` objects).
 *
 * @internal
 */
final class Nested
{
    public const int MAX_DEPTH = 3;

    public const int MAX_FIELDS = 50;

    public const int MAX_REPEATER_ROWS = 100;

    private const array CHILD_TYPES = [
        FieldType::Text, FieldType::Textarea, FieldType::Boolean, FieldType::Select, FieldType::Radio,
        FieldType::Checkbox, FieldType::Datetime, FieldType::Time, FieldType::Money, FieldType::Phone,
        FieldType::Tags, FieldType::TextList, FieldType::KeyValue, FieldType::RichText, FieldType::Markdown,
        FieldType::Group, FieldType::Repeater,
    ];

    private function __construct() {}

    /** Why a group or repeater (or a plain field holding children) may not be sent. */
    public static function fieldProblem(Field $field): ?string
    {
        if (! $field->isNested()) {
            return null;
        }
        $kind = $field->type->value;
        $children = $field->children();
        if ($children === [] || count($children) > self::MAX_FIELDS) {
            return sprintf('a %s has 1 to %d fields, not %d (D121)', $kind, self::MAX_FIELDS, count($children));
        }
        $names = [];
        foreach ($children as $child) {
            if (isset($names[$child->name])) {
                return "two children are named `{$child->name}` (D121)";
            }
            $names[$child->name] = true;
            if (! in_array($child->type, self::CHILD_TYPES, true)) {
                return "child `{$child->name}` is a {$child->type->value}, which a group or repeater does not hold (D121)";
            }
            if ($child->isSecretName()) {
                return "child `{$child->name}` looks like a secret, and nested fields are never masked: leave it out or mark it notSecret() (XIT-154, D121)";
            }
            $refused = self::refusedChildKey($child);
            if ($refused !== null) {
                return "child `{$child->name}` carries {$refused}, which a group or repeater does not hold (D121)";
            }
            $problem = $child->problem();
            if ($problem !== null) {
                return $problem;
            }
        }
        if (self::depth($field) > self::MAX_DEPTH) {
            return sprintf('groups and repeaters nest at most %d levels (D121)', self::MAX_DEPTH);
        }
        if ($field->type === FieldType::Group) {
            return null;
        }
        [$min, $max] = $field->rowBounds();
        if ($min > $max) {
            return "a repeater's `min` {$min} is above its `max` {$max} (D122)";
        }
        $descendants = self::descendants($field);
        if (array_any($descendants, static fn (Field $child): bool => $child->type === FieldType::Repeater)) {
            return 'no repeater inside a repeater (D122)';
        }
        if (! self::lockedItself($field)) {
            foreach ($descendants as $child) {
                if ($child->flag('readonly') || $child->flag('disabled') || $child->get('visible') === false) {
                    return "an editable repeater has no readonly, disabled or invisible child; `{$child->name}` is one: send the repeater readonly (D122)";
                }
            }
        }

        return null;
    }

    /**
     * The field as this actor gets it: children whose gates fail are left out, a repeater with
     * a gated or locked descendant goes out readonly (D122); null when nothing is left.
     *
     * @throws UnresolvedPermission
     */
    public static function settle(Field $field): ?Field
    {
        if (! $field->isNested()) {
            return $field;
        }
        $children = [];
        foreach ($field->children() as $child) {
            if (! $child->gate()->check()) {
                continue;
            }
            $settled = self::settle($child);
            if ($settled !== null) {
                $children[] = $settled;
            }
        }
        if ($children === []) {
            return null;
        }
        $partial = $field->type === FieldType::Repeater
            && ! self::lockedItself($field)
            && array_any(self::descendants($field), self::locked(...));
        $settled = $field->withSettledChildren($children);

        return $partial ? $settled->with('readonly', true) : $settled;
    }

    /** Whether a save writes into this field as sent: a group sends a child, a repeater is whole. */
    public static function editableAsSent(Field $field): bool
    {
        return match ($field->type) {
            FieldType::Group => self::sendsAChild($field),
            FieldType::Repeater => self::sendsAChild($field) && ! array_any(self::descendants($field), self::locked(...)),
            default => true,
        };
    }

    /** Whether the field is sent at all (a group or repeater sends some child). */
    public static function sentAtAll(Field $field): bool
    {
        return ! $field->isNested() || self::sendsAChild($field);
    }

    /** Why `$value` does not fit the shape of `$field`, if it does not. */
    public static function valueProblem(Field $field, mixed $value): ?string
    {
        if ($value === null || ! $field->isNested()) {
            return null;
        }
        if ($field->type === FieldType::Group) {
            $object = self::object($value);

            return $object === null ? "the value of group `{$field->name}` is an object" : self::keysFit($field, $object);
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return "the value of repeater `{$field->name}` is a list";
        }
        [, $max] = $field->rowBounds();
        if (count($value) > $max) {
            return "the value of repeater `{$field->name}` has more than {$max} rows";
        }
        foreach ($value as $row) {
            $object = self::object($row);
            $problem = $object === null ? "a row of repeater `{$field->name}` is not an object" : self::keysFit($field, $object);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /** `$value` with the members of children `$field` (settled) does not send left out. */
    public static function sentValue(Field $field, mixed $value): mixed
    {
        $strip = static function (array $object) use ($field): stdClass {
            $kept = new stdClass;
            foreach ($object as $name => $member) {
                $child = self::child($field, (string) $name);
                if ($child !== null) {
                    $kept->{$name} = self::sentValue($child, $member);
                }
            }

            return $kept;
        };
        if ($field->type === FieldType::Group && ($object = self::object($value)) !== null) {
            return $strip($object);
        }
        if ($field->type === FieldType::Repeater && is_array($value) && array_is_list($value)) {
            return array_map(static fn (mixed $row): mixed => ($object = self::object($row)) === null ? $row : $strip($object), $value);
        }

        return $value;
    }

    /**
     * The 422 errors of a submitted group or repeater value: wrong shapes, row bounds and
     * required children, under dotted keys (`items.0.name`).
     */
    public static function errors(Field $field, mixed $value): ?ValidationError
    {
        if (! $field->isNested()) {
            return null;
        }
        $errors = new ValidationError;
        self::gather($field, $value, $field->name, $errors);

        return $errors->isEmpty() ? null : $errors;
    }

    /**
     * A JSON object the client sent, as an array; null for anything else, `[]` included (a
     * decoded body keeps objects as `stdClass`).
     *
     * @return array<array-key, mixed>|null
     */
    public static function sentObject(mixed $value): ?array
    {
        return $value instanceof stdClass ? get_object_vars($value) : null;
    }

    /** @return array<array-key, mixed>|null an object as an array, null when not an object */
    public static function object(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        return is_array($value) && ($value === [] || ! array_is_list($value)) ? $value : null;
    }

    private static function gather(Field $field, mixed $value, string $key, ValidationError $errors): void
    {
        $label = $field->labelText();
        if ($field->type === FieldType::Group) {
            $object = self::object($value);
            if ($object === null) {
                $errors->error($key, "The {$label} field must be a group of values.");

                return;
            }
            self::checkChildren($field, $object, $key, $errors);

            return;
        }
        if (! is_array($value) || ! array_is_list($value)) {
            $errors->error($key, "The {$label} field must be a list.");

            return;
        }
        [$min, $max] = $field->rowBounds();
        if (count($value) < $min) {
            $errors->error($key, "The {$label} field needs at least {$min} rows.");
        }
        if (count($value) > $max) {
            $errors->error($key, "The {$label} field has at most {$max} rows.");

            return;
        }
        foreach ($value as $index => $row) {
            $object = self::object($row);
            if ($object === null) {
                $errors->error("{$key}.{$index}", "Each row of {$label} must be a group of values.");
            } else {
                self::checkChildren($field, $object, "{$key}.{$index}", $errors);
            }
        }
    }

    /** @param array<array-key, mixed> $object */
    private static function checkChildren(Field $field, array $object, string $key, ValidationError $errors): void
    {
        foreach ($field->children() as $child) {
            if (! $child->isWritten()) {
                continue;
            }
            $childKey = "{$key}.{$child->name}";
            $value = $object[$child->name] ?? null;
            if ($child->flag('required') && self::blank($value)) {
                $errors->error($childKey, "The {$child->labelText()} field is required.");

                continue;
            }
            if ($child->isNested() && $value !== null) {
                self::gather($child, $value, $childKey, $errors);
            }
        }
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    /** @param array<array-key, mixed> $object */
    private static function keysFit(Field $field, array $object): ?string
    {
        foreach ($object as $name => $value) {
            $child = self::child($field, (string) $name);
            if ($child === null) {
                return "`{$field->name}` carries `{$name}`, which is none of its fields";
            }
            if ($child->strayNonGeographic($value)) {
                return "phone input `{$field->name}.{$name}` carries a non-geographic value without `nonGeographic` (D114)";
            }
            $problem = self::valueProblem($child, $value);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    private static function child(Field $field, string $name): ?Field
    {
        foreach ($field->children() as $child) {
            if ($child->name === $name) {
                return $child;
            }
        }

        return null;
    }

    private static function refusedChildKey(Field $child): ?string
    {
        return match (true) {
            $child->isPassword() || $child->inputTypeIs(InputType::Hidden) => 'a password or hidden input',
            $child->flag('confirmation') => '`confirmation`',
            $child->get('autocomplete') === 'one-time-code' => 'a one-time-code input',
            $child->flag('masked') => '`masked`',
            $child->has('mask') => '`mask`',
            $child->flag('revealable') => '`revealable`',
            $child->flag('sensitive') => '`sensitive`',
            $child->dependencies() !== [] => '`dependsOn`',
            $child->flag('disableUntilDependenciesSet') => '`disableUntilDependenciesSet`',
            $child->has('generator') => '`generator`',
            default => null,
        };
    }

    private static function depth(Field $field): int
    {
        if (! $field->isNested()) {
            return 0;
        }

        return 1 + array_reduce($field->children(), static fn (int $most, Field $child): int => max($most, self::depth($child)), 0);
    }

    /** @return list<Field> */
    private static function descendants(Field $field): array
    {
        $all = [];
        $pending = $field->children();
        while (($child = array_pop($pending)) !== null) {
            $all[] = $child;
            array_push($pending, ...$child->children());
        }

        return $all;
    }

    private static function locked(Field $child): bool
    {
        try {
            $sent = $child->gate()->check();
        } catch (UnresolvedPermission) {
            $sent = false;
        }

        return ! $sent
            || $child->get('visible') === false
            || $child->flag('readonly')
            || $child->flag('disabled');
    }

    private static function lockedItself(Field $field): bool
    {
        return $field->flag('readonly') || $field->flag('disabled');
    }

    private static function sendsAChild(Field $field): bool
    {
        return array_any(
            $field->children(),
            static fn (Field $child): bool => $child->isVisible() && (! $child->isNested() || self::sendsAChild($child)),
        );
    }

    /**
     * The value a save keeps for `$field` from `$sent` over `$stored` (D121, D122): a group
     * takes each child it writes from the sent object and keeps the stored value of the rest; a
     * repeater is replaced row by row with its known children; a translatable value (D71)
     * merges its listed locales over the stored ones.
     */
    public static function savedValue(Field $field, mixed $sent, mixed $stored): mixed
    {
        if ($field->type === FieldType::Group) {
            $sentObject = self::sentObject($sent) ?? [];
            $storedObject = self::object($stored);
            $merged = new stdClass;
            foreach ($field->children() as $child) {
                $storedChild = $storedObject[$child->name] ?? null;
                $hasStored = $storedObject !== null && array_key_exists($child->name, $storedObject);
                if (array_key_exists($child->name, $sentObject) && $child->isWritten()) {
                    $merged->{$child->name} = self::savedValue($child, $sentObject[$child->name], $storedChild);
                } elseif ($hasStored) {
                    $merged->{$child->name} = $storedChild;
                }
            }

            return $merged;
        }
        if ($field->type === FieldType::Repeater && is_array($sent) && array_is_list($sent)) {
            return array_map(static function (mixed $row) use ($field): mixed {
                $object = self::sentObject($row);
                if ($object === null) {
                    return $row;
                }
                $kept = new stdClass;
                foreach ($field->children() as $child) {
                    if (array_key_exists($child->name, $object)) {
                        $kept->{$child->name} = self::savedValue($child, $object[$child->name], null);
                    }
                }

                return $kept;
            }, $sent);
        }

        return Translations::merged($field, $sent, $stored) ?? $sent;
    }

    /**
     * A stored or patched value as this actor may see it: a group or repeater keeps only the
     * children it is sent (D121); null when the field sends nothing.
     *
     * @return array{mixed}|null the value in a one-item tuple, so a null value stays apart
     *
     * @throws UnresolvedPermission
     */
    public static function visibleValue(Field $field, mixed $value): ?array
    {
        if (! $field->isNested()) {
            return [$value];
        }
        $settled = self::settle($field);

        return $settled === null ? null : [self::sentValue($settled, $value)];
    }
}
