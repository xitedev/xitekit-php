<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Mcp\OAuth\ClientCredentials;
use Xite\Xitekit\Core\Mcp\OAuth\Metadata;
use Xite\Xitekit\Core\Mcp\OAuth\OAuthError;
use Xite\Xitekit\Core\Mcp\OAuth\OAuthErrorCode;
use Xite\Xitekit\Core\Mcp\OAuth\Params;
use Xite\Xitekit\Core\Mcp\OAuth\Pkce;
use Xite\Xitekit\Core\Mcp\OAuth\TokenRequest;
use Xite\Xitekit\Core\Mcp\OAuth\TokenResponse;
use Xite\Xitekit\Core\Mcp\TokenKind;
use Xite\Xitekit\Core\Mcp\TokenSecret;

/**
 * The authorization server's back channel (D243 items 3 and 5): the discovery documents, the
 * token endpoint and the revocation endpoint, outside the `web` group (no session, no CSRF),
 * registered by {@see McpServer::oauthRoutes()}.
 *
 * A code exchange and a refresh run in one transaction with the code or refresh token row
 * locked: of two concurrent requests one claims it, the other sees the claim. Notifications
 * and bookkeeping follow the commit and never fail the answer.
 */
final readonly class McpOAuth
{
    /**
     * Refused token and revocation requests from one address (an IPv6 /64) per minute before
     * any request from it answers `429`. Requests that succeed are never counted: hosted agents
     * share egress addresses.
     */
    public const int FAILURES_PER_MINUTE = 30;

    /** How long a spent refresh token, presented again by its client, gets the same pair. */
    public const int LEEWAY_SECONDS = McpTokens::LEEWAY_SECONDS;

    private McpTokens $tokens;

    private McpGrants $grants;

    private McpClients $clients;

    public function __construct(private McpServer $server, private McpDatabase $db = new McpDatabase)
    {
        $this->tokens = new McpTokens($db);
        $this->grants = new McpGrants($db);
        $this->clients = new McpClients($db);
    }

    /** RFC 8414 metadata, CORS-open, cached an hour. */
    public function authorizationServerMetadata(): Response
    {
        return self::publicDocument(Metadata::authorizationServer($this->server->issuer()));
    }

    /** RFC 9728 metadata, CORS-open, cached an hour. */
    public function protectedResourceMetadata(): Response
    {
        return self::publicDocument(Metadata::protectedResource($this->server->resource(), $this->server->issuer(), $this->server->app()->info()->name));
    }

    /** `POST /oauth/token`: the `authorization_code` and `refresh_token` grants (form-urlencoded, `no-store`). */
    public function token(Request $request): Response
    {
        $key = self::failureKey((string) $request->ip());
        $found = $this->backChannel($request, $key);
        if ($found instanceof Response) {
            return $found;
        }
        [$params, $credentials, $client] = $found;
        try {
            $parsed = TokenRequest::parse($params, $this->server->resource(), $this->server->allowHttp());
            $outcome = $parsed->refresh
                ? $this->refreshing($client, (string) $parsed->token->expose(), $parsed->requestedLevel)
                : $this->db->transaction(fn (): TokenOutcome => $this->exchange($client, (string) $parsed->token->expose(), (string) $parsed->redirectUri, (string) $parsed->codeVerifier?->expose()));
        } catch (OAuthError $error) {
            $outcome = TokenOutcome::refused($error);
        }
        foreach ($outcome->notices as [$grant, $audit, $event]) {
            $this->audit($audit);
            $this->tell($grant, $event);
        }
        if ($outcome->answer instanceof OAuthError) {
            self::countFailure($key);

            return self::oauthError($outcome->answer, $credentials->basic);
        }
        try {
            $this->clients->touch($client->id);
        } catch (Throwable) {
            Log::error('xitekit: MCP client bookkeeping failed');
        }

        return self::noStore(new JsonResponse($outcome->answer->toArray(), 200, [], JSON_UNESCAPED_SLASHES));
    }

    /**
     * `POST /oauth/revoke` (RFC 7009): an access or refresh token of the calling client ends
     * its whole grant; any other token answers `200` and nothing changes.
     */
    public function revoke(Request $request): Response
    {
        $key = self::failureKey((string) $request->ip());
        $found = $this->backChannel($request, $key);
        if ($found instanceof Response) {
            return $found;
        }
        [$params, $credentials, $client] = $found;
        try {
            $presented = TokenRequest::revoked($params);
        } catch (OAuthError $error) {
            self::countFailure($key);

            return self::oauthError($error, $credentials->basic);
        }
        if ($presented !== null) {
            $grantId = McpClient::number($this->db->run(fn (): mixed => $this->db->table(McpTables::TOKENS)
                ->where('token_hash', TokenSecret::hashOf((string) $presented->expose()))->whereIn('kind', ['access', 'refresh'])->value('grant_id')));
            $grant = $grantId === null ? null : $this->grants->find($grantId);
            if ($grant !== null && $grant->clientRef === $client->id && $this->grants->end($grant->id, 'client')) {
                $this->audit(new OAuthAudit('mcp.oauth.connection_ended', $grant->owner, $client->clientId, $grant->id, null, 'client_revoked'));
            }
        }

        return self::noStore(new Response('', 200));
    }

    /**
     * The throttle, the form body and the client authentication shared by the token and
     * revocation endpoints. Every refusal is counted against the address.
     *
     * @return array{Params, ClientCredentials, McpClient}|Response
     */
    private function backChannel(Request $request, string $key): array|Response
    {
        try {
            if (RateLimiter::tooManyAttempts($key, self::FAILURES_PER_MINUTE)) {
                return self::tooMany(max(1, RateLimiter::availableIn($key)));
            }
        } catch (Throwable) {
            // Fails closed: without the throttle, secrets, codes and refresh tokens could be guessed.
            Log::error('xitekit: MCP OAuth rate limiter failed');

            return self::oauthError(new OAuthError(OAuthErrorCode::TemporarilyUnavailable, 'try again later'), false);
        }
        $found = $this->readClient($request);
        if ($found instanceof Response) {
            self::countFailure($key);
        }

        return $found;
    }

    /** @return array{Params, ClientCredentials, McpClient}|Response */
    private function readClient(Request $request): array|Response
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));
        if ($type !== 'application/x-www-form-urlencoded') {
            return self::oauthError(OAuthError::invalidRequest('the body must be application/x-www-form-urlencoded'), false);
        }
        $authorization = $request->headers->all('authorization');
        if (count($authorization) > 1) {
            return self::oauthError(OAuthError::invalidRequest('one Authorization header'), false);
        }
        $authorization = is_string($authorization[0] ?? null) ? $authorization[0] : null;
        try {
            $params = Params::parse($request->getContent());
            $credentials = ClientCredentials::read($authorization, $params);
        } catch (OAuthError $error) {
            return self::oauthError($error, $authorization !== null);
        }
        // One description for every refusal: an unknown, a disabled and a wrongly
        // authenticated client look the same.
        $refused = self::oauthError(OAuthError::invalidClient('client authentication failed'), $credentials->basic);
        $client = $credentials->clientId === null ? null : $this->clients->find($credentials->clientId);
        if ($client === null || $client->isDisabled()) {
            return $refused;
        }
        $secret = $credentials->secret?->expose();
        $authenticated = $client->isConfidential()
            ? is_string($secret) && $this->clients->secretMatches($client, $secret)
            : $secret === null;

        return $authenticated ? [$params, $credentials, $client] : $refused;
    }

    /** The `authorization_code` grant, in a transaction. */
    private function exchange(McpClient $client, #[\SensitiveParameter] string $code, string $redirectUri, #[\SensitiveParameter] string $verifier): TokenOutcome
    {
        $row = $this->db->table(McpTables::CODES)->where('code_hash', TokenSecret::hashOf($code))->lockForUpdate()->first();
        $grant = $row === null ? null : $this->grants->find(McpClient::number($row->grant_id ?? null) ?? 0);
        if ($row === null || $grant === null || $grant->clientRef !== $client->id) {
            // Unknown, or another client's code: refused without spending it.
            return TokenOutcome::invalid();
        }
        $now = McpTokens::clock();
        // Spent here, whatever follows: a code is tried once. A code spent before is a replay,
        // and a replay ends the whole grant.
        $claimed = ($row->used_at ?? null) === null
            && $this->db->table(McpTables::CODES)->where('id', $row->id)->whereNull('used_at')->update(['used_at' => $now]) === 1;
        if (! $claimed) {
            $outcome = TokenOutcome::invalid();

            return $this->grants->end($grant->id, 'code_replay')
                ? $outcome->tell($grant, $client, new McpEvent(McpEventKind::ConnectionEnded, $client->name, null, 'code_replay'))
                : $outcome;
        }
        $challenge = is_string($row->code_challenge ?? null) ? $row->code_challenge : '';
        if ((McpClient::number($row->expires_at ?? null) ?? 0) <= $now
            || ! hash_equals(is_string($row->redirect_uri ?? null) ? $row->redirect_uri : '', $redirectUri)
            || ! Pkce::verify($verifier, $challenge)
            || $grant->revokedAt !== null || $grant->activatedAt !== null || $grant->expiresAt <= $now
            || $grant->owner->userType !== $this->server->app()->userType()
            || ! hash_equals($grant->resource, $this->server->resource())) {
            return TokenOutcome::invalid();
        }
        $level = $this->eligible($grant, $grant->level);
        if ($level === null) {
            return TokenOutcome::invalid();
        }
        $activated = $this->db->table(McpTables::GRANTS)->where('id', $grant->id)->whereNull('activated_at')->whereNull('revoked_at')
            ->update(['activated_at' => $now]);
        if ($activated !== 1) {
            return TokenOutcome::invalid();
        }
        $pair = $this->tokens->issuePair($grant, $grant->level, $this->refreshExpiry($grant, $grant->level, $now));

        return TokenOutcome::answered(self::answer($pair, $level))
            ->tell($grant, $client, new McpEvent(McpEventKind::Connected, $client->name, $level));
    }

    /**
     * The `refresh_token` grant: the grant row is looked up before the transaction and locked
     * as its first statement, then the token row. That is the order a level change takes, so
     * the two never interleave; and no plain read precedes the lock, so on MySQL (repeatable
     * read) every read after it sees what the request it waited for committed.
     */
    private function refreshing(McpClient $client, #[\SensitiveParameter] string $presented, ?McpLevel $asked): TokenOutcome
    {
        if (! TokenSecret::isShaped($presented, TokenKind::Refresh)) {
            return TokenOutcome::invalid();
        }
        $hash = TokenSecret::hashOf($presented);
        $grantId = McpClient::number($this->db->run(fn (): mixed => $this->db->table(McpTables::TOKENS)->where('token_hash', $hash)->where('kind', 'refresh')->value('grant_id')));
        if ($grantId === null) {
            return TokenOutcome::invalid();
        }

        return $this->db->transaction(function () use ($client, $hash, $grantId, $asked): TokenOutcome {
            $this->grants->lock($grantId);

            return $this->refresh($client, $hash, $grantId, $asked);
        });
    }

    /** The `refresh_token` grant, in the transaction holding the grant lock: rotation with reuse detection and a 30-second leeway for the client's own retry. */
    private function refresh(McpClient $client, string $hash, int $grantId, ?McpLevel $asked): TokenOutcome
    {
        $row = $this->db->table(McpTables::TOKENS)->where('token_hash', $hash)->where('kind', 'refresh')->where('grant_id', $grantId)->lockForUpdate()->first();
        $grant = $row === null ? null : $this->grants->find($grantId);
        if ($row === null || $grant === null) {
            return TokenOutcome::invalid();
        }
        if ($grant->clientRef !== $client->id) {
            // A refresh token in another client's hands leaked: end the grant.
            return $this->endForReuse($grant, $client, 'refresh_foreign_client');
        }
        $now = McpTokens::clock();
        if (! $grant->isLive($now) || $grant->owner->userType !== $this->server->app()->userType() || ! hash_equals($grant->resource, $this->server->resource())) {
            return TokenOutcome::invalid();
        }
        $usedAt = McpClient::number($row->used_at ?? null);
        if ($usedAt !== null) {
            return $this->reused($client, $grant, $row, $now, $usedAt);
        }
        $held = McpLevel::tryFrom(is_string($row->level ?? null) ? $row->level : '');
        if (($row->revoked_at ?? null) !== null || (McpClient::number($row->expires_at ?? null) ?? 0) <= $now || $held === null) {
            return TokenOutcome::invalid();
        }
        $held = $held->min($grant->level);
        if ($asked !== null && $asked->rank() > $held->rank()) {
            return TokenOutcome::refused(new OAuthError(OAuthErrorCode::InvalidScope, 'a refresh may narrow the scope, never widen it'));
        }
        $level = $asked ?? $held;
        $effective = $this->eligible($grant, $level);
        if ($effective === null) {
            return TokenOutcome::invalid();
        }
        $rotated = $this->db->table(McpTables::TOKENS)->where('id', $row->id)->whereNull('used_at')->whereNull('revoked_at')->update(['used_at' => $now]);
        if ($rotated !== 1) {
            return TokenOutcome::invalid();
        }
        $pair = $this->tokens->issuePair($grant, $level, $this->refreshExpiry($grant, $level, $now));
        $this->db->table(McpTables::TOKENS)->where('id', $row->id)->update(['successor' => self::seal($pair->access->expose(), $pair->refresh->expose(), $effective)]);

        return TokenOutcome::answered(self::answer($pair, $effective));
    }

    /** The pair a rotation answered, sealed with the application key on the spent refresh token. */
    private static function seal(#[\SensitiveParameter] string $access, #[\SensitiveParameter] string $refresh, McpLevel $level): string
    {
        return Crypt::encryptString(json_encode(['access' => $access, 'refresh' => $refresh, 'expires_in' => McpGrants::ACCESS_SECONDS, 'level' => $level->value], JSON_THROW_ON_ERROR));
    }

    /**
     * A refresh token presented after it was spent. Within the leeway, when the pair it was
     * rotated into is still unused (and of the same grant), its client gets that pair again;
     * otherwise the grant ends (reuse = theft). The answer's scope is the sealed one: a level
     * lowered within the leeway already lowered the token rows themselves.
     */
    private function reused(McpClient $client, Grant $grant, object $row, int $now, int $usedAt): TokenOutcome
    {
        if ($now - $usedAt <= self::LEEWAY_SECONDS && is_string($row->successor ?? null)) {
            try {
                $rotated = json_decode(Crypt::decryptString($row->successor), true, 4, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $rotated = null;
            }
            if (is_array($rotated) && is_string($rotated['access'] ?? null) && is_string($rotated['refresh'] ?? null)
                && is_int($rotated['expires_in'] ?? null) && is_string($rotated['level'] ?? null)
                && ($level = McpLevel::tryFrom($rotated['level'])) !== null
                && $this->db->table(McpTables::TOKENS)->where('token_hash', TokenSecret::hashOf($rotated['refresh']))->where('kind', 'refresh')->where('grant_id', $grant->id)
                    ->whereNull('used_at')->whereNull('revoked_at')->exists()) {
                return TokenOutcome::answered(new TokenResponse($rotated['access'], $rotated['refresh'], $rotated['expires_in'], $level));
            }
        }

        return $this->endForReuse($grant, $client, 'refresh_reuse');
    }

    /** Ends `$grant` after its refresh token was replayed, or presented by another client: the actor is told about the grant's own client. */
    private function endForReuse(Grant $grant, McpClient $presenter, string $reason): TokenOutcome
    {
        $outcome = TokenOutcome::invalid();
        if (! $this->grants->end($grant->id, 'refresh_reuse')) {
            return $outcome;
        }
        $own = $grant->clientRef === $presenter->id ? $presenter : $this->clients->findByRef($grant->clientRef);

        return $own === null ? $outcome : $outcome->tell($grant, $own, new McpEvent(McpEventKind::ConnectionEnded, $own->name, null, $reason));
    }

    /** The level the grant's actor reaches now: the lower of `$level` and the cap; null when the actor may not use MCP now (a cap of none ends every grant and token). */
    private function eligible(Grant $grant, McpLevel $level): ?McpLevel
    {
        $user = $this->server->app()->user($grant->owner->userId);
        if ($user === null) {
            return null;
        }
        $cap = $this->server->app()->maxLevel($user)->level();
        if ($cap === null) {
            // Inside the transaction holding this grant's lock: two such refreshes of one actor
            // can deadlock; one then answers 500 and the revocation still lands.
            $this->tokens->revokeAll($grant->owner);

            return null;
        }

        return $level->min($cap);
    }

    /** A refresh token's expiry: the level's life from now, never past the grant's ceiling. */
    private function refreshExpiry(Grant $grant, McpLevel $level, int $now): int
    {
        return min($now + $this->server->app()->refreshDays()->days($level) * 86400, $grant->expiresAt);
    }

    private function audit(OAuthAudit $entry): void
    {
        try {
            $this->server->app()->oauthAudit($entry);
        } catch (Throwable) {
            Log::error('xitekit: MCP OAuth audit failed');
        }
    }

    /** Tells the grant's actor about `$event` when the actor still exists; a failure is logged. */
    private function tell(Grant $grant, McpEvent $event): void
    {
        try {
            $user = $this->server->app()->user($grant->owner->userId);
            if ($user !== null) {
                $this->server->app()->notify($user, $event);
            }
        } catch (Throwable) {
            Log::error('xitekit: MCP notification failed');
        }
    }

    private static function answer(IssuedPair $pair, McpLevel $level): TokenResponse
    {
        return new TokenResponse($pair->access->expose(), $pair->refresh->expose(), McpGrants::ACCESS_SECONDS, $level);
    }

    /** The throttle key of `$ip`: an IPv6 address by its /64. */
    private static function failureKey(string $ip): string
    {
        return 'xkmcp:oauth-failed:'.hash('sha256', McpServer::addressKey($ip));
    }

    private static function countFailure(string $key): void
    {
        try {
            RateLimiter::hit($key, 60);
        } catch (Throwable) {
            Log::error('xitekit: MCP OAuth rate limiter failed');
        }
    }

    private static function oauthError(OAuthError $error, bool $basic): Response
    {
        $response = new JsonResponse($error->body(), $error->status(), [], JSON_UNESCAPED_SLASHES);
        if ($basic && $error->status() === 401) {
            $response->headers->set('WWW-Authenticate', 'Basic realm="oauth"');
        }

        return self::noStore($response);
    }

    private static function tooMany(int $retryAfter): Response
    {
        $response = new JsonResponse(OAuthError::invalidRequest('too many refused requests')->body(), 429, ['Retry-After' => (string) $retryAfter]);

        return self::noStore($response);
    }

    /** @param array<string, mixed> $document */
    private static function publicDocument(array $document): Response
    {
        return new JsonResponse($document, 200, ['Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES);
    }

    private static function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
