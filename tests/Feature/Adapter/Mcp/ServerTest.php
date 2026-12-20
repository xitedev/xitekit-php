<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpLimits;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\Args;
use Xite\Xitekit\Core\Mcp\Mode;
use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\Registry;
use Xite\Xitekit\Core\Mcp\TokenKind;
use Xite\Xitekit\Core\Mcp\TokenSecret;
use Xite\Xitekit\Core\Mcp\Tool;
use Xite\Xitekit\Laravel\Mcp\Budget;
use Xite\Xitekit\Laravel\Mcp\CallAudit;
use Xite\Xitekit\Laravel\Mcp\IssuedToken;
use Xite\Xitekit\Laravel\Mcp\McpAppDefaults;
use Xite\Xitekit\Laravel\Mcp\McpInfo;
use Xite\Xitekit\Laravel\Mcp\McpServer;
use Xite\Xitekit\Laravel\Mcp\McpTables;
use Xite\Xitekit\Laravel\Mcp\McpTokens;
use Xite\Xitekit\Laravel\Mcp\Owner;
use Xite\Xitekit\Tests\Support\AdapterApp;

final class ServerTestApp extends McpAppDefaults
{
    /** @var array<string, array{cap: ?McpLevel, permissions: list<string>}> */
    public array $accounts = [];

    /** @var list<CallAudit> */
    public array $audits = [];

    public Budget $budget;

    public string $type = 'admin';

    public string $url = 'https://app.example.com/mcp';

    public bool $boom = false;

    public bool $auditFails = false;

    /** @var list<string> */
    public array $records = [];

    public function __construct()
    {
        $this->budget = new Budget;
    }

    public function registry(): Registry
    {
        return Registry::of(
            Tool::whoami('whoami', 'Who you are.', static fn (ServerTestApp $app): array => ['type' => $app->type]),
            Tool::read('items_list', 'items.view', 'Lists items.', Args::make()->string('q', 'Search.'), static fn (ServerTestApp $app): array => $app->boom ? throw new RuntimeException('boom') : ['items' => $app->records]),
            Tool::write('items_add', 'items.manage', 'Adds an item.', Args::make()->string('name', required: true)->string('note', 'A note.'), static function (ServerTestApp $app, array $args, Mode $mode): array {
                if ($mode === Mode::Apply) {
                    $app->records[] = $args['name'];
                }

                return ['added' => $args['name'], 'applied' => $mode === Mode::Apply];
            }),
            Tool::destructive('items_clear', 'items.manage', 'Clears items.', Args::none(), static fn (ServerTestApp $app): array => ['cleared' => true]),
        );
    }

    public function info(): McpInfo
    {
        return new McpInfo('Test', '1.0.0', 'Start with whoami.');
    }

    public function userType(): string
    {
        return $this->type;
    }

    public function user(string $id): ?Authenticatable
    {
        return isset($this->accounts[$id]) ? new GenericUser(['id' => (int) $id]) : null;
    }

    public function maxLevel(Authenticatable $user): McpMaxLevel
    {
        return McpMaxLevel::of($this->accounts[(string) $user->getAuthIdentifier()]['cap'] ?? null);
    }

    public function permissions(Authenticatable $user): iterable
    {
        return $this->accounts[(string) $user->getAuthIdentifier()]['permissions'] ?? [];
    }

    public function context(Authenticatable $user, Principal $principal, string $requestId): mixed
    {
        return $this;
    }

    public function mcpUrl(): string
    {
        return $this->url;
    }

    public function budget(): Budget
    {
        return $this->budget;
    }

    public function audit(Authenticatable $user, CallAudit $entry): void
    {
        if ($this->auditFails) {
            throw new RuntimeException('audit store down');
        }
        $this->audits[] = $entry;
    }
}

/** @param list<string> $permissions */
function serverAccount(object $test, int $id, ?McpLevel $cap = McpLevel::Full, array $permissions = ['items.view', 'items.manage']): void
{
    $test->app_->accounts[(string) $id] = ['cap' => $cap, 'permissions' => $permissions];
}

function serverToken(int $id, McpLevel $level, string $type = 'admin'): string
{
    $owner = Owner::fromParts($type, (string) $id);
    assert($owner instanceof Owner);
    $issued = new McpTokens()->create($owner, 'Agent', $level, null, McpMaxLevel::of(McpLevel::Full), McpLimits::defaults());
    assert($issued instanceof IssuedToken);

    return $issued->secret->expose();
}

/** @param array<string, string> $headers */
function serverRpc(object $test, ?string $token, string $method, ?array $params = null, array $headers = [], bool $notification = false): TestResponse
{
    $message = ['jsonrpc' => '2.0', 'method' => $method];
    if (! $notification) {
        $message['id'] = 1;
    }
    if ($params !== null) {
        $message['params'] = $params;
    }
    $server = ['HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'];
    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = "Bearer {$token}";
    }
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return $test->call('POST', '/mcp', [], [], [], $server, json_encode($message, JSON_THROW_ON_ERROR));
}

/** An access (or refresh) token of an OAuth grant of admin `$id`; returns the secret. */
function serverAccess(int $id, array $grant = [], array $token = [], TokenKind $kind = TokenKind::Access): string
{
    $now = McpTokens::clock();
    $owner = Owner::fromParts('admin', (string) $id);
    assert($owner instanceof Owner);
    $clientId = DB::table(McpTables::CLIENTS)->insertGetId([
        'client_key' => hash('sha256', 'c'.random_int(1, PHP_INT_MAX)), 'client_id' => 'https://agent.example.com/c.json', 'kind' => 'cimd',
        'name' => 'Agent', 'redirect_uris' => '[]', 'auth_method' => 'none', 'created_at' => $now,
    ]);
    $grantId = DB::table(McpTables::GRANTS)->insertGetId([
        'owner_key' => $owner->key(), 'user_type' => 'admin', 'user_id' => (string) $id, 'client_ref' => $clientId, 'level' => 'read',
        'resource' => 'https://app.example.com/mcp', 'created_at' => $now, 'activated_at' => $now, 'expires_at' => $now + 86400, ...$grant,
    ]);
    $secret = TokenSecret::generate($kind);
    DB::table(McpTables::TOKENS)->insert([
        'kind' => $kind->value, 'token_hash' => $secret->hash(), 'prefix' => $secret->shownPrefix(), 'owner_key' => $owner->key(),
        'user_type' => 'admin', 'user_id' => (string) $id, 'grant_id' => $grantId, 'resource' => 'https://app.example.com/mcp',
        'level' => 'read', 'created_at' => $now, 'expires_at' => $now + 3600, ...$token,
    ]);

    return $secret->expose();
}

/** @return list<string> */
function serverTools(object $test, string $token): array
{
    return array_column(serverRpc($test, $token, 'tools/list')->assertOk()->json('result.tools'), 'name');
}

function serverCall(object $test, string $token, string $tool, array $args = []): TestResponse
{
    return serverRpc($test, $token, 'tools/call', ['name' => $tool, 'arguments' => (object) $args]);
}

beforeEach(function (): void {
    AdapterApp::install();
    config(['xitekit.mcp.path' => '/mcp']);
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000003_create_xitekit_mcp_tables.php')->up();
    $this->app_ = new ServerTestApp;
    $this->app->instance(McpServer::class, new McpServer($this->app_));
    McpServer::routes();
    Route::get('/api/me', static fn (): array => ['ok' => true]);
});

it('answers 401 with a challenge without a live token', function (): void {
    $metadata = 'resource_metadata="https://app.example.com/.well-known/oauth-protected-resource/mcp"';
    expect(serverRpc($this, null, 'tools/list')->headers->get('Cache-Control'))->toContain('no-store');
    serverRpc($this, null, 'tools/list')->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer scope="mcp:read", '.$metadata)
        ->assertExactJson(['error' => 'unauthorized', 'message' => 'A valid MCP bearer token is required.']);
    serverRpc($this, 'xkmcp_pat_'.str_repeat('a', 43), 'tools/list')->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token", scope="mcp:read", '.$metadata);
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Read);
    serverRpc($this, $token, 'ping')->assertOk()->assertExactJson(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]);
    // A token in the query is refused even beside a valid header.
    $this->call('POST', '/mcp?access_token=x', [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}')
        ->assertUnauthorized();
    // A blocked or deleted actor, and a token of another user model, are refused.
    unset($this->app_->accounts['1']);
    serverRpc($this, $token, 'ping')->assertUnauthorized();
    serverAccount($this, 1);
    $this->app_->type = 'customer';
    serverRpc($this, $token, 'ping')->assertUnauthorized();
});

it('lists tools by permission, token level and cap, and steps up above the level', function (): void {
    serverAccount($this, 1, McpLevel::Write, ['items.view', 'items.manage']);
    $read = serverToken(1, McpLevel::Read);
    $full = serverToken(1, McpLevel::Full);
    expect(serverTools($this, $read))->toBe(['items_list', 'whoami'])
        ->and(serverTools($this, $full))->toBe(['items_add', 'items_list', 'whoami']);
    $stepUp = serverCall($this, $read, 'items_add', ['name' => 'a', 'idempotency_key' => 'key-aaaaaaaaaaaaaaaa'])->assertForbidden()
        ->assertExactJson(['error' => 'insufficient_scope', 'message' => 'This tool needs the mcp:write scope.', 'scope' => 'mcp:write']);
    expect($stepUp->headers->get('WWW-Authenticate'))->toStartWith('Bearer error="insufficient_scope", scope="mcp:write"')
        ->and($this->app_->audits[0]->outcome)->toBe('denied')
        ->and($this->app_->audits[0]->tool)->toBe('items_add');
    // Above the cap a tool narrows away: unknown, never a step up.
    serverCall($this, $full, 'items_clear', ['confirm' => true, 'reason' => 'a long enough reason'])->assertOk()
        ->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.error.code', 'forbidden');
    serverAccount($this, 1, McpLevel::Full, ['items.view']);
    expect(serverTools($this, $full))->toBe(['items_list', 'whoami']);
    serverCall($this, $full, 'items_add', ['name' => 'a', 'idempotency_key' => 'key-aaaaaaaaaaaaaaaa'])->assertOk()->assertJsonPath('result.isError', true);
    expect(end($this->app_->audits)->tool)->toBe('unknown');
});

it('serves the JSON-RPC methods and refuses malformed requests', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Read);
    serverRpc($this, $token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'a', 'version' => '1']])->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-06-18')->assertJsonPath('result.serverInfo.name', 'Test')
        ->assertJsonPath('result.instructions', 'Start with whoami.');
    serverRpc($this, $token, 'initialize', ['protocolVersion' => '2099-01-01'], ['MCP-Protocol-Version' => '2099-01-01'])->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-11-25');
    serverRpc($this, $token, 'initialize', ['protocolVersion' => '2025-03-26'])->assertStatus(400);
    serverRpc($this, $token, 'notifications/initialized', notification: true)->assertStatus(202)->assertContent('');
    serverRpc($this, $token, 'resources/list')->assertNotFound()->assertJsonPath('error.code', -32601);
    serverRpc($this, $token, 'ping', headers: ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(400);
    serverCall($this, $token, 'whoami')->assertOk()->assertJsonPath('result.structuredContent', ['type' => 'admin'])
        ->assertJsonPath('result.content.0.text', '{"type":"admin"}');
    serverRpc($this, $token, 'tools/call', ['arguments' => []])->assertOk()->assertJsonPath('error.code', -32602);
    $headers = ['HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'];
    $this->call('POST', '/mcp', [], [], [], $headers, '{not json')->assertStatus(400)->assertJsonPath('error.code', -32700);
    $this->call('POST', '/mcp', [], [], [], $headers, '[{"jsonrpc":"2.0","id":1,"method":"ping"}]')->assertStatus(400);
    $this->call('POST', '/mcp', [], [], [], $headers, '{"jsonrpc":"2.0","id":1,"result":{}}')->assertStatus(400);
    $this->call('POST', '/mcp', [], [], [], $headers, '{"jsonrpc":"2.0","id":null,"method":"ping"}')->assertStatus(400);
    $this->call('POST', '/mcp', [], [], [], ['HTTP_ACCEPT' => 'application/json'] + $headers, '{"jsonrpc":"2.0","id":1,"method":"ping"}')->assertStatus(406);
    $this->call('POST', '/mcp', [], [], [], ['HTTP_ACCEPT' => 'application/json, text/event-stream;q=0'] + $headers, '{"jsonrpc":"2.0","id":1,"method":"ping"}')->assertStatus(406);
    $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'text/plain'] + $headers, '{"jsonrpc":"2.0","id":1,"method":"ping"}')->assertStatus(415);
    $this->get('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
    $this->delete('/mcp')->assertStatus(405);
});

it('refuses browser origins that are not allowed', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Read);
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'https://evil.example.com'])->assertForbidden();
    $this->app->instance(McpServer::class, new McpServer($this->app_)->allowedOrigins('https://console.example.com'));
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'https://console.example.com'])->assertOk();
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'https://console.example.com:8443'])->assertForbidden();
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'null'])->assertForbidden();
});

it('replays a write by its key and audits every call with redacted arguments', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Write);
    $args = ['name' => 'first', 'note' => 'password=hunter-two xkmcp_pat_leaked', 'idempotency_key' => 'key-aaaaaaaaaaaaaaaa'];
    serverCall($this, $token, 'items_add', $args)->assertOk()->assertJsonPath('result.structuredContent.applied', true);
    serverCall($this, $token, 'items_add', $args)->assertOk()->assertJsonPath('result.structuredContent.added', 'first');
    expect($this->app_->records)->toBe(['first'])
        ->and(array_map(static fn (CallAudit $entry): bool => $entry->replayed, $this->app_->audits))->toBe([false, true])
        ->and(json_encode($this->app_->audits[0]->args))->not->toContain('hunter')->not->toContain('xkmcp_pat_leaked')
        ->and($this->app_->audits[0]->outcome)->toBe('ok')
        ->and($this->app_->audits[0]->principal->kind->value)->toBe('pat');
    serverCall($this, $token, 'items_add', ['name' => 'dry', 'dry_run' => true])->assertOk()->assertJsonPath('result.structuredContent.applied', false);
    expect(end($this->app_->audits)->dryRun)->toBeTrue();
    serverCall($this, $token, 'items_add', ['note' => 'x'])->assertOk()->assertJsonPath('result.isError', true);
    expect(end($this->app_->audits)->outcome)->toBe('invalid');
});

it('keeps the guard arguments of oversized calls in the audit', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Write);
    serverCall($this, $token, 'items_add', ['name' => str_repeat('n', 20000), 'dry_run' => true]);
    $args = end($this->app_->audits)->args;
    expect($args->dry_run)->toBeTrue()
        ->and($args->name->bytes)->toBeGreaterThan(1024)
        ->and(strlen(json_encode($args)))->toBeLessThan(McpServer::AUDIT_ARGS_BYTES);
});

it('refuses calls over the budget and audits a flood once a minute', function (): void {
    serverAccount($this, 1);
    $this->app_->budget = new Budget(reads: 2);
    $token = serverToken(1, McpLevel::Read);
    serverCall($this, $token, 'items_list')->assertOk();
    serverCall($this, $token, 'items_list')->assertOk();
    foreach (range(1, 3) as $ignored) {
        serverCall($this, $token, 'items_list')->assertOk()->assertJsonPath('result.structuredContent.error.code', 'rate_limited');
    }
    $throttled = array_values(array_filter($this->app_->audits, static fn (CallAudit $entry): bool => $entry->throttled));
    expect($this->app_->audits)->toHaveCount(3)->and($throttled)->toHaveCount(1);
    // The actor has twice the principal's budget across all their tokens.
    $second = serverToken(1, McpLevel::Read);
    serverCall($this, $second, 'items_list')->assertOk()->assertJsonPath('result.structuredContent.items', []);
    serverCall($this, $second, 'items_list')->assertOk()->assertJsonPath('result.structuredContent.items', []);
    serverCall($this, $second, 'items_list')->assertOk()->assertJsonPath('result.structuredContent.error.code', 'rate_limited');
});

it('refuses requests over the request and body budgets', function (): void {
    serverAccount($this, 1);
    $this->app_->budget = new Budget(requests: 2, maxBody: 300);
    $token = serverToken(1, McpLevel::Read);
    serverCall($this, $token, 'items_list', ['q' => str_repeat('q', 400)])->assertStatus(413);
    serverRpc($this, $token, 'ping')->assertOk();
    serverRpc($this, $token, 'ping')->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error', 'rate_limited');
});

it('ends every token for good at a cap of none', function (): void {
    serverAccount($this, 1, null);
    $token = serverToken(1, McpLevel::Read);
    serverRpc($this, $token, 'ping')->assertUnauthorized();
    serverAccount($this, 1);
    serverRpc($this, $token, 'ping')->assertUnauthorized();
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe(0);
});

it('throttles refused tokens from one address, never a valid one', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Read);
    foreach (range(1, McpServer::FAILED_AUTH_PER_MINUTE) as $ignored) {
        serverRpc($this, 'xkmcp_pat_wrong', 'ping')->assertUnauthorized();
    }
    serverRpc($this, 'xkmcp_pat_wrong', 'ping')->assertStatus(429)->assertHeader('Retry-After');
    serverRpc($this, $token, 'ping')->assertOk();
});

it('lets no other route take an MCP token', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Read);
    $this->get('/api/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    $this->get('/api/me', ['Authorization' => 'bearer  xkmcp_at_anything'])->assertUnauthorized();
    $this->get('/api/me?token=xkmcp_pat_x')->assertUnauthorized();
    $this->get('/api/me?token=%78kmcp_pat_x')->assertUnauthorized();
    $this->get('/api/me', ['Authorization' => 'Bearer other-token'])->assertOk();
    // Any scheme, case or place a token guard reads.
    $this->get('/api/me', ['Authorization' => 'Token XKMCP_pat_x'])->assertUnauthorized();
    $this->get('/api/me', ['Authorization' => 'Basic '.base64_encode('user:xkmcp_pat_x')])->assertUnauthorized();
    $this->get('/api/me', ['Authorization' => 'Basic '.base64_encode('xkmcp_pat_x:')])->assertUnauthorized();
    $this->call('GET', '/api/me', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer other-token, Bearer xkmcp_pat_x'])->assertUnauthorized();
    $this->post('/api/me', ['api_token' => 'xkmcp_pat_x'])->assertUnauthorized();
    $this->postJson('/api/me', ['access_token' => 'xkmcp_pat_x'])->assertUnauthorized();
    $this->get('/api/me?q=%2578kmcp')->assertOk();
    Route::post('/api/echo', static fn (): array => ['ok' => true]);
    $this->post('/api/echo', ['token' => ['xkmcp_pat_x']])->assertOk();
    $this->postJson('/api/echo', ['token' => ['nested' => 'x']])->assertOk();
    // Off: with no MCP path every route refuses them, the endpoint's path too.
    config(['xitekit.mcp.path' => null]);
    expect(McpServer::isEndpoint('/mcp'))->toBeFalse();
    $this->post('/mcp', [], ['Authorization' => "Bearer {$token}"])->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
});

it('takes a live access token of the MCP URL only', function (): void {
    serverAccount($this, 1);
    serverRpc($this, serverAccess(1), 'ping')->assertOk();
    serverRpc($this, serverAccess(1, token: ['resource' => 'https://other.example.com/mcp']), 'ping')->assertUnauthorized();
    serverRpc($this, serverAccess(1, token: ['resource' => 'https://APP.example.com/mcp']), 'ping')->assertUnauthorized();
    serverRpc($this, serverAccess(1, token: ['expires_at' => McpTokens::clock()]), 'ping')->assertUnauthorized();
    serverRpc($this, serverAccess(1, token: ['revoked_at' => McpTokens::clock()]), 'ping')->assertUnauthorized();
    serverRpc($this, serverAccess(1, grant: ['revoked_at' => McpTokens::clock()]), 'ping')->assertUnauthorized();
    serverRpc($this, serverAccess(1, grant: ['activated_at' => null]), 'ping')->assertUnauthorized();
    serverRpc($this, serverAccess(1, kind: TokenKind::Refresh), 'ping')->assertUnauthorized();
});

it('never runs a tools/call sent as a notification', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Write);
    serverRpc($this, $token, 'tools/call', ['name' => 'items_add', 'arguments' => ['name' => 'a', 'idempotency_key' => 'key-aaaaaaaaaaaaaaaa']], notification: true)
        ->assertStatus(202);
    expect($this->app_->records)->toBe([])->and($this->app_->audits)->toBe([]);
});

it('frees the call slot after a tool throws and reports the cause', function (): void {
    Exceptions::fake();
    serverAccount($this, 1);
    $this->app_->budget = new Budget(concurrency: 1);
    $this->app_->boom = true;
    $token = serverToken(1, McpLevel::Read);
    foreach (range(1, 2) as $ignored) {
        serverCall($this, $token, 'items_list')->assertOk()->assertJsonPath('result.structuredContent.error.code', 'internal')
            ->assertJsonMissingPath('result.structuredContent.error.message_detail');
    }
    Exceptions::assertReported(static fn (RuntimeException $error): bool => $error->getMessage() === 'boom');
    $this->app_->boom = false;
    serverCall($this, $token, 'items_list')->assertOk()->assertJsonPath('result.structuredContent.items', []);
});

it('answers internal when the audit hook fails', function (): void {
    serverAccount($this, 1);
    $this->app_->auditFails = true;
    serverCall($this, serverToken(1, McpLevel::Read), 'items_list')->assertOk()
        ->assertJsonPath('result.structuredContent.error.code', 'internal')->assertDontSee('audit store down');
});

it('charges step-up refusals to the read budget', function (): void {
    serverAccount($this, 1);
    $this->app_->budget = new Budget(reads: 1);
    $token = serverToken(1, McpLevel::Read);
    $add = ['name' => 'a', 'idempotency_key' => 'key-aaaaaaaaaaaaaaaa'];
    serverCall($this, $token, 'items_add', $add)->assertForbidden();
    serverCall($this, $token, 'items_add', $add)->assertStatus(429)->assertHeader('Retry-After');
});

it('matches allowed origins by scheme, host and port', function (): void {
    serverAccount($this, 1);
    $token = serverToken(1, McpLevel::Read);
    $this->app->instance(McpServer::class, new McpServer($this->app_)->allowedOrigins('HTTPS://Console.Example.com:443/'));
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'https://console.example.com'])->assertOk();
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'http://console.example.com'])->assertForbidden();
    serverRpc($this, $token, 'ping', headers: ['Origin' => 'https://console.example.com.evil.com'])->assertForbidden();
    expect(fn () => new McpServer($this->app_)->allowedOrigins('https://console.example.com/path'))->toThrow(InvalidArgumentException::class);
});

it('refuses a misconfigured MCP URL at construction', function (): void {
    foreach (['http://app.example.com/mcp', 'https://app.example.com/mcp?x=1', 'https://u:p@app.example.com/mcp', 'nope'] as $url) {
        $this->app_->url = $url;
        expect(fn () => new McpServer($this->app_))->toThrow(InvalidArgumentException::class);
    }
    $this->app_->url = 'http://127.0.0.1:8000/mcp';
    expect(new McpServer($this->app_)->allowHttp())->toBeTrue();
    $this->app_->url = 'http://127.0.0.1:8000/mcp/../x';
    expect(fn () => new McpServer($this->app_))->toThrow(InvalidArgumentException::class);
    // The configured path must be the URL's.
    $this->app_->url = 'https://app.example.com/agents/mcp';
    expect(fn () => new McpServer($this->app_))->toThrow(InvalidArgumentException::class, 'xitekit.mcp.path');
    $this->app_->url = 'https://app.example.com/'.str_repeat('m', 260);
    expect(fn () => new McpServer($this->app_))->toThrow(InvalidArgumentException::class);
});

it('refuses a cache store that forgets outside tests', function (): void {
    $this->app['env'] = 'production';
    config(['cache.default' => 'array']);
    expect(fn () => new McpServer($this->app_))->toThrow(InvalidArgumentException::class, 'cache store');
    config(['cache.default' => 'file', 'cache.limiter' => 'array']);
    expect(fn () => new McpServer($this->app_))->toThrow(InvalidArgumentException::class, 'rate limiter');
    config(['cache.limiter' => null]);
    expect(new McpServer($this->app_))->toBeInstanceOf(McpServer::class);
    foreach (['/mcp?x=1', '/mcp/{id}', ['mcp']] as $path) {
        config(['xitekit.mcp.path' => $path]);
        expect(fn () => McpServer::endpoint())->toThrow(InvalidArgumentException::class);
    }
});
