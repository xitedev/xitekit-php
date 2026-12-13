<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;

/**
 * A bulk run id (`command.schema.json#/$defs/runStarted`, `runId`): 1 to 64 characters of
 * `A-Z a-z 0-9 _ -`, one plain path segment of `{endpoint}/actions/runs/{runId}`.
 */
final readonly class RunId
{
    /** The broadcast event of run progress (D82), with a {@see RunProgress} payload. */
    public const string PROGRESS_EVENT = 'xk.run.progress';

    private function __construct(public string $value) {}

    /** @throws InvalidArgumentException when `$id` is not a run id */
    public static function of(string $id): self
    {
        return self::tryFrom($id) ?? throw new InvalidArgumentException('a run id is 1 to 64 characters of [A-Za-z0-9_-]');
    }

    /**
     * A fresh run id of 128 random bits. A run id names the run's private channel and poll URL,
     * so it must not be guessable (D132): never build one from a counter.
     */
    public static function random(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }

    /** `$id` when it is a run id, else null. */
    public static function tryFrom(string $id): ?self
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1 ? new self($id) : null;
    }

    /**
     * The run id of a private run channel name exactly as the wire has it,
     * `private-xk.run.{runId}`; null for any other name (`presence-`, no prefix, a suffix).
     */
    public static function fromChannel(string $name): ?self
    {
        return str_starts_with($name, 'private-xk.run.') ? self::tryFrom(substr($name, strlen('private-xk.run.'))) : null;
    }

    /**
     * The private channel of this run's progress (D82), `private-xk.run.{runId}` on the wire; a
     * Laravel broadcaster names it `xk.run.{runId}` and adds the prefix. Authorize it only for the
     * actor and login session that started the run.
     */
    public function channel(): string
    {
        return 'private-xk.run.'.$this->value;
    }
}
