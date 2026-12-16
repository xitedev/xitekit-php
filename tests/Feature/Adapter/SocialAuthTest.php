<?php

declare(strict_types=1);

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Auth\SocialAction;
use Xite\Xitekit\Laravel\Events\PasswordChanged;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Social\Claims;
use Xite\Xitekit\Laravel\Social\Jwks;
use Xite\Xitekit\Laravel\Social\LinkedIdentity;
use Xite\Xitekit\Laravel\Social\LinkOutcome;
use Xite\Xitekit\Laravel\Social\OpenIdClient;
use Xite\Xitekit\Laravel\Social\Provider;
use Xite\Xitekit\Laravel\Social\SocialAccounts;
use Xite\Xitekit\Laravel\Social\SocialAuth;
use Xite\Xitekit\Laravel\Social\SocialEvent;
use Xite\Xitekit\Laravel\Social\SocialIdentity;
use Xite\Xitekit\Laravel\Social\UnlinkOutcome;
use Xite\Xitekit\Laravel\TwoFactor;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;
use Xite\Xitekit\Tests\Support\Spec;

const GOOGLE_CLIENT = 'google-client.example.test';
const TELEGRAM_CLIENT = '1234567890';

function socialUrl(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

function socialB64(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** A compact JWS over `$claims`, signed by `$key` (RS256 or ES256), or unsigned with alg none. */
function socialToken(array $claims, ?OpenSSLAsymmetricKey $key, string $alg = 'RS256', array $header = []): string
{
    $head = socialB64((string) json_encode(['alg' => $alg, 'typ' => 'JWT', ...$header]));
    $body = socialB64((string) json_encode($claims));
    if ($key === null) {
        return "{$head}.{$body}.";
    }
    openssl_sign("{$head}.{$body}", $signature, $key, OPENSSL_ALGO_SHA256);
    if ($alg === 'ES256') {
        // DER SEQUENCE{r, s} to the raw r||s of JWS.
        $offset = 3 + (ord($signature[1]) & 0x80 ? 1 : 0);
        $rLength = ord($signature[$offset]);
        $r = substr($signature, $offset + 1, $rLength);
        $s = substr($signature, $offset + 1 + $rLength + 2);
        $signature = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    return "{$head}.{$body}.".socialB64($signature);
}

function socialJwk(OpenSSLAsymmetricKey $key, string $kid): array
{
    $details = openssl_pkey_get_details($key);
    if (isset($details['rsa'])) {
        return ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'n' => socialB64($details['rsa']['n']), 'e' => socialB64($details['rsa']['e'])];
    }

    return ['kty' => 'EC', 'crv' => 'P-256', 'kid' => $kid, 'x' => socialB64(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => socialB64(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))];
}

function socialSecret(): string
{
    $actor = json_decode((string) file_get_contents(Spec::dir().'/fixtures/access/two-factor-challenge/actor.json'));

    return $actor->member->twoFactor->secret;
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-06T12:00:00Z');
    config([
        'auth.providers.users.model' => User::class, 'session.driver' => 'array', 'cache.default' => 'array',
        'services.google' => ['client_id' => GOOGLE_CLIENT, 'client_secret' => 'google-secret-word', 'redirect' => 'http://localhost/auth/google/callback'],
        'services.telegram' => ['client_id' => TELEGRAM_CLIENT, 'client_secret' => 'telegram-secret-word', 'redirect' => 'http://localhost/auth/telegram/callback'],
    ]);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password')->nullable();
        $table->boolean('blocked')->default(false);
        $table->rememberToken();
        $table->timestamps();
    });
    Schema::create('social_links', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('provider');
        $table->string('subject');
        $table->string('account');
        $table->unique(['provider', 'subject']);
        $table->unique(['user_id', 'provider']);
    });
    $migration = require __DIR__.'/../../../database/migrations/0000_00_00_000001_create_xitekit_two_factor_tables.php';
    $migration->up();
    DB::table('users')->insert([
        ['id' => 3, 'name' => 'Member User', 'email' => 'member@example.test', 'password' => Hash::make('pass-word-member'), 'blocked' => false],
        ['id' => 4, 'name' => 'Social User', 'email' => 'social@example.test', 'password' => null, 'blocked' => false],
        ['id' => 5, 'name' => 'Blocked User', 'email' => 'blocked@example.test', 'password' => null, 'blocked' => true],
        ['id' => 6, 'name' => 'Guarded User', 'email' => 'guarded@example.test', 'password' => Hash::make('pass-word-member'), 'blocked' => false],
    ]);
    DB::table('social_links')->insert([
        ['user_id' => 4, 'provider' => 'google', 'subject' => 'google-sub-4', 'account' => "s\u{2022}\u{2022}\u{2022}@example.test"],
        ['user_id' => 5, 'provider' => 'google', 'subject' => 'google-sub-5', 'account' => 'Google'],
        ['user_id' => 6, 'provider' => 'google', 'subject' => 'google-sub-6', 'account' => 'Google'],
        ['user_id' => 6, 'provider' => 'telegram', 'subject' => 'tg-sub-6', 'account' => '@guarded'],
        ['user_id' => 3, 'provider' => 'telegram', 'subject' => 'tg-sub-3', 'account' => '@member'],
    ]);
    AdapterApp::install();
    $this->events = new ArrayObject;
    $accounts = new class($this->events) extends SocialAccounts
    {
        public function __construct(private ArrayObject $events) {}

        public function find(string $provider, string $subject): ?Authenticatable
        {
            $id = DB::table('social_links')->where('provider', $provider)->where('subject', $subject)->value('user_id');

            return $id === null ? null : User::query()->find($id);
        }

        public function identities(Authenticatable $user): array
        {
            return DB::table('social_links')->where('user_id', $user->getAuthIdentifier())->orderBy('provider')->get()
                ->map(fn ($row) => new LinkedIdentity($row->provider, $row->account))->all();
        }

        public function link(Authenticatable $user, SocialIdentity $identity): LinkOutcome
        {
            if (DB::table('social_links')->where('provider', $identity->provider)->where('subject', $identity->subject)->exists()) {
                return LinkOutcome::Taken;
            }
            if (DB::table('social_links')->where('user_id', $user->getAuthIdentifier())->where('provider', $identity->provider)->exists()) {
                return LinkOutcome::AlreadyLinked;
            }
            DB::table('social_links')->insert(['user_id' => $user->getAuthIdentifier(), 'provider' => $identity->provider, 'subject' => $identity->subject, 'account' => $identity->display]);

            return LinkOutcome::Linked;
        }

        public function unlink(Authenticatable $user, string $provider): UnlinkOutcome
        {
            if (! $this->mayUnlink($user, $provider)) {
                return UnlinkOutcome::LastWay;
            }

            return DB::table('social_links')->where('user_id', $user->getAuthIdentifier())->where('provider', $provider)->delete() === 1 ? UnlinkOutcome::Unlinked : UnlinkOutcome::NotLinked;
        }

        public function active(Authenticatable $user): bool
        {
            return ! DB::table('users')->where('id', $user->getAuthIdentifier())->value('blocked');
        }

        public function unlinkAll(Authenticatable $user): void
        {
            DB::table('social_links')->where('user_id', $user->getAuthIdentifier())->delete();
        }

        public function onEvent(?Authenticatable $user, SocialEvent $event): void
        {
            $this->events->append([$user?->getAuthIdentifier(), $event->type->name, $event->reason?->value]);
        }
    };
    $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login');
    app()->instance(TwoFactor::class, $twoFactor);
    $twoFactor->enrollExisting(User::query()->findOrFail(6), socialSecret(), ['q4w8e-r2t6y', 'a3s7d-f9g2h', 'z5x1c-v7b3n', 'm6k2j-h8g4f', 'p9o3i-u5y7t', 'l2k6j-h4g8d', 'c7v3b-n9m1q', 'w4e8r-t2y6u']);
    $social = SocialAuth::make($accounts, $twoFactor, '/login', '/profile/social', '/dashboard')
        ->provider(Provider::google('/auth/google/redirect'))
        ->provider(Provider::telegram('/auth/telegram/redirect'));
    app()->instance(SocialAuth::class, $social);
    Route::middleware('web')->get('/auth/{provider}/redirect', fn (Request $request, string $provider) => $social->start($request, $provider));
    Route::middleware('web')->get('/auth/{provider}/callback', fn (Request $request, string $provider) => $social->callback($request, $provider));
    Route::middleware('web')->post('/_xk/profile/social/{action}', fn (Request $request, string $action) => $social->action($request, $action));
    Route::middleware('web')->get('/login', fn () => response()->noContent())->name('login');
    Route::middleware(['web', 'auth'])->get('/_test/bind', function (Request $request) use ($twoFactor) {
        $twoFactor->bindSession($request, $request->user());

        return response()->noContent();
    });
    $this->withoutMiddleware(EnforcedCsrf::class);
    // A browser keeps its session id; the test client would start a new one on every request.
    $this->withCookie((string) config('session.cookie'), str_repeat('a', 40))->withCredentials();

    $this->rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $this->ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $this->jwks = ['keys' => [socialJwk($this->rsa, 'rsa-1'), socialJwk($this->ec, 'ec-1')]];
    $this->claims = [];
    $this->token = null;
    $this->keyFetches = 0;
    Http::fake(function (ClientRequest $request) {
        $now = Carbon::now()->getTimestamp();
        if ($request->url() === OpenIdClient::GOOGLE_TOKEN_URL) {
            $claims = ['iss' => 'https://accounts.google.com', 'aud' => GOOGLE_CLIENT, 'sub' => 'google-sub-4', 'iat' => $now, 'exp' => $now + 3600, 'nonce' => $this->nonce ?? '', ...$this->claims];

            return Http::response(['id_token' => socialToken($claims, null, 'RS256'), 'access_token' => 'ya29-fake']);
        }
        if ($request->url() === OpenIdClient::TELEGRAM_TOKEN_URL) {
            $claims = ['iss' => OpenIdClient::TELEGRAM_ISSUER, 'aud' => TELEGRAM_CLIENT, 'sub' => 'tg-sub-6', 'iat' => $now, 'exp' => $now + 3600, 'preferred_username' => 'guarded', ...$this->claims];

            return Http::response(['id_token' => $this->token ?? socialToken($claims, $this->rsa, 'RS256', ['kid' => 'rsa-1'])]);
        }
        if ($request->url() === OpenIdClient::TELEGRAM_JWKS_URL) {
            $this->keyFetches++;

            return Http::response($this->jwks);
        }

        return Http::response('', 500);
    });
});

afterEach(function (): void {
    Pages::forgetResolver();
    Carbon::setTestNow();
});

/** Starts a flow and returns the query of the provider URL (state, nonce, code_challenge…). */
function socialStart(object $test, string $provider = 'google'): array
{
    $start = $test->get("/auth/{$provider}/redirect")->assertStatus(302);
    $query = socialUrl((string) $start->headers->get('Location'));
    $test->nonce = $query['nonce'] ?? null;

    return $query;
}

function socialCallback(object $test, array $query, string $provider = 'google', string $code = 'auth-code'): TestResponse
{
    return $test->get("/auth/{$provider}/callback?state={$query['state']}&code={$code}");
}

/** Signs `$id` in as the second step would: the session passed the actor's factor. */
function socialSignIn(object $test, int $id): void
{
    Auth::login(User::query()->findOrFail($id));
    $test->get('/_test/bind')->assertNoContent();
}

function socialLink(object $test, string $provider = 'google', string $password = 'pass-word-member'): TestResponse
{
    return $test->postJson('/_xk/profile/social/link', ['provider' => $provider, 'values' => ['current_password' => $password]], ['X-Xitekit' => '1']);
}

function lastEvent(object $test): mixed
{
    $events = $test->events->getArrayCopy();

    return $events === [] ? null : $events[array_key_last($events)];
}

function socialRefused(TestResponse $answer, string $label = 'Google'): void
{
    $answer->assertStatus(303)->assertHeader('Location', '/login')
        ->assertHeader('Cache-Control', 'no-store')->assertHeader('Referrer-Policy', 'no-referrer');
    expect(session('errors')?->getBag('default')->get('email'))->toBe([str_replace('{provider}', $label, SocialAuth::PROVIDER_FAILED)])
        ->and(Auth::check())->toBeFalse();
}

it('offers configured providers only and starts a PKCE flow', function (): void {
    $social = app(SocialAuth::class);
    expect(array_map(fn ($button) => $button->toArray(), $social->providers()))->toBe([
        ['id' => 'google', 'label' => 'Continue with Google', 'href' => '/auth/google/redirect'],
        ['id' => 'telegram', 'label' => 'Continue with Telegram', 'href' => '/auth/telegram/redirect'],
    ]);
    $start = $this->get('/auth/google/redirect?state=attacker&redirect_uri=https://evil.example.test')->assertStatus(302)
        ->assertHeader('Cache-Control', 'no-store')->assertHeader('Referrer-Policy', 'no-referrer');
    $location = (string) $start->headers->get('Location');
    $query = socialUrl($location);
    expect($location)->toStartWith(OpenIdClient::GOOGLE_AUTHORIZE_URL.'?')
        ->and($query['client_id'])->toBe(GOOGLE_CLIENT)
        ->and($query['redirect_uri'])->toBe('http://localhost/auth/google/callback')
        ->and($query['scope'])->toBe('openid email profile')
        ->and($query['state'])->not->toBe('attacker')->toMatch('/^[0-9a-f]{64}$/')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['prompt'])->toBe('select_account')
        ->and($query['nonce'])->toMatch('/^[0-9a-f]{32}$/');
    $this->get('/auth/google/redirect', ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location');
    $this->get('/auth/github/redirect')->assertStatus(404)->assertHeader('Cache-Control', 'no-store');
    config(['services.telegram.redirect' => 'relative/callback']);
    $this->get('/auth/telegram/redirect')->assertStatus(404);
    $this->get('/auth/telegram/callback')->assertStatus(404);
    expect(array_map(fn ($button) => $button->toArray()['id'], $social->providers()))->toBe(['google']);
});

it('signs a linked actor in through Google with the verifier of its challenge', function (): void {
    $query = socialStart($this);
    socialCallback($this, $query)->assertStatus(303)->assertHeader('Location', '/dashboard')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect(Auth::id())->toBe(4)->and($this->events->getArrayCopy())->toBe([[4, 'SignedIn', null]]);
    Http::assertSent(function (ClientRequest $request) use ($query): bool {
        $verifier = $request['code_verifier'] ?? '';

        return $request->url() === OpenIdClient::GOOGLE_TOKEN_URL && $request['code'] === 'auth-code'
            && $request['client_secret'] === 'google-secret-word'
            && socialB64(hash('sha256', $verifier, true)) === $query['code_challenge'];
    });
});

it('opens the two-factor challenge for an enrolled actor', function (): void {
    $this->claims = ['sub' => 'google-sub-6'];
    socialCallback($this, socialStart($this))->assertStatus(303)->assertHeader('Location', '/two-factor-challenge');
    expect(Auth::check())->toBeFalse()->and($this->events->getArrayCopy())->toBe([[6, 'ChallengeOpened', null]]);
});

it('answers every refused sign-in alike and logs the reason only', function (array $claims, string $reason): void {
    $this->claims = $claims;
    socialRefused(socialCallback($this, socialStart($this)));
    expect($this->events->getArrayCopy()[0][1] ?? null)->toBe('SignInRefused')
        ->and($this->events->getArrayCopy()[0][2] ?? null)->toBe($reason);
})->with([
    'an unknown subject' => [['sub' => 'google-sub-unknown'], 'unknown_identity'],
    'a blocked actor' => [['sub' => 'google-sub-5'], 'inactive'],
    'another audience' => [['aud' => 'other-client'], 'claims'],
    'another issuer' => [['iss' => 'https://accounts.google.com.evil.example.test'], 'claims'],
    'a stale token' => [['exp' => 1_700_000_000], 'claims'],
    'another nonce' => [['nonce' => 'not-the-nonce'], 'claims'],
]);

it('refuses a callback without its flow, of another state or replayed', function (): void {
    socialRefused($this->get('/auth/google/callback?state=x&code=y'));
    $query = socialStart($this);
    socialRefused($this->get('/auth/google/callback?state=wrong&code=auth-code'));
    socialRefused(socialCallback($this, $query));
    $query = socialStart($this);
    socialStart($this);
    socialRefused(socialCallback($this, $query));
    $query = socialStart($this);
    socialRefused($this->get("/auth/google/callback?state={$query['state']}&state={$query['state']}&code=x"));
    $query = socialStart($this);
    socialRefused(socialCallback($this, $query, 'telegram'), 'Telegram');
    $query = socialStart($this);
    $this->travel(601)->seconds();
    socialRefused(socialCallback($this, $query));
    Http::assertNothingSent();
});

it('sends a cancel back to the login page without an error', function (): void {
    $query = socialStart($this);
    $this->get("/auth/google/callback?state={$query['state']}&error=access_denied")->assertStatus(303)->assertHeader('Location', '/login');
    expect(session('errors'))->toBeNull();
});

it('throttles failed callbacks of an address', function (): void {
    foreach (range(1, SocialAuth::FAILED_PER_MINUTE) as $_) {
        socialRefused($this->get('/auth/google/callback?state=x&code=y'));
    }
    socialRefused(socialCallback($this, socialStart($this)));
    Http::assertNothingSent();
    expect(Auth::check())->toBeFalse();
});

it('refuses a sign-in callback of a signed-in actor', function (): void {
    $query = socialStart($this);
    Auth::login(User::query()->findOrFail(3));
    $this->get('/auth/google/redirect')->assertStatus(303)->assertHeader('Location', '/dashboard');
    $this->get("/auth/google/callback?state={$query['state']}&code=x")->assertStatus(303)->assertHeader('Location', '/login');
    expect(lastEvent($this))->toBe([null, 'SignInRefused', 'signed_in'])->and(Auth::id())->toBe(3);
    Http::assertNothingSent();
});

it('signs in through Telegram only with two-factor and a signature of its keys', function (): void {
    $query = socialStart($this, 'telegram');
    expect($query)->not->toHaveKey('nonce')->and($query['scope'])->toBe('openid profile');
    socialCallback($this, $query, 'telegram')->assertStatus(303)->assertHeader('Location', '/two-factor-challenge');
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === OpenIdClient::TELEGRAM_TOKEN_URL
        && $request->hasHeader('Authorization', 'Basic '.base64_encode(TELEGRAM_CLIENT.':telegram-secret-word')));
    $this->claims = ['sub' => 'tg-sub-3'];
    socialRefused(socialCallback($this, socialStart($this, 'telegram'), 'telegram'), 'Telegram');
    expect(lastEvent($this))->toBe([3, 'SignInRefused', 'two_factor_required']);
});

it('checks Telegram tokens against its keys', function (?string $token, string $reason): void {
    $now = Carbon::now()->getTimestamp();
    $claims = ['iss' => OpenIdClient::TELEGRAM_ISSUER, 'aud' => TELEGRAM_CLIENT, 'sub' => 'tg-sub-6', 'iat' => $now, 'exp' => $now + 3600];
    $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $this->token = match ($token) {
        'es256' => socialToken($claims, $this->ec, 'ES256', ['kid' => 'ec-1']),
        'none' => socialToken($claims, null, 'none'),
        'foreign' => socialToken($claims, $other, 'RS256', ['kid' => 'rsa-1']),
        'crit' => socialToken($claims, $this->rsa, 'RS256', ['kid' => 'rsa-1', 'crit' => ['exp']]),
        'hs256' => socialToken($claims, null, 'HS256'),
        default => null,
    };
    $answer = socialCallback($this, socialStart($this, 'telegram'), 'telegram');
    if ($reason === 'ok') {
        $answer->assertStatus(303)->assertHeader('Location', '/two-factor-challenge');
    } else {
        socialRefused($answer, 'Telegram');
        expect(lastEvent($this)[2])->toBe($reason);
    }
})->with([
    'ES256' => ['es256', 'ok'],
    'alg none' => ['none', 'claims'],
    'a foreign key' => ['foreign', 'claims'],
    'a critical header' => ['crit', 'claims'],
    'HS256' => ['hs256', 'claims'],
]);

it('refetches Telegram keys once for a new key id', function (): void {
    socialCallback($this, socialStart($this, 'telegram'), 'telegram')->assertStatus(303);
    $now = Carbon::now()->getTimestamp();
    $rotated = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $this->jwks = ['keys' => [socialJwk($rotated, 'rsa-2')]];
    $this->token = socialToken(['iss' => OpenIdClient::TELEGRAM_ISSUER, 'aud' => TELEGRAM_CLIENT, 'sub' => 'tg-sub-6', 'iat' => $now, 'exp' => $now + 3600], $rotated, 'RS256', ['kid' => 'rsa-2']);
    $this->flushSession();
    socialCallback($this, socialStart($this, 'telegram'), 'telegram')->assertStatus(303)->assertHeader('Location', '/two-factor-challenge');
    $this->token = socialToken(['iss' => OpenIdClient::TELEGRAM_ISSUER, 'aud' => TELEGRAM_CLIENT, 'sub' => 'tg-sub-6', 'iat' => $now, 'exp' => $now + 3600], $rotated, 'RS256', ['kid' => 'rsa-3']);
    $this->flushSession();
    socialRefused(socialCallback($this, socialStart($this, 'telegram'), 'telegram'), 'Telegram');
    expect($this->keyFetches)->toBe(2);
});

it('links Google after re-authentication through an intent bound to the session', function (): void {
    socialSignIn($this, 3);
    $json = ['X-Xitekit' => '1'];
    $this->postJson('/_xk/profile/social/link', ['provider' => 'google', 'values' => []])->assertStatus(400);
    $this->postJson('/_xk/profile/social/link', ['provider' => 'google', 'values' => []], ['X-Xitekit' => '1', 'X-Inertia' => 'true'])->assertStatus(400);
    $this->postJson('/_xk/profile/social/rename', ['provider' => 'google', 'values' => []], $json)->assertStatus(404);
    $this->postJson('/_xk/profile/social/link', ['provider' => 'github', 'values' => []], $json)->assertStatus(422)->assertJsonPath('errors.provider', [SocialAuth::PROVIDER_UNKNOWN]);
    $this->postJson('/_xk/profile/social/link', ['provider' => 'google', 'values' => ['current_password' => 'wrong-word']], $json)->assertStatus(422)->assertJsonPath('errors.current_password', [TwoFactor::PASSWORD_INVALID]);
    $this->postJson('/_xk/profile/social/link', ['provider' => 'google', 'values' => ['current_password' => 'pass-word-member']], $json)
        ->assertOk()->assertExactJson(['redirect' => '/auth/google/redirect'])->assertHeader('Cache-Control', 'no-store');
    $this->claims = ['sub' => 'google-sub-new', 'email' => 'member@example.test', 'email_verified' => true];
    socialCallback($this, socialStart($this))->assertStatus(303)->assertHeader('Location', '/profile/social');
    expect(DB::table('social_links')->where('user_id', 3)->where('provider', 'google')->value('account'))->toBe("m\u{2022}\u{2022}\u{2022}@example.test")
        ->and(session(Pages::FLASH)[0]['type'] ?? null)->toBe('success')
        ->and(session(TwoFactor::SESSION_VERSION))->toBeString()
        ->and(Auth::id())->toBe(3)
        ->and(lastEvent($this))->toBe([3, 'Linked', null]);
});

it('refuses a link of a taken identity or from another session', function (): void {
    socialSignIn($this, 3);
    $link = fn () => socialLink($this)->assertOk();
    $link();
    $this->claims = ['sub' => 'google-sub-4'];
    socialCallback($this, socialStart($this))->assertStatus(303)->assertHeader('Location', '/profile/social');
    expect(session(Pages::FLASH)[0]['message'] ?? null)->toBe('This Google account is connected to another user.')
        ->and(DB::table('social_links')->where('user_id', 3)->where('provider', 'google')->exists())->toBeFalse();
    $link();
    $query = socialStart($this);
    socialSignIn($this, 6);
    socialCallback($this, $query)->assertStatus(303)->assertHeader('Location', '/profile/social');
    expect(DB::table('social_links')->where('subject', 'google-sub-4')->value('user_id'))->toBe(4)
        ->and(lastEvent($this))->not->toBe([6, 'Linked', null]);
    Http::assertSentCount(2);
});

it('unlinks only when another way to sign in is left', function (): void {
    socialSignIn($this, 4);
    $social = app(SocialAuth::class);
    expect($social->state(User::query()->findOrFail(4))->toArray())->toBe(['providers' => [
        ['id' => 'google', 'label' => 'Google', 'status' => 'linked', 'account' => "s\u{2022}\u{2022}\u{2022}@example.test", 'actions' => []],
        ['id' => 'telegram', 'label' => 'Telegram', 'status' => 'unlinked', 'actions' => []],
    ]])
        ->and($social->settingsForm(User::query()->findOrFail(4))?->toArray()['preset'] ?? null)->toBe('profile.social');
    $this->postJson('/_xk/profile/social/unlink', ['provider' => 'google', 'values' => []], ['X-Xitekit' => '1'])->assertStatus(403);
    $this->postJson('/_xk/profile/social/link', ['provider' => 'telegram', 'values' => []], ['X-Xitekit' => '1'])->assertStatus(403);
    socialSignIn($this, 3);
    $this->postJson('/_xk/profile/social/unlink', ['provider' => 'telegram', 'values' => ['current_password' => 'wrong-word']], ['X-Xitekit' => '1'])->assertStatus(422);
    $this->postJson('/_xk/profile/social/unlink', ['provider' => 'telegram', 'values' => ['current_password' => 'pass-word-member']], ['X-Xitekit' => '1'])
        ->assertOk()->assertExactJson(['status' => 'unlinked']);
    expect(DB::table('social_links')->where('user_id', 3)->count())->toBe(0);
    $this->postJson('/_xk/profile/social/unlink', ['provider' => 'telegram', 'values' => ['current_password' => 'pass-word-member']], ['X-Xitekit' => '1'])->assertStatus(403);
    Auth::logout();
    $this->postJson('/_xk/profile/social/unlink', ['provider' => 'telegram', 'values' => []], ['X-Xitekit' => '1'])->assertStatus(401);
});

it('removes the links on a password reset, not on a change', function (): void {
    event(new PasswordChanged(User::query()->findOrFail(3), false));
    expect(DB::table('social_links')->where('user_id', 3)->count())->toBe(1);
    event(new PasswordChanged(User::query()->findOrFail(3), true));
    expect(DB::table('social_links')->where('user_id', 3)->count())->toBe(0);
    event(new PasswordReset(User::query()->findOrFail(6)));
    expect(DB::table('social_links')->where('user_id', 6)->count())->toBe(0)
        ->and(lastEvent($this))->toBe([6, 'LinksRemoved', null]);
});

it('links nothing for a session that changed, ended or reset since the intent', function (string $change): void {
    socialSignIn($this, 3);
    socialLink($this)->assertOk();
    $this->claims = ['sub' => 'google-sub-new'];
    $query = socialStart($this);
    if ($change === 'session id') {
        $this->withCookie((string) config('session.cookie'), str_repeat('b', 40));
    } elseif ($change === 'password reset') {
        DB::table('users')->where('id', 3)->update(['password' => Hash::make('pass-word-other')]);
        // The next request reads the actor afresh.
        Auth::forgetGuards();
    } elseif ($change === 'factor change') {
        // Another session of the actor links or unlinks: this one ends.
        $other = Request::create('/');
        $other->setLaravelSession(new Store('other', new ArraySessionHandler(1)));
        app(TwoFactor::class)->endOtherSessions($other, User::query()->findOrFail(3));
    } else {
        Auth::logout();
    }
    socialCallback($this, $query)->assertStatus(303)->assertHeader('Location', '/profile/social');
    expect(DB::table('social_links')->where('subject', 'google-sub-new')->exists())->toBeFalse();
})->with(['session id', 'password reset', 'factor change', 'guest']);

it('refuses a Telegram link without two-factor, an intent of another provider and a refused identity', function (): void {
    socialSignIn($this, 3);
    DB::table('social_links')->where('user_id', 3)->delete();
    expect(app(SocialAuth::class)->state(User::query()->findOrFail(3))->provider('telegram')?->offers(SocialAction::Link))->toBeFalse();
    socialLink($this, 'telegram')->assertStatus(403);
    socialLink($this)->assertOk();
    $this->get('/auth/telegram/redirect')->assertStatus(303)->assertHeader('Location', '/dashboard');
    $this->get('/auth/google/redirect')->assertStatus(303)->assertHeader('Location', '/dashboard');
    Http::assertNothingSent();
});

it('throttles starts and logs refusals without the subject', function (): void {
    Log::spy();
    $this->claims = ['sub' => 'google-sub-unknown'];
    socialRefused(socialCallback($this, socialStart($this)));
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context === ['provider' => 'google', 'reason' => 'unknown_identity', 'detail' => '']
        && ! str_contains($message.json_encode($context), 'google-sub-unknown'));
    $query = socialStart($this);
    $this->get("/auth/google/callback?state={$query['state']}&error=server_error")->assertStatus(303)->assertHeader('Location', '/login');
    expect(lastEvent($this))->toBe([null, 'SignInRefused', 'provider']);
    foreach (range(3, SocialAuth::PER_ADDRESS_PER_MINUTE) as $_) {
        $this->get('/auth/google/redirect')->assertStatus(302);
    }
    $this->get('/auth/google/redirect')->assertStatus(429)->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store');
});

it('refuses an identity the application does not allow', function (): void {
    $social = SocialAuth::make(new class extends SocialAccounts
    {
        public function find(string $provider, string $subject): ?Authenticatable
        {
            return User::query()->find(4);
        }

        public function identities(Authenticatable $user): array
        {
            return [];
        }

        public function link(Authenticatable $user, SocialIdentity $identity): LinkOutcome
        {
            return LinkOutcome::Linked;
        }

        public function unlink(Authenticatable $user, string $provider): UnlinkOutcome
        {
            return UnlinkOutcome::NotLinked;
        }

        public function active(Authenticatable $user): bool
        {
            return true;
        }

        public function allows(Authenticatable $user, SocialIdentity $identity): bool
        {
            return $identity->hostedDomain === 'example.test';
        }

        public function unlinkAll(Authenticatable $user): void {}
    }, app(TwoFactor::class), '/login', '/profile/social', '/dashboard')->provider(Provider::google('/auth/google/redirect'));
    expect(app(SocialAuth::class))->toBe($social);
    Route::middleware('web')->get('/hd/{provider}/redirect', fn (Request $request, string $provider) => $social->start($request, $provider));
    Route::middleware('web')->get('/hd/{provider}/callback', fn (Request $request, string $provider) => $social->callback($request, $provider));
    $start = fn () => socialUrl((string) $this->get('/hd/google/redirect')->headers->get('Location'));
    $query = $start();
    $this->nonce = $query['nonce'];
    $this->claims = ['hd' => 'other.example.test'];
    socialRefused($this->get("/hd/google/callback?state={$query['state']}&code=c"));
    $query = $start();
    $this->nonce = $query['nonce'];
    $this->claims = ['hd' => 'example.test'];
    $this->get("/hd/google/callback?state={$query['state']}&code=c")->assertStatus(303)->assertHeader('Location', '/dashboard');
});

it('checks the claims of an ID token', function (): void {
    $now = 1_800_000_000;
    $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'client', 'sub' => '1234', 'exp' => $now + 3600, 'iat' => $now - 10];
    $check = fn (array $changes): ?string => Claims::problem([...$claims, ...$changes], OpenIdClient::GOOGLE_ISSUERS, 'client', $now);
    expect($check([]))->toBeNull()
        ->and($check(['iss' => 'https://accounts.google.com.evil']))->toBe('iss')
        ->and($check(['aud' => 'someone-else']))->toBe('aud')
        ->and($check(['aud' => ['client', 'other']]))->toBe('aud')
        ->and($check(['aud' => ['client', 'other'], 'azp' => 'client']))->toBeNull()
        ->and($check(['aud' => ['client', 'other'], 'azp' => 'other']))->toBe('aud')
        ->and($check(['azp' => 'other']))->toBe('azp')
        ->and($check(['exp' => $now - Claims::SKEW_SECONDS - 1]))->toBe('exp')
        ->and($check(['iat' => $now + Claims::SKEW_SECONDS + 1]))->toBe('iat')
        ->and($check(['sub' => ' ']))->toBe('sub')
        ->and($check(['sub' => 1234]))->toBe('sub')
        ->and(Claims::problem([], OpenIdClient::GOOGLE_ISSUERS, 'client', $now))->toBe('iss')
        ->and(Claims::problem($claims, OpenIdClient::GOOGLE_ISSUERS, '', $now))->toBe('no client id')
        ->and(Claims::maskEmail('sasha@example.test'))->toBe("s\u{2022}\u{2022}\u{2022}@example.test")
        ->and(print_r(new SocialIdentity('google', '109876543210', 'Google'), true))->not->toContain('109876543210');
    foreach (['scope', 'STATE', 'response_mode', 'Nonce', 'redirect_uri'] as $name) {
        expect(fn () => Provider::telegram('/auth/telegram/redirect')->parameter($name, 'x'))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => Provider::google('/_xk/auth/google'))->toThrow(InvalidArgumentException::class)
        ->and(Provider::google('/auth/google/redirect')->parameter('hl', 'uk')->parameters())->toBe(['prompt' => 'select_account', 'hl' => 'uk']);
});

it('refuses weak or ambiguous keys', function (): void {
    $small = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
    $claims = ['sub' => 'x'];
    expect(Jwks::verify(socialToken($claims, $small, 'RS256', ['kid' => 'k']), ['keys' => [socialJwk($small, 'k')]]))->toBe('key')
        ->and(Jwks::verify(socialToken($claims, $this->rsa, 'RS256', ['kid' => 'k']), ['keys' => [socialJwk($this->rsa, 'k'), socialJwk($this->rsa, 'k')]]))->toBe('duplicate kid')
        ->and(Jwks::verify(socialToken($claims, $this->rsa, 'RS256'), ['keys' => [socialJwk($this->rsa, 'a'), socialJwk($this->rsa, 'b')]]))->toBe(Jwks::UNKNOWN_KEY)
        ->and(Jwks::verify(socialToken($claims, $this->rsa, 'RS256', ['kid' => 'k']), ['keys' => [[...socialJwk($this->rsa, 'k'), 'use' => 'enc']]]))->toBe(Jwks::UNKNOWN_KEY)
        ->and(Jwks::verify(socialToken($claims, $this->rsa, 'RS256', ['kid' => 'k']), ['keys' => [socialJwk($this->rsa, 'k')]]))->toBe($claims)
        ->and(Jwks::verify(socialToken($claims, $this->rsa, 'RS256', ['kid' => 'k']), ['keys' => [[...socialJwk($this->rsa, 'k'), 'e' => 'AQ']]]))->toBe('key')
        ->and(Jwks::verify(socialToken($claims, $this->rsa, 'RS256', ['kid' => 'k']).'x', ['keys' => [socialJwk($this->rsa, 'k')]]))->toBe('signature encoding')
        ->and(Jwks::verify('a.b', ['keys' => []]))->toBe('token shape');
});
