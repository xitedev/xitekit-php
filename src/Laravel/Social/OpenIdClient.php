<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The OpenID Connect code flow of the built-in providers: the authorization URL (state, PKCE
 * S256 and, for Google, a nonce, kept in the flow record, never in a cookie), the code exchange
 * and the ID token's checks. Endpoints are fixed: no runtime discovery, and no key URL from a
 * token header is ever read. Google's ID token comes straight from its token endpoint over TLS
 * (OpenID Connect Core 3.1.3.7), so its claims are checked without its signature; Telegram's is
 * checked against Telegram's keys first.
 *
 * @internal
 */
final class OpenIdClient
{
    public const string GOOGLE_AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const string GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** @var list<string> */
    public const array GOOGLE_ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    public const string TELEGRAM_ISSUER = 'https://oauth.telegram.org';

    public const string TELEGRAM_AUTHORIZE_URL = 'https://oauth.telegram.org/auth';

    public const string TELEGRAM_TOKEN_URL = 'https://oauth.telegram.org/token';

    public const string TELEGRAM_JWKS_URL = 'https://oauth.telegram.org/.well-known/jwks.json';

    /** The only scopes asked of Telegram (D215 item 3: never `phone`). */
    public const string TELEGRAM_SCOPES = 'openid profile';

    public const string GOOGLE_SCOPES = 'openid email profile';

    private const int JWKS_SECONDS = 60 * 60;

    /** A token signed by a key not in the kept set refetches the keys at most once a minute. */
    private const int REFETCH_SECONDS = 60;

    /** After a failed fetch of the keys, callbacks are refused at once for this long. */
    private const int DOWN_SECONDS = 5;

    private const string JWKS_KEY = 'xksoc:jwks:telegram';

    private const int BODY_LIMIT = 64 * 1024;

    private function __construct() {}

    /**
     * A new login (kept in the flow record) and the provider's authorization URL for it.
     *
     * @return array{array{state: string, verifier: string, nonce: ?string, callback: string}, string}
     */
    public static function begin(Provider $provider, ProviderClient $client): array
    {
        $google = $provider->kind === ProviderKind::Google;
        $login = [
            'state' => bin2hex(random_bytes(32)),
            'verifier' => bin2hex(random_bytes(32)),
            'nonce' => $google ? bin2hex(random_bytes(16)) : null,
            'callback' => $client->redirect,
        ];
        $query = [
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect,
            'response_type' => 'code',
            'scope' => $google ? self::GOOGLE_SCOPES : self::TELEGRAM_SCOPES,
            'state' => $login['state'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $login['verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if ($login['nonce'] !== null) {
            $query['nonce'] = $login['nonce'];
        }
        $base = $google ? self::GOOGLE_AUTHORIZE_URL : self::TELEGRAM_AUTHORIZE_URL;

        return [$login, $base.'?'.http_build_query([...$query, ...$provider->parameters()], '', '&', PHP_QUERY_RFC3986)];
    }

    /**
     * The identity of a callback: its `state` matched against the login, the code exchanged, the
     * ID token checked.
     *
     * @param  array<array-key, mixed>|null  $login
     * @return array{id: string, nickname: ?string, verifiedEmail: ?string, hostedDomain: ?string}
     *
     * @throws Unvouched
     */
    public static function finish(Request $request, ?array $login, Provider $provider, ProviderClient $client, int $now): array
    {
        $raw = $request->server('QUERY_STRING', '');
        $query = self::query(is_string($raw) ? $raw : '');
        $state = $query['state'] ?? null;
        $error = $query['error'] ?? null;
        $code = $query['code'] ?? null;
        if ($login === null || ! is_string($login['state'] ?? null) || ! is_string($login['verifier'] ?? null) || ! is_string($login['callback'] ?? null)) {
            throw Unvouched::provider('no login');
        }
        // The state first: an answer without this browser's state answers no start of it, a cancel included.
        if (! is_string($state) || ! hash_equals($login['state'], $state)) {
            throw Unvouched::provider('state');
        }
        if ($error !== null) {
            if ($error === 'access_denied') {
                throw Unvouched::denied();
            }

            throw Unvouched::provider('callback error '.substr((string) preg_replace('/[^A-Za-z0-9_]/', '', $error), 0, 40));
        }
        if (! is_string($code) || $code === '') {
            throw Unvouched::provider('no code');
        }
        $google = $provider->kind === ProviderKind::Google;
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $login['callback'],
            'client_id' => $client->id,
            'code_verifier' => $login['verifier'],
        ];
        $http = self::http();
        if ($google) {
            $form['client_secret'] = $client->secret;
        } else {
            // RFC 6749 section 2.3.1: both parts form-urlencoded before Basic.
            $http = $http->withBasicAuth(urlencode($client->id), urlencode($client->secret));
        }
        $token = self::idToken(self::send(static fn () => $http->asForm()->post($google ? self::GOOGLE_TOKEN_URL : self::TELEGRAM_TOKEN_URL, $form), 'token endpoint'));
        if ($google) {
            $claims = self::payload($token) ?? throw Unvouched::claims('token payload');
            $problem = Claims::problem($claims, self::GOOGLE_ISSUERS, $client->id, $now);
            if ($problem === null && (! is_string($login['nonce'] ?? null) || ! is_string($claims['nonce'] ?? null) || ! hash_equals($login['nonce'], $claims['nonce']))) {
                $problem = 'nonce';
            }
        } else {
            $claims = self::verifiedTelegram($token);
            $problem = Claims::problem($claims, [self::TELEGRAM_ISSUER], $client->id, $now);
        }
        if ($problem !== null) {
            throw Unvouched::claims($problem);
        }
        $email = $google && ($claims['email_verified'] ?? null) === true && is_string($claims['email'] ?? null) ? $claims['email'] : null;

        return [
            'id' => is_string($claims['sub'] ?? null) ? $claims['sub'] : '',
            'nickname' => ! $google && is_string($claims['preferred_username'] ?? null) ? $claims['preferred_username'] : null,
            'verifiedEmail' => $email,
            'hostedDomain' => $google && is_string($claims['hd'] ?? null) ? $claims['hd'] : null,
        ];
    }

    /**
     * The callback's query: each name once (a repeated `state`, `code` or `error` refuses it).
     *
     * @return array<string, string>
     *
     * @throws Unvouched
     */
    private static function query(string $raw): array
    {
        $out = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = rawurldecode(str_replace('+', ' ', $name));
            if (in_array($name, ['state', 'code', 'error'], true)) {
                if (array_key_exists($name, $out)) {
                    throw Unvouched::provider('repeated parameter');
                }
                $out[$name] = rawurldecode(str_replace('+', ' ', $value));
            }
        }

        return $out;
    }

    private static function http(): PendingRequest
    {
        return Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->acceptJson();
    }

    /**
     * @param  callable(): Response  $call
     *
     * @throws Unvouched
     */
    private static function send(callable $call, string $what): Response
    {
        try {
            $response = $call();
        } catch (Throwable) {
            throw Unvouched::provider("{$what} unreachable");
        }
        if (! $response->successful()) {
            throw Unvouched::provider("{$what} HTTP {$response->status()}");
        }
        if (strlen($response->body()) > self::BODY_LIMIT) {
            throw Unvouched::provider("{$what} answer too large");
        }

        return $response;
    }

    /** @throws Unvouched */
    private static function idToken(Response $response): string
    {
        $body = json_decode($response->body(), true, 16);
        if (! is_array($body)) {
            throw Unvouched::provider('token answer not JSON');
        }

        return is_string($body['id_token'] ?? null) ? $body['id_token'] : throw Unvouched::provider('no id_token');
    }

    /** @return array<array-key, mixed>|null */
    private static function payload(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[1]) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $value = $bytes === false ? null : json_decode($bytes, true, 32);

        return is_array($value) && ! array_is_list($value) ? $value : null;
    }

    /**
     * The claims of a Telegram ID token after its signature is checked against the kept keys
     * (refetched once for a new key).
     *
     * @return array<array-key, mixed>
     *
     * @throws Unvouched
     */
    private static function verifiedTelegram(string $token): array
    {
        $kept = Cache::get(self::JWKS_KEY);
        $fetched = ! is_array($kept);
        $keys = $fetched ? self::fetchKeys() : $kept;
        $claims = Jwks::verify($token, $keys);
        if ($claims === Jwks::UNKNOWN_KEY && ! $fetched && Cache::add(self::JWKS_KEY.':refetch', true, self::REFETCH_SECONDS)) {
            try {
                $keys = self::fetchKeys();
            } catch (Unvouched $failed) {
                // A failed refetch does not hold back the next one for a minute.
                Cache::forget(self::JWKS_KEY.':refetch');

                throw $failed;
            }
            $claims = Jwks::verify($token, $keys);
        }

        return is_array($claims) ? $claims : throw Unvouched::claims($claims);
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws Unvouched
     */
    private static function fetchKeys(): array
    {
        if (Cache::has(self::JWKS_KEY.':down')) {
            throw Unvouched::provider('keys endpoint down');
        }
        try {
            $body = json_decode(self::send(static fn () => self::http()->get(self::TELEGRAM_JWKS_URL), 'keys')->body(), true, 16);
            if (! is_array($body) || ! is_array($body['keys'] ?? null) || ! array_is_list($body['keys'])) {
                throw Unvouched::provider('keys not a set');
            }
        } catch (Unvouched $failed) {
            Cache::put(self::JWKS_KEY.':down', true, self::DOWN_SECONDS);

            throw $failed;
        }
        Cache::put(self::JWKS_KEY, $body, self::JWKS_SECONDS);

        return $body;
    }
}
