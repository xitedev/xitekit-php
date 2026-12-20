<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Uri\WhatWg\Url;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\OAuth\DocumentRefusal;
use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\Registry;
use Xite\Xitekit\Laravel\Mcp\ClientRefusal;
use Xite\Xitekit\Laravel\Mcp\FetchRefusal;
use Xite\Xitekit\Laravel\Mcp\McpAppDefaults;
use Xite\Xitekit\Laravel\Mcp\McpClient;
use Xite\Xitekit\Laravel\Mcp\McpClients;
use Xite\Xitekit\Laravel\Mcp\McpInfo;
use Xite\Xitekit\Laravel\Mcp\McpTables;
use Xite\Xitekit\Laravel\Mcp\RegisteredClient;

final class ClientsTestApp extends McpAppDefaults
{
    /** @var list<string> */
    public array $addresses = ['93.184.215.14'];

    public bool $resolveFails = false;

    public function registry(): Registry
    {
        return Registry::of();
    }

    public function info(): McpInfo
    {
        return new McpInfo('Test', '1.0.0');
    }

    public function userType(): string
    {
        return 'admin';
    }

    public function user(string $id): ?Authenticatable
    {
        return null;
    }

    public function maxLevel(Authenticatable $user): McpMaxLevel
    {
        return McpMaxLevel::of(null);
    }

    public function permissions(Authenticatable $user): iterable
    {
        return [];
    }

    public function context(Authenticatable $user, Principal $principal, string $requestId): mixed
    {
        return null;
    }

    public function mcpUrl(): string
    {
        return 'https://app.example.com/mcp';
    }

    public function owns(Authenticatable $user): bool
    {
        return true;
    }

    public function impersonated(Request $request): bool
    {
        return false;
    }

    public function account(Authenticatable $user): string
    {
        return 'someone';
    }

    public function resolve(string $host): array
    {
        return $this->resolveFails ? throw new RuntimeException('no dns') : $this->addresses;
    }
}

const CIMD_URL = 'https://agent.example.com/oauth/client.json';

/** @param array<string, mixed> $overrides */
function cimdDocument(array $overrides = []): string
{
    return json_encode([
        'client_id' => CIMD_URL, 'client_name' => "Agent\u{202E} Desk", 'client_uri' => 'https://agent.example.com',
        'redirect_uris' => ['https://agent.example.com/callback', 'http://127.0.0.1/callback'],
        'token_endpoint_auth_method' => 'none', ...$overrides,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function cimdFetch(ClientsTestApp $app, string $url = CIMD_URL): McpClient|FetchRefusal|DocumentRefusal
{
    $parsed = Url::parse($url);
    assert($parsed !== null);

    return new McpClients()->cimdClient($app, $parsed);
}

beforeEach(function (): void {
    $this->serve = Http::response('', 500);
    $this->sentOptions = null;
    Http::fake([CIMD_URL => function (ClientRequest $request, array $options) {
        $this->sentOptions = $options;

        return $this->serve instanceof Closure ? ($this->serve)() : $this->serve;
    }]);
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000003_create_xitekit_mcp_tables.php')->up();
    $this->travelTo('2026-03-01 10:00:00');
    $this->mcpApp = new ClientsTestApp;
});

it('fetches a client metadata document once and keeps it while fresh', function (): void {
    $this->serve = Http::response(cimdDocument(), 200, ['Cache-Control' => 'max-age=600']);
    $client = cimdFetch($this->mcpApp);
    expect($client)->toBeInstanceOf(McpClient::class)
        ->and($client->kind)->toBe('cimd')
        ->and($client->name)->toBe('Agent Desk')
        ->and($client->redirectUris)->toBe(['https://agent.example.com/callback', 'http://127.0.0.1/callback'])
        ->and($client->isConfidential())->toBeFalse();
    Http::assertSent(static fn (ClientRequest $request): bool => $request->hasHeader('Accept', 'application/json'));
    cimdFetch($this->mcpApp);
    Http::assertSentCount(1);
    // Stale after its cache life: fetched again and updated in place.
    $this->travel(601)->seconds();
    $this->serve = Http::response(cimdDocument(['client_name' => 'Renamed', 'redirect_uris' => ['https://agent.example.com/new']]));
    $again = cimdFetch($this->mcpApp);
    expect($again->id)->toBe($client->id)->and($again->name)->toBe('Renamed')->and($again->redirectUris)->toBe(['https://agent.example.com/new'])
        ->and(DB::table(McpTables::CLIENTS)->count())->toBe(1);
});

it('refuses addresses that are not public unicast before connecting', function (array $addresses): void {
    $this->mcpApp->addresses = $addresses;
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Address);
    Http::assertNothingSent();
})->with([
    'loopback' => [['127.0.0.1']],
    'private' => [['10.0.0.5']],
    'link-local metadata' => [['169.254.169.254']],
    'one bad among good' => [['93.184.215.14', '192.168.1.1']],
    'mapped v6' => [['::ffff:127.0.0.1']],
    'unique local v6' => [['fd00::1']],
    'garbage' => [['not-an-ip']],
]);

it('answers unreachable, status and document refusals', function (): void {
    $this->mcpApp->addresses = [];
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Unreachable);
    $this->mcpApp->resolveFails = true;
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Unreachable);
    $this->mcpApp->resolveFails = false;
    $this->mcpApp->addresses = ['93.184.215.14'];
    $this->serve = Http::response('', 302, ['Location' => 'https://evil.example.com/c.json']);
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Status);
    $this->serve = Http::response(cimdDocument(), 404);
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Status);
    $this->serve = Http::response(cimdDocument(['client_id' => 'https://agent.example.com/other.json']));
    expect(cimdFetch($this->mcpApp))->toBe(DocumentRefusal::IdMismatch);
    $this->serve = Http::response(cimdDocument(['pad' => str_repeat('x', 17000)]));
    expect(cimdFetch($this->mcpApp))->toBe(DocumentRefusal::TooLarge);
    $this->serve = Http::response('[]');
    expect(cimdFetch($this->mcpApp))->toBe(DocumentRefusal::NotObject);
    $this->serve = static fn () => throw new ConnectionException('timed out');
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Unreachable);
    foreach (['https://93.184.215.14/c.json', 'https://agent.example.com/', 'https://agent.example.com/c.json?x=1', 'https://localhost/c.json', 'https://agent.example.com/'.str_repeat('a', 600)] as $url) {
        expect(cimdFetch($this->mcpApp, $url))->toBe(DocumentRefusal::IdMismatch);
    }
    expect(DB::table(McpTables::CLIENTS)->count())->toBe(0);
});

it('keeps a disabled client disabled without fetching it again', function (): void {
    $this->serve = Http::response(cimdDocument());
    cimdFetch($this->mcpApp);
    expect(new McpClients()->disable(CIMD_URL))->toBeTrue()
        ->and(new McpClients()->disable(CIMD_URL))->toBeFalse();
    $this->travel(2)->days();
    expect(cimdFetch($this->mcpApp)->isDisabled())->toBeTrue();
    Http::assertSentCount(1);
});

it('registers clients by hand and checks a confidential secret', function (): void {
    $public = new McpClients()->register('Desk agent', ['http://127.0.0.1:7777/cb'], false);
    expect($public)->toBeInstanceOf(RegisteredClient::class)
        ->and($public->secret)->toBeNull()
        ->and($public->client->clientId)->toStartWith('xkclient_')->not->toContain('xkmcp_');
    $confidential = new McpClients()->register('Server agent', ['https://agent.example.com/cb'], true);
    assert($confidential instanceof RegisteredClient && $confidential->secret !== null);
    $secret = (string) $confidential->secret->expose();
    $clients = new McpClients;
    expect($clients->secretMatches($confidential->client, $secret))->toBeTrue()
        ->and($clients->secretMatches($confidential->client, $secret.'x'))->toBeFalse()
        ->and($clients->secretMatches($public->client, ''))->toBeFalse()
        ->and(DB::table(McpTables::CLIENTS)->where('id', $confidential->client->id)->value('secret_hash'))->not->toBe($secret)
        ->and(fn () => serialize($confidential))->toThrow(LogicException::class)
        ->and($clients->find($confidential->client->clientId)?->id)->toBe($confidential->client->id)
        ->and($clients->find(strtoupper($confidential->client->clientId)))->toBeNull()
        ->and($clients->findByRef($public->client->id)?->name)->toBe('Desk agent');
    expect($clients->register('', ['https://agent.example.com/cb'], false))->toBe(ClientRefusal::BadName)
        ->and($clients->register(str_repeat('n', 101), ['https://agent.example.com/cb'], false))->toBe(ClientRefusal::BadName)
        ->and($clients->register('A', [], false))->toBe(ClientRefusal::BadRedirect)
        ->and($clients->register('A', ['https://10.0.0.1/cb'], false))->toBe(ClientRefusal::BadRedirect)
        ->and($clients->register('A', ['https://agent.example.com/cb#x'], false))->toBe(ClientRefusal::BadRedirect)
        ->and($clients->register('A', array_fill(0, 11, 'https://agent.example.com/cb'), false))->toBe(ClientRefusal::BadRedirect);
});

it('registers and disables clients from the console', function (): void {
    $this->artisan('xitekit:mcp:client:create', ['name' => 'Agent', '--redirect-uri' => ['https://agent.example.com/cb'], '--confidential' => true])
        ->expectsOutputToContain('client_secret: ')->assertSuccessful();
    $clientId = DB::table(McpTables::CLIENTS)->value('client_id');
    $this->artisan('xitekit:mcp:client:create', ['name' => 'Agent', '--redirect-uri' => ['ftp://x']])->assertFailed();
    $this->artisan('xitekit:mcp:client:disable', ['client_id' => $clientId])->assertSuccessful();
    $this->artisan('xitekit:mcp:client:disable', ['client_id' => $clientId])->assertFailed();
});

it('records a use at most once a minute', function (): void {
    $registered = new McpClients()->register('Agent', ['https://agent.example.com/cb'], false);
    assert($registered instanceof RegisteredClient);
    new McpClients()->touch($registered->client->id);
    $first = DB::table(McpTables::CLIENTS)->value('last_used_at');
    $this->travel(30)->seconds();
    new McpClients()->touch($registered->client->id);
    expect(DB::table(McpTables::CLIENTS)->value('last_used_at'))->toBe($first);
    $this->travel(31)->seconds();
    new McpClients()->touch($registered->client->id);
    expect(DB::table(McpTables::CLIENTS)->value('last_used_at'))->toBeGreaterThan($first);
});

it('fetches with the pinned transport and no decoding', function (): void {
    $this->mcpApp->addresses = ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'];
    $this->serve = Http::response(cimdDocument());
    expect(cimdFetch($this->mcpApp))->toBeInstanceOf(McpClient::class);
    $options = $this->sentOptions;
    expect($options['allow_redirects'])->toBeFalse()
        ->and($options['verify'])->toBeTrue()
        ->and($options['timeout'])->toBe(3)
        ->and($options['protocols'])->toBe(['https'])
        ->and($options['proxy']['no'])->toBe(['*'])
        ->and($options['decode_content'])->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['agent.example.com:443:93.184.215.14,[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'])
        ->and($options['curl'][CURLOPT_FORBID_REUSE])->toBeTrue()
        ->and(($options['progress'])(0, 16384))->toBeFalse()
        ->and(($options['progress'])(0, 16385))->toBeTrue()
        ->and(($options['progress'])(16385, 0))->toBeTrue();
    Http::assertSent(static fn (ClientRequest $request): bool => $request->hasHeader('Accept-Encoding', 'identity'));
});

it('refuses an encoded body and keeps a stored client when a refetch fails', function (): void {
    $this->serve = Http::response(gzencode(cimdDocument()), 200, ['Content-Encoding' => 'gzip']);
    expect(cimdFetch($this->mcpApp))->toBe(DocumentRefusal::TooLarge);
    $this->serve = Http::response(cimdDocument());
    $stored = cimdFetch($this->mcpApp);
    $this->travel(2)->days();
    $this->serve = Http::response('', 503);
    expect(cimdFetch($this->mcpApp))->toBe(FetchRefusal::Status)
        ->and(new McpClients()->find(CIMD_URL)?->name)->toBe($stored->name);
});

it('never lets a metadata fetch touch a pre-registered client', function (): void {
    $registered = new McpClients()->register('Agent', ['https://agent.example.com/cb'], false);
    assert($registered instanceof RegisteredClient);
    $this->serve = Http::response(cimdDocument());
    cimdFetch($this->mcpApp);
    $again = new McpClients()->find($registered->client->clientId);
    expect($again?->kind)->toBe('preregistered')->and($again?->name)->toBe('Agent')
        ->and(DB::table(McpTables::CLIENTS)->count())->toBe(2);
});
