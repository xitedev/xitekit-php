<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\ConsentResponse;
use Xite\Xitekit\Core\Auth\ConsentState;
use Xite\Xitekit\Core\Auth\McpClient as ShownClient;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Auth\McpReauth;
use Xite\Xitekit\Core\Mcp\OAuth\Authorize;
use Xite\Xitekit\Core\Mcp\OAuth\AuthorizeError;
use Xite\Xitekit\Core\Mcp\OAuth\ClientAndRedirect;
use Xite\Xitekit\Core\Mcp\OAuth\MatchedRedirect;
use Xite\Xitekit\Core\Mcp\OAuth\OAuthError;
use Xite\Xitekit\Core\Mcp\OAuth\OAuthErrorCode;
use Xite\Xitekit\Core\Mcp\OAuth\Params;
use Xite\Xitekit\Core\Mcp\OAuth\Redirect;
use Xite\Xitekit\Core\Mcp\OAuth\Uri;
use Xite\Xitekit\Core\Mcp\TokenSecret;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\Http\Middleware\TwoFactorGuard;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Protocol;
use Xite\Xitekit\Laravel\SignUps;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * The front channel of the authorization server (D241, D243 items 3 and 4): `GET
 * /oauth/authorize`, the consent page and its decision, for the signed-in actor of the `web`
 * group. Until the redirect URI is trusted (a known, enabled client that registered it, on an
 * allowed host) every refusal is an error page; later refusals go back to the agent.
 */
final readonly class McpConsent
{
    /** How long a stored authorization request waits for the decision. */
    public const int REQUEST_SECONDS = 600;

    /** Requests pending per login session; the oldest beyond are dropped. */
    public const int PENDING_PER_SESSION = 5;

    /** Authorization requests per actor and minute: each may fetch a client metadata document. */
    public const int AUTHORIZE_PER_MINUTE = 20;

    /** The answer to a decision on a request that is gone. */
    public const string EXPIRED = 'This authorization request has expired. Start again in the app.';

    /** A random value of the login session; its hash binds stored requests to the session. */
    private const string SESSION_BINDING = 'xitekit.mcp.consent.binding';

    /** The id of the request the consent page shows: the latest one. */
    private const string SESSION_CURRENT = 'xitekit.mcp.consent.current';

    private const int MAX_QUERY_BYTES = 8192;

    private const int MAX_ID_BYTES = 64;

    private McpClients $clients;

    private McpGrants $grants;

    private McpReauthentication $reauth;

    public function __construct(private McpServer $server, private McpDatabase $db = new McpDatabase)
    {
        $this->clients = new McpClients($db);
        $this->grants = new McpGrants($db);
        $this->reauth = new McpReauthentication($server->app());
    }

    /**
     * `GET /oauth/authorize` of `$user`: stores a valid request for 10 minutes (5 pending per
     * login session) and sends the browser to {@see McpApp::consentUrl()} with `303`. `403`
     * while impersonated or for an actor without MCP access (before any fetch), `429` past
     * {@see AUTHORIZE_PER_MINUTE}, `400` until the redirect URI is trusted, then a redirect to
     * the agent with `error`, `state` and `iss`. An Inertia visit gets `409` with
     * `X-Inertia-Location`, so the page loads as a full document.
     */
    public function authorize(Request $request, Authenticatable $user): Response
    {
        $app = $this->server->app();
        $this->refuseActor($request, $user);
        if ($request->hasHeader('X-Inertia')) {
            // The path and query only, never an origin taken from `Host`.
            $location = $request->getRequestUri();

            return self::fullLoad(str_starts_with($location, '/') && ! str_starts_with($location, '//') ? $location : '/');
        }
        $owner = $this->owner($user);
        if ($app->maxLevel($user)->level() === null) {
            self::refuse(403);
        }
        $key = 'xkmcp:authorize:'.$owner->key();
        try {
            SignUps::limitOnce($key, self::AUTHORIZE_PER_MINUTE, 60);
        } catch (TooManyRequestsHttpException) {
            self::refuse(429);
        }
        $query = Tables::raw($request);
        if (strlen($query) > self::MAX_QUERY_BYTES) {
            self::refuse(400);
        }
        try {
            $params = Params::parse($query);
        } catch (OAuthError) {
            self::refuse(400);
        }
        $asked = Authorize::clientAndRedirect($params);
        if (! $asked instanceof ClientAndRedirect) {
            self::refuse(400);
        }
        $client = $this->client($asked->clientId);
        if ($client === null || $client->isDisabled() || ! $this->redirectHostAllowed($asked->redirect)) {
            self::refuse(400);
        }
        $matched = Authorize::match($asked, $client->redirectUris);
        if (! $matched instanceof MatchedRedirect) {
            self::refuse(400);
        }
        $issuer = $this->server->issuer();
        try {
            $checked = Authorize::validate($params, $matched, $this->server->resource(), $this->server->allowHttp());
        } catch (AuthorizeError $refused) {
            return self::private(new RedirectResponse(Authorize::errorRedirect($matched->redirect, $refused->error, $refused->state, $issuer), 303));
        }
        $id = TokenSecret::randomText();
        $sessionHash = TokenSecret::hashOf($this->binding($request));
        $now = McpTokens::clock();
        $this->db->transaction(function () use ($id, $sessionHash, $owner, $client, $checked, $now): void {
            $this->db->table(McpTables::REQUESTS)->insert([
                'request_hash' => TokenSecret::hashOf($id), 'session_hash' => $sessionHash, 'owner_key' => $owner->key(),
                'client_ref' => $client->id, 'redirect_uri' => $checked->redirectUri, 'code_challenge' => $checked->codeChallenge,
                'resource' => $checked->resource, 'state' => $checked->state, 'level' => $checked->requested->value,
                'created_at' => $now, 'expires_at' => $now + self::REQUEST_SECONDS,
            ]);
            $stale = $this->db->table(McpTables::REQUESTS)->where('session_hash', $sessionHash)->whereNull('used_at')
                ->orderByDesc('id')->offset(self::PENDING_PER_SESSION)->limit(1000)->pluck('id')->all();
            if ($stale !== []) {
                $this->db->table(McpTables::REQUESTS)->whereIn('id', $stale)->delete();
            }
        });
        $request->session()->put(self::SESSION_CURRENT, $id);

        return self::private(new RedirectResponse(self::checkedConsentUrl($app->consentUrl()), 303));
    }

    /**
     * The consent page (`auth.consent`) of the request {@see authorize()} stored last in this
     * session: `no-store`, `no-referrer`, `X-Frame-Options: DENY`. A missing, spent or expired
     * request, or one of another actor or session, is a `400` page; `403` while impersonated or
     * for an actor without MCP access.
     */
    public function page(Request $request, Authenticatable $user): Response
    {
        $app = $this->server->app();
        $this->refuseActor($request, $user);
        if ($request->hasHeader('X-Inertia')) {
            // Always a full document, so its frame headers apply.
            return self::fullLoad(self::checkedConsentUrl($app->consentUrl()));
        }
        $owner = $this->owner($user);
        $id = $request->session()->get(self::SESSION_CURRENT);
        $stored = is_string($id) ? $this->pending($request, $id, $owner) : null;
        if ($stored === null) {
            self::refuse(400);
        }
        [$client, $redirect] = $this->usable($stored) ?? self::refuse(400);
        $kind = $this->reauth->kind($user);
        $max = $this->grantable($app->maxLevel($user), $kind, $this->reauth->recentSignin($request)) ?? self::refuse(403);
        $requested = $stored->level;
        $loopbackOnly = $redirect->loopback && array_all($client->redirectUris, static function (string $uri): bool {
            $registered = Redirect::check($uri);

            return $registered instanceof Redirect && $registered->loopback;
        });
        $state = ConsentState::of($id, $this->shown($client, $redirect), $redirect->hostDisplay(), $app->account($user), $max, $requested)
            ->loopbackOnly($loopbackOnly)
            ->grantDays($app->grantDays());
        if ($state->problem() !== null) {
            // A name or host the page cannot show.
            Log::info('xitekit: MCP consent state refused', ['problem' => $state->problem()]);
            self::refuse(400);
        }
        $request->attributes->set(SecurityHeaders::DENY_FRAMING, true);
        $response = Pages::render(Page::form(AuthForms::consent($state, $kind)), $request)->toResponse($request);
        $response->headers->set('X-Frame-Options', 'DENY');

        return self::private($response);
    }

    /**
     * `POST` {@see AuthForms::AUTH_CONSENT}: a plain-JSON call (`X-Xitekit: 1`; `400` with
     * `X-Inertia`) of the signed-in actor (`401`), `403` while impersonated. A request that is
     * missing, spent, expired, not this actor's and session's, or whose client or redirect host
     * is no longer allowed is a `409`; a failed re-authentication or a level the actor may not
     * approve is a `422` (or `429`) that leaves the request unspent. Approve makes a pending
     * grant and a code; deny spends the request. Both answer `{redirect}`, `no-store`.
     */
    public function decision(Request $request, ?Authenticatable $user): Response
    {
        if ($request->hasHeader('X-Inertia') || trim((string) $request->header(Protocol::HEADER)) !== '1') {
            return self::private(new JsonResponse(['message' => 'Bad Request'], 400));
        }
        if ($user === null) {
            return self::private(new JsonResponse(['message' => 'Unauthenticated.'], 401));
        }
        $app = $this->server->app();
        if ($app->impersonated($request) || ! $this->passedTwoFactor($request, $user)) {
            return self::private(new JsonResponse(['message' => 'This action is unauthorized.'], 403));
        }
        $owner = $this->owner($user);
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $id = $body['request'] ?? null;
        $stored = is_string($id) ? $this->pending($request, $id, $owner) : null;
        $usable = $stored === null ? null : $this->usable($stored);
        if ($stored === null || $usable === null) {
            return self::expired();
        }
        [$client, $redirect] = $usable;
        $issuer = $this->server->issuer();
        $state = $stored->state;
        $back = static fn (OAuthErrorCode $code, string $description): string => Authorize::errorRedirect($redirect, new OAuthError($code, $description), $state, $issuer);

        $decision = $body['decision'] ?? null;
        if ($decision === 'deny') {
            if (! $this->spend($stored)) {
                return self::expired();
            }
            $this->audit(new OAuthAudit('mcp.oauth.denied', $owner, $client->clientId));
            $location = $back(OAuthErrorCode::AccessDenied, 'the user denied the request');
        } elseif ($decision === 'approve') {
            $level = is_string($body['level'] ?? null) ? McpLevel::tryFrom($body['level']) : null;
            if ($level === null) {
                return self::private(McpReauthentication::unprocessable('level', 'Choose a level.'));
            }
            $kind = $this->reauth->kind($user);
            $recent = $this->reauth->recentSignin($request);
            if ($kind === McpReauth::Signin && $level !== McpLevel::Read && ! $recent) {
                return self::private(McpReauthentication::unprocessable('level', McpReauthentication::SIGN_IN_AGAIN));
            }
            $max = $this->grantable($app->maxLevel($user), $kind, $recent);
            if ($max === null || ! $level->atMost($max)) {
                return self::private(McpReauthentication::unprocessable('level', 'This level is not allowed for your account.'));
            }
            if ($level !== McpLevel::Read) {
                $values = is_array($body['values'] ?? null) ? array_filter($body['values'], is_string(...), ARRAY_FILTER_USE_KEY) : [];
                $refused = $this->reauth->check($request, $user, $kind, $values);
                if ($refused !== null) {
                    return self::private($refused);
                }
            }
            if (! $this->spend($stored)) {
                return self::expired();
            }
            try {
                $issued = $this->grants->approve(new Approval($owner, $client, $level, $stored->resource, $stored->redirectUri,
                    $stored->codeChallenge, $app->grantDays(), $request->ip()));
            } catch (Throwable $failure) {
                report($failure);
                $issued = null;
            }
            if ($issued instanceof IssuedCode) {
                $this->audit(new OAuthAudit('mcp.oauth.authorized', $owner, $client->clientId, $issued->grantId, $level));
                $location = Authorize::codeRedirect($redirect, $issued->code->expose(), $state, $issuer);
            } elseif ($issued === GrantRefusal::TooMany) {
                $location = $back(OAuthErrorCode::AccessDenied, 'the account holds too many connections');
            } elseif ($issued === GrantRefusal::BadRequest || $issued === GrantRefusal::Disabled) {
                return self::expired();
            } else {
                $location = $back(OAuthErrorCode::ServerError, 'the authorization could not be stored');
            }
        } else {
            return self::private(McpReauthentication::unprocessable('decision', 'Approve or deny.'));
        }

        return self::private(new JsonResponse(ConsentResponse::redirectTo($location)->toArray(), 200, [], JSON_UNESCAPED_SLASHES));
    }

    /**
     * The client as the consent page and the profile show it: its name, the host of its metadata
     * document (else of `$redirect`), verified when both that host and the `https` redirect host
     * are {@see McpApp::trustedClientHosts()} (D243 item 4), decided on every load.
     */
    public function shown(McpClient $client, Redirect $redirect): ShownClient
    {
        $document = $client->kind === 'cimd' ? Uri::clientDocumentUrl($client->clientId) : null;
        $host = $document?->getAsciiHost() ?? $redirect->hostDisplay();
        $trusted = $this->server->app()->trustedClientHosts();
        $isTrusted = static fn (string $name): bool => array_any($trusted, static fn (string $item): bool => strcasecmp($item, $name) === 0);
        $verified = $document !== null && ! $redirect->loopback && str_starts_with($redirect->text(), 'https://')
            && $isTrusted($host) && $isTrusted($redirect->hostDisplay());

        return ShownClient::of($client->name, $host, $verified);
    }

    /** The client `$clientId` names: a metadata document fetched (or kept), else a stored client that is not one. */
    private function client(string $clientId): ?McpClient
    {
        $url = Uri::clientDocumentUrl($clientId);
        if ($url !== null) {
            $client = $this->clients->cimdClient($this->server->app(), $url);
            if (! $client instanceof McpClient) {
                Log::info('xitekit: MCP client document refused', ['refusal' => $client->name]);

                return null;
            }

            return $client;
        }
        $client = $this->clients->find($clientId);

        return $client !== null && $client->kind !== 'cimd' ? $client : null;
    }

    /**
     * Loopback always; an `https` host only when {@see McpApp::redirectHosts()} lists it
     * (exactly, case-insensitive) or lists nothing.
     */
    private function redirectHostAllowed(Redirect $redirect): bool
    {
        if ($redirect->loopback) {
            return true;
        }
        $hosts = $this->server->app()->redirectHosts();
        $host = $redirect->hostDisplay();

        return $hosts === null || array_any($hosts, static fn (string $allowed): bool => strcasecmp($allowed, $host) === 0);
    }

    /**
     * The stored request's client and redirect while both may still be used: the client
     * enabled and still registering the redirect URI, its host still allowed.
     *
     * @return ?array{McpClient, Redirect}
     */
    private function usable(ConsentRequest $stored): ?array
    {
        $client = $this->clients->findByRef($stored->clientRef);
        $redirect = Redirect::check($stored->redirectUri);
        if ($client === null || $client->isDisabled() || ! $redirect instanceof Redirect || ! $this->redirectHostAllowed($redirect)) {
            return null;
        }
        // A document fetched again since may have dropped the redirect URI.
        $registered = array_any($client->redirectUris, static fn (string $uri): bool => Uri::redirectMatches($uri, $stored->redirectUri));

        return $registered ? [$client, $redirect] : null;
    }

    /** The stored request `$id` when it is unspent, unexpired, the actor's and this session's. */
    private function pending(Request $request, string $id, Owner $owner): ?ConsentRequest
    {
        $binding = $request->session()->get(self::SESSION_BINDING);
        if (! is_string($binding) || $id === '' || strlen($id) > self::MAX_ID_BYTES) {
            return null;
        }
        $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::REQUESTS)
            ->where('request_hash', TokenSecret::hashOf($id))->first());
        $stored = $row === null ? null : ConsentRequest::fromRow($row);
        if ($stored === null || $stored->used || $stored->expiresAt <= McpTokens::clock()
            || ! hash_equals($stored->ownerKey, $owner->key())
            || ! hash_equals($stored->sessionHash, TokenSecret::hashOf($binding))) {
            return null;
        }

        return $stored;
    }

    /** Spends the stored request; false when another decision spent it first. */
    private function spend(ConsentRequest $stored): bool
    {
        return $this->db->run(fn (): int => $this->db->table(McpTables::REQUESTS)->where('id', $stored->id)->whereNull('used_at')
            ->update(['used_at' => McpTokens::clock()])) > 0;
    }

    /**
     * The highest level the actor may approve: the cap, and only `read` for an actor without
     * password or two-factor whose primary sign-in is older than 5 minutes (D241 item 3).
     */
    private function grantable(McpMaxLevel $cap, McpReauth $kind, bool $recentSignin): ?McpLevel
    {
        $level = $cap->level();
        if ($level === null) {
            return null;
        }

        return $kind === McpReauth::Signin && ! $recentSignin ? McpLevel::Read : $level;
    }

    /** The session's binding value, made on first use. */
    private function binding(Request $request): string
    {
        $binding = $request->session()->get(self::SESSION_BINDING);
        if (is_string($binding) && $binding !== '') {
            return $binding;
        }
        $binding = TokenSecret::randomText();
        $request->session()->put(self::SESSION_BINDING, $binding);

        return $binding;
    }

    private function owner(Authenticatable $user): Owner
    {
        return Owner::of($this->server->app()->userType(), $user) ?? throw new LogicException('mcp: the actor\'s id is not a usable owner id');
    }

    /** `$url` when it is a plain local path (`/…` of unreserved characters and slashes), for {@see McpApp::consentUrl()}. */
    public static function checkedConsentUrl(string $url): string
    {
        if (preg_match('~^/(?!/)[A-Za-z0-9._\~/-]*$~D', $url) !== 1) {
            throw new LogicException('mcp: `consentUrl()` must be a local path');
        }

        return $url;
    }

    private function audit(OAuthAudit $entry): void
    {
        try {
            $this->server->app()->oauthAudit($entry);
        } catch (Throwable) {
            Log::error('xitekit: MCP OAuth audit failed');
        }
    }

    /**
     * Refuses an impersonated session (D243 item 7) and, when the container has a
     * {@see TwoFactor}, a session of an enrolled actor that has not passed its current factor
     * (D241 item 1: past the challenge and the enrollment guard, even where the application left
     * {@see TwoFactorGuard} off these routes).
     */
    private function refuseActor(Request $request, Authenticatable $user): void
    {
        if ($this->server->app()->impersonated($request) || ! $this->passedTwoFactor($request, $user)) {
            self::refuse(403);
        }
    }

    private function passedTwoFactor(Request $request, Authenticatable $user): bool
    {
        if (! app()->bound(TwoFactor::class)) {
            return true;
        }
        $twoFactor = app(TwoFactor::class);

        if ($twoFactor->store()->enrollment($user) === null) {
            // Not yet enrolled where the application requires it: the enrollment guard's case.
            return ! $twoFactor->mustEnroll($user);
        }

        return $twoFactor->sessionPassed($request, $user);
    }

    /** Ends the consent requests of the login session on `$session`: a new sign-in never inherits them. */
    public static function endLogin(Session $session): void
    {
        $session->forget([self::SESSION_BINDING, self::SESSION_CURRENT]);
    }

    /** An error page, `no-store` and `no-referrer` (its URL may hold the OAuth query). */
    private static function refuse(int $status): never
    {
        abort($status, '', ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    /** `409` with `X-Inertia-Location`: the Inertia client loads `$location` as a full document. */
    private static function fullLoad(string $location): Response
    {
        return self::private(new Response('', 409, ['X-Inertia-Location' => $location]));
    }

    private static function expired(): Response
    {
        return self::private(new JsonResponse(['message' => self::EXPIRED], 409));
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
