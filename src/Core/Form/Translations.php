<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\ValidationError;

/**
 * Translatable values (`field.translatable`, D71): `{locale: value}`, each locale holding a value
 * of the field type itself; errors under `name.locale` (`name.locale.index` for list items).
 */
final class Translations
{
    public const string VALUE_MESSAGE = 'The value must be an object of translations.';

    public const string TEXT_MESSAGE = 'The translation must be text.';

    public const string CONTROL_MESSAGE = 'Must not hold control characters.';

    public const string PAIRS_MESSAGE = 'The translation must be an object of texts.';

    public const string OPTION_MESSAGE = 'Is not one of the options.';

    private function __construct() {}

    /** Whether one translation is empty: null, `""`, `[]` or `{}`. */
    public static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || ($value instanceof stdClass && get_object_vars($value) === []);
    }

    /**
     * The translations a save writes for `$field` from the submitted `$values`, by locale; only
     * the field's own locales, each cleaned like a value of the field type. Null when the save
     * leaves the field alone (not sent, not written, not translatable).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|null
     *
     * @throws ValidationError for a value that is no object or a translation of the wrong shape
     */
    public static function sent(Field $field, array $values): ?array
    {
        $locales = $field->locales();
        if (! array_key_exists($field->name, $values) || $locales === []) {
            return null;
        }
        if ($field->flag('readonly') || $field->flag('disabled') || $field->isMasked()
            || ! $field->isVisible() || $field->get('visible') === false || ! $field->translates()) {
            return null;
        }
        $object = Nested::object($values[$field->name]);
        if ($object === null) {
            throw ValidationError::of($field->name, self::VALUE_MESSAGE);
        }
        $errors = new ValidationError;
        $sent = [];
        foreach ($object as $locale => $value) {
            $locale = (string) $locale;
            if (! in_array($locale, $locales, true)) {
                continue;
            }
            try {
                $sent[$locale] = self::translation($field, $locale, $value);
            } catch (ValidationError $error) {
                $errors->merge($error);
            }
        }
        if (! $errors->isEmpty()) {
            $first = array_values($errors->errors())[0][0] ?? '';

            throw $errors->message($first);
        }
        ksort($sent, SORT_STRING);

        return $sent;
    }

    /**
     * The value a form shows for a translatable field: every locale of the field, each the
     * stored translation when it has the field's shape, else the empty value.
     *
     * @param  array<array-key, mixed>|stdClass  $stored  the stored translations by locale
     */
    public static function value(Field $field, array|stdClass $stored): stdClass
    {
        $stored = Nested::object($stored) ?? [];
        $value = new stdClass;
        foreach ($field->locales() as $locale) {
            $shown = array_key_exists($locale, $stored) ? self::shown($field, $stored[$locale]) : null;
            $value->{$locale} = $shown === null ? $field->emptyValue() : $shown[0];
        }

        return $value;
    }

    /**
     * D71: `$sent` translations merged over `$stored` ones, only the field's own locales; null
     * when the field is not translatable or `$sent` is no object.
     *
     * @internal
     */
    public static function merged(Field $field, mixed $sent, mixed $stored): ?stdClass
    {
        $locales = $field->locales();
        $object = Nested::object($sent);
        if ($locales === [] || $object === null) {
            return null;
        }
        $merged = Nested::object($stored) ?? [];
        foreach ($object as $locale => $value) {
            if (in_array((string) $locale, $locales, true)) {
                $merged[(string) $locale] = $value;
            }
        }
        $result = new stdClass;
        foreach ($merged as $locale => $value) {
            $result->{(string) $locale} = $value;
        }

        return $result;
    }

    /** @return array{mixed}|null */
    private static function shown(Field $field, mixed $value): ?array
    {
        $texts = static fn (array $items): array => array_values(array_filter($items, is_string(...)));
        $scalar = static fn (mixed $item): bool => is_string($item) || is_int($item) || is_float($item) || is_bool($item);

        return match ($field->type) {
            FieldType::Tags, FieldType::TextList => is_array($value) && array_is_list($value) ? [$texts($value)] : null,
            FieldType::KeyValue => ($pairs = Nested::object($value)) === null ? null : [(object) array_filter($pairs, is_string(...))],
            FieldType::Select, FieldType::Radio, FieldType::Checkbox => match (true) {
                is_array($field->emptyValue()) => is_array($value) && array_is_list($value) ? [array_values(array_filter($value, $scalar))] : null,
                default => $scalar($value) ? [$value] : null,
            },
            FieldType::Text, FieldType::Textarea, FieldType::RichText, FieldType::Markdown => is_string($value) ? [$value] : null,
            default => null,
        };
    }

    /** @throws ValidationError */
    private static function translation(Field $field, string $locale, mixed $value): mixed
    {
        $key = "{$field->name}.{$locale}";
        $refuse = static fn (string $message): ValidationError => ValidationError::of($key, $message);

        switch ($field->type) {
            case FieldType::Tags:
            case FieldType::TextList:
                return $field->stringList($value, $key);
            case FieldType::KeyValue:
                if ($value === null) {
                    return new stdClass;
                }
                $pairs = Nested::object($value);
                if ($pairs !== null && array_all($pairs, static fn (mixed $text, int|string $name): bool => ! self::hasControl((string) $name) && is_string($text) && ! self::hasControl($text))) {
                    return $value;
                }

                throw $refuse(self::PAIRS_MESSAGE);
            case FieldType::Select:
            case FieldType::Radio:
            case FieldType::Checkbox:
                $list = is_array($field->emptyValue());
                $offered = static fn (mixed $item): bool => array_any(
                    $field->optionList(),
                    static fn (SelectOption $option): bool => self::same($option->value, $item),
                );
                if ($value === null) {
                    return $list ? [] : null;
                }
                if ($list && is_array($value) && array_is_list($value) && array_all($value, $offered)) {
                    return $value;
                }
                if (! $list && $offered($value)) {
                    return $value;
                }

                throw $refuse(self::OPTION_MESSAGE);
            default:
                if ($value === null) {
                    return '';
                }
                if (! is_string($value) || ! Text::isUtf8($value)) {
                    throw $refuse(self::TEXT_MESSAGE);
                }
                if (self::hasControl($value)) {
                    throw $refuse(self::CONTROL_MESSAGE);
                }

                return $value;
        }
    }

    /** JSON equality of an option value and a sent scalar (`1` and `1.0` alike, `"1"` not). */
    private static function same(string|bool|int $option, mixed $item): bool
    {
        if (is_float($item) && is_int($option)) {
            return is_finite($item) && CanonicalJson::number($item) === (string) $option;
        }

        return $option === $item;
    }

    /** A control character other than tab, line feed and carriage return. */
    private static function hasControl(string $text): bool
    {
        return preg_match('/[^\P{Cc}\t\n\r]/u', $text) === 1 || ! Text::isUtf8($text);
    }
}
