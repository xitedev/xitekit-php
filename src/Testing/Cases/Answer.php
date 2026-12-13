<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/**
 * One answer as the runner reads it: the status, every header line in order (one entry per
 * line, names as sent) and the body text.
 */
final readonly class Answer
{
    /** @param list<array{string, string}> $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}

    /** @return list<string> the values of every line of the header `$name` (any case), in order */
    public function header(string $name): array
    {
        $values = [];
        foreach ($this->headers as [$found, $value]) {
            if (strcasecmp($found, $name) === 0) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
