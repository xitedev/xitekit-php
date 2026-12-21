<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use BackedEnum;
use JsonSerializable;
use RuntimeException;

/**
 * The body of a 422 answer (`validation-error.schema.json`): `{message?, errors}` with dotted
 * keys (`name`, `name.uk`, `items.0.name`) and at least one message each. Thrown by the request
 * readers; serialized as the answer.
 */
final class ValidationError extends RuntimeException implements JsonSerializable
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    private ?string $summary = null;

    public function __construct()
    {
        parent::__construct('The given data was invalid.');
    }

    /** One error under `$key` (a field name, an enum case of one, or an error path). */
    public static function of(string|BackedEnum $key, string $message): self
    {
        return (new self)->error($key, $message);
    }

    /** Add `$message` under `$key`. */
    public function error(string|BackedEnum $key, string $message): self
    {
        $this->errors[Name::of($key)][] = $message;

        return $this;
    }

    /** Add every message of `$other`. */
    public function merge(self $other): self
    {
        foreach ($other->errors as $key => $messages) {
            foreach ($messages as $message) {
                $this->error($key, $message);
            }
        }

        return $this;
    }

    /** The top-level `message`. */
    public function message(string $message): self
    {
        $this->summary = $message;

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->errors === [];
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * The errors as an Inertia page's `props.errors`: one string per key (D20).
     *
     * @return array<string, string>
     */
    public function pageErrors(): array
    {
        return array_map(
            static fn (array $messages): string => implode(' ', array_filter($messages, static fn (string $message): bool => $message !== '')),
            $this->errors,
        );
    }

    /** Why this body may not be sent, if it may not. */
    public function problem(): ?string
    {
        if ($this->errors === []) {
            return 'a 422 body needs at least one error';
        }
        if ($this->summary !== null && ($this->summary === '' || ! Validate::plainText($this->summary))) {
            return 'the 422 message is empty or not plain text';
        }
        foreach ($this->errors as $key => $messages) {
            $key = (string) $key;
            if (! Validate::errorKey($key)) {
                return "error key `{$key}` is not a dotted path";
            }
            foreach ($messages as $message) {
                if ($message === '' || ! Text::isUtf8($message)) {
                    return "error key `{$key}` needs non-empty messages";
                }
            }
        }

        return null;
    }

    /**
     * @return array{message?: string, errors: array<string, list<string>>}
     *
     * @throws InvalidPayload when the body breaks the schema
     */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        $body = ['errors' => $this->errors];
        if ($this->summary !== null) {
            $body = ['message' => $this->summary, ...$body];
        }

        return $body;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $body = $this->toArray();
        $body['errors'] = (object) $body['errors'];

        return $body;
    }
}
