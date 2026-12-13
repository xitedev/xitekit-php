<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Number;

/**
 * Progress of a bulk run (`command.schema.json#/$defs/runProgress`): `done` counts rows done,
 * `failed` rows the per-row policy refused or the handler failed on, both of `total`. The answer of
 * `GET {endpoint}/actions/runs/{runId}` and the payload of {@see RunId::PROGRESS_EVENT}.
 */
final readonly class RunProgress implements JsonSerializable
{
    private function __construct(public int $done, public int $total, public int $failed, public bool $finished) {}

    /** @throws InvalidArgumentException for counts that are negative, unsafe or inconsistent */
    public static function of(int $done, int $total, int $failed, bool $finished): self
    {
        foreach ([$done, $total, $failed] as $count) {
            if ($count < 0 || ! Number::isSafe($count)) {
                throw new InvalidArgumentException('run progress counts are safe non-negative integers');
            }
        }
        if ($done + $failed > $total) {
            throw new InvalidArgumentException('run progress: done + failed <= total');
        }

        return new self($done, $total, $failed, $finished);
    }

    /** @return array{done: int, total: int, failed: int, finished: bool} */
    public function jsonSerialize(): array
    {
        return ['done' => $this->done, 'total' => $this->total, 'failed' => $this->failed, 'finished' => $this->finished];
    }
}
