<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use stdClass;
use Xite\Xitekit\Core\Validate;

/**
 * The body of a form save (`form.schema.json#/$defs/saveRequest`): `POST {endpoint}` creates,
 * `PUT {endpoint}/{key}` updates. `values` by field name, and the lock the load gave, returned
 * unchanged: `updatedAt`, `version` (D67) and the `locked` handle. A malformed `locked` does not
 * fail the body: its token reads as `''`, which never resolves (like an unknown one).
 */
final readonly class SaveRequest
{
    /** @param array<string, mixed> $values */
    private function __construct(
        public array $values,
        public ?string $updatedAt,
        public ?string $version,
        public ?string $locked,
    ) {}

    /**
     * Reads a decoded body (objects as `stdClass`): an object with `values` (an object) and only
     * `updatedAt` (a UTC instant), `version` (a lock version) and `locked` besides.
     *
     * @throws InvalidArgumentException when the body is not a save request
     */
    public static function fromJson(mixed $body): self
    {
        if (! $body instanceof stdClass || ! ($body->values ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('a save request is an object with `values`');
        }
        foreach (array_keys(get_object_vars($body)) as $member) {
            if (! in_array((string) $member, ['values', 'updatedAt', 'version', 'locked'], true)) {
                throw new InvalidArgumentException('a save request has only values, updatedAt, version and locked');
            }
        }
        $updatedAt = null;
        if (property_exists($body, 'updatedAt')) {
            $updatedAt = is_string($body->updatedAt) && Validate::instant($body->updatedAt) ? $body->updatedAt
                : throw new InvalidArgumentException('a save `updatedAt` is a UTC instant');
        }
        $version = null;
        if (property_exists($body, 'version')) {
            $version = is_string($body->version) && Validate::lockVersion($body->version) ? $body->version
                : throw new InvalidArgumentException('a save `version` is a lock version');
        }
        $locked = null;
        if (property_exists($body, 'locked')) {
            $token = $body->locked instanceof stdClass ? ($body->locked->token ?? null) : null;
            $locked = is_string($token) && preg_match('/^[A-Za-z0-9._~-]{16,1024}$/D', $token) === 1 ? $token : '';
        }
        $values = [];
        foreach (get_object_vars($body->values) as $name => $value) {
            $values[(string) $name] = $value;
        }

        return new self($values, $updatedAt, $version, $locked);
    }

    /**
     * The lock and values a save sent, as the server reads them: nothing fails here. `values` is
     * the body's `values` object (else none), a malformed `updatedAt` or `version` reads as one
     * that never matches, a malformed `locked` as `''`, which never resolves; the save is refused
     * for that. Use {@see fromJson()} to refuse a body that breaks `saveRequest` instead.
     */
    public static function read(mixed $body): self
    {
        $values = [];
        if ($body instanceof stdClass && ($body->values ?? null) instanceof stdClass) {
            foreach (get_object_vars($body->values) as $name => $value) {
                $values[(string) $name] = $value;
            }
        }
        $text = static fn (string $key): ?string => $body instanceof stdClass && property_exists($body, $key)
            ? (is_string($body->{$key}) ? $body->{$key} : "\0")
            : null;
        $locked = null;
        if ($body instanceof stdClass && property_exists($body, 'locked')) {
            $token = $body->locked instanceof stdClass ? ($body->locked->token ?? null) : null;
            $locked = is_string($token) && preg_match('/^[A-Za-z0-9._~-]{16,1024}$/D', $token) === 1 ? $token : '';
        }

        return new self($values, $text('updatedAt'), $text('version'), $locked);
    }

    /**
     * A save of `$values` without a lock.
     *
     * @param  array<string, mixed>  $values
     */
    public static function of(array $values): self
    {
        return new self($values, null, null, null);
    }

    /**
     * Whether this update must be refused with `409` against `$stored`, the record as it is now
     * (D67): with a stored `version` that is the lock, else a stored `updatedAt`; a different or
     * missing one conflicts. A record with neither has no lock. Compare after the session,
     * ability, scope and locked-state checks, and again in the transaction of the write.
     */
    public function conflicts(FormModel $stored): bool
    {
        $lock = $stored->toArray();
        if (isset($lock['version'])) {
            return $this->version !== $lock['version'];
        }
        if (isset($lock['updatedAt'])) {
            return $this->updatedAt !== $lock['updatedAt'];
        }

        return false;
    }

    /**
     * The values the save's rules see ({@see Values::asSaved()}): the sent value of each field
     * the save writes, the stored one otherwise. Run the rules of every written field over them,
     * not only of the fields the body sends: a required field left out is still required.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function valuesForRules(Form $form, array $stored): array
    {
        return Values::asSaved($this->values, $form, $stored);
    }

    /**
     * The values this save writes to the record of `$form` (built and authorized for the actor
     * and the record): only fields the body sends that the save writes (sent to the actor,
     * visible, neither readonly, disabled nor masked). Unknown names, hidden, readonly and
     * masked fields and fields the actor is not sent are left out. Pass the stored values of the
     * record (`[]` only for a create): a group keeps its unwritten children from them. A
     * password input comes back as sent, blank too: drop a blank one before writing, and never
     * store a `_confirmation` input.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function valuesToWrite(Form $form, array $stored): array
    {
        $written = [];
        foreach (Values::asSaved($this->values, $form, $stored) as $name => $value) {
            $field = $form->fieldNamed((string) $name);
            if (array_key_exists((string) $name, $this->values) && $field !== null && $field->isWritten()) {
                $written[(string) $name] = $value;
            }
        }

        return $written;
    }
}
