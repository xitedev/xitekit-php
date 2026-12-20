<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Xite\Xitekit\Laravel\Mcp\McpClients;

/** Disables an MCP OAuth client: its tokens stop working at once. */
final class DisableClientCommand extends Command
{
    protected $signature = 'xitekit:mcp:client:disable {client_id : The client id}';

    protected $description = 'Disable an MCP OAuth client';

    public function handle(): int
    {
        $clientId = $this->argument('client_id');
        if (! new McpClients()->disable($clientId)) {
            $this->components->error('No such enabled client.');

            return self::FAILURE;
        }
        Log::info('MCP client disabled from the console', ['client_id' => $clientId]);
        $this->components->info('Client disabled.');

        return self::SUCCESS;
    }
}
