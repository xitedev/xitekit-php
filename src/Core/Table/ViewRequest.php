<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use stdClass;
use Xite\Xitekit\Core\ValidationError;

/**
 * The body of `POST {endpoint}/views` (`#/$defs/viewSaveRequest`) or `PUT {endpoint}/views/{id}`
 * (`#/$defs/viewUpdateRequest`, a key left out keeps its value), read leniently so a refusal is
 * a `422` under the key at fault.
 */
final readonly class ViewRequest
{
    /** @param list<array{string, string}>|null $state */
    private function __construct(public ?string $name, public ?array $state, public ?bool $default) {}

    /**
     * A save body: `name` and `state` required.
     *
     * @throws ViewRefusal
     */
    public static function save(mixed $body): self
    {
        return self::read($body, true);
    }

    /**
     * An update body: every key optional, at least one of them.
     *
     * @throws ViewRefusal
     */
    public static function update(mixed $body): self
    {
        $read = self::read($body, false);
        if ($read->name === null && $read->state === null && $read->default === null) {
            throw ViewRefusal::malformed();
        }

        return $read;
    }

    /** @throws ViewRefusal */
    private static function read(mixed $body, bool $all): self
    {
        if (! $body instanceof stdClass) {
            throw ViewRefusal::malformed();
        }
        $default = null;
        if (property_exists($body, 'default')) {
            if (! is_bool($body->default)) {
                throw ViewRefusal::malformed();
            }
            $default = $body->default;
        }
        $errors = new ValidationError;
        $name = null;
        if ($all || property_exists($body, 'name')) {
            $name = is_string($body->name ?? null) ? ViewState::cleanName($body->name) : null;
            if ($name === null) {
                $errors->error('name', ViewState::NAME_INVALID_MESSAGE);
            }
        }
        $state = null;
        if ($all || property_exists($body, 'state')) {
            $state = ViewState::read(self::arrays($body->state ?? null));
            if ($state === null || ViewState::problem($state) !== null) {
                $state = null;
                $errors->error('state', ViewState::STATE_INVALID_MESSAGE);
            }
        }
        if (! $errors->isEmpty()) {
            throw ViewRefusal::invalid($errors);
        }

        return new self($name, $state, $default);
    }

    /** A decoded JSON list of lists as PHP lists (objects stay objects, so they are refused). */
    private static function arrays(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }
}
