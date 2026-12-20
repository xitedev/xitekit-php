<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use InvalidArgumentException;

/**
 * Calls per minute by kind, and calls running at once (D243 item 8). Each principal (grant or
 * personal token) has the budget; an actor has twice it across all their principals.
 * Open-world calls count as destructive. A kind is turned off by leaving its tools out, not by
 * a budget, so every number is at least 1.
 */
final readonly class Budget
{
    /**
     * @param  int  $reads  read calls per minute
     * @param  int  $writes  write calls per minute
     * @param  int  $destructive  destructive and open-world calls per minute
     * @param  int  $concurrency  calls of one principal running at once
     * @param  int  $requests  requests of one principal per minute, any method
     * @param  int  $maxBody  the largest request body, in bytes
     */
    public function __construct(
        public int $reads = 120,
        public int $writes = 30,
        public int $destructive = 10,
        public int $concurrency = 4,
        public int $requests = 300,
        public int $maxBody = 1048576,
    ) {
        foreach ([$reads, $writes, $destructive, $concurrency, $requests, $maxBody] as $number) {
            if ($number < 1) {
                throw new InvalidArgumentException('mcp: every budget is at least 1');
            }
        }
    }
}
