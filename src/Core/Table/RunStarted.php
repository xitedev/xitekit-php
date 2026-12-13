<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use JsonSerializable;

/**
 * The answer of `POST {endpoint}/actions/{key}` (`command.schema.json#/$defs/runStarted`): the
 * run id, and for a foreground run its final progress.
 */
final readonly class RunStarted implements JsonSerializable
{
    private function __construct(public RunId $runId, public ?RunProgress $progress) {}

    public static function background(RunId $runId): self
    {
        return new self($runId, null);
    }

    public static function finished(RunId $runId, RunProgress $progress): self
    {
        return new self($runId, $progress);
    }

    /** @return array{runId: string, progress?: array{done: int, total: int, failed: int, finished: bool}} */
    public function jsonSerialize(): array
    {
        return $this->progress === null ? ['runId' => $this->runId->value] : ['runId' => $this->runId->value, 'progress' => $this->progress->jsonSerialize()];
    }
}
