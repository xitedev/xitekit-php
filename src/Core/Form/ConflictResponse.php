<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Validate;

/**
 * The body of a save's `409` (`form.schema.json#/$defs/conflictResponse`): the lock did not
 * match. It carries the current lock (`version` or `updatedAt`), never the current values.
 */
final class ConflictResponse implements JsonSerializable
{
    private ?string $message = null;

    private ?string $updatedAt = null;

    private ?string $version = null;

    public static function make(): self
    {
        return new self;
    }

    public function message(string $message): self
    {
        $this->message = Check::plainText($message, 'conflict message');

        return $this;
    }

    public function updatedAt(string $instant): self
    {
        if (! Validate::instant($instant)) {
            throw new InvalidArgumentException('a conflict `updatedAt` is a UTC instant');
        }
        $this->updatedAt = $instant;

        return $this;
    }

    public function version(string $version): self
    {
        if (! Validate::lockVersion($version)) {
            throw new InvalidArgumentException('a conflict `version` is a lock version');
        }
        $this->version = $version;

        return $this;
    }

    /** @return array{conflict: true, message?: string, updatedAt?: string, version?: string} */
    public function toArray(): array
    {
        return ['conflict' => true, ...array_filter(['message' => $this->message, 'updatedAt' => $this->updatedAt, 'version' => $this->version], static fn (?string $value): bool => $value !== null)];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
