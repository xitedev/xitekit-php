<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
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

const OAUTH_VERIFIER = 'verifier-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const OAUTH_REDIRECT = 'https://agent.example.com/cb';

function oauthClient(bool $confidential = false): RegisteredClient
{
    $registered = new McpClients()->register('Agent', [OAUTH_REDIRECT], $confidential);
    assert($registered instanceof RegisteredClient);

    return $registered;
}

function oauthCode(McpClient $client, int $user = 1, McpLevel $level = McpLevel::Write): IssuedCode
{
    $owner = Owner::fromParts('admin', (string) $user);
    assert($owner instanceof Owner);
    $issued = new McpGrants()->approve(new Approval($owner, $client, $level, 'https://app.example.com/mcp', OAUTH_REDIRECT, Pkce::challengeOf(OAUTH_VERIFIER), McpGrants::defaultCeilingDays()));
    assert($issued instanceof IssuedCode);

    return $issued;
}

/** @param array<string, string> $params */
function oauthPost(object $test, string $path, array $params, ?string $basic = null): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '203.0.113.7'];
    if ($basic !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Basic '.base64_encode($basic);
    }

    return $test->call('POST', $path, [], [], [], $server, http_build_query($params));
}

function oauthExchange(object $test, RegisteredClient $client, string $code, array $extra = []): TestResponse
{
    return oauthPost($test, '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => OAUTH_REDIRECT,
        'code_verifier' => OAUTH_VERIFIER, 'client_id' => $client->client->clientId, ...$extra]);
}

function oauthRefresh(object $test, RegisteredClient $client, string $refresh, array $extra = []): TestResponse
{
    return oauthPost($test, '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client->client->clientId, ...$extra]);
}

function oauthPing(object $test, string $token): TestResponse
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
    $client = oauthClient();
    $issued = oauthCode($client->client);
    $answer = oauthExchange($this, $client, (string) $issued->code->expose())->assertOk()
        ->assertJsonPath('token_type', 'Bearer')->assertJsonPath('scope', 'mcp:write')->assertJsonPath('expires_in', 3600);
    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('Pragma'))->toBe('no-cache')
        ->and($answer->json('access_token'))->toStartWith('xkmcp_at_')
        ->and($answer->json('refresh_token'))->toStartWith('xkmcp_rt_')
        ->and($this->mcp->events[0]->kind)->toBe(McpEventKind::Connected)
        ->and($this->mcp->oauthAudits[0]->action)->toBe('mcp.oauth.connected');
    oauthPing($this, $answer->json('access_token'))->assertOk();
    // The refresh token is never a bearer token.
    oauthPing($this, $answer->json('refresh_token'))->assertUnauthorized();
    // A replay ends the whole grant and tells the actor.
    oauthExchange($this, $client, (string) $issued->code->expose())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    oauthPing($this, $answer->json('access_token'))->assertUnauthorized();
    expect(end($this->mcp->events)->reason)->toBe('code_replay')
        ->and(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('code_replay');
});

it('spends a code tried with a wrong verifier or redirect', function (array $extra): void {
    $client = oauthClient();
    $issued = oauthCode($client->client);
    oauthExchange($this, $client, (string) $issued->code->expose(), $extra)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    oauthExchange($this, $client, (string) $issued->code->expose())->assertStatus(400);
    expect(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('code_replay');
})->with([
    'verifier' => [['code_verifier' => 'verifier-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb']],
    'redirect' => [['redirect_uri' => 'https://agent.example.com/other']],
]);

it('refuses another client\'s code without spending it, and an expired code', function (): void {
    $client = oauthClient();
    $other = oauthClient();
    $issued = oauthCode($client->client);
    oauthExchange($this, $other, (string) $issued->code->expose())->assertStatus(400);
    oauthExchange($this, $client, (string) $issued->code->expose())->assertOk();
    $late = oauthCode($client->client);
    $this->travel(61)->seconds();
    oauthExchange($this, $client, (string) $late->code->expose())->assertStatus(400);
    oauthExchange($this, $client, (string) $issued->code->expose(), ['resource' => 'https://other.example.com/mcp'])->assertStatus(400)->assertJsonPath('error', 'invalid_target');
});

it('ends every grant at a cap of none on exchange', function (): void {
    $client = oauthClient();
    $issued = oauthCode($client->client);
    $this->mcp->accounts['1']['cap'] = null;
    oauthExchange($this, $client, (string) $issued->code->expose())->assertStatus(400);
    expect(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('all');
});

it('rotates refresh tokens with a leeway for the client\'s own retry', function (): void {
    $client = oauthClient();
    $pair = oauthExchange($this, $client, (string) oauthCode($client->client)->code->expose())->json();
    $first = oauthRefresh($this, $client, $pair['refresh_token'])->assertOk()->json();
    expect($first['refresh_token'])->not->toBe($pair['refresh_token']);
    // Within 30 seconds the same token gets the same pair.
    $this->travel(20)->seconds();
    expect(oauthRefresh($this, $client, $pair['refresh_token'])->assertOk()->json('refresh_token'))->toBe($first['refresh_token']);
    // Narrowing is allowed, widening is not.
    oauthRefresh($this, $client, $first['refresh_token'], ['scope' => 'mcp:full'])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
    $narrow = oauthRefresh($this, $client, $first['refresh_token'], ['scope' => 'mcp:read'])->assertOk()->assertJsonPath('scope', 'mcp:read')->json();
    oauthPing($this, $narrow['access_token'])->assertOk();
    // A spent token after the leeway is theft: the grant ends and the actor is told.
    $this->travel(31)->seconds();
    oauthRefresh($this, $client, $first['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    oauthPing($this, $narrow['access_token'])->assertUnauthorized();
    expect(end($this->mcp->events)->reason)->toBe('refresh_reuse')
        ->and(end($this->mcp->oauthAudits)->reason)->toBe('refresh_reuse');
});

it('ends a grant whose refresh token another client presents', function (): void {
    $client = oauthClient();
    $thief = oauthClient();
    $pair = oauthExchange($this, $client, (string) oauthCode($client->client)->code->expose())->json();
    oauthRefresh($this, $thief, $pair['refresh_token'])->assertStatus(400);
    oauthPing($this, $pair['access_token'])->assertUnauthorized();
    expect(end($this->mcp->events)->reason)->toBe('refresh_foreign_client');
});

it('authenticates confidential clients and refuses unknown or disabled ones alike', function (): void {
    $client = oauthClient(true);
    $id = $client->client->clientId;
    $secret = (string) $client->secret?->expose();
    $code = fn (): string => (string) oauthCode($client->client)->code->expose();
    $params = fn (string $code): array => ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => OAUTH_REDIRECT, 'code_verifier' => OAUTH_VERIFIER];
    oauthPost($this, '/oauth/token', $params($code()), "{$id}:{$secret}")->assertOk();
    oauthPost($this, '/oauth/token', [...$params($code()), 'client_id' => $id, 'client_secret' => $secret])->assertOk();
    oauthPost($this, '/oauth/token', $params($code()), "{$id}:wrong")->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Basic realm="oauth"')->assertJsonPath('error_description', 'client authentication failed');
    oauthPost($this, '/oauth/token', [...$params($code()), 'client_id' => $id])->assertUnauthorized();
    oauthPost($this, '/oauth/token', [...$params($code()), 'client_id' => 'xkclient_unknown'])->assertUnauthorized()->assertJsonPath('error_description', 'client authentication failed');
    new McpClients()->disable($id);
    oauthPost($this, '/oauth/token', $params($code()), "{$id}:{$secret}")->assertUnauthorized()->assertJsonPath('error_description', 'client authentication failed');
    // A public client may not send a secret.
    $public = oauthClient();
    oauthExchange($this, $public, (string) oauthCode($public->client)->code->expose(), ['client_secret' => 'x'])->assertUnauthorized();
});

it('revokes the grant of the calling client only', function (): void {
    $client = oauthClient();
    $other = oauthClient();
    $pair = oauthExchange($this, $client, (string) oauthCode($client->client)->code->expose())->json();
    oauthPost($this, '/oauth/revoke', ['token' => $pair['access_token'], 'client_id' => $other->client->clientId])->assertOk()->assertContent('');
    oauthPing($this, $pair['access_token'])->assertOk();
    oauthPost($this, '/oauth/revoke', ['token' => 'not-ours', 'client_id' => $client->client->clientId])->assertOk();
    oauthPost($this, '/oauth/revoke', ['token' => 'xkmcp_pat_'.str_repeat('a', 43), 'client_id' => $client->client->clientId])->assertStatus(400)->assertJsonPath('error', 'unsupported_token_type');
    oauthPost($this, '/oauth/revoke', ['token' => $pair['refresh_token'], 'client_id' => $client->client->clientId])->assertOk();
    oauthPing($this, $pair['access_token'])->assertUnauthorized();
    expect(end($this->mcp->oauthAudits)->reason)->toBe('client_revoked')
        ->and(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('client');
});

it('refuses malformed back-channel requests and throttles refused addresses', function (): void {
    $client = oauthClient();
    $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    oauthPost($this, '/oauth/token', ['grant_type' => 'password', 'client_id' => $client->client->clientId])->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');
    $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '203.0.113.7'], 'grant_type=refresh_token&grant_type=refresh_token&client_id='.$client->client->clientId)->assertStatus(400);
    foreach (range(3, McpOAuth::FAILURES_PER_MINUTE) as $ignored) {
        oauthRefresh($this, $client, 'xkmcp_rt_'.str_repeat('a', 43))->assertStatus(400);
    }
    oauthRefresh($this, $client, 'xkmcp_rt_'.str_repeat('a', 43))->assertStatus(429)->assertHeader('Retry-After');
});

it('lets MCP tokens reach the token and revocation endpoints only', function (): void {
    expect(McpServer::isEndpoint('/oauth/token'))->toBeTrue()->and(McpServer::isEndpoint('/oauth/revoke'))->toBeTrue();
    $this->post('/elsewhere', ['token' => 'xkmcp_rt_x'])->assertUnauthorized();
    $client = oauthClient();
    oauthPost($this, '/oauth/revoke', ['token' => 'xkmcp_rt_'.str_repeat('a', 43), 'client_id' => $client->client->clientId])->assertOk();
});

it('issues grants within the ceiling and the most an actor holds', function (): void {
    $client = oauthClient();
    $owner = Owner::fromParts('admin', '1');
    $approval = static fn (array $over = []): Approval => new Approval(...[
        'owner' => $owner, 'client' => $client->client, 'level' => McpLevel::Read, 'resource' => 'https://app.example.com/mcp',
        'redirectUri' => OAUTH_REDIRECT, 'codeChallenge' => Pkce::challengeOf(OAUTH_VERIFIER), 'ceiling' => McpGrants::defaultCeilingDays(), ...$over,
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
    $client = oauthClient();
    $pair = oauthExchange($this, $client, (string) oauthCode($client->client, 1, McpLevel::Read)->code->expose())->json();
    $owner = Owner::fromParts('admin', '1');
    $stranger = Owner::fromParts('admin', '2');
    $grants = new McpGrants;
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
    oauthPing($this, $pair['access_token'])->assertUnauthorized();
});
