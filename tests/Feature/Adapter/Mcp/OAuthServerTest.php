<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Mcp\OAuth\Pkce;
use Xite\Xitekit\Laravel\Mcp\Approval;
use Xite\Xitekit\Laravel\Mcp\GrantRefusal;
use Xite\Xitekit\Laravel\Mcp\IssuedCode;
use Xite\Xitekit\Laravel\Mcp\McpClient;
use Xite\Xitekit\Laravel\Mcp\McpClients;
use Xite\Xitekit\Laravel\Mcp\McpEventKind;
use Xite\Xitekit\Laravel\Mcp\McpGrants;
use Xite\Xitekit\Laravel\Mcp\McpOAuth;
use Xite\Xitekit\Laravel\Mcp\McpServer;
use Xite\Xitekit\Laravel\Mcp\McpTables;
use Xite\Xitekit\Laravel\Mcp\McpTokens;
use Xite\Xitekit\Laravel\Mcp\Owner;
use Xite\Xitekit\Laravel\Mcp\RegisteredClient;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\McpTestApp;

const AS_VERIFIER = 'verifier-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const AS_REDIRECT = 'https://agent.example.com/cb';

function asClient(bool $confidential = false): RegisteredClient
{
    $registered = new McpClients()->register('Agent', [AS_REDIRECT], $confidential);
    assert($registered instanceof RegisteredClient);

    return $registered;
}

function asCode(McpClient $client, int $user = 1, McpLevel $level = McpLevel::Write): IssuedCode
{
    $owner = Owner::fromParts('admin', (string) $user);
    assert($owner instanceof Owner);
    $issued = new McpGrants()->approve(new Approval($owner, $client, $level, 'https://app.example.com/mcp', AS_REDIRECT, Pkce::challengeOf(AS_VERIFIER), McpGrants::defaultCeilingDays()));
    assert($issued instanceof IssuedCode);

    return $issued;
}

/** @param array<string, string> $params */
function asPost(object $test, string $path, array $params, ?string $basic = null): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '203.0.113.7'];
    if ($basic !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Basic '.base64_encode($basic);
    }

    return $test->call('POST', $path, [], [], [], $server, http_build_query($params));
}

function asExchange(object $test, RegisteredClient $client, string $code, array $extra = []): TestResponse
{
    return asPost($test, '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => AS_REDIRECT,
        'code_verifier' => AS_VERIFIER, 'client_id' => $client->client->clientId, ...$extra]);
}

function asRefresh(object $test, RegisteredClient $client, string $refresh, array $extra = []): TestResponse
{
    return asPost($test, '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client->client->clientId, ...$extra]);
}

function asPing(object $test, string $token): TestResponse
{
    return $test->call('POST', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
}

beforeEach(function (): void {
    AdapterApp::install();
    config(['xitekit.mcp.path' => '/mcp']);
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000003_create_xitekit_mcp_tables.php')->up();
    $this->travelTo('2026-03-01 10:00:00');
    $this->mcp = new McpTestApp;
    $this->mcp->accounts['1'] = ['cap' => McpLevel::Full, 'permissions' => []];
    $this->app->instance(McpServer::class, new McpServer($this->mcp));
    McpServer::routes();
    McpServer::oauthRoutes();
    Route::post('/elsewhere', static fn (): array => ['ok' => true]);
});

it('serves the discovery documents', function (): void {
    $this->get('/.well-known/oauth-authorization-server')->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('token_endpoint', 'https://app.example.com/oauth/token')
        ->assertJsonPath('client_id_metadata_document_supported', true)
        ->assertJsonMissingPath('registration_endpoint');
    $this->get('/.well-known/oauth-protected-resource/mcp')->assertOk()
        ->assertJsonPath('resource', 'https://app.example.com/mcp')
        ->assertJsonPath('authorization_servers', ['https://app.example.com']);
});

it('exchanges a code once for a pair that reaches the MCP endpoint', function (): void {
    $client = asClient();
    $issued = asCode($client->client);
    $answer = asExchange($this, $client, (string) $issued->code->expose())->assertOk()
        ->assertJsonPath('token_type', 'Bearer')->assertJsonPath('scope', 'mcp:write')->assertJsonPath('expires_in', 3600);
    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('Pragma'))->toBe('no-cache')
        ->and($answer->json('access_token'))->toStartWith('xkmcp_at_')
        ->and($answer->json('refresh_token'))->toStartWith('xkmcp_rt_')
        ->and($this->mcp->events[0]->kind)->toBe(McpEventKind::Connected)
        ->and($this->mcp->oauthAudits[0]->action)->toBe('mcp.oauth.connected');
    asPing($this, $answer->json('access_token'))->assertOk();
    // The refresh token is never a bearer token.
    asPing($this, $answer->json('refresh_token'))->assertUnauthorized();
    // A replay ends the whole grant and tells the actor.
    asExchange($this, $client, (string) $issued->code->expose())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    asPing($this, $answer->json('access_token'))->assertUnauthorized();
    expect(end($this->mcp->events)->reason)->toBe('code_replay')
        ->and(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('code_replay');
});

it('spends a code tried with a wrong verifier or redirect', function (array $extra): void {
    $client = asClient();
    $issued = asCode($client->client);
    asExchange($this, $client, (string) $issued->code->expose(), $extra)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    asExchange($this, $client, (string) $issued->code->expose())->assertStatus(400);
    expect(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('code_replay');
})->with([
    'verifier' => [['code_verifier' => 'verifier-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb']],
    'redirect' => [['redirect_uri' => 'https://agent.example.com/other']],
]);

it('refuses another client\'s code without spending it, and an expired code', function (): void {
    $client = asClient();
    $other = asClient();
    $issued = asCode($client->client);
    asExchange($this, $other, (string) $issued->code->expose())->assertStatus(400);
    asExchange($this, $client, (string) $issued->code->expose())->assertOk();
    $late = asCode($client->client);
    $this->travel(61)->seconds();
    asExchange($this, $client, (string) $late->code->expose())->assertStatus(400);
    asExchange($this, $client, (string) $issued->code->expose(), ['resource' => 'https://other.example.com/mcp'])->assertStatus(400)->assertJsonPath('error', 'invalid_target');
});

it('ends every grant at a cap of none on exchange', function (): void {
    $client = asClient();
    $issued = asCode($client->client);
    $this->mcp->accounts['1']['cap'] = null;
    asExchange($this, $client, (string) $issued->code->expose())->assertStatus(400);
    expect(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('all');
});

it('rotates refresh tokens with a leeway for the client\'s own retry', function (): void {
    $client = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client)->code->expose())->json();
    $first = asRefresh($this, $client, $pair['refresh_token'])->assertOk()->json();
    expect($first['refresh_token'])->not->toBe($pair['refresh_token']);
    // Within 30 seconds the same token gets the same pair.
    $this->travel(20)->seconds();
    expect(asRefresh($this, $client, $pair['refresh_token'])->assertOk()->json('refresh_token'))->toBe($first['refresh_token']);
    // Narrowing is allowed, widening is not.
    asRefresh($this, $client, $first['refresh_token'], ['scope' => 'mcp:full'])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
    $narrow = asRefresh($this, $client, $first['refresh_token'], ['scope' => 'mcp:read'])->assertOk()->assertJsonPath('scope', 'mcp:read')->json();
    asPing($this, $narrow['access_token'])->assertOk();
    // A spent token after the leeway is theft: the grant ends and the actor is told.
    $this->travel(31)->seconds();
    asRefresh($this, $client, $first['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    asPing($this, $narrow['access_token'])->assertUnauthorized();
    expect(end($this->mcp->events)->reason)->toBe('refresh_reuse')
        ->and(end($this->mcp->oauthAudits)->reason)->toBe('refresh_reuse');
});

it('ends a grant whose refresh token another client presents', function (): void {
    $client = asClient();
    $thief = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client)->code->expose())->json();
    asRefresh($this, $thief, $pair['refresh_token'])->assertStatus(400);
    asPing($this, $pair['access_token'])->assertUnauthorized();
    expect(end($this->mcp->events)->reason)->toBe('refresh_foreign_client');
});

it('authenticates confidential clients and refuses unknown or disabled ones alike', function (): void {
    $client = asClient(true);
    $id = $client->client->clientId;
    $secret = (string) $client->secret?->expose();
    $code = fn (): string => (string) asCode($client->client)->code->expose();
    $params = fn (string $code): array => ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => AS_REDIRECT, 'code_verifier' => AS_VERIFIER];
    asPost($this, '/oauth/token', $params($code()), "{$id}:{$secret}")->assertOk();
    asPost($this, '/oauth/token', [...$params($code()), 'client_id' => $id, 'client_secret' => $secret])->assertOk();
    asPost($this, '/oauth/token', $params($code()), "{$id}:wrong")->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Basic realm="oauth"')->assertJsonPath('error_description', 'client authentication failed');
    asPost($this, '/oauth/token', [...$params($code()), 'client_id' => $id])->assertUnauthorized();
    asPost($this, '/oauth/token', [...$params($code()), 'client_id' => 'xkclient_unknown'])->assertUnauthorized()->assertJsonPath('error_description', 'client authentication failed');
    new McpClients()->disable($id);
    asPost($this, '/oauth/token', $params($code()), "{$id}:{$secret}")->assertUnauthorized()->assertJsonPath('error_description', 'client authentication failed');
    // A public client may not send a secret.
    $public = asClient();
    asExchange($this, $public, (string) asCode($public->client)->code->expose(), ['client_secret' => 'x'])->assertUnauthorized();
});

it('revokes the grant of the calling client only', function (): void {
    $client = asClient();
    $other = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client)->code->expose())->json();
    asPost($this, '/oauth/revoke', ['token' => $pair['access_token'], 'client_id' => $other->client->clientId])->assertOk()->assertContent('');
    asPing($this, $pair['access_token'])->assertOk();
    asPost($this, '/oauth/revoke', ['token' => 'not-ours', 'client_id' => $client->client->clientId])->assertOk();
    asPost($this, '/oauth/revoke', ['token' => 'xkmcp_pat_'.str_repeat('a', 43), 'client_id' => $client->client->clientId])->assertStatus(400)->assertJsonPath('error', 'unsupported_token_type');
    asPost($this, '/oauth/revoke', ['token' => $pair['refresh_token'], 'client_id' => $client->client->clientId])->assertOk();
    asPing($this, $pair['access_token'])->assertUnauthorized();
    expect(end($this->mcp->oauthAudits)->reason)->toBe('client_revoked')
        ->and(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('client');
});

it('refuses malformed back-channel requests and throttles refused addresses', function (): void {
    $client = asClient();
    $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    asPost($this, '/oauth/token', ['grant_type' => 'password', 'client_id' => $client->client->clientId])->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');
    $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '203.0.113.7'], 'grant_type=refresh_token&grant_type=refresh_token&client_id='.$client->client->clientId)->assertStatus(400);
    foreach (range(3, McpOAuth::FAILURES_PER_MINUTE) as $ignored) {
        asRefresh($this, $client, 'xkmcp_rt_'.str_repeat('a', 43))->assertStatus(400);
    }
    asRefresh($this, $client, 'xkmcp_rt_'.str_repeat('a', 43))->assertStatus(429)->assertHeader('Retry-After');
});

it('lets an MCP token reach the revocation body only', function (): void {
    expect(McpServer::isEndpoint('/oauth/token'))->toBeFalse()->and(McpServer::isEndpoint('/oauth/revoke'))->toBeFalse();
    $this->post('/elsewhere', ['token' => 'xkmcp_rt_x'])->assertUnauthorized();
    $client = asClient();
    asPost($this, '/oauth/revoke', ['token' => 'xkmcp_rt_'.str_repeat('a', 43), 'client_id' => $client->client->clientId])->assertOk();
    // Its Authorization and query are refused like anywhere else.
    $this->call('POST', '/oauth/revoke?x=xkmcp_rt_a', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'token=a&client_id='.$client->client->clientId)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_AUTHORIZATION' => 'Bearer xkmcp_at_a'], 'grant_type=refresh_token')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    $this->call('GET', '/oauth/revoke?token=xkmcp_rt_a')->assertUnauthorized();
});

it('refuses to share the token path with another route', function (): void {
    expect(fn () => McpServer::oauthRoutes())->toThrow(InvalidArgumentException::class, 'oauth_path');
});

it('answers 404 on the routes when no server is bound', function (): void {
    $this->app->forgetInstance(McpServer::class);
    $this->app->offsetUnset(McpServer::class);
    $this->get('/.well-known/oauth-authorization-server')->assertNotFound();
});

it('replays a rotation only while its successor is unused and the grant is live', function (): void {
    $client = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client)->code->expose())->json();
    $first = asRefresh($this, $client, $pair['refresh_token'])->assertOk()->json();
    asRefresh($this, $client, $first['refresh_token'])->assertOk();
    // The successor is spent: the old token presented again ends the grant.
    asRefresh($this, $client, $pair['refresh_token'])->assertStatus(400);
    expect(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('refresh_reuse');
    $client2 = asClient();
    $pair2 = asExchange($this, $client2, (string) asCode($client2->client)->code->expose())->json();
    asRefresh($this, $client2, $pair2['refresh_token'])->assertOk();
    asPost($this, '/oauth/revoke', ['token' => $pair2['access_token'], 'client_id' => $client2->client->clientId])->assertOk();
    asRefresh($this, $client2, $pair2['refresh_token'])->assertStatus(400)->assertJsonMissingPath('access_token');
});

it('reads the actor and the cap live on refresh', function (): void {
    $client = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client, 1, McpLevel::Full)->code->expose())->json();
    $this->mcp->accounts['1']['cap'] = McpLevel::Read;
    $narrow = asRefresh($this, $client, $pair['refresh_token'])->assertOk()->assertJsonPath('scope', 'mcp:read')->json();
    unset($this->mcp->accounts['1']);
    asRefresh($this, $client, $narrow['refresh_token'])->assertStatus(400);
    $this->mcp->accounts['1'] = ['cap' => null, 'permissions' => []];
    asRefresh($this, $client, $narrow['refresh_token'])->assertStatus(400);
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe(0);
});

it('refuses expired refresh tokens and grants past their end', function (): void {
    $client = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client, 1, McpLevel::Full)->code->expose())->json();
    $this->travel(8)->days();
    asRefresh($this, $client, $pair['refresh_token'])->assertStatus(400);
    $pair = asExchange($this, $client, (string) asCode($client->client, 1, McpLevel::Read)->code->expose())->json();
    DB::table(McpTables::GRANTS)->whereNull('revoked_at')->update(['expires_at' => McpTokens::clock()]);
    asRefresh($this, $client, $pair['refresh_token'])->assertStatus(400);
});

it('keeps a grant a confidential client revokes with a wrong secret', function (): void {
    $client = asClient(true);
    $id = $client->client->clientId;
    $pair = asPost($this, '/oauth/token', ['grant_type' => 'authorization_code', 'code' => (string) asCode($client->client)->code->expose(), 'redirect_uri' => AS_REDIRECT, 'code_verifier' => AS_VERIFIER], $id.':'.$client->secret?->expose())->assertOk()->json();
    $refused = asPost($this, '/oauth/revoke', ['token' => $pair['refresh_token']], "{$id}:wrong")->assertUnauthorized();
    expect($refused->headers->get('Cache-Control'))->toContain('no-store');
    asPing($this, $pair['access_token'])->assertOk();
});

it('counts refused requests per address only, IPv6 by its /64', function (): void {
    $client = asClient();
    $refuse = fn (string $ip) => $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => $ip], 'grant_type=refresh_token&refresh_token=x&client_id='.$client->client->clientId);
    foreach (range(1, McpOAuth::FAILURES_PER_MINUTE) as $at) {
        $refuse('2001:db8:1:2::'.dechex($at))->assertStatus(400);
    }
    $limited = $refuse('2001:db8:1:2::ffff')->assertStatus(429);
    expect($limited->headers->get('Cache-Control'))->toContain('no-store');
    $refuse('2001:db8:1:3::1')->assertStatus(400);
    // Successes are never counted.
    $issued = asCode($client->client);
    $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '198.51.100.1'], http_build_query(['grant_type' => 'authorization_code', 'code' => (string) $issued->code->expose(), 'redirect_uri' => AS_REDIRECT, 'code_verifier' => AS_VERIFIER, 'client_id' => $client->client->clientId]))->assertOk();
});

it('fails closed when the throttle store fails', function (): void {
    RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache down'));
    $client = asClient();
    asRefresh($this, $client, 'xkmcp_rt_'.str_repeat('a', 43))->assertStatus(503)->assertJsonPath('error', 'temporarily_unavailable');
});

it('issues grants within the ceiling and the most an actor holds', function (): void {
    $client = asClient();
    $owner = Owner::fromParts('admin', '1');
    $approval = static fn (array $over = []): Approval => new Approval(...[
        'owner' => $owner, 'client' => $client->client, 'level' => McpLevel::Read, 'resource' => 'https://app.example.com/mcp',
        'redirectUri' => AS_REDIRECT, 'codeChallenge' => Pkce::challengeOf(AS_VERIFIER), 'ceiling' => McpGrants::defaultCeilingDays(), ...$over,
    ]);
    $grants = new McpGrants;
    expect($grants->approve($approval(['redirectUri' => 'https://agent.example.com/x'])))->toBe(GrantRefusal::BadRequest)
        ->and($grants->approve($approval(['codeChallenge' => 'short'])))->toBe(GrantRefusal::BadRequest)
        ->and($grants->approve($approval(['resource' => 'https://APP.example.com/mcp'])))->toBe(GrantRefusal::BadRequest)
        ->and($grants->approve($approval(['maxGrants' => 1])))->toBeInstanceOf(IssuedCode::class)
        ->and($grants->approve($approval(['maxGrants' => 1])))->toBe(GrantRefusal::TooMany);
    // A pending grant counts for an hour only.
    $this->travel(3601)->seconds();
    expect($grants->approve($approval(['maxGrants' => 1])))->toBeInstanceOf(IssuedCode::class);
    new McpClients()->disable($client->client->clientId);
    expect($grants->approve($approval(['client' => new McpClients()->find($client->client->clientId)])))->toBe(GrantRefusal::Disabled);
});

it('changes a grant level compared and set, and revokes it for its owner only', function (): void {
    $client = asClient();
    $pair = asExchange($this, $client, (string) asCode($client->client, 1, McpLevel::Read)->code->expose())->json();
    $owner = Owner::fromParts('admin', '1');
    $stranger = Owner::fromParts('admin', '2');
    $grants = new McpGrants;
    $pending = asCode($client->client, 1, McpLevel::Read);
    expect($grants->list($owner))->toHaveCount(1)->and($grants->findLive($owner, $pending->grantId))->toBeNull();
    $grant = $grants->list($owner)[0];
    expect($grants->findLive($stranger, $grant->id))->toBeNull()
        ->and($grants->changeLevel($owner, $grant->id, McpLevel::Write, McpLevel::Full, McpGrants::defaultCeilingDays(), McpGrants::defaultRefreshDays()))->toBe(GrantRefusal::Changed)
        ->and($grants->checkLevel($owner, $grant->id, McpLevel::Full, McpGrants::defaultCeilingDays()))->toBe(McpLevel::Read);
    $raised = $grants->changeLevel($owner, $grant->id, McpLevel::Read, McpLevel::Full, McpGrants::defaultCeilingDays(), McpGrants::defaultRefreshDays());
    expect($raised->level)->toBe(McpLevel::Full)
        ->and($raised->expiresAt)->toBe($grant->createdAt + 30 * 86400)
        ->and(DB::table(McpTables::TOKENS)->where('kind', 'refresh')->value('expires_at'))->toBeLessThanOrEqual(McpTokens::clock() + 7 * 86400);
    $lowered = $grants->changeLevel($owner, $grant->id, McpLevel::Full, McpLevel::Read, McpGrants::defaultCeilingDays(), McpGrants::defaultRefreshDays());
    expect($lowered->level)->toBe(McpLevel::Read)
        ->and(DB::table(McpTables::TOKENS)->where('grant_id', $grant->id)->pluck('level')->unique()->all())->toBe(['read']);
    expect($grants->revoke($stranger, $grant->id))->toBeFalse()
        ->and($grants->revoke($owner, $grant->id))->toBeTrue();
    asPing($this, $pair['access_token'])->assertUnauthorized();
});
