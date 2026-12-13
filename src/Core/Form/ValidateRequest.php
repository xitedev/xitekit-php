<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;

/**
 * A live validation call (`form.schema.json#/$defs/validateRequest`, D25): the form's values, the
 * field to check and, on an edit form, the record key.
 */
final readonly class ValidateRequest
{
    /** @param array<string, mixed> $values */
    private function __construct(public array $values, public string $field, public ?Key $key) {}

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException when `$field` is not a field name
     */
    public static function of(array $values, string $field, ?Key $key = null): self
    {
        if (! Validate::name($field)) {
            throw new InvalidArgumentException('validate `field` is not a name');
        }

        return new self($values, $field, $key);
    }

    /** The request in `$body`, or why it is refused (a bad `key` is an unknown record). */
    public static function read(string $body): self|ValidateRefusal
    {
        $read = RequestBody::read($body, ['field']);

        return $read instanceof RequestBody ? new self($read->values, $read->names['field'], $read->key) : $read;
    }

    /** As {@see read()}, for a create form: a sent `key` is dropped unread. */
    public static function readIgnoringKey(string $body): self|ValidateRefusal
    {
        $read = RequestBody::read($body, ['field'], false);

        return $read instanceof RequestBody ? new self($read->values, $read->names['field'], null) : $read;
    }

    /**
     * The field to validate when a save would write it (sent to the actor, visible, neither
     * readonly, disabled nor masked); null otherwise, so the answer is valid with no errors.
     */
    public function target(Form $form): ?Field
    {
        $field = $form->fieldNamed($this->field);

        return $field !== null && $field->isWritten() ? $field : null;
    }

    /**
     * The values the rules see: what a save would keep, so a field the save ignores is read from
     * `$stored`, never from the request.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function valuesForRules(Form $form, array $stored = []): array
    {
        return Values::asSaved($this->values, $form, $stored);
    }
}
