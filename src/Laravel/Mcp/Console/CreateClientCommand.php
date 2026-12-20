<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Xite\Xitekit\Laravel\Mcp\ClientRefusal;
use Xite\Xitekit\Laravel\Mcp\McpClients;

/** Registers an MCP OAuth client by hand (an agent without client metadata documents); a confidential client's secret is printed once. */
final class CreateClientCommand extends Command
{
    protected $signature = 'xitekit:mcp:client:create
        {name : The client\'s name, shown on the consent page}
        {--redirect-uri=* : An exact redirect URI (repeat for several): https on a public host, or loopback http}
        {--confidential : A confidential client, which authenticates with a secret}';

    protected $description = 'Register an MCP OAuth client by hand';

    public function handle(): int
    {
        $uris = array_values(array_filter($this->option('redirect-uri'), is_string(...)));
        $registered = new McpClients()->register($this->argument('name'), $uris, (bool) $this->option('confidential'));
        if ($registered === ClientRefusal::BadName) {
            $this->components->error('Name the client in 1 to 100 characters.');

            return self::FAILURE;
        }
        if ($registered === ClientRefusal::BadRedirect) {
            $this->components->error('Give 1 to '.McpClients::MAX_REDIRECT_URIS.' redirect URIs: https on a public host name with the default port, or http on a loopback address; no fragment, userinfo or wildcard.');

            return self::FAILURE;
        }
        Log::info('MCP client registered from the console', ['client_id' => $registered->client->clientId]);
        $this->components->info("Client `{$registered->client->clientId}` registered.");
        $this->line("client_id: {$registered->client->clientId}");
        if ($registered->secret !== null) {
            $this->components->warn('The secret is shown once: store it now.');
            $this->line('client_secret: '.(string) $registered->secret->expose());
        }

        return self::SUCCESS;
    }
}
