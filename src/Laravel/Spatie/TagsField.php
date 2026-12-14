<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Tags\HasTags;
use Spatie\Tags\Tag;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\FieldType;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\ValidationError;

/**
 * A `tags` field over one `spatie/laravel-tags` namespace (`type`) in one locale. Install the
 * library yourself: it is suggested, not required.
 *
 * Show the field with {@see value()} and {@see suggestions()} (which take a {@see TagScope}:
 * suggestions list existing tag names, which can be other tenants' data, so the default is
 * none); save it with {@see save()}, which cleans the value as D60 says and replaces the model's
 * tags in that namespace:
 *
 * ```php
 * // One namespace per tenant, so every tag in it is the actor's tenant's.
 * $topics = TagsField::make('en')->ofType("tenant-{$team}:topics");
 * $field = Field::tags('topics')->suggestions($topics->suggestions(TagScope::wholeNamespace(), 200));
 * $form->field($field)->value('topics', $topics->value($post));
 * // On save, with the same field and the sent values:
 * $topics->save($field, $values, $reachedPost);
 * ```
 */
final class TagsField
{
    private ?string $type = null;

    private function __construct(private readonly string $locale) {}

    /** Untyped tags (`type` is null), named in `$locale` (the library's locale with null). */
    public static function make(?string $locale = null): self
    {
        $locale ??= Tag::getLocale();
        // The library puts the locale into a JSON path of its queries.
        if (! is_string($locale) || preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/D', $locale) !== 1) {
            throw new InvalidArgumentException('TagsField: a locale is a language tag such as `en` or `pt_BR`');
        }

        return new self($locale);
    }

    /** Tags of the namespace `$type` only. */
    public function ofType(string $type): self
    {
        $field = clone $this;
        $field->type = $type;

        return $field;
    }

    /**
     * The field's value: the names of the model's tags in this namespace, in the library's tag
     * order (it keeps no per-model order), each name once. Only names that are valid D60 labels
     * are shown (trimmed, not empty, at most 255 characters, no control characters); a tag
     * without such a name in the locale is not shown (no fallback), and {@see save()} keeps it
     * attached.
     *
     * @return list<string>
     */
    public function value(Model $taggable): array
    {
        return $this->labels($this->attached($taggable));
    }

    /**
     * Up to `$limit` names of existing tags in this namespace that `$scope` lets the actor see,
     * for `Field::suggestions()`: valid labels, each once. {@see TagScope::none()} offers nothing
     * and reads nothing; {@see TagScope::wholeNamespace()} reads the whole namespace, so keep such
     * namespaces small; {@see TagScope::attachedTo()} reads the tags of the reached records, in
     * their order. With `onlySuggestions()`, {@see save()} also accepts the names already
     * attached, so a limit below the namespace size never refuses an unchanged value.
     *
     * @return list<string>
     */
    public function suggestions(TagScope $scope, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $tags = [];
        if ($scope->namespace) {
            // Labels are filtered here, so read in pages until enough are found.
            $labels = [];
            foreach (self::tagClass()::query()->where('type', $this->type)->ordered()->lazy(200) as $tag) {
                $label = $this->label($tag);
                if ($label !== null && ! in_array($label, $labels, true)) {
                    $labels[] = $label;
                    if (count($labels) >= $limit) {
                        break;
                    }
                }
            }

            return $labels;
        } else {
            foreach ($scope->records ?? [] as $record) {
                array_push($tags, ...$this->attached($record));
            }
        }

        return array_slice($this->labels($tags), 0, $limit);
    }

    /**
     * Save the field from the form's `$values`, in one transaction: the value is cleaned as D60
     * says (`Field::stringList()`; a field with `allowCreate: false` also accepts the names
     * already attached), then the model's tags of this namespace are replaced. A name matches an
     * attached tag with that name first, then the library's lookup (a name or a slug in the
     * locale), and an unknown name becomes a new tag in the locale. Tags in other namespaces stay
     * attached, and so do attached tags that {@see value()} does not show. Does nothing when the
     * field is absent from `$values` or a save does not write it (gated, hidden, readonly,
     * disabled); `required` is the application's rule. The model is reached through the actor's
     * scope. Two saves at once may create the same new tag twice: the library has no unique index.
     *
     * @param  array<string, mixed>  $values
     * @param  Reached<Model>  $taggable
     *
     * @throws HttpResponseException a `422` for a value D60 refuses; nothing is written then
     * @throws InvalidArgumentException for a field that is no `tags` field or an unsaved model
     */
    public function save(Field $field, array $values, Reached $taggable): void
    {
        if ($field->type !== FieldType::Tags) {
            throw new InvalidArgumentException('TagsField: the field is a tags field');
        }
        $taggable = $taggable->record;
        if (! $taggable->exists) {
            throw new InvalidArgumentException('TagsField: the reached record is a stored model');
        }
        if (! array_key_exists($field->name, $values) || ! $field->isWritten()) {
            return;
        }
        $sent = $values[$field->name];
        $write = function () use ($field, $sent, $taggable): void {
            $attached = $this->attached($taggable);
            $shown = $this->labels($attached);
            try {
                $names = $this->accepting($field, $shown)->stringList($sent);
            } catch (ValidationError $error) {
                throw new HttpResponseException(new JsonResponse($error, 422));
            }
            $unknown = array_values(array_filter($names, static fn (string $name): bool => ! in_array($name, $shown, true)));
            $found = $unknown === [] ? [] : array_values(collect(self::tagClass()::findOrCreate($unknown, $this->type, $this->locale))->all());
            $ids = [];
            foreach ($names as $name) {
                if (in_array($name, $shown, true)) {
                    foreach ($attached as $tag) {
                        if ($this->label($tag) === $name) {
                            $ids[] = $tag->getKey();
                        }
                    }
                } elseif ($found !== []) {
                    $tag = array_shift($found);
                    if ($tag instanceof Model) {
                        $ids[] = $tag->getKey();
                    }
                }
            }
            foreach ($attached as $tag) {
                if ($this->label($tag) === null) {
                    $ids[] = $tag->getKey();
                }
            }
            self::call($taggable, 'syncTagIds', array_values(array_unique($ids, SORT_REGULAR)), $this->type);
            $taggable->unsetRelation('tags');
        };
        // The tag rows on the tag model's connection, the pivot rows on the taggable's.
        $tagConnection = DB::connection((new (self::tagClass()))->getConnectionName());
        $pivotConnection = $taggable->getConnection();
        $tagConnection->transaction(static fn () => $pivotConnection === $tagConnection ? $write() : $pivotConnection->transaction($write));
    }

    /** @param list<string> $shown */
    private function accepting(Field $field, array $shown): Field
    {
        if ($field->get('allowCreate') !== false) {
            return $field;
        }
        $suggestions = $field->get('suggestions');
        $offered = is_array($suggestions) ? array_values(array_filter($suggestions, is_string(...))) : [];

        return (clone $field)->suggestions(array_values(array_unique([...$offered, ...$shown])));
    }

    /** @return list<Tag> the model's tags of this namespace, read now */
    private function attached(Model $taggable): array
    {
        $taggable->unsetRelation('tags');
        $tags = self::call($taggable, 'tagsWithType', $this->type);

        return $tags instanceof Collection || $tags instanceof \Illuminate\Support\Collection
            ? array_values(array_filter($tags->all(), static fn (mixed $tag): bool => $tag instanceof Tag))
            : [];
    }

    /**
     * The distinct labels of `$tags`, in order.
     *
     * @param  list<Tag>  $tags
     * @return list<string>
     */
    private function labels(array $tags): array
    {
        $labels = [];
        foreach ($tags as $tag) {
            $label = $this->label($tag);
            if ($label !== null && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /** The tag's name in the locale when it is a valid D60 label, which a save gives back unchanged. */
    private function label(Tag $tag): ?string
    {
        $name = $tag->getTranslation('name', $this->locale, false);

        return is_string($name) && $name !== '' && Text::isUtf8($name) && $name === Text::trim($name)
            && Text::length($name) <= Field::MAX_STRING_LIST_ITEM && ! Text::hasControl($name) ? $name : null;
    }

    /** @return class-string<Tag> */
    private static function tagClass(): string
    {
        $class = Config::get('tags.tag_model', Tag::class);
        if (! is_string($class) || ! is_a($class, Tag::class, true)) {
            throw new InvalidArgumentException('TagsField: tags.tag_model names a Spatie\Tags\Tag model');
        }

        return $class;
    }

    /** A method of the library's trait, on a model checked to use it. */
    private static function call(Model $taggable, string $method, mixed ...$arguments): mixed
    {
        if (! in_array(HasTags::class, class_uses_recursive($taggable), true)) {
            throw new InvalidArgumentException('TagsField: the model uses Spatie\Tags\HasTags');
        }

        return $taggable->{$method}(...$arguments);
    }
}
