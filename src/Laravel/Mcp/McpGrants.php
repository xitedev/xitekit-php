<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Mcp\OAuth\Pkce;
use Xite\Xitekit\Core\Mcp\OAuth\Uri;
use Xite\Xitekit\Core\Mcp\TokenSecret;
use Xite\Xitekit\Core\Secret;

/**
 * OAuth grants (D243 items 3 and 5): issued pending by a consent approval with a single-use
 * code, active once the code is exchanged, and ended by the actor, the client, a security rule
 * or {@see McpTokens::revokeAll()}. An ended grant takes every token of it.
 */
final readonly class McpGrants
{
    /** How long an authorization code lives. */
    public const int CODE_SECONDS = 60;

    /** How long an access token lives. */
    public const int ACCESS_SECONDS = 3600;

    /** The most grants an actor holds (live, or pending for the last hour). */
    public const int MAX_GRANTS = 20;

    private const array COLUMNS = ['id', 'user_type', 'user_id', 'client_ref', 'level', 'resource', 'created_at', 'activated_at', 'expires_at', 'revoked_at', 'revoked_reason', 'last_used_at', 'redirect_uri'];

    public function __construct(private McpDatabase $db = new McpDatabase) {}

    /** OAuth grant ceilings by level: 180, 90 and 30 days. */
    public static function defaultCeilingDays(): LevelDays
    {
        return LevelDays::of(180, 90, 30);
    }

    /** OAuth refresh token lives by level: 30, 30 and 7 days, sliding, never past the grant's ceiling. */
    public static function defaultRefreshDays(): LevelDays
    {
        return LevelDays::of(30, 30, 7);
    }

    /**
     * A pending grant and its code for `$approval`: refused for a disabled client, a redirect
     * URI the client did not register, a malformed challenge, a resource that is not canonical,
     * a ceiling of zero days, or an actor at the most grants.
     */
    public function approve(Approval $approval): IssuedCode|GrantRefusal
    {
        if ($approval->client->isDisabled()) {
            return GrantRefusal::Disabled;
        }
        $registered = array_any($approval->client->redirectUris, static fn (string $uri): bool => Uri::redirectMatches($uri, $approval->redirectUri));
        if (! $registered || ! Pkce::isWellFormedChallenge($approval->codeChallenge)
            || Uri::canonicalResource($approval->resource, true) !== $approval->resource) {
            return GrantRefusal::BadRequest;
        }
        $now = McpTokens::clock();
        $days = $approval->ceiling->days($approval->level);
        if ($days <= 0) {
            return GrantRefusal::BadDays;
        }
        $code = TokenSecret::randomText();
        $owner = $approval->owner;

        // Count and insert under the actor's lock: parallel approvals never pass the limit.
        $result = Cache::lock('xkmcp:grants:'.$owner->key(), 10)->block(5, fn (): IssuedCode|GrantRefusal => $this->db->transaction(function () use ($approval, $owner, $now, $days, $code): IssuedCode|GrantRefusal {
            $held = $this->db->table(McpTables::GRANTS)->where('owner_key', $owner->key())->whereNull('revoked_at')->where('expires_at', '>', $now)
                ->where(static fn (Builder $query) => $query->whereNotNull('activated_at')->orWhere('created_at', '>', $now - McpTokens::PENDING_SECONDS))
                ->count();
            if ($held >= $approval->maxGrants) {
                return GrantRefusal::TooMany;
            }
            $grantId = $this->db->table(McpTables::GRANTS)->insertGetId([
                'owner_key' => $owner->key(), 'user_type' => $owner->userType, 'user_id' => $owner->userId,
                'client_ref' => $approval->client->id, 'level' => $approval->level->value, 'resource' => $approval->resource,
                'created_at' => $now, 'expires_at' => $now + $days * 86400,
                'created_ip' => $approval->ip === null ? null : substr($approval->ip, 0, 45), 'redirect_uri' => $approval->redirectUri,
            ]);
            $this->db->table(McpTables::CODES)->insert([
                'code_hash' => TokenSecret::hashOf($code), 'grant_id' => $grantId, 'redirect_uri' => $approval->redirectUri,
                'code_challenge' => $approval->codeChallenge, 'expires_at' => $now + self::CODE_SECONDS,
            ]);

            return new IssuedCode($grantId, new Secret($code));
        }));
        assert($result instanceof IssuedCode || $result instanceof GrantRefusal);

        return $result;
    }

    /** The grant `$id`, in any state. */
    public function find(int $id): ?Grant
    {
        $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::GRANTS)->select(self::COLUMNS)->where('id', $id)->first());

        return $row === null ? null : Grant::fromRow($row);
    }

    /** @return list<Grant> the actor's live grants, newest first */
    public function list(Owner $owner): array
    {
        $now = McpTokens::clock();
        $rows = $this->db->run(fn (): array => $this->live($this->db->table(McpTables::GRANTS)->select(self::COLUMNS), $owner, $now)
            ->orderByDesc('created_at')->orderByDesc('id')->get()->all());

        return array_values(array_filter(array_map(static fn (object $row): ?Grant => Grant::fromRow($row), $rows)));
    }

    /** The actor's live grant `$id`. */
    public function findLive(Owner $owner, int $id): ?Grant
    {
        $now = McpTokens::clock();
        $row = $this->db->run(fn (): ?object => $this->live($this->db->table(McpTables::GRANTS)->select(self::COLUMNS), $owner, $now)->where('id', $id)->first());

        return $row === null ? null : Grant::fromRow($row);
    }

    /** The level of the actor's live grant `$id` when it may change to `$level`: the level the change is decided on. */
    public function checkLevel(Owner $owner, int $id, McpLevel $level, LevelDays $ceiling): McpLevel|GrantRefusal
    {
        $current = $this->findLive($owner, $id);
        if ($current === null) {
            return GrantRefusal::NotFound;
        }
        $expiry = self::expiryAt($current, $level, $ceiling);

        return $expiry instanceof GrantRefusal ? $expiry : $current->level;
    }

    /**
     * Changes the level of the actor's live grant `$id` from `$expected` to `$level`, compared
     * and set: a raise clamps the expiry to the new level's ceiling from creation and the
     * refresh tokens to the new level's life; a lowering lowers every token of the grant.
     */
    public function changeLevel(Owner $owner, int $id, McpLevel $expected, McpLevel $level, LevelDays $ceiling, LevelDays $refresh): Grant|GrantRefusal
    {
        $changed = $this->db->transaction(function () use ($owner, $id, $expected, $level, $ceiling, $refresh): ?GrantRefusal {
            $this->db->table(McpTables::GRANTS)->where('id', $id)->where('owner_key', $owner->key())->lockForUpdate()->value('id');
            $current = $this->findLive($owner, $id);
            if ($current === null) {
                return GrantRefusal::NotFound;
            }
            if ($current->level !== $expected) {
                return GrantRefusal::Changed;
            }
            if ($level === $expected) {
                return null;
            }
            $expiresAt = self::expiryAt($current, $level, $ceiling);
            if ($expiresAt instanceof GrantRefusal) {
                return $expiresAt;
            }
            $now = McpTokens::clock();
            $updated = $this->live($this->db->table(McpTables::GRANTS), $owner, $now)->where('id', $id)
                ->where('level', $expected->value)->where('expires_at', $current->expiresAt)
                ->update(['level' => $level->value, 'expires_at' => $expiresAt]);
            if ($updated === 0) {
                return GrantRefusal::Changed;
            }
            $tokens = fn (): Builder => $this->db->table(McpTables::TOKENS)->where('grant_id', $id)->whereNull('revoked_at');
            if ($level->rank() > $expected->rank()) {
                $idle = min($now + $refresh->days($level) * 86400, $expiresAt);
                $tokens()->where('level', $expected->value)->update(['level' => $level->value]);
                $tokens()->where('kind', 'refresh')->whereNull('used_at')->where('expires_at', '>', $idle)->update(['expires_at' => $idle]);
            } else {
                $above = array_map(static fn (McpLevel $other): string => $other->value, array_filter(McpLevel::all(), static fn (McpLevel $other): bool => $other->rank() > $level->rank()));
                $tokens()->whereIn('level', array_values($above))->update(['level' => $level->value]);
            }

            return null;
        });
        if ($changed !== null) {
            return $changed;
        }

        return $this->findLive($owner, $id) ?? GrantRefusal::NotFound;
    }

    /** Ends the actor's live grant `$id` (reason `user`); false when there is none. */
    public function revoke(Owner $owner, int $id): bool
    {
        return $this->findLive($owner, $id) !== null && $this->end($id, 'user');
    }

    /** Ends grant `$id` and every token of it; false when it had ended already. */
    public function end(int $id, string $reason): bool
    {
        $now = McpTokens::clock();

        return $this->db->transaction(function () use ($id, $reason, $now): bool {
            $ended = $this->db->table(McpTables::GRANTS)->where('id', $id)->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'revoked_reason' => $reason]);
            $this->db->table(McpTables::TOKENS)->where('grant_id', $id)->whereNull('revoked_at')->update(['revoked_at' => $now]);

            return $ended > 0;
        });
    }

    /** Locks grant `$id` for the transaction (a no-op on SQLite, which serializes writers). */
    public function lock(int $id): void
    {
        $this->db->run(fn (): mixed => $this->db->table(McpTables::GRANTS)->where('id', $id)->lockForUpdate()->value('id'));
    }

    private function live(Builder $query, Owner $owner, int $now): Builder
    {
        return $query->where('owner_key', $owner->key())->whereNotNull('activated_at')->whereNull('revoked_at')->where('expires_at', '>', $now);
    }

    /** The expiry of `$current` at `$level`: its own, clamped on a raise to the level's ceiling from creation. */
    private static function expiryAt(Grant $current, McpLevel $level, LevelDays $ceiling): int|GrantRefusal
    {
        $expiresAt = $current->expiresAt;
        if ($level->rank() > $current->level->rank()) {
            $days = $ceiling->days($level);
            if ($days <= 0) {
                return GrantRefusal::BadDays;
            }
            $expiresAt = min($expiresAt, $current->createdAt + $days * 86400);
        }

        return $expiresAt <= McpTokens::clock() ? GrantRefusal::BadDays : $expiresAt;
    }
}
