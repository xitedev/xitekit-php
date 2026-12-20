<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\Mcp;
use Xite\Xitekit\Core\Auth\McpClient as ShownClient;
use Xite\Xitekit\Core\Auth\McpConnection;
use Xite\Xitekit\Core\Auth\McpItemAction;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Auth\McpResponse;
use Xite\Xitekit\Core\Auth\McpState;
use Xite\Xitekit\Core\Auth\McpToken;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Mcp\OAuth\Redirect;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Protocol;

/**
 * The `profile.mcp` section (D242) of the signed-in actor: personal tokens (create, change the
 * level, revoke) and the agents connected over OAuth, one per live grant (change the level,
 * revoke). Raising a level or creating a token re-authenticates ({@see McpReauthentication});
 * an id that is unknown or another actor's is the bare `404`.
 */
final readonly class McpProfile
{
    /** What the section shows for a connection whose client cannot be shown as stored. */
    private const string UNKNOWN_CLIENT = 'Unknown app';

    private const string UNKNOWN_HOST = 'unknown.invalid';

    private const string UNNAMED_TOKEN = 'Unnamed token';

    private McpTokens $tokens;

    private McpGrants $grants;

    private McpClients $clients;

    private McpReauthentication $reauth;

    public function __construct(private McpServer $server, McpDatabase $db = new McpDatabase)
    {
        $this->tokens = new McpTokens($db);
        $this->grants = new McpGrants($db);
        $this->clients = new McpClients($db);
        $this->reauth = new McpReauthentication($server->app());
    }

    /** The actor's `profile.mcp` state: tokens, connections, the cap, limits and how it re-authenticates. */
    public function state(Authenticatable $user): McpState
    {
        $app = $this->server->app();
        $owner = $this->owner($user);
        $cap = $app->maxLevel($user);
        // At most the wire's 100 items each: a list past the limits (a create race) still renders.
        $tokens = array_slice(array_values(array_filter(array_map(fn (StoredToken $token): ?McpToken => self::wireToken($token, $cap), $this->tokens->list($owner)))), 0, Mcp::MAX_ITEMS);
        $connections = array_map(fn (Grant $grant): McpConnection => $this->wireConnection($grant, $cap), array_slice($this->grants->list($owner), 0, Mcp::MAX_ITEMS));

        return McpState::of($app->mcpUrl(), $cap, $this->reauth->kind($user), $tokens, $connections, $app->limits());
    }

    /** The `profile.mcp` form; null while the session is impersonated or has not passed two-factor (answer `403` then). */
    public function form(Request $request, Authenticatable $user): ?Form
    {
        if ($this->server->app()->impersonated($request) || $this->server->ownerOf($user) === null || ! $this->reauth->sessionPassed($request, $user)) {
            return null;
        }

        return AuthForms::profileMcp($this->state($user));
    }

    /** The section as its own page: `no-store`, `403` while impersonated. */
    public function page(Request $request, Authenticatable $user): Response
    {
        $form = $this->form($request, $user) ?? abort(403);
        $response = Pages::render(Page::form($form), $request)->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * `POST` {@see AuthForms::PROFILE_MCP}`/{path}` (`tokens`, `tokens/{id}/level`,
     * `tokens/{id}/revoke`, `connections/{id}/level`, `connections/{id}/revoke`): a plain-JSON
     * call (`X-Xitekit: 1`; `400` with `X-Inertia`) of a signed-in actor (`401`); `403` while
     * impersonated or for an action the state does not offer; the bare `404` for an unknown
     * path or an id that is unknown or another actor's. Every answer is `no-store`.
     */
    public function action(Request $request, ?Authenticatable $user, string $path): Response
    {
        if ($request->hasHeader('X-Inertia') || trim((string) $request->header(Protocol::HEADER)) !== '1') {
            return self::plain(400, 'Bad Request');
        }
        if ($user === null) {
            return self::plain(401, 'Unauthenticated.');
        }
        if ($this->server->app()->impersonated($request) || $this->server->ownerOf($user) === null || ! $this->reauth->sessionPassed($request, $user)) {
            return self::forbidden();
        }
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $values = is_array($body['values'] ?? null) ? array_filter($body['values'], is_string(...), ARRAY_FILTER_USE_KEY) : [];
        // The proof stays only in `$values`, a sensitive parameter: never in a trace's arguments.
        unset($body['values']);
        $segments = explode('/', trim($path, '/'));
        $id = isset($segments[1]) && preg_match('/^[1-9][0-9]{0,17}$/D', $segments[1]) === 1 ? (int) $segments[1] : null;

        return match (true) {
            $segments === ['tokens'] => $this->create($request, $user, $body, $values),
            $id !== null && count($segments) === 3 && $segments[0] === 'tokens' && $segments[2] === 'level' => $this->changeToken($request, $user, $id, $body, $values),
            $id !== null && count($segments) === 3 && $segments[0] === 'tokens' && $segments[2] === 'revoke' => $this->revokeToken($user, $id),
            $id !== null && count($segments) === 3 && $segments[0] === 'connections' && $segments[2] === 'level' => $this->changeConnection($request, $user, $id, $body, $values),
            $id !== null && count($segments) === 3 && $segments[0] === 'connections' && $segments[2] === 'revoke' => $this->revokeConnection($user, $id),
            default => self::notFound(),
        };
    }

    /**
     * @param  array<mixed>  $body
     * @param  array<string, mixed>  $values
     */
    private function create(Request $request, Authenticatable $user, #[\SensitiveParameter] array $body, #[\SensitiveParameter] array $values): Response
    {
        $state = $this->state($user);
        if (! $state->offersCreate()) {
            return self::forbidden();
        }
        $level = self::level($body);
        if ($level === null) {
            return self::unprocessable('level', 'Choose a level.');
        }
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';
        $days = $body['days'] ?? null;
        if ($days !== null && (! is_int($days) || $days < 0)) {
            return self::unprocessable('days', 'Choose a lifetime in days.');
        }
        $limits = $this->server->app()->limits();
        // Refused before re-authenticating: a request that cannot pass never spends a code.
        $checked = McpTokens::checkCreate($name, $level, $days, $state->maxLevel, $limits);
        if ($checked instanceof TokenRefusal) {
            return self::refusal($checked);
        }
        $refused = $this->reauth->check($request, $user, $state->reauth, $values);
        if ($refused !== null) {
            return self::private($refused);
        }
        $issued = $this->tokens->create($this->owner($user), $name, $level, $days, $state->maxLevel, $limits);
        if ($issued instanceof TokenRefusal) {
            return self::refusal($issued);
        }
        $token = self::wireToken($issued->token, $state->maxLevel) ?? throw new LogicException('mcp: a created token cannot be shown');
        $this->notify($user, new McpEvent(McpEventKind::TokenCreated, $issued->token->name ?? '', $level));

        return self::answer(McpResponse::created($token, $issued->secret->expose()));
    }

    /**
     * @param  array<mixed>  $body
     * @param  array<string, mixed>  $values
     */
    private function changeToken(Request $request, Authenticatable $user, int $id, #[\SensitiveParameter] array $body, #[\SensitiveParameter] array $values): Response
    {
        $owner = $this->owner($user);
        $cap = $this->server->app()->maxLevel($user);
        $stored = $this->tokens->find($owner, $id);
        $shown = $stored === null ? null : self::wireToken($stored, $cap);
        // A token the section cannot show is answered like an unknown one.
        if ($shown === null) {
            return self::notFound();
        }
        // The actions are decided again on every call: a revoke-only token never changes level.
        if ($cap->level() === null || ! in_array(McpItemAction::Level, $shown->offered(), true)) {
            return self::forbidden();
        }
        $level = self::level($body);
        if ($level === null) {
            return self::unprocessable('level', 'Choose a level.');
        }
        $limits = $this->server->app()->limits();
        $was = $this->tokens->checkLevel($owner, $id, $level, $cap, $limits);
        if ($was instanceof TokenRefusal) {
            return self::levelRefusal($was);
        }
        if ($level->rank() > $was->rank()) {
            $refused = $this->reauth->check($request, $user, $this->reauth->kind($user), $values);
            if ($refused !== null) {
                return self::private($refused);
            }
        }
        $changed = $this->tokens->changeLevel($owner, $id, $was, $level, $cap, $limits);
        if ($changed instanceof TokenRefusal) {
            return self::levelRefusal($changed);
        }
        [$token, $secret] = $changed;
        $wire = self::wireToken($token, $cap) ?? throw new LogicException('mcp: a changed token cannot be shown');
        if ($secret === null) {
            return self::answer(McpResponse::token($wire));
        }
        $this->notify($user, new McpEvent(McpEventKind::TokenRaised, $token->name ?? '', $level));

        return self::answer(McpResponse::created($wire, $secret->expose()));
    }

    private function revokeToken(Authenticatable $user, int $id): Response
    {
        return $this->tokens->revoke($this->owner($user), $id) ? self::answer(McpResponse::revoked()) : self::notFound();
    }

    /**
     * @param  array<mixed>  $body
     * @param  array<string, mixed>  $values
     */
    private function changeConnection(Request $request, Authenticatable $user, int $id, #[\SensitiveParameter] array $body, #[\SensitiveParameter] array $values): Response
    {
        $app = $this->server->app();
        $owner = $this->owner($user);
        $grant = $this->grants->findLive($owner, $id);
        if ($grant === null) {
            return self::notFound();
        }
        $cap = $app->maxLevel($user);
        $max = $cap->level();
        // The actions are decided again on every call: a connection shown as revoke-only (no
        // cap, or a client that cannot be shown) never changes level.
        if ($max === null || ! in_array(McpItemAction::Level, $this->wireConnection($grant, $cap)->offered(), true)) {
            return self::forbidden();
        }
        $name = $this->clients->findByRef($grant->clientRef)->name ?? self::UNKNOWN_CLIENT;
        $level = self::level($body);
        if ($level === null) {
            return self::unprocessable('level', 'Choose a level.');
        }
        if (! $level->atMost($max)) {
            return self::forbidden();
        }
        // Refused before re-authenticating: a change that cannot pass never spends a code.
        $was = $this->grants->checkLevel($owner, $id, $level, $app->grantDays());
        if ($was === GrantRefusal::BadDays) {
            return self::unprocessable('level', 'This connection is older than the level allows.');
        }
        if (! $was instanceof McpLevel) {
            return self::notFound();
        }
        if ($level->rank() > $was->rank()) {
            $refused = $this->reauth->check($request, $user, $this->reauth->kind($user), $values);
            if ($refused !== null) {
                return self::private($refused);
            }
        }
        $changed = $this->grants->changeLevel($owner, $id, $was, $level, $app->grantDays(), $app->refreshDays());
        if ($changed === GrantRefusal::NotFound) {
            return self::notFound();
        }
        if ($changed === GrantRefusal::BadDays) {
            return self::unprocessable('level', 'This connection is older than the level allows.');
        }
        if (! $changed instanceof Grant) {
            return self::private(new JsonResponse(['message' => 'The connection changed meanwhile. Reload and try again.'], 409));
        }
        $client = $this->clientId($changed);
        if ($level !== $was) {
            $this->audit(new OAuthAudit('mcp.oauth.connection_level', $owner, $client, $id, $level));
        }
        $wire = $this->wireConnection($changed, $cap);
        if ($level->rank() > $was->rank()) {
            $this->notify($user, new McpEvent(McpEventKind::ConnectionRaised, $name, $level));
        }

        return self::answer(McpResponse::connection($wire));
    }

    private function revokeConnection(Authenticatable $user, int $id): Response
    {
        $owner = $this->owner($user);
        $grant = $this->grants->findLive($owner, $id);
        if ($grant === null || ! $this->grants->revoke($owner, $id)) {
            return self::notFound();
        }
        $this->audit(new OAuthAudit('mcp.oauth.connection_revoked', $owner, $this->clientId($grant), $id));

        return self::answer(McpResponse::revoked());
    }

    /**
     * A personal token as the section lists it. One whose name cannot be shown is listed
     * unnamed and can only be revoked, so the actor can end it; null only for a token whose
     * stored prefix is unusable.
     */
    private static function wireToken(StoredToken $token, McpMaxLevel $cap): ?McpToken
    {
        $make = fn (string $name): McpToken => McpToken::of($token->id, $name, $token->level, $token->prefix, self::instant($token->createdAt), self::instant($token->expiresAt))
            ->lastUsedAt($token->lastUsedAt === null ? null : self::instant($token->lastUsedAt));
        try {
            $wire = $make($token->name ?? '');
        } catch (\InvalidArgumentException) {
            Log::warning('xitekit: an MCP token is shown degraded', ['token' => $token->id]);
            try {
                return $make(self::UNNAMED_TOKEN)->actions(McpItemAction::Revoke);
            } catch (\InvalidArgumentException) {
                return null;
            }
        }

        return $cap->level() === null ? $wire->actions(McpItemAction::Revoke) : $wire;
    }

    /**
     * A grant as the section lists it. One whose client is gone or cannot be shown as stored is
     * still listed, as an unknown app that can only be revoked, so the actor can end it.
     */
    private function wireConnection(Grant $grant, McpMaxLevel $cap): McpConnection
    {
        $actions = $cap->level() === null ? [McpItemAction::Revoke] : [McpItemAction::Level, McpItemAction::Revoke];
        $client = $this->clients->findByRef($grant->clientRef);
        $redirect = $grant->redirectUri === null ? null : Redirect::check($grant->redirectUri);
        if ($client !== null && $redirect instanceof Redirect) {
            try {
                $wire = $this->connection($grant, $this->server->consent()->shown($client, $redirect), $actions);
                if ($wire->problem() === null) {
                    return $wire;
                }
            } catch (\InvalidArgumentException) {
                // Shown degraded below.
            }
        }
        Log::warning('xitekit: an MCP connection is shown degraded', ['grant' => $grant->id]);

        return $this->connection($grant, ShownClient::of(self::UNKNOWN_CLIENT, self::UNKNOWN_HOST), [McpItemAction::Revoke]);
    }

    /** @param list<McpItemAction> $actions */
    private function connection(Grant $grant, ShownClient $client, array $actions): McpConnection
    {
        return McpConnection::of($grant->id, $client, $grant->level, self::instant($grant->createdAt), self::instant($grant->expiresAt))
            ->lastUsedAt($grant->lastUsedAt === null ? null : self::instant($grant->lastUsedAt))
            ->actions(...$actions);
    }

    /** The grant's client id for an audit entry; `unknown` once the client is gone or the lookup fails. */
    private function clientId(Grant $grant): string
    {
        try {
            return $this->clients->findByRef($grant->clientRef)->clientId ?? 'unknown';
        } catch (Throwable) {
            Log::error('xitekit: MCP client lookup for the audit failed');

            return 'unknown';
        }
    }

    /** `YYYY-MM-DDTHH:MM:SSZ`, the instant format of the wire (D242). */
    private static function instant(int $at): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $at);
    }

    /** @param array<mixed> $body */
    private static function level(array $body): ?McpLevel
    {
        return is_string($body['level'] ?? null) ? McpLevel::tryFrom($body['level']) : null;
    }

    private function owner(Authenticatable $user): Owner
    {
        // Another user model (or an id that cannot own tokens) is not an MCP actor here.
        return $this->server->ownerOf($user) ?? abort(403);
    }

    private function notify(Authenticatable $user, McpEvent $event): void
    {
        try {
            $this->server->app()->notify($user, $event);
        } catch (Throwable) {
            Log::error('xitekit: MCP notification failed');
        }
    }

    private function audit(OAuthAudit $entry): void
    {
        try {
            $this->server->app()->oauthAudit($entry);
        } catch (Throwable) {
            Log::error('xitekit: MCP OAuth audit failed');
        }
    }

    private static function refusal(TokenRefusal $refused): Response
    {
        return match ($refused) {
            TokenRefusal::TooMany, TokenRefusal::AboveCap => self::forbidden(),
            TokenRefusal::BadName => self::unprocessable('name', 'Name it in 1 to 80 characters.'),
            TokenRefusal::BadDays => self::unprocessable('days', 'This lifetime is not allowed for the level.'),
            TokenRefusal::Changed => self::plain(409, 'The token changed meanwhile. Reload and try again.'),
            TokenRefusal::NotFound => self::notFound(),
        };
    }

    /** A level change's refusal: the lifetime is the level's, so it is reported under `level`. */
    private static function levelRefusal(TokenRefusal $refused): Response
    {
        return $refused === TokenRefusal::BadDays ? self::unprocessable('level', 'This token is older than the level allows.') : self::refusal($refused);
    }

    private static function answer(McpResponse $response): Response
    {
        return self::private(new JsonResponse($response->toArray(), 200, [], JSON_UNESCAPED_SLASHES));
    }

    private static function unprocessable(string $field, string $message): Response
    {
        return self::private(McpReauthentication::unprocessable($field, $message));
    }

    private static function forbidden(): Response
    {
        return self::plain(403, 'This action is unauthorized.');
    }

    private static function notFound(): Response
    {
        return self::plain(404, 'Not Found');
    }

    private static function plain(int $status, string $message): Response
    {
        return self::private(new JsonResponse(['message' => $message], $status));
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
