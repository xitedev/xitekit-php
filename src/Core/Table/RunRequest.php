<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use stdClass;

/**
 * The body of `POST {endpoint}/actions/{key}` (`command.schema.json#/$defs/runRequest`). It
 * names no rows: the run takes the selection stored for this table and actor
 * ({@see SelectedRows}). Keys other than `fields`, `background` and `state` (a forged `keys`
 * list, a `filter`) are dropped, never applied (`access/locked-selection`). Validate `fields`
 * like any form input (`422` with their keys); refuse the run with `422` under the command key
 * when a sent `state` does not resolve (D66).
 */
final readonly class RunRequest
{
    private function __construct(
        public stdClass $fields,
        public ?bool $background,
        public ?string $state,
    ) {}

    /**
     * Reads a decoded JSON body (`json_decode($body)`). A sent `state` that is not a locked
     * state is kept as an empty token, which resolves to nothing (D66 item 8).
     *
     * @throws InvalidArgumentException when the body is not an object or `fields` or `background` break the schema (a 400)
     */
    public static function fromJson(mixed $body): self
    {
        if (! $body instanceof stdClass || ! ($body->fields ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('run: the body is `{fields, background?, state?}`');
        }
        $background = $body->background ?? null;
        if (property_exists($body, 'background') && ! is_bool($background)) {
            throw new InvalidArgumentException('run: `background` is a boolean');
        }
        $state = null;
        if (property_exists($body, 'state')) {
            $token = $body->state instanceof stdClass ? ($body->state->token ?? null) : null;
            $state = is_string($token) && preg_match('/^[A-Za-z0-9._~-]{16,1024}$/D', $token) === 1 ? $token : '';
        }

        return new self(clone $body->fields, is_bool($background) ? $background : null, $state);
    }

    /** Whether the client asked for a background run (answer with the run id only). */
    public function inBackground(): bool
    {
        return $this->background === true;
    }
}
