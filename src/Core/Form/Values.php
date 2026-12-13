<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Xite\Xitekit\Core\Json\CanonicalJson;

/**
 * What the form endpoints read of submitted and stored values: which fields the actor sees and
 * edits, and the values a save would keep.
 *
 * @internal
 */
final class Values
{
    private function __construct() {}

    /**
     * Whether the actor is sent the field's value in clear: sent at all, visible, neither
     * masked, sensitive nor a password.
     */
    public static function seen(Field $field): bool
    {
        return Nested::sentAtAll($field)
            && $field->isVisible()
            && ! $field->isMasked()
            && ! $field->flag('sensitive')
            && ! $field->isPassword();
    }

    /** Whether the actor sees the field and may change it. */
    public static function editable(Field $field): bool
    {
        return self::seen($field)
            && ! $field->flag('readonly')
            && ! $field->flag('disabled')
            && Nested::editableAsSent($field);
    }

    /**
     * The value of `$field` with `$sent` applied over `$stored`: a translatable value merges its
     * locales, a group or repeater its writable children; null `$sent` keeps the stored value.
     *
     * @param  array{mixed}|null  $sent  the sent value in a one-item tuple, null when not sent
     * @param  array{mixed}|null  $stored  likewise for the stored value
     * @return array{mixed}|null
     */
    public static function merged(Field $field, ?array $sent, ?array $stored): ?array
    {
        if ($sent === null) {
            return $stored;
        }
        $translated = Translations::merged($field, $sent[0], $stored[0] ?? null);
        if ($translated !== null) {
            return [$translated];
        }
        if ($field->isNested()) {
            return [Nested::savedValue($field, $sent[0], $stored[0] ?? null)];
        }

        return $sent;
    }

    /**
     * The values a save would keep: for each field the sent value when the save writes it, else
     * the stored one; `name_confirmation` beside a written confirmation field.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function asSaved(array $sent, Form $form, array $stored): array
    {
        $values = [];
        foreach ($form->fields() as $field) {
            $writes = $field->isWritten();
            $value = self::merged(
                $field,
                $writes ? self::pick($sent, $field->name) : null,
                self::pick($stored, $field->name),
            );
            if ($value !== null) {
                $values[$field->name] = $value[0];
            }
            $confirmation = "{$field->name}_confirmation";
            if ($writes && $field->flag('confirmation') && array_key_exists($confirmation, $sent)) {
                $values[$confirmation] = $sent[$confirmation];
            }
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array{mixed}|null
     */
    public static function pick(array $values, string $name): ?array
    {
        return array_key_exists($name, $values) ? [$values[$name]] : null;
    }

    /**
     * A value as a query string carries it: text as is, a number in its canonical JSON form
     * (`1.0` reads `1`, as a client's query would carry it), a boolean as
     * `1` or `0`, a list item by item; null for anything else.
     *
     * @return string|list<string>|null
     */
    public static function wireText(mixed $value): string|array|null
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? CanonicalJson::number($value) : null,
            is_bool($value) => $value ? '1' : '0',
            is_array($value) && array_is_list($value) => self::wireList($value),
            default => null,
        };
    }

    /**
     * @param  list<mixed>  $items
     * @return list<string>|null
     */
    private static function wireList(array $items): ?array
    {
        $texts = [];
        foreach ($items as $item) {
            $text = self::wireText($item);
            if (! is_string($text)) {
                return null;
            }
            $texts[] = $text;
        }

        return $texts;
    }
}
