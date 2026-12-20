<?php

declare(strict_types=1);

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpLimits;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Mcp\OAuth\Pkce;
use Xite\Xitekit\Laravel\Events\PasswordChanged;
use Xite\Xitekit\Laravel\Events\TwoFactorChange;
use Xite\Xitekit\Laravel\Events\TwoFactorChanged;
use Xite\Xitekit\Laravel\Mcp\Approval;
use Xite\Xitekit\Laravel\Mcp\GrantRefusal;
use Xite\Xitekit\Laravel\Mcp\IssuedCode;
use Xite\Xitekit\Laravel\Mcp\McpClients;
use Xite\Xitekit\Laravel\Mcp\McpEventKind;
use Xite\Xitekit\Laravel\Mcp\McpGrants;
use Xite\Xitekit\Laravel\Mcp\McpServer;
use Xite\Xitekit\Laravel\Mcp\McpTables;
use Xite\Xitekit\Laravel\Mcp\McpTokens;
use Xite\Xitekit\Laravel\Mcp\Owner;
use Xite\Xitekit\Laravel\Mcp\RegisteredClient;
use Xite\Xitekit\Laravel\Mcp\TokenRefusal;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\TwoFactor;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;
use Xite\Xitekit\Tests\Support\McpTestApp;

function pfPass(): string
{
    return 'Synthetic-Pass-7310';
}

function pfCall(object $test, string $path, array $body = [], array $headers = ['X-Xitekit' => '1']): TestResponse
{
    return $test->postJson('/_xk/profile/mcp/'.$path, $body, $headers);
}

/** @return array<string, mixed> the profile.mcp state of the page */
function pfState(object $test): array
{
    return $test->get('/profile/mcp')->assertOk()->viewData('page')['props']['schema']['mcp'];
}

function pfOwner(int $user): Owner
{
    $owner = Owner::fromParts('admin', (string) $user);
    assert($owner instanceof Owner);

    return $owner;
}

/** A live OAuth grant of `$user` at `$level`: its id. */
function pfGrant(int $user, McpLevel $level = McpLevel::Read): int
{
    $registered = new McpClients()->register('Agent Desk', ['https://agent.example.com/cb'], false);
    assert($registered instanceof RegisteredClient);
    $issued = new McpGrants()->approve(new Approval(pfOwner($user), $registered->client, $level, 'https://app.example.com/mcp',
        'https://agent.example.com/cb', Pkce::challengeOf('verifier-dddddddddddddddddddddddddddddddddddddddddddd'), McpGrants::defaultCeilingDays()));
    assert($issued instanceof IssuedCode);
    DB::table(McpTables::GRANTS)->where('id', $issued->grantId)->update(['activated_at' => McpTokens::clock()]);

    return $issued->grantId;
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
        ['id' => 3, 'name' => 'Member', 'email' => 'member@example.test', 'password' => Hash::make(pfPass())],
        ['id' => 4, 'name' => 'Social', 'email' => 'social@example.test', 'password' => ''],
        ['id' => 5, 'name' => 'Other', 'email' => 'other@example.test', 'password' => Hash::make(pfPass())],
    ]);
    AdapterApp::install();
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000003_create_xitekit_mcp_tables.php')->up();
    $this->travelTo('2026-03-01 10:00:00');
    Pages::shareUsing(fn () => SharedProps::guest('en'));
    $this->mcp = new McpTestApp;
    foreach (['3', '4', '5'] as $id) {
        $this->mcp->accounts[$id] = ['cap' => McpLevel::Full, 'permissions' => []];
    }
    $this->app->instance(McpServer::class, new McpServer($this->mcp));
    McpServer::routes();
    Route::middleware(['web', 'guest'])->get('/login', fn () => 'login')->name('login');
    Route::middleware(['web', 'auth'])->group(fn () => McpServer::profileRoutes('/profile/mcp'));
    Route::getRoutes()->refreshNameLookups();
    $this->withoutMiddleware(EnforcedCsrf::class);
});

afterEach(fn () => Pages::forgetResolver());

it('shows the section with its cap, limits and re-authentication', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $page = $this->get('/profile/mcp')->assertOk();
    expect($page->headers->get('Cache-Control'))->toContain('no-store');
    $state = $page->viewData('page')['props']['schema']['mcp'];
    expect($state['maxLevel'])->toBe('full')
        ->and($state['reauth'])->toBe('password')
        ->and($state['tokens'])->toBe([])
        ->and($state['actions'])->toBe(['create'])
        ->and($state['mcpUrl'])->toBe('https://app.example.com/mcp');
    $this->mcp->impersonating = true;
    $this->get('/profile/mcp')->assertForbidden();
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertForbidden();
});

it('creates a token only after the password and shows its secret once', function (): void {
    Auth::login(User::query()->findOrFail(3));
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'write'])->assertStatus(422)->assertJsonValidationErrors('current_password');
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'write', 'values' => ['current_password' => 'Wrong-Pass-0000']])->assertStatus(422);
    expect(DB::table(McpTables::TOKENS)->count())->toBe(0);
    $created = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'write', 'days' => 30, 'values' => ['current_password' => pfPass()]])->assertOk();
    expect($created->headers->get('Cache-Control'))->toContain('no-store');
    $secret = $created->json('secret');
    expect($secret)->toStartWith('xkmcp_pat_')
        ->and($created->json('token.level'))->toBe('write')
        ->and($created->json('token.expiresAt'))->toBe('2026-03-31T10:00:00Z')
        ->and($this->mcp->events[0]->kind)->toBe(McpEventKind::TokenCreated);
    $page = $this->get('/profile/mcp')->assertOk();
    expect($page->getContent())->not->toContain($secret)
        ->and($page->viewData('page')['props']['schema']['mcp']['tokens'][0]['name'])->toBe('Laptop');
    $this->call('POST', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$secret}", 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}')->assertOk();
});

it('refuses a create the limits or the cap refuse before asking the password', function (array $body, int $status): void {
    Auth::login(User::query()->findOrFail(3));
    $this->mcp->accounts['3']['cap'] = McpLevel::Write;
    pfCall($this, 'tokens', $body)->assertStatus($status);
    expect(DB::table(McpTables::TOKENS)->count())->toBe(0);
})->with([
    'above the cap' => [['name' => 'Laptop', 'level' => 'full'], 403],
    'blank name' => [['name' => ' ', 'level' => 'read'], 422],
    'too long' => [['name' => 'Laptop', 'level' => 'write', 'days' => 91], 422],
    'no level' => [['name' => 'Laptop'], 422],
    'days as text' => [['name' => 'Laptop', 'level' => 'read', 'days' => '30'], 422],
]);

it('lowers without and raises with re-authentication, rotating the secret on a raise', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $created = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'write', 'values' => ['current_password' => pfPass()]])->assertOk();
    $id = $created->json('token.id');
    $lowered = pfCall($this, "tokens/{$id}/level", ['level' => 'read'])->assertOk();
    expect($lowered->json('token.level'))->toBe('read')->and($lowered->json())->not->toHaveKey('secret');
    pfCall($this, "tokens/{$id}/level", ['level' => 'full'])->assertStatus(422)->assertJsonValidationErrors('current_password');
    $raised = pfCall($this, "tokens/{$id}/level", ['level' => 'full', 'values' => ['current_password' => pfPass()]])->assertOk();
    expect($raised->json('secret'))->toStartWith('xkmcp_pat_')->not->toBe($created->json('secret'))
        ->and(end($this->mcp->events)->kind)->toBe(McpEventKind::TokenRaised);
    $ping = fn (string $token) => $this->call('POST', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
    $ping($created->json('secret'))->assertUnauthorized();
    $ping($raised->json('secret'))->assertOk();
});

it('answers the bare 404 for another actor\'s, an unknown or a malformed id', function (): void {
    Auth::login(User::query()->findOrFail(5));
    $theirs = pfCall($this, 'tokens', ['name' => 'Theirs', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->json('token.id');
    $grant = pfGrant(5);
    Auth::login(User::query()->findOrFail(3));
    foreach (["tokens/{$theirs}/level", "tokens/{$theirs}/revoke", "connections/{$grant}/level", "connections/{$grant}/revoke", 'tokens/999/revoke', 'tokens/abc/revoke', 'tokens/0/level', 'other'] as $path) {
        pfCall($this, $path, ['level' => 'read'])->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    }
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe(1)
        ->and(DB::table(McpTables::GRANTS)->whereNull('revoked_at')->count())->toBe(1);
});

it('revokes a token once', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->json('token.id');
    pfCall($this, "tokens/{$id}/revoke")->assertOk()->assertExactJson(['status' => 'revoked']);
    pfCall($this, "tokens/{$id}/revoke")->assertNotFound();
});

it('lists connected agents and changes or ends them', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $grant = pfGrant(3);
    $connection = pfState($this)['connections'][0];
    expect($connection['client']['name'])->toBe('Agent Desk')
        ->and($connection['level'])->toBe('read')
        ->and($connection['actions'])->toBe(['level', 'revoke']);
    pfCall($this, "connections/{$grant}/level", ['level' => 'write'])->assertStatus(422)->assertJsonValidationErrors('current_password');
    pfCall($this, "connections/{$grant}/level", ['level' => 'write', 'values' => ['current_password' => pfPass()]])->assertOk()
        ->assertJsonPath('connection.level', 'write');
    expect(end($this->mcp->oauthAudits)->action)->toBe('mcp.oauth.connection_level')
        ->and(end($this->mcp->events)->kind)->toBe(McpEventKind::ConnectionRaised);
    pfCall($this, "connections/{$grant}/level", ['level' => 'read'])->assertOk()->assertJsonPath('connection.level', 'read');
    pfCall($this, "connections/{$grant}/revoke")->assertOk();
    expect(end($this->mcp->oauthAudits)->action)->toBe('mcp.oauth.connection_revoked');
    pfCall($this, "connections/{$grant}/revoke")->assertNotFound();
});

it('offers only revoke once the cap is none', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->json('token.id');
    $grant = pfGrant(3);
    $this->mcp->accounts['3']['cap'] = null;
    $state = pfState($this);
    expect($state['actions'])->toBe([])
        ->and($state['tokens'][0]['actions'])->toBe(['revoke'])
        ->and($state['connections'][0]['actions'])->toBe(['revoke']);
    pfCall($this, 'tokens', ['name' => 'More', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertForbidden();
    pfCall($this, "tokens/{$id}/level", ['level' => 'read'])->assertForbidden();
    pfCall($this, "connections/{$grant}/level", ['level' => 'read'])->assertForbidden();
    pfCall($this, "tokens/{$id}/revoke")->assertOk();
});

it('takes only plain JSON calls of a signed-in actor', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->post('/_xk/profile/mcp/tokens', ['name' => 'Laptop', 'level' => 'read'], ['Accept' => 'application/json'])->assertStatus(400);
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read'], ['X-Xitekit' => '1', 'X-Inertia' => 'true'])->assertStatus(400);
    Auth::logout();
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read'])->assertUnauthorized();
});

it('lets an actor without password or code create only right after signing in', function (): void {
    Auth::login(User::query()->findOrFail(4));
    expect(pfState($this)['reauth'])->toBe('signin');
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read'])->assertStatus(422)->assertJsonValidationErrors('level');
    $this->mcp->signedInAt = now()->getTimestamp() - 30;
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read'])->assertOk();
});

it('ends every MCP token and grant on a password change or reset', function (object $event, bool $ends): void {
    Auth::login(User::query()->findOrFail(3));
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertOk();
    pfGrant(3);
    event($event);
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe($ends ? 0 : 1)
        ->and(DB::table(McpTables::GRANTS)->whereNull('revoked_at')->count())->toBe($ends ? 0 : 1);
})->with([
    'password changed' => [fn () => new PasswordChanged(User::query()->findOrFail(3), false), true],
    'password reset' => [fn () => new PasswordReset(User::query()->findOrFail(3)), true],
    'recovery code used' => [fn () => new TwoFactorChanged(User::query()->findOrFail(3), TwoFactorChange::RecoveryCodeUsed), false],
    'another actor' => [fn () => new PasswordChanged(User::query()->findOrFail(5), false), false],
]);

it('refuses a call without the CSRF token', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->withMiddleware(EnforcedCsrf::class);
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertStatus(419);
    expect(DB::table(McpTables::TOKENS)->count())->toBe(0);
});

it('refuses level and revoke calls while impersonated, with no-store', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->json('token.id');
    $grant = pfGrant(3);
    $this->mcp->impersonating = true;
    foreach (["tokens/{$id}/level", "tokens/{$id}/revoke", "connections/{$grant}/level", "connections/{$grant}/revoke"] as $path) {
        $answer = pfCall($this, $path, ['level' => 'write'])->assertForbidden();
        expect($answer->headers->get('Cache-Control'))->toContain('no-store');
    }
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe(1);
});

it('refuses a user of another model with the same id', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->mcp->strangers = ['3'];
    $this->get('/profile/mcp')->assertForbidden();
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertForbidden();
    // Nor does its password change end the access of the actor with that id.
    $this->mcp->strangers = [];
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertOk();
    $this->mcp->strangers = ['3'];
    event(new PasswordChanged(User::query()->findOrFail(3), false));
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe(1);
});

it('raises neither a token nor a connection above the cap, but lowers one above it', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'full', 'values' => ['current_password' => pfPass()]])->json('token.id');
    $grant = pfGrant(3);
    $this->mcp->accounts['3']['cap'] = McpLevel::Read;
    pfCall($this, "connections/{$grant}/level", ['level' => 'write', 'values' => ['current_password' => pfPass()]])->assertForbidden();
    pfCall($this, "tokens/{$id}/level", ['level' => 'read'])->assertOk()->assertJsonPath('token.level', 'read');
    pfCall($this, "tokens/{$id}/level", ['level' => 'write', 'values' => ['current_password' => pfPass()]])->assertForbidden();
});

it('stops offering create at the token limit and refuses a raise past the level\'s life', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->mcp->limitsOverride = McpLimits::of(1, LevelDays::of(365, 90, 30));
    $id = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'days' => 365, 'values' => ['current_password' => pfPass()]])->json('token.id');
    expect(pfState($this)['actions'])->toBe([]);
    pfCall($this, 'tokens', ['name' => 'More', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertForbidden();
    $this->travel(40)->days();
    pfCall($this, "tokens/{$id}/level", ['level' => 'full', 'values' => ['current_password' => pfPass()]])->assertStatus(422)->assertJsonValidationErrors('level');
});

it('answers 409 when the level changed since it was decided on', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $id = pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'write', 'values' => ['current_password' => pfPass()]])->json('token.id');
    $limits = McpLimits::defaults();
    $cap = McpMaxLevel::of(McpLevel::Full);
    expect(new McpTokens()->changeLevel(pfOwner(3), (int) $id, McpLevel::Read, McpLevel::Full, $cap, $limits))->toBe(TokenRefusal::Changed);
    $grant = pfGrant(3);
    expect(new McpGrants()->changeLevel(pfOwner(3), $grant, McpLevel::Write, McpLevel::Full, McpGrants::defaultCeilingDays(), McpGrants::defaultRefreshDays()))
        ->toBe(GrantRefusal::Changed);
});

it('lists a connection whose client is gone as an unknown app that can only be revoked', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $grant = pfGrant(3);
    DB::table(McpTables::CLIENTS)->delete();
    $connection = pfState($this)['connections'][0];
    expect($connection['client']['name'])->toBe('Unknown app')->and($connection['actions'])->toBe(['revoke']);
    pfCall($this, "connections/{$grant}/level", ['level' => 'write', 'values' => ['current_password' => pfPass()]])->assertForbidden();
    pfCall($this, "connections/{$grant}/revoke")->assertOk();
});

it('asks a fresh two-factor code of an enrolled actor and refuses a session that has not passed it', function (): void {
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000001_create_xitekit_two_factor_tables.php')->up();
    $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login');
    app()->instance(TwoFactor::class, $twoFactor);
    Route::middleware(['web', 'auth'])->get('/_test/bind', function (Request $request) use ($twoFactor) {
        $twoFactor->bindSession($request, $request->user());

        return response()->noContent();
    });
    $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
    $twoFactor->enrollExisting(User::query()->findOrFail(3), $secret, ['q4w8e-r2t6y', 'a3s7d-f9g2h', 'z5x1c-v7b3n', 'm6k2j-h8g4f', 'p9o3i-u5y7t', 'l2k6j-h4g8d', 'c7v3b-n9m1q', 'w4e8r-t2y6u']);
    Auth::login(User::query()->findOrFail(3));
    $this->get('/profile/mcp')->assertForbidden();
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertForbidden();
    $this->get('/_test/bind')->assertNoContent();
    expect(pfState($this)['reauth'])->toBe('code');
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['current_password' => pfPass()]])->assertStatus(422)->assertJsonValidationErrors('code');
    $parsed = TotpSecret::fromBase32($secret);
    assert($parsed !== null);
    $code = Totp::make()->code($parsed, Totp::stepAt(now()->getTimestamp()));
    pfCall($this, 'tokens', ['name' => 'Laptop', 'level' => 'read', 'values' => ['code' => $code]])->assertOk();
    pfCall($this, 'tokens', ['name' => 'Again', 'level' => 'read', 'values' => ['code' => $code]])->assertStatus(422);
});

it('kills OAuth tokens too on a password reset, and fails the request when revocation keeps failing', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $grant = pfGrant(3);
    DB::table(McpTables::TOKENS)->insert(['token_hash' => str_repeat('a', 64), 'kind' => 'access', 'prefix' => 'xkmcp_at_aaaa', 'owner_key' => pfOwner(3)->key(),
        'user_type' => 'admin', 'user_id' => '3', 'grant_id' => $grant, 'level' => 'read', 'resource' => 'https://app.example.com/mcp',
        'created_at' => McpTokens::clock(), 'expires_at' => McpTokens::clock() + 3600]);
    event(new PasswordReset(User::query()->findOrFail(3)));
    expect(DB::table(McpTables::TOKENS)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table(McpTables::GRANTS)->whereNull('revoked_at')->count())->toBe(0);
    Schema::drop(McpTables::TOKENS);
    expect(fn () => event(new PasswordChanged(User::query()->findOrFail(3), true)))->toThrow(Throwable::class);
});

it('ends every MCP token before turning two-factor off, and keeps two-factor on when that fails', function (): void {
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000001_create_xitekit_two_factor_tables.php')->up();
    $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login');
    app()->instance(TwoFactor::class, $twoFactor);
    Route::middleware(['web', 'auth'])->get('/_test/bind', function (Request $request) use ($twoFactor) {
        $twoFactor->bindSession($request, $request->user());

        return response()->noContent();
    });
    Route::middleware(['web', 'auth'])->post('/_xk/profile/two-factor/{action}', fn (Request $request, string $action) => $twoFactor->action($request, $action));
    $twoFactor->enrollExisting(User::query()->findOrFail(3), 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', ['q4w8e-r2t6y', 'a3s7d-f9g2h', 'z5x1c-v7b3n', 'm6k2j-h8g4f', 'p9o3i-u5y7t', 'l2k6j-h4g8d', 'c7v3b-n9m1q', 'w4e8r-t2y6u']);
    Auth::login(User::query()->findOrFail(3));
    $this->get('/_test/bind')->assertNoContent();
    pfGrant(3);
    Schema::rename(McpTables::TOKENS, 'xk_mcp_tokens_away');
    $this->postJson('/_xk/profile/two-factor/disable', ['values' => ['current_password' => pfPass()]], ['X-Xitekit' => '1'])->assertStatus(500);
    expect($twoFactor->store()->enrollment(User::query()->findOrFail(3)))->not->toBeNull();
    Schema::rename('xk_mcp_tokens_away', McpTables::TOKENS);
    $this->travel(61)->seconds();
    $this->postJson('/_xk/profile/two-factor/disable', ['values' => ['current_password' => pfPass()]], ['X-Xitekit' => '1'])->assertOk();
    expect(DB::table(McpTables::GRANTS)->whereNull('revoked_at')->count())->toBe(0);
});
