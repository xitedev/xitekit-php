<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Spatie\Translatable\HasTranslations;
use stdClass;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Translations;

/**
 * Translatable fields (`Field::translatable()`, D71) backed by `spatie/laravel-translatable`: the
 * JSON `{locale: value}` columns of a model using `HasTranslations`. Every type D71 translates
 * works: text, lists (`tags`, `text_list`), `key_value` objects and option values are stored as
 * the locale's JSON value. Install the library yourself: it is suggested, not required.
 *
 * Show a value with {@see value()}; on save, read it with {@see Translations::sent()} (merge its
 * `ValidationError` with the other values' errors) and write it with {@see apply()} before saving
 * the model:
 *
 * ```php
 * $field = $form->fieldNamed('title');
 * $form->value('title', Translatable::value($post, 'title', $field));
 * // on save, with the same field:
 * Translatable::apply($post, 'title', Translations::sent($field, $values));
 * $post->save();
 * ```
 */
final class Translatable
{
    /**
     * The stored translations of `$key` as `$field`'s value (D71): every locale the field lists,
     * with its stored translation when that is a valid value of the field type, else the type's
     * empty value. No fallback locale is applied, so an untranslated locale shows empty and a
     * save does not copy the fallback into it.
     *
     * @throws InvalidArgumentException for a model without `HasTranslations`
     */
    public static function value(Model $model, string $key, Field $field): stdClass
    {
        $stored = self::call($model, 'getTranslations', $key);

        return Translations::value($field, is_array($stored) ? $stored : []);
    }

    /**
     * Write a read value into `$model`: each locale sent empty (`""`, `[]`, `{}` or `null`) loses
     * its stored translation, then each other locale gets its value; locales the value leaves out
     * keep theirs. Null (the field was not sent, or is readonly, disabled, masked or gated) writes
     * nothing. Save the model afterwards.
     *
     * An empty value is a removal even with the library's `allow_empty_string_for_translation`.
     * Removals run first: `forgetTranslation()` rewrites the remaining locales, so setting
     * afterwards gives each set's event the true old value.
     *
     * @param  array<string, mixed>|null  $sent  what {@see Translations::sent()} answered
     *
     * @throws InvalidArgumentException for a model without `HasTranslations`
     */
    public static function apply(Model $model, string $key, ?array $sent): void
    {
        self::call($model, 'isTranslatableAttribute', $key) === true
            || throw new InvalidArgumentException("Translatable: `{$key}` is no translatable attribute of the model");
        if ($sent === null) {
            return;
        }
        foreach ($sent as $locale => $value) {
            if (Translations::isEmpty($value) && self::call($model, 'hasTranslation', $key, (string) $locale) === true) {
                self::call($model, 'forgetTranslation', $key, (string) $locale);
            }
        }
        foreach ($sent as $locale => $value) {
            if (! Translations::isEmpty($value)) {
                self::call($model, 'setTranslation', $key, (string) $locale, $value);
            }
        }
    }

    /** A method of the library's trait, on a model checked to use it. */
    private static function call(Model $model, string $method, mixed ...$arguments): mixed
    {
        if (! in_array(HasTranslations::class, class_uses_recursive($model), true)) {
            throw new InvalidArgumentException('Translatable: the model uses Spatie\Translatable\HasTranslations');
        }

        return $model->{$method}(...$arguments);
    }
}
