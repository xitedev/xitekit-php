<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp\Console;

use Illuminate\Console\Command;
use Xite\Xitekit\Laravel\Mcp\McpTokens;

/** Deletes MCP tokens, keys, codes, requests, grants and clients no request can reach any more: schedule it hourly. */
final class PruneCommand extends Command
{
    protected $signature = 'xitekit:mcp:prune';

    protected $description = 'Delete MCP tokens, codes, requests, grants and clients no request can reach any more';

    public function handle(): int
    {
        $deleted = new McpTokens()->prune();
        $this->components->info("{$deleted} MCP rows pruned.");

        return self::SUCCESS;
    }
}
