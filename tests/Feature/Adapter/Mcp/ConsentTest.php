<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Mcp\OAuth\Pkce;
use Xite\Xitekit\Laravel\Mcp\McpClients;
use Xite\Xitekit\Laravel\Mcp\McpConsent;
use Xite\Xitekit\Laravel\Mcp\McpServer;
use Xite\Xitekit\Laravel\Mcp\McpTables;
use Xite\Xitekit\Laravel\Mcp\RegisteredClient;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\TwoFactor;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;
use Xite\Xitekit\Tests\Support\McpTestApp;

const CT_VERIFIER = 'verifier-cccccccccccccccccccccccccccccccccccccccccccc';
const CT_REDIRECT = 'https://agent.example.com/cb';
function ctPass(): string
{
    return 'Synthetic-Pass-4821';
}

function ctClient(array $redirects = [CT_REDIRECT]): RegisteredClient
{
    $registered = new McpClients()->register('Agent Desk', $redirects, false);
    assert($registered instanceof RegisteredClient);

    return $registered;
}

/** @param array<string, string> $overrides */
function ctQuery(RegisteredClient $client, array $overrides = []): string
{
    return http_build_query([
        'response_type' => 'code', 'client_id' => $client->client->clientId, 'redirect_uri' => CT_REDIRECT,
        'code_challenge' => Pkce::challengeOf(CT_VERIFIER), 'code_challenge_method' => 'S256', 'state' => 'st-1',
        'scope' => 'mcp:write', 'resource' => 'https://app.example.com/mcp', ...$overrides,
    ]);
}

function ctDecide(object $test, array $body, array $headers = ['X-Xitekit' => '1']): TestResponse
{
    return $test->postJson('/_xk/auth/consent', $body, $headers);
}

/** The request id the consent page shows. */
function ctRequestId(TestResponse $page): string
{
    $id = $page->viewData('page')['props']['schema']['consent']['request'] ?? null;
    assert(is_string($id));

    return $id;
}

/** Stores a request and opens its page: the request id. */
function ctOpen(object $test, RegisteredClient $client, array $overrides = []): string
{
    $test->get('/oauth/authorize?'.ctQuery($client, $overrides))->assertStatus(303)->assertHeader('Location', '/oauth/authorize/consent');

    return ctRequestId($test->get('/oauth/authorize/consent')->assertOk());
}

/** @return list<string> the levels the consent page allows */
function ctAllowed(array $consent): array
{
    return array_values(array_map(static fn (array $level): string => $level['id'], array_filter($consent['levels'], static fn (array $level): bool => $level['allowed'])));
}

/** @return array<string, string> the query of a redirect location */
function ctParams(string $location): array
{
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    return $params;
}

beforeEach(function (): void {
    config(['auth.providers.users.model' => User::class, 'session.driver' => 'array', 'xitekit.mcp.path' => '/mcp']);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    DB::table('users')->insert([
        ['id' => 3, 'name' => 'Member', 'email' => 'member@example.test', 'password' => Hash::make(ctPass())],
        ['id' => 4, 'name' => 'Social', 'email' => 'social@example.test', 'password' => ''],
    ]);
    AdapterApp::install();
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000003_create_xitekit_mcp_tables.php')->up();
    $this->travelTo('2026-03-01 10:00:00');
    Pages::shareUsing(fn () => SharedProps::guest('en'));
    $this->mcp = new McpTestApp;
    $this->mcp->accounts['3'] = ['cap' => McpLevel::Full, 'permissions' => []];
    $this->mcp->accounts['4'] = ['cap' => McpLevel::Full, 'permissions' => []];
    $this->app->instance(McpServer::class, new McpServer($this->mcp));
    McpServer::routes();
    McpServer::oauthRoutes();
    Route::middleware(['web', 'guest'])->get('/login', fn () => 'login')->name('login');
    Route::middleware(['web', 'auth'])->group(fn () => McpServer::consentRoutes());
    Route::getRoutes()->refreshNameLookups();
    $this->withoutMiddleware(EnforcedCsrf::class);
    Http::preventStrayRequests();
});

afterEach(fn () => Pages::forgetResolver());

it('stores a request, shows the consent page and approves read into a code the token endpoint takes', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $authorize = $this->get('/oauth/authorize?'.ctQuery($client, ['scope' => 'mcp:read']))->assertStatus(303)
        ->assertHeader('Location', '/oauth/authorize/consent');
    expect($authorize->headers->get('Cache-Control'))->toContain('no-store')
        ->and($authorize->headers->get('Referrer-Policy'))->toBe('no-referrer');
    $page = $this->get('/oauth/authorize/consent')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    expect($page->headers->get('Cache-Control'))->toContain('no-store');
    $consent = $page->viewData('page')['props']['schema']['consent'];
    expect($consent['client']['name'])->toBe('Agent Desk')
        ->and($consent['client']['verified'])->toBeFalse()
        ->and($consent['account'])->toBe('user3@example.test')
        ->and($consent['requested'])->toBe('read');
    // Nothing of the stored request is in the page but its id.
    expect($page->getContent())->not->toContain('st-1')->not->toContain(Pkce::challengeOf(CT_VERIFIER));

    $answer = ctDecide($this, ['request' => $consent['request'], 'decision' => 'approve', 'level' => 'read'])->assertOk();
    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
    $location = $answer->json('redirect');
    $params = ctParams($location);
    expect($location)->toStartWith(CT_REDIRECT.'?code=')
        ->and($params['state'])->toBe('st-1')
        ->and($params['iss'])->toBe('https://app.example.com')
        ->and($this->mcp->oauthAudits[0]->action)->toBe('mcp.oauth.authorized')
        ->and($this->mcp->oauthAudits[0]->level)->toBe(McpLevel::Read);
    $token = $this->call('POST', '/oauth/token', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query([
        'grant_type' => 'authorization_code', 'code' => $params['code'], 'redirect_uri' => CT_REDIRECT,
        'code_verifier' => CT_VERIFIER, 'client_id' => $client->client->clientId,
    ]));
    $token->assertOk()->assertJsonPath('scope', 'mcp:read');
    // The request is spent: a second decision is refused.
    ctDecide($this, ['request' => $consent['request'], 'decision' => 'approve', 'level' => 'read'])->assertStatus(409)
        ->assertJsonPath('message', McpConsent::EXPIRED);
});

it('answers an error page before the redirect URI is trusted', function (array $overrides): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $answer = $this->get('/oauth/authorize?'.ctQuery($client, $overrides))->assertStatus(400);
    expect($answer->headers->get('Location'))->toBeNull()
        ->and(DB::table(McpTables::REQUESTS)->count())->toBe(0);
})->with([
    'unknown client' => [['client_id' => 'xkclient_unknown']],
    'unregistered redirect' => [['redirect_uri' => 'https://agent.example.com/other']],
    'redirect on another host' => [['redirect_uri' => 'https://evil.example.com/cb']],
    'no redirect' => [['redirect_uri' => '']],
    'http redirect off loopback' => [['redirect_uri' => 'http://agent.example.com/cb']],
]);

it('refuses a repeated client id or redirect with an error page', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $this->get('/oauth/authorize?'.ctQuery($client).'&client_id='.urlencode($client->client->clientId))->assertStatus(400);
    $this->get('/oauth/authorize?'.ctQuery($client).'&redirect_uri='.urlencode(CT_REDIRECT))->assertStatus(400);
    $this->get('/oauth/authorize?'.ctQuery($client).'&pad='.str_repeat('a', 7000))->assertStatus(303);
    // Past 8 KiB: refused (the error page of a URL too long for its `url` is the bare 404).
    $this->get('/oauth/authorize?'.ctQuery($client).'&pad='.str_repeat('a', 8200))->assertNotFound()->assertHeaderMissing('Location');
    expect(DB::table(McpTables::REQUESTS)->count())->toBe(1);
});

it('redirects later errors to the agent with state and iss', function (array $overrides, string $error): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $location = (string) $this->get('/oauth/authorize?'.ctQuery($client, $overrides))->assertStatus(303)->headers->get('Location');
    $params = ctParams($location);
    expect($location)->toStartWith(CT_REDIRECT.'?error=')
        ->and($params['error'])->toBe($error)
        ->and($params['state'])->toBe('st-1')
        ->and($params['iss'])->toBe('https://app.example.com')
        ->and(DB::table(McpTables::REQUESTS)->count())->toBe(0);
})->with([
    'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request'],
    'no challenge' => [['code_challenge' => ''], 'invalid_request'],
    'implicit flow' => [['response_type' => 'token'], 'unsupported_response_type'],
    'foreign resource' => [['resource' => 'https://other.example.com/mcp'], 'invalid_target'],
]);

it('refuses a client metadata document that cannot be used with an error page', function (): void {
    Auth::login(User::query()->findOrFail(3));
    Http::fake(['https://agent.example.com/oauth/client.json' => Http::response('', 500)]);
    $client = ctClient();
    $this->get('/oauth/authorize?'.ctQuery($client, ['client_id' => 'https://agent.example.com/oauth/client.json']))->assertStatus(400);
    Http::assertSentCount(1);
});

it('shows a metadata document client verified only on trusted https hosts', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $document = json_encode(['client_id' => 'https://agent.example.com/oauth/client.json', 'client_name' => 'Agent Desk',
        'redirect_uris' => [CT_REDIRECT], 'token_endpoint_auth_method' => 'none'], JSON_UNESCAPED_SLASHES);
    Http::fake(['https://agent.example.com/oauth/client.json' => static fn (ClientRequest $request) => Http::response((string) $document, 200, ['Content-Type' => 'application/json'])]);
    $client = ctClient();
    $overrides = ['client_id' => 'https://agent.example.com/oauth/client.json'];
    $this->get('/oauth/authorize?'.ctQuery($client, $overrides))->assertStatus(303);
    $shown = $this->get('/oauth/authorize/consent')->assertOk()->viewData('page')['props']['schema']['consent']['client'];
    expect($shown['verified'])->toBeFalse()->and($shown['clientHost'])->toBe('agent.example.com');
    $this->mcp->trusted = ['agent.example.com'];
    $shown = $this->get('/oauth/authorize/consent')->assertOk()->viewData('page')['props']['schema']['consent']['client'];
    expect($shown['verified'])->toBeTrue();
});

it('refuses every step while impersonated', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $id = ctOpen($this, $client);
    $this->mcp->impersonating = true;
    $this->get('/oauth/authorize?'.ctQuery($client))->assertForbidden();
    $this->get('/oauth/authorize/consent')->assertForbidden();
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertForbidden();
    expect(DB::table(McpTables::GRANTS)->count())->toBe(0);
});

it('sends an Inertia visit to a full page load', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $answer = $this->get('/oauth/authorize?'.ctQuery($client), ['X-Inertia' => 'true'])->assertStatus(409);
    expect($answer->headers->get('X-Inertia-Location'))->toBe('/oauth/authorize?'.ctQuery($client))
        ->and(DB::table(McpTables::REQUESTS)->count())->toBe(0);
});

it('refuses an actor without MCP access before fetching anything', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->mcp->accounts['3']['cap'] = null;
    $this->get('/oauth/authorize?'.ctQuery(ctClient(), ['client_id' => 'https://agent.example.com/oauth/client.json']))->assertForbidden();
    Http::assertNothingSent();
});

it('limits authorization requests per actor', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    for ($i = 0; $i < McpConsent::AUTHORIZE_PER_MINUTE; $i++) {
        $this->get('/oauth/authorize?'.ctQuery($client))->assertStatus(303);
    }
    $this->get('/oauth/authorize?'.ctQuery($client))->assertStatus(429);
    expect(DB::table(McpTables::REQUESTS)->whereNull('used_at')->count())->toBe(McpConsent::PENDING_PER_SESSION);
});

it('binds a request to its actor and login session', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $id = ctOpen($this, $client);
    // Another login session (a new binding) sees neither the page nor the decision.
    session()->forget('xitekit.mcp.consent.binding');
    $this->get('/oauth/authorize/consent')->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertStatus(409);
    // Another actor in the same session neither (set without a login event, which would end the binding).
    $id = ctOpen($this, $client);
    Auth::setUser(User::query()->findOrFail(4));
    $this->get('/oauth/authorize/consent')->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertStatus(409);
    ctDecide($this, ['request' => 'not-a-request', 'decision' => 'deny'])->assertStatus(409);
    ctDecide($this, ['decision' => 'deny'])->assertStatus(409);
    expect(DB::table(McpTables::GRANTS)->count())->toBe(0);
});

it('lets a stored request expire after ten minutes', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    $this->travel(McpConsent::REQUEST_SECONDS)->seconds();
    $this->get('/oauth/authorize/consent')->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertStatus(409);
});

it('takes only plain JSON decisions of a signed-in actor', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    ctDecide($this, ['request' => $id, 'decision' => 'deny'], ['X-Xitekit' => '1', 'X-Inertia' => 'true'])->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'maybe'])->assertStatus(422)->assertJsonPath('errors.decision', ['Approve or deny.']);
    ctDecide($this, ['request' => $id, 'decision' => 'approve'])->assertStatus(422)->assertJsonPath('errors.level', ['Choose a level.']);
    Auth::logout();
    ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertStatus(401);
    expect(DB::table(McpTables::REQUESTS)->whereNull('used_at')->count())->toBe(1);
});

it('denies into access_denied and spends the request', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    $location = ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertOk()->json('redirect');
    expect(ctParams($location)['error'])->toBe('access_denied')
        ->and(ctParams($location)['state'])->toBe('st-1')
        ->and($this->mcp->oauthAudits[0]->action)->toBe('mcp.oauth.denied')
        ->and(DB::table(McpTables::GRANTS)->count())->toBe(0);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertStatus(409);
});

it('asks the password before write or full and keeps the request on a refusal', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write'])->assertStatus(422)->assertJsonValidationErrors('current_password');
    $wrong = ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'full', 'values' => ['current_password' => 'Wrong-Pass-0000']])->assertStatus(422);
    expect($wrong->getContent())->not->toContain('Wrong-Pass-0000');
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write', 'values' => ['current_password' => ctPass()]])->assertOk();
    expect(DB::table(McpTables::GRANTS)->value('level'))->toBe('write');
});

it('limits wrong passwords', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    for ($i = 0; $i < 5; $i++) {
        ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write', 'values' => ['current_password' => 'Wrong-Pass-0000']])->assertStatus(422);
    }
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write', 'values' => ['current_password' => ctPass()]])->assertStatus(429);
});

it('lets an actor without password or code approve read only, unless it signed in just now', function (): void {
    Auth::login(User::query()->findOrFail(4));
    $id = ctOpen($this, ctClient());
    $consent = $this->get('/oauth/authorize/consent')->viewData('page')['props']['schema']['consent'];
    expect(ctAllowed($consent))->toBe(['read']);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write'])->assertStatus(422)
        ->assertJsonPath('errors.level', ['Sign in again, then repeat this within 5 minutes.']);
    $this->mcp->signedInAt = now()->getTimestamp() - 60;
    expect(ctAllowed($this->get('/oauth/authorize/consent')->viewData('page')['props']['schema']['consent']))->toBe(['read', 'write', 'full']);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write'])->assertOk();
});

it('refuses a level above the cap', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->mcp->accounts['3']['cap'] = McpLevel::Read;
    $id = ctOpen($this, ctClient());
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write', 'values' => ['current_password' => ctPass()]])->assertStatus(422)
        ->assertJsonPath('errors.level', ['This level is not allowed for your account.']);
    $this->mcp->accounts['3']['cap'] = null;
    $this->get('/oauth/authorize/consent')->assertForbidden();
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertStatus(422);
    expect(DB::table(McpTables::GRANTS)->count())->toBe(0);
});

it('keeps redirects to the allowed hosts, narrowed or disabled after the request was stored', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $this->mcp->redirectHosts = ['other.example.com'];
    $this->get('/oauth/authorize?'.ctQuery($client))->assertStatus(400);
    $this->mcp->redirectHosts = ['Agent.example.com'];
    $id = ctOpen($this, $client);
    $this->mcp->redirectHosts = [];
    $this->get('/oauth/authorize/consent')->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertStatus(409);
    $this->mcp->redirectHosts = null;
    new McpClients()->disable($client->client->clientId);
    ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertStatus(409);
    $this->get('/oauth/authorize?'.ctQuery($client))->assertStatus(400);
});

it('denies with access_denied when the actor holds the most grants', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    for ($i = 0; $i < 20; $i++) {
        $id = ctOpen($this, $client, ['scope' => 'mcp:read']);
        ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertOk();
        $this->travel(4)->seconds();
    }
    $id = ctOpen($this, $client, ['scope' => 'mcp:read']);
    $location = ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertOk()->json('redirect');
    expect(ctParams($location)['error'])->toBe('access_denied');
});

function ctEnroll(object $test, int $user): string
{
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000001_create_xitekit_two_factor_tables.php')->up();
    $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login');
    app()->instance(TwoFactor::class, $twoFactor);
    Route::middleware(['web', 'auth'])->get('/_test/bind', function (Request $request) use ($twoFactor) {
        $twoFactor->bindSession($request, $request->user());

        return response()->noContent();
    });
    $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
    $twoFactor->enrollExisting(User::query()->findOrFail($user), $secret, ['q4w8e-r2t6y', 'a3s7d-f9g2h', 'z5x1c-v7b3n', 'm6k2j-h8g4f', 'p9o3i-u5y7t', 'l2k6j-h4g8d', 'c7v3b-n9m1q', 'w4e8r-t2y6u']);

    return $secret;
}

function ctTotp(string $secret): string
{
    $parsed = TotpSecret::fromBase32($secret);
    assert($parsed !== null);

    return Totp::make()->code($parsed, Totp::stepAt(now()->getTimestamp()));
}

it('asks a fresh two-factor code of an enrolled actor, even one with a password', function (int $user): void {
    $secret = ctEnroll($this, $user);
    Auth::login(User::query()->findOrFail($user));
    // A session that has not passed the factor is refused everywhere.
    $client = ctClient();
    $this->get('/oauth/authorize?'.ctQuery($client))->assertForbidden();
    $this->get('/_test/bind')->assertNoContent();
    $id = ctOpen($this, $client);
    $schema = $this->get('/oauth/authorize/consent')->viewData('page')['props']['schema'];
    expect(ctAllowed($schema['consent']))->toBe(['read', 'write', 'full'])
        ->and(array_column($schema['fields'], 'name'))->toBe(['code']);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'full', 'values' => ['current_password' => ctPass()]])->assertStatus(422)->assertJsonValidationErrors('code');
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'full', 'values' => ['code' => '000000']])->assertStatus(422)->assertJsonValidationErrors('code');
    expect(DB::table(McpTables::GRANTS)->count())->toBe(0);
    $code = ctTotp($secret);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'full', 'values' => ['code' => $code]])->assertOk();
    expect(DB::table(McpTables::GRANTS)->value('level'))->toBe('full');
    // The code is single use.
    $id = ctOpen($this, $client);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'full', 'values' => ['code' => $code]])->assertStatus(422);
})->with(['with a password' => [3], 'without a password' => [4]]);

it('refuses a decision of an enrolled actor whose session has not passed the factor', function (): void {
    ctEnroll($this, 3);
    Auth::login(User::query()->findOrFail(3));
    $this->get('/_test/bind')->assertNoContent();
    $id = ctOpen($this, ctClient());
    session()->forget(TwoFactor::SESSION_VERSION);
    $this->get('/oauth/authorize/consent')->assertForbidden();
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertForbidden();
    expect(DB::table(McpTables::GRANTS)->count())->toBe(0);
});

it('ends the requests of a login session at sign-out and sign-in', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    Auth::logout();
    Auth::login(User::query()->findOrFail(3));
    $this->get('/oauth/authorize/consent')->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'read'])->assertStatus(409);
});

it('refuses a decision without the CSRF token or the protocol header', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = ctOpen($this, ctClient());
    $this->post('/_xk/auth/consent', ['request' => $id, 'decision' => 'deny'], ['Accept' => 'application/json'])->assertStatus(400);
    $this->withMiddleware(EnforcedCsrf::class);
    ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertStatus(419);
    expect(DB::table(McpTables::REQUESTS)->whereNull('used_at')->count())->toBe(1);
});

it('sends a guest to sign in without storing anything', function (): void {
    $client = ctClient();
    $this->get('/oauth/authorize?'.ctQuery($client))->assertRedirect('/login');
    $this->get('/oauth/authorize/consent')->assertRedirect('/login');
    expect(DB::table(McpTables::REQUESTS)->count())->toBe(0);
});

it('answers 400 for the consent page without a stored request, and keeps an Inertia visit a full load', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->get('/oauth/authorize/consent')->assertStatus(400);
    ctOpen($this, ctClient());
    $this->get('/oauth/authorize/consent', ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', '/oauth/authorize/consent');
});

it('frames the consent page nowhere, whatever the policy allows', function (): void {
    Auth::login(User::query()->findOrFail(3));
    ctOpen($this, ctClient());
    $page = $this->get('/oauth/authorize/consent')->assertOk();
    expect($page->headers->all('content-security-policy'))->toContain("frame-ancestors 'none'")
        ->and($page->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('drops the oldest pending request of a session past five', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $client = ctClient();
    $first = ctOpen($this, $client);
    for ($i = 0; $i < McpConsent::PENDING_PER_SESSION; $i++) {
        $this->get('/oauth/authorize?'.ctQuery($client))->assertStatus(303);
    }
    ctDecide($this, ['request' => $first, 'decision' => 'deny'])->assertStatus(409);
});

it('refuses a decision once a re-fetched metadata document dropped the redirect URI', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $url = 'https://agent.example.com/oauth/client.json';
    $this->redirects = [CT_REDIRECT];
    Http::fake([$url => fn () => Http::response((string) json_encode(['client_id' => $url, 'client_name' => 'Agent Desk',
        'redirect_uris' => $this->redirects, 'token_endpoint_auth_method' => 'none'], JSON_UNESCAPED_SLASHES), 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'max-age=60'])]);
    $client = ctClient();
    $id = ctOpen($this, $client, ['client_id' => $url]);
    $this->redirects = ['https://agent.example.com/new'];
    $this->travel(301)->seconds();
    $this->get('/oauth/authorize?'.ctQuery($client, ['client_id' => $url]))->assertStatus(400);
    ctDecide($this, ['request' => $id, 'decision' => 'deny'])->assertStatus(409);
});

it('counts only a sign-in of the last five minutes', function (int $age): void {
    Auth::login(User::query()->findOrFail(4));
    $id = ctOpen($this, ctClient());
    $this->mcp->signedInAt = now()->getTimestamp() - $age;
    ctDecide($this, ['request' => $id, 'decision' => 'approve', 'level' => 'write'])->assertStatus(422)->assertJsonValidationErrors('level');
})->with(['older' => [301], 'in the future' => [-5]]);

it('redirects a request object, and a repeated state without echoing it', function (string $extra, bool $echoed): void {
    Auth::login(User::query()->findOrFail(3));
    $location = (string) $this->get('/oauth/authorize?'.ctQuery(ctClient()).$extra)->assertStatus(303)->headers->get('Location');
    expect(ctParams($location)['error'])->toBe('invalid_request')
        ->and(array_key_exists('state', ctParams($location)))->toBe($echoed)
        ->and(DB::table(McpTables::REQUESTS)->count())->toBe(0);
})->with(['repeated state' => ['&state=st-2', false], 'repeated challenge' => ['&code_challenge=x', true], 'request object' => ['&request=eyJ', true]]);

it('refuses an actor the application requires to enroll until it does', function (): void {
    ctEnroll($this, 3);
    app()->instance(TwoFactor::class, app(TwoFactor::class)->requiredFor(static fn ($user): bool => true));
    Auth::login(User::query()->findOrFail(4));
    $this->get('/oauth/authorize?'.ctQuery(ctClient()))->assertForbidden();
    expect(DB::table(McpTables::REQUESTS)->count())->toBe(0);
});

it('takes only a plain local path as the consent page', function (string $url): void {
    expect(fn () => McpConsent::checkedConsentUrl($url))->toThrow(LogicException::class);
})->with(['https://evil.example.com/consent', '//evil.example.com/consent', '/consent?x=1', '/consent/{id}', '/a\\b', 'consent']);
