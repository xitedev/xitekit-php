<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\Mcp;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpLimits;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\TokenKind;
use Xite\Xitekit\Core\Mcp\TokenSecret;

/**
 * Personal MCP tokens (D242, D243 item 3), the bearer check of the MCP endpoint, the actor-wide
 * revocation and pruning. Only the SHA-256 of a secret is stored; the secret leaves only in the
 * answer that created or rotated it.
 */
final readonly class McpTokens
{
    /** How long an idempotency key holds, in hours. */
    public const int KEY_HOURS = 24;

    /** How long a spent refresh token's answer is kept for a retry, in seconds. */
    public const int LEEWAY_SECONDS = 30;

    /** How long a grant that was never exchanged waits, in seconds. */
    public const int PENDING_SECONDS = 3600;

    private const array COLUMNS = ['id', 'kind', 'prefix', 'user_type', 'user_id', 'grant_id', 'name', 'level', 'created_at', 'expires_at', 'last_used_at', 'last_ip'];

    public function __construct(private McpDatabase $db = new McpDatabase) {}

    /** Default lifetimes of a new personal token, in days: 30, 30 and 7. */
    public static function defaultDays(): LevelDays
    {
        return LevelDays::of(30, 30, 7);
    }

    /** @return list<StoredToken> the owner's live personal tokens, newest first */
    public function list(Owner $owner): array
    {
        $rows = $this->db->run(fn (): array => $this->db->table(McpTables::TOKENS)->select(self::COLUMNS)
            ->where('kind', TokenKind::Personal->value)->where('owner_key', $owner->key())
            ->whereNull('revoked_at')->where('expires_at', '>', self::clock())
            ->orderByDesc('created_at')->orderByDesc('id')->get()->all());

        return array_values(array_filter(array_map(static fn (object $row): ?StoredToken => StoredToken::fromRow($row), $rows)));
    }

    /**
     * The checks of {@see create()} that need no database: the name, the level under `$cap`
     * and the lifetime. Run them before re-authenticating, so a request that would be refused
     * never spends a code.
     *
     * @return int|TokenRefusal the lifetime in days
     */
    public static function checkCreate(string $name, McpLevel $level, ?int $days, McpMaxLevel $cap, McpLimits $limits): int|TokenRefusal
    {
        if (! self::isName(trim($name))) {
            return TokenRefusal::BadName;
        }
        if (! $cap->allows($level)) {
            return TokenRefusal::AboveCap;
        }
        $longest = $limits->maxDays->days($level);
        $lifetime = $days ?? min(self::defaultDays()->days($level), $longest);

        return $lifetime < 1 || $lifetime > $longest ? TokenRefusal::BadDays : $lifetime;
    }

    /** Creates a personal token named `$name` at `$level` for `$days` (default {@see defaultDays()}). The caller re-authenticated the owner first (D242). */
    public function create(Owner $owner, string $name, McpLevel $level, ?int $days, McpMaxLevel $cap, McpLimits $limits): IssuedToken|TokenRefusal
    {
        $name = trim($name);
        $lifetime = self::checkCreate($name, $level, $days, $cap, $limits);
        if ($lifetime instanceof TokenRefusal) {
            return $lifetime;
        }
        $secret = TokenSecret::generate(TokenKind::Personal);

        // Count, then insert: two creates racing in one instant may both pass. Creating needs a
        // re-authenticated session, so the cap is a tidiness limit, not a security bound.
        return $this->db->transaction(function () use ($owner, $name, $level, $lifetime, $limits, $secret): IssuedToken|TokenRefusal {
            if (count($this->list($owner)) >= $limits->tokens) {
                return TokenRefusal::TooMany;
            }
            $now = self::clock();
            $this->db->table(McpTables::TOKENS)->insert([
                'kind' => TokenKind::Personal->value, 'token_hash' => $secret->hash(), 'prefix' => $secret->shownPrefix(),
                'owner_key' => $owner->key(), 'user_type' => $owner->userType, 'user_id' => $owner->userId,
                'name' => $name, 'level' => $level->value, 'created_at' => $now, 'expires_at' => $now + $lifetime * 86400,
            ]);
            $row = $this->db->table(McpTables::TOKENS)->select(self::COLUMNS)->where('token_hash', $secret->hash())->first();
            $token = $row === null ? null : StoredToken::fromRow($row);
            if ($token === null) {
                throw new \RuntimeException('the MCP token was not stored');
            }

            return new IssuedToken($token, $secret);
        });
    }

    /**
     * The read-only checks of {@see changeLevel()}: the owner's live token `$id` exists,
     * `$level` is within `$cap`, and a raise leaves it some life. Decide on the level it
     * answers (re-authenticate when `$level` is above it), then pass that to {@see changeLevel()}.
     */
    public function checkLevel(Owner $owner, int $id, McpLevel $level, McpMaxLevel $cap, McpLimits $limits): McpLevel|TokenRefusal
    {
        $current = $this->find($owner, $id);
        if ($current === null) {
            return TokenRefusal::NotFound;
        }
        if (! $cap->allows($level)) {
            return TokenRefusal::AboveCap;
        }
        if ($level->rank() > $current->level->rank() && self::raisedExpiry($current, $level, $limits) === null) {
            return TokenRefusal::BadDays;
        }

        return $current->level;
    }

    /**
     * Changes the level of the owner's live personal token `$id`. A raise rotates the secret
     * (the old one dies) and clamps the expiry to the new level's longest life counted from
     * creation; a raise never extends a lifetime (D243 item 3).
     *
     * The token changes only from `$expected`, the level the caller decided on: when it holds
     * another level now, or moved since it was read, nothing is written
     * ({@see TokenRefusal::Changed}), so a concurrent lowering never turns an unauthenticated
     * "same level" call into a raise.
     *
     * @return array{0: StoredToken, 1: ?TokenSecret}|TokenRefusal the token, and its new secret after a raise
     */
    public function changeLevel(Owner $owner, int $id, McpLevel $expected, McpLevel $level, McpMaxLevel $cap, McpLimits $limits): array|TokenRefusal
    {
        if (! $cap->allows($level)) {
            return TokenRefusal::AboveCap;
        }
        $current = $this->find($owner, $id);
        if ($current === null) {
            return TokenRefusal::NotFound;
        }
        if ($current->level !== $expected) {
            return TokenRefusal::Changed;
        }
        if ($level === $current->level) {
            return [$current, null];
        }
        // The old level, expiry and prefix in every condition: of two concurrent changes one
        // applies, and a token that left and came back to `$expected` meanwhile is not raised.
        $unchanged = fn () => $this->db->table(McpTables::TOKENS)->where('id', $id)->where('kind', TokenKind::Personal->value)
            ->where('owner_key', $owner->key())->where('level', $current->level->value)->where('expires_at', $current->expiresAt)
            ->where('prefix', $current->prefix)->whereNull('revoked_at')->where('expires_at', '>', self::clock());
        if ($level->rank() < $current->level->rank()) {
            if ($this->db->run(fn (): int => $unchanged()->update(['level' => $level->value])) === 0) {
                return TokenRefusal::Changed;
            }
            $token = $this->find($owner, $id);

            return $token === null ? TokenRefusal::NotFound : [$token, null];
        }
        $expiresAt = self::raisedExpiry($current, $level, $limits);
        if ($expiresAt === null) {
            return TokenRefusal::BadDays;
        }
        $secret = TokenSecret::generate(TokenKind::Personal);
        $changed = $this->db->run(fn (): int => $unchanged()->update([
            'level' => $level->value, 'token_hash' => $secret->hash(), 'prefix' => $secret->shownPrefix(), 'expires_at' => $expiresAt,
        ]));
        if ($changed === 0) {
            return TokenRefusal::Changed;
        }
        $token = $this->find($owner, $id);

        return $token === null ? TokenRefusal::NotFound : [$token, $secret];
    }

    /** Revokes the owner's personal token `$id`; false when there is no such live token. */
    public function revoke(Owner $owner, int $id): bool
    {
        return $this->db->run(fn (): int => $this->db->table(McpTables::TOKENS)->where('id', $id)->where('kind', TokenKind::Personal->value)
            ->where('owner_key', $owner->key())->whereNull('revoked_at')->update(['revoked_at' => self::clock()])) > 0;
    }

    /**
     * Revokes every MCP token of the owner, personal and OAuth, and ends every OAuth grant:
     * call it on a password change or reset, a reset of the second factor, and when the owner
     * is blocked or deleted (D243 item 8). Returns how many tokens were live.
     */
    public function revokeAll(Owner $owner): int
    {
        $now = self::clock();

        return $this->db->transaction(function () use ($owner, $now): int {
            $this->db->table(McpTables::GRANTS)->where('owner_key', $owner->key())->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'revoked_reason' => 'all']);

            return $this->db->table(McpTables::TOKENS)->where('owner_key', $owner->key())->whereNull('revoked_at')->update(['revoked_at' => $now]);
        });
    }

    /**
     * The live token a presented bearer secret names, or null: wrong shape, unknown, revoked
     * or expired. A personal token, or an OAuth access token whose grant is live and active,
     * whose client is enabled and whose resource is `$resource` (our canonical resource, the
     * audience); an access token's level is the lower of its own and its grant's, read live.
     * Refresh tokens are spent at the token endpoint only, never here.
     */
    public function authenticate(#[\SensitiveParameter] string $presented, string $resource): ?StoredToken
    {
        $now = self::clock();
        $kind = TokenKind::ofSecret($presented);
        if ($kind === TokenKind::Personal && TokenSecret::isShaped($presented, $kind)) {
            $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::TOKENS)->select(self::COLUMNS)
                ->where('token_hash', TokenSecret::hashOf($presented))->where('kind', $kind->value)
                ->whereNull('revoked_at')->where('expires_at', '>', $now)->first());

            return $row === null ? null : StoredToken::fromRow($row);
        }
        if ($kind === TokenKind::Access && TokenSecret::isShaped($presented, $kind)) {
            $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::TOKENS.' as t')
                ->join(McpTables::GRANTS.' as g', 'g.id', '=', 't.grant_id')
                ->join(McpTables::CLIENTS.' as c', 'c.id', '=', 'g.client_ref')
                ->select(array_map(static fn (string $column): string => "t.{$column}", self::COLUMNS))->addSelect('g.level as grant_level', 't.resource as token_resource')
                ->where('t.token_hash', TokenSecret::hashOf($presented))->where('t.kind', $kind->value)
                ->whereNull('t.revoked_at')->where('t.expires_at', '>', $now)->where('t.resource', $resource)
                ->whereNull('g.revoked_at')->whereNotNull('g.activated_at')->where('g.expires_at', '>', $now)
                ->whereColumn('g.owner_key', 't.owner_key')->whereNull('c.disabled_at')->first());

            // Compared again byte for byte: a case-insensitive collation must not widen the audience.
            if ($row === null || ! is_string($row->grant_level ?? null) || ! is_string($row->token_resource ?? null) || ! hash_equals($row->token_resource, $resource)) {
                return null;
            }

            return StoredToken::fromRow($row, $row->grant_level);
        }

        return null;
    }

    /** Records a use of `$token` that was let in (address and user agent), at most once a minute. */
    public function touch(StoredToken $token, ?string $ip, ?string $userAgent): void
    {
        $now = self::clock();
        if ($token->lastUsedAt !== null && $now - $token->lastUsedAt < 60) {
            return;
        }
        $this->db->run(function () use ($token, $now, $ip, $userAgent): void {
            $this->db->table(McpTables::TOKENS)->where('id', $token->id)->update([
                'last_used_at' => $now,
                'last_ip' => $ip === null ? null : substr($ip, 0, 45),
                'user_agent' => $userAgent === null ? null : mb_substr(mb_scrub($userAgent, 'UTF-8'), 0, 255),
            ]);
            if ($token->grantId !== null) {
                $this->db->table(McpTables::GRANTS)->where('id', $token->grantId)
                    ->where(static fn (Builder $query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', $now - 60))
                    ->update(['last_used_at' => $now]);
            }
        });
    }

    /**
     * Deletes what no request can reach any more: tokens revoked or expired 30 days ago,
     * idempotency keys older than 24 hours, OAuth codes, requests and grants past use, and
     * client documents that never got a grant; and clears the sealed answers of spent refresh
     * tokens past their leeway. Schedule it hourly (`xitekit:mcp:prune`). Returns the rows deleted.
     */
    public function prune(): int
    {
        $now = self::clock();
        $dayAgo = $now - 86400;
        $monthAgo = $now - 30 * 86400;

        return $this->db->transaction(function () use ($now, $dayAgo, $monthAgo): int {
            $deleted = $this->db->table(McpTables::TOKENS)->where('expires_at', '<=', $monthAgo)->delete()
                + $this->db->table(McpTables::TOKENS)->where('revoked_at', '<=', $monthAgo)->delete()
                + $this->db->table(McpTables::IDEMPOTENCY)->where('created_at', '<=', $now - self::KEY_HOURS * 3600)->delete();
            $this->db->table(McpTables::TOKENS)->whereNotNull('successor')->where('used_at', '<=', $now - 2 * self::LEEWAY_SECONDS)->update(['successor' => null]);
            $deleted += $this->db->table(McpTables::CODES)->where('expires_at', '<=', $dayAgo)->delete()
                + $this->db->table(McpTables::GRANTS)->whereNull('activated_at')->where('created_at', '<=', $now - self::PENDING_SECONDS)->delete()
                + $this->db->table(McpTables::GRANTS)->where('expires_at', '<=', $monthAgo)->delete()
                + $this->db->table(McpTables::GRANTS)->where('revoked_at', '<=', $monthAgo)->delete()
                + $this->db->table(McpTables::REQUESTS)->where('expires_at', '<=', $dayAgo)->delete();
            // Tokens and codes of grants pruned now or earlier go with them.
            $deleted += $this->db->table(McpTables::TOKENS.' as t')->whereNotNull('t.grant_id')
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from(McpTables::GRANTS.' as g')->whereColumn('g.id', 't.grant_id'))
                ->delete()
                + $this->db->table(McpTables::CODES.' as k')
                    ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from(McpTables::GRANTS.' as g')->whereColumn('g.id', 'k.grant_id'))
                    ->delete();
            // Clients from metadata documents that never got a grant: any signed-in actor can
            // make one by opening an authorization link, so they do not pile up.
            $deleted += $this->db->table(McpTables::CLIENTS.' as c')->where('c.kind', 'cimd')->where('c.created_at', '<=', $dayAgo)
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from(McpTables::GRANTS.' as g')->whereColumn('g.client_ref', 'c.id'))
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from(McpTables::REQUESTS.' as r')->whereColumn('r.client_ref', 'c.id'))
                ->delete();

            return $deleted;
        });
    }

    /** Issues an access token ({@see McpGrants::ACCESS_SECONDS}) and a refresh token (until `$refreshExpiresAt`, never past the grant) of `$grant` at `$level`. */
    public function issuePair(Grant $grant, McpLevel $level, int $refreshExpiresAt): IssuedPair
    {
        $access = TokenSecret::generate(TokenKind::Access);
        $refresh = TokenSecret::generate(TokenKind::Refresh);
        $now = self::clock();
        $row = static fn (TokenSecret $secret, TokenKind $kind, int $expiresAt): array => [
            'kind' => $kind->value, 'token_hash' => $secret->hash(), 'prefix' => $secret->shownPrefix(),
            'owner_key' => $grant->owner->key(), 'user_type' => $grant->owner->userType, 'user_id' => $grant->owner->userId,
            'grant_id' => $grant->id, 'resource' => $grant->resource, 'level' => $level->value, 'created_at' => $now, 'expires_at' => $expiresAt,
        ];
        $this->db->run(fn (): bool => $this->db->table(McpTables::TOKENS)->insert([
            $row($access, TokenKind::Access, $now + McpGrants::ACCESS_SECONDS),
            $row($refresh, TokenKind::Refresh, min($refreshExpiresAt, $grant->expiresAt)),
        ]));

        return new IssuedPair($access, $refresh);
    }

    /** The owner's live personal token `$id`. */
    public function find(Owner $owner, int $id): ?StoredToken
    {
        $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::TOKENS)->select(self::COLUMNS)->where('id', $id)
            ->where('kind', TokenKind::Personal->value)->where('owner_key', $owner->key())
            ->whereNull('revoked_at')->where('expires_at', '>', self::clock())->first());

        return $row === null ? null : StoredToken::fromRow($row);
    }

    /** Now, in Unix seconds, as the framework's clock (and its tests) say. */
    public static function clock(): int
    {
        return Date::now()->getTimestamp();
    }

    /** The expiry of `$current` raised to `$level`: its own, clamped to the level's longest life from creation; null when that is already past. */
    private static function raisedExpiry(StoredToken $current, McpLevel $level, McpLimits $limits): ?int
    {
        $expiresAt = min($current->expiresAt, $current->createdAt + $limits->maxDays->days($level) * 86400);

        return $expiresAt > self::clock() ? $expiresAt : null;
    }

    /** A token name: 1 to 80 characters, not blank, no control or bidi formatting characters (they would disguise the name in the list). */
    private static function isName(string $name): bool
    {
        return Mcp::isDisplayText($name, Mcp::MAX_TOKEN_NAME)
            && preg_match('/[\p{Cc}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', $name) !== 1;
    }
}
