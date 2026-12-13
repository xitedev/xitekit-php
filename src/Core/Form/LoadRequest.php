<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Validate;

/**
 * A form load (`form.schema.json#/$defs/loadRequest`, D59, D73) read from its query string: the
 * record `key` of an edit form and `fill[name]` / `fill[name][]` prefill values of a create form.
 * Lenient and bounded: a bad pair is skipped, never a 422.
 */
final readonly class LoadRequest
{
    public const int MAX_FILL_VALUE = 4000;

    /** @param array<string, string|list<string>> $fill */
    private function __construct(public ?Key $key, public array $fill) {}

    /** The same request without its `key`: the load of a form that never edits a record. */
    public function withoutKey(): self
    {
        return new self(null, $this->fill);
    }

    public static function parse(string $query): self
    {
        $key = null;
        $fill = [];
        foreach (QueryString::pairs($query, TableQuery::MAX_QUERY_PAIRS) as [$name, $value]) {
            if ($name === 'key') {
                $key = Key::fromUrl($value);

                continue;
            }
            if (! str_starts_with($name, 'fill[')) {
                continue;
            }
            $inner = substr($name, strlen('fill['));
            $list = str_ends_with($inner, '][]');
            $field = $list ? substr($inner, 0, -3) : (str_ends_with($inner, ']') ? substr($inner, 0, -1) : '');
            if (! Validate::name($field) || (count($fill) >= OptionsRequest::MAX_VALUES && ! array_key_exists($field, $fill))) {
                continue;
            }
            $value = self::fillText($value);
            if (! $list) {
                $fill[$field] = $value;
            } elseif (! is_array($fill[$field] ?? null)) {
                $fill[$field] = [$value];
            } elseif (count($fill[$field]) < TableQuery::MAX_LIST_ITEMS) {
                $fill[$field][] = $value;
            }
        }
        ksort($fill, SORT_STRING);

        return new self($key, $fill);
    }

    /** Whether the query names a `key` at all (an edit load, even when the key is bad). */
    public static function sentKey(string $query): bool
    {
        return array_any(QueryString::pairs($query), static fn (array $pair): bool => $pair[0] === 'key');
    }

    /**
     * The prefill values a create form may take: of inputs the actor may change in clear, never
     * translatable, money, key-value, upload, component, masked or password inputs.
     *
     * @return array<string, string|list<string>>
     */
    public function fillFor(Form $form): array
    {
        return array_filter($this->fill, static function (string $name) use ($form): bool {
            $field = $form->fieldNamed($name);

            return $field !== null
                && $field->isVisible()
                && ! $field->flag('readonly')
                && ! $field->flag('disabled')
                && ! $field->isMasked()
                && ! $field->isPassword()
                && ! $field->has('translatable')
                && ! in_array($field->type, [FieldType::Money, FieldType::KeyValue, FieldType::File, FieldType::MediaGallery, FieldType::Component], true);
        }, ARRAY_FILTER_USE_KEY);
    }

    /** Control characters other than tab, line feed and carriage return dropped; at most 4000 characters. */
    private static function fillText(string $value): string
    {
        return mb_substr((string) preg_replace('/[^\P{Cc}\t\n\r]/u', '', $value), 0, self::MAX_FILL_VALUE, 'UTF-8');
    }
}
