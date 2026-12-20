<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpLimits;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\ConfirmClaims;
use Xite\Xitekit\Core\Mcp\ReservedKind;
use Xite\Xitekit\Core\Mcp\Settle;
use Xite\Xitekit\Core\Mcp\TokenKind;
use Xite\Xitekit\Core\Mcp\TokenSecret;
use Xite\Xitekit\Core\Mcp\ToolError;
use Xite\Xitekit\Core\Mcp\ToolErrorCode;
use Xite\Xitekit\Laravel\Mcp\IssuedToken;
use Xite\Xitekit\Laravel\Mcp\McpGuards;
use Xite\Xitekit\Laravel\Mcp\McpTables;
use Xite\Xitekit\Laravel\Mcp\McpTokens;
use Xite\Xitekit\Laravel\Mcp\Owner;
use Xite\Xitekit\Laravel\Mcp\TokenRefusal;

const MCP_RESOURCE = 'https://app.example.com/mcp';

function mcpMigrate(): void
{
    (require __DIR__.'/../../../../database/migrations/0000_00_00_000003_create_xitekit_mcp_tables.php')->up();
}

function mcpOwner(int|string $id = 1): Owner
{
    $owner = Owner::of('admin', new GenericUser(['id' => $id]));
    assert($owner instanceof Owner);

    return $owner;
}

function mcpIssue(McpTokens $tokens, Owner $owner, McpLevel $level = McpLevel::Read, ?int $days = null, ?McpMaxLevel $cap = null): IssuedToken
{
    $issued = $tokens->create($owner, 'Agent', $level, $days, $cap ?? McpMaxLevel::of(McpLevel::Full), McpLimits::defaults());
    assert($issued instanceof IssuedToken);

    return $issued;
}

/** An OAuth grant of `$owner` with an access token at `$level`; returns the secret. */
function mcpAccess(Owner $owner, McpLevel $tokenLevel, McpLevel $grantLevel, array $grant = [], array $client = [], array $token = []): string
{
    $now = McpTokens::clock();
    $clientId = DB::table(McpTables::CLIENTS)->insertGetId([
        'client_key' => hash('sha256', 'c'.random_int(1, PHP_INT_MAX)), 'client_id' => 'https://agent.example.com/c.json', 'kind' => 'cimd',
        'name' => 'Agent', 'redirect_uris' => '[]', 'auth_method' => 'none', 'created_at' => $now, ...$client,
    ]);
    $grantId = DB::table(McpTables::GRANTS)->insertGetId([
        'owner_key' => $owner->key(), 'user_type' => $owner->userType, 'user_id' => $owner->userId, 'client_ref' => $clientId,
        'level' => $grantLevel->value, 'resource' => MCP_RESOURCE, 'created_at' => $now, 'activated_at' => $now, 'expires_at' => $now + 86400, ...$grant,
    ]);
    $secret = TokenSecret::generate(TokenKind::Access);
    DB::table(McpTables::TOKENS)->insert([
        'kind' => 'access', 'token_hash' => $secret->hash(), 'prefix' => $secret->shownPrefix(), 'owner_key' => $owner->key(),
        'user_type' => $owner->userType, 'user_id' => $owner->userId, 'grant_id' => $grantId, 'resource' => MCP_RESOURCE,
        'level' => $tokenLevel->value, 'created_at' => $now, 'expires_at' => $now + 3600, ...$token,
    ]);

    return $secret->expose();
}

beforeEach(function (): void {
    mcpMigrate();
    $this->tokens = new McpTokens;
    $this->travelTo('2026-03-01 10:00:00');
});

it('names owners only by well-formed ids', function (): void {
    expect(mcpOwner(5)->key())->toBe(mcpOwner('5')->key())
        ->and(mcpOwner(5)->key())->not->toBe(Owner::fromParts('user', '5')?->key())
        ->and(Owner::fromParts('admin', '5 '))->toBeNull()
        ->and(Owner::fromParts('admin', ''))->toBeNull()
        ->and(Owner::fromParts('admin', "5\n"))->toBeNull()
        ->and(Owner::fromParts('admin', str_repeat('x', 65)))->toBeNull()
        ->and(Owner::of('admin', new GenericUser(['id' => null])))->toBeNull();
});

it('creates personal tokens and keeps only the digest', function (): void {
    $issued = mcpIssue($this->tokens, mcpOwner(), McpLevel::Write);
    $secret = $issued->secret->expose();
    $row = DB::table(McpTables::TOKENS)->first();
    expect($secret)->toStartWith('xkmcp_pat_')
        ->and(json_encode($row))->not->toContain(substr($secret, 10))
        ->and($row->token_hash)->toBe(hash('sha256', $secret))
        ->and($issued->token->expiresAt - $issued->token->createdAt)->toBe(30 * 86400)
        ->and($this->tokens->authenticate($secret, MCP_RESOURCE)?->id)->toBe($issued->token->id)
        ->and($this->tokens->list(mcpOwner()))->toHaveCount(1)
        ->and($this->tokens->list(mcpOwner(2)))->toBe([]);
    $full = mcpIssue($this->tokens, mcpOwner(), McpLevel::Full);
    expect($full->token->expiresAt - $full->token->createdAt)->toBe(7 * 86400);
});

it('refuses bad names, lifetimes, levels above the cap and too many tokens', function (): void {
    $limits = McpLimits::of(2, LevelDays::of(10, 10, 5));
    $cap = McpMaxLevel::of(McpLevel::Write);
    foreach (['', '   ', str_repeat('n', 81), "a\u{202E}b", "a\nb", "a\u{200B}b"] as $name) {
        expect($this->tokens->create(mcpOwner(), $name, McpLevel::Read, null, $cap, $limits))->toBe(TokenRefusal::BadName);
    }
    expect($this->tokens->create(mcpOwner(), 'A', McpLevel::Full, null, $cap, $limits))->toBe(TokenRefusal::AboveCap)
        ->and($this->tokens->create(mcpOwner(), 'A', McpLevel::Read, null, McpMaxLevel::of(null), $limits))->toBe(TokenRefusal::AboveCap)
        ->and($this->tokens->create(mcpOwner(), 'A', McpLevel::Read, 0, $cap, $limits))->toBe(TokenRefusal::BadDays)
        ->and($this->tokens->create(mcpOwner(), 'A', McpLevel::Read, 11, $cap, $limits))->toBe(TokenRefusal::BadDays)
        ->and(McpTokens::checkCreate('A', McpLevel::Read, null, $cap, $limits))->toBe(10);
    $this->tokens->create(mcpOwner(), 'A', McpLevel::Read, null, $cap, $limits);
    $this->tokens->create(mcpOwner(), 'B', McpLevel::Read, null, $cap, $limits);
    expect($this->tokens->create(mcpOwner(), 'C', McpLevel::Read, null, $cap, $limits))->toBe(TokenRefusal::TooMany)
        ->and($this->tokens->create(mcpOwner(2), 'C', McpLevel::Read, null, $cap, $limits))->toBeInstanceOf(IssuedToken::class);
});

it('rotates the secret on a raise and never extends a lifetime', function (): void {
    $limits = McpLimits::defaults();
    $full = McpMaxLevel::of(McpLevel::Full);
    $issued = mcpIssue($this->tokens, mcpOwner(), McpLevel::Read, 30);
    $old = $issued->secret->expose();
    $id = $issued->token->id;
    expect($this->tokens->checkLevel(mcpOwner(), $id, McpLevel::Full, $full, $limits))->toBe(McpLevel::Read);
    $raised = $this->tokens->changeLevel(mcpOwner(), $id, McpLevel::Read, McpLevel::Full, $full, $limits);
    assert(is_array($raised));
    [$token, $secret] = $raised;
    expect($secret)->toBeInstanceOf(TokenSecret::class)
        ->and($token->level)->toBe(McpLevel::Full)
        ->and($token->expiresAt)->toBe($issued->token->createdAt + 30 * 86400)
        ->and($this->tokens->authenticate($old, MCP_RESOURCE))->toBeNull()
        ->and($this->tokens->authenticate($secret->expose(), MCP_RESOURCE)?->level)->toBe(McpLevel::Full);
    // Lowering keeps the secret and the expiry.
    $lowered = $this->tokens->changeLevel(mcpOwner(), $id, McpLevel::Full, McpLevel::Read, $full, $limits);
    assert(is_array($lowered));
    expect($lowered[1])->toBeNull()->and($lowered[0]->expiresAt)->toBe($token->expiresAt);
    // A raise of a token older than the new level's longest life is refused and keeps it alive.
    $aged = mcpIssue($this->tokens, mcpOwner(), McpLevel::Read, 300);
    $this->travel(31)->days();
    expect($this->tokens->checkLevel(mcpOwner(), $aged->token->id, McpLevel::Full, $full, $limits))->toBe(TokenRefusal::BadDays)
        ->and($this->tokens->changeLevel(mcpOwner(), $aged->token->id, McpLevel::Read, McpLevel::Full, $full, $limits))->toBe(TokenRefusal::BadDays)
        ->and($this->tokens->authenticate($aged->secret->expose(), MCP_RESOURCE))->not->toBeNull();
});

it('changes a level only from the level decided on and within the cap', function (): void {
    $limits = McpLimits::defaults();
    $full = McpMaxLevel::of(McpLevel::Full);
    $issued = mcpIssue($this->tokens, mcpOwner(), McpLevel::Write);
    $id = $issued->token->id;
    expect($this->tokens->changeLevel(mcpOwner(), $id, McpLevel::Read, McpLevel::Full, $full, $limits))->toBe(TokenRefusal::Changed)
        ->and($this->tokens->changeLevel(mcpOwner(), $id, McpLevel::Write, McpLevel::Full, McpMaxLevel::of(McpLevel::Write), $limits))->toBe(TokenRefusal::AboveCap)
        ->and($this->tokens->checkLevel(mcpOwner(), $id, McpLevel::Full, McpMaxLevel::of(McpLevel::Write), $limits))->toBe(TokenRefusal::AboveCap)
        ->and($this->tokens->changeLevel(mcpOwner(2), $id, McpLevel::Write, McpLevel::Read, $full, $limits))->toBe(TokenRefusal::NotFound)
        ->and($this->tokens->checkLevel(mcpOwner(2), $id, McpLevel::Read, $full, $limits))->toBe(TokenRefusal::NotFound);
    $same = $this->tokens->changeLevel(mcpOwner(), $id, McpLevel::Write, McpLevel::Write, $full, $limits);
    assert(is_array($same));
    expect($same[1])->toBeNull()
        ->and($this->tokens->authenticate($issued->secret->expose(), MCP_RESOURCE)?->level)->toBe(McpLevel::Write);
});

it('revokes one token of its owner only, and every token and grant of an owner', function (): void {
    $mine = mcpIssue($this->tokens, mcpOwner());
    $other = mcpIssue($this->tokens, mcpOwner(2));
    expect($this->tokens->revoke(mcpOwner(2), $mine->token->id))->toBeFalse()
        ->and($this->tokens->revoke(mcpOwner(), $mine->token->id))->toBeTrue()
        ->and($this->tokens->revoke(mcpOwner(), $mine->token->id))->toBeFalse()
        ->and($this->tokens->authenticate($mine->secret->expose(), MCP_RESOURCE))->toBeNull();
    $second = mcpIssue($this->tokens, mcpOwner());
    $access = mcpAccess(mcpOwner(), McpLevel::Read, McpLevel::Read);
    expect($this->tokens->revokeAll(mcpOwner()))->toBe(2)
        ->and($this->tokens->authenticate($second->secret->expose(), MCP_RESOURCE))->toBeNull()
        ->and($this->tokens->authenticate($access, MCP_RESOURCE))->toBeNull()
        ->and(DB::table(McpTables::GRANTS)->value('revoked_reason'))->toBe('all')
        ->and($this->tokens->authenticate($other->secret->expose(), MCP_RESOURCE))->not->toBeNull();
});

it('lets in access tokens only with a live grant, an enabled client and our resource', function (): void {
    $owner = mcpOwner();
    $live = mcpAccess($owner, McpLevel::Full, McpLevel::Write);
    $token = $this->tokens->authenticate($live, MCP_RESOURCE);
    expect($token?->level)->toBe(McpLevel::Write)
        ->and($token?->principal()?->id)->toBe((string) $token?->grantId)
        ->and($token?->principal()?->kind->value)->toBe('grant')
        ->and($this->tokens->authenticate($live, 'https://other.example.com/mcp'))->toBeNull();
    $now = McpTokens::clock();
    foreach ([
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, grant: ['revoked_at' => $now]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, grant: ['activated_at' => null]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, grant: ['expires_at' => $now]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, grant: ['owner_key' => mcpOwner(2)->key()]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, client: ['disabled_at' => $now]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, token: ['expires_at' => $now]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, token: ['revoked_at' => $now]),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, token: ['level' => 'admin']),
        mcpAccess($owner, McpLevel::Read, McpLevel::Read, grant: ['level' => 'admin']),
    ] as $dead) {
        expect($this->tokens->authenticate($dead, MCP_RESOURCE))->toBeNull();
    }
    // Refresh tokens, unshaped and foreign secrets are never let in here.
    $refresh = TokenSecret::generate(TokenKind::Refresh);
    DB::table(McpTables::TOKENS)->where('token_hash', hash('sha256', $live))->update(['kind' => 'refresh', 'token_hash' => $refresh->hash()]);
    expect($this->tokens->authenticate($refresh->expose(), MCP_RESOURCE))->toBeNull()
        ->and($this->tokens->authenticate('xkmcp_pat_short', MCP_RESOURCE))->toBeNull()
        ->and($this->tokens->authenticate('random', MCP_RESOURCE))->toBeNull();
    // A personal token presented as an access token's hash never matches the other kind.
    $personal = mcpIssue($this->tokens, $owner);
    DB::table(McpTables::TOKENS)->where('id', $personal->token->id)->update(['kind' => 'access']);
    expect($this->tokens->authenticate($personal->secret->expose(), MCP_RESOURCE))->toBeNull();
});

it('expires tokens and prunes what no request can reach', function (): void {
    $issued = mcpIssue($this->tokens, mcpOwner(), McpLevel::Read, 1);
    $this->travel(1)->days();
    expect($this->tokens->authenticate($issued->secret->expose(), MCP_RESOURCE))->toBeNull()
        ->and($this->tokens->list(mcpOwner()))->toBe([]);
    $this->travelTo(now()->addDays(30)->subSecond());
    expect($this->tokens->prune())->toBe(0);
    $this->travel(1)->seconds();
    expect($this->tokens->prune())->toBe(1)
        ->and(DB::table(McpTables::TOKENS)->count())->toBe(0);
    $this->artisan('xitekit:mcp:prune')->expectsOutputToContain('0 MCP rows pruned.')->assertSuccessful();
});

it('prunes the tokens of a pruned grant with it', function (): void {
    $secret = mcpAccess(mcpOwner(), McpLevel::Read, McpLevel::Read, token: ['expires_at' => McpTokens::clock() + 90 * 86400]);
    expect($this->tokens->authenticate($secret, MCP_RESOURCE))->not->toBeNull();
    $this->travel(31)->days();
    // The grant ended a month ago; its long-lived token goes with it, not 30 days after its own end.
    expect($this->tokens->prune())->toBeGreaterThanOrEqual(2)
        ->and(DB::table(McpTables::GRANTS)->count())->toBe(0)
        ->and(DB::table(McpTables::TOKENS)->count())->toBe(0);
});

it('records a use at most once a minute', function (): void {
    $issued = mcpIssue($this->tokens, mcpOwner());
    $this->tokens->touch($issued->token, '203.0.113.9', "Agent\xFF".str_repeat('x', 300));
    $row = DB::table(McpTables::TOKENS)->first();
    expect($row->last_ip)->toBe('203.0.113.9')
        ->and(mb_strlen($row->user_agent))->toBe(255);
    $token = $this->tokens->authenticate($issued->secret->expose(), MCP_RESOURCE);
    assert($token !== null);
    $this->tokens->touch($token, '203.0.113.10', null);
    expect(DB::table(McpTables::TOKENS)->value('last_ip'))->toBe('203.0.113.9');
});

it('reserves, replays and frees idempotency keys', function (): void {
    $guards = new McpGuards;
    expect($guards->reserve('personal:1', 'k1', 'notes.save', str_repeat('a', 64))->kind)->toBe(ReservedKind::Fresh)
        ->and($guards->reserve('personal:1', 'k1', 'notes.save', str_repeat('a', 64))->kind)->toBe(ReservedKind::Running)
        ->and($guards->reserve('personal:1', 'k1', 'notes.save', str_repeat('b', 64))->kind)->toBe(ReservedKind::Mismatch)
        ->and($guards->reserve('personal:1', 'k1', 'notes.drop', str_repeat('a', 64))->kind)->toBe(ReservedKind::Mismatch)
        ->and($guards->reserve('personal:2', 'k1', 'notes.save', str_repeat('a', 64))->kind)->toBe(ReservedKind::Fresh);
    $guards->settle('personal:1', 'k1', Settle::answer((object) ['id' => 5, 'price' => 1.0]));
    $replay = $guards->reserve('personal:1', 'k1', 'notes.save', str_repeat('a', 64));
    expect($replay->kind)->toBe(ReservedKind::Replay)
        ->and(json_encode($replay->answer, JSON_PRESERVE_ZERO_FRACTION))->toBe('{"id":5,"price":1.0}');
    $guards->settle('personal:2', 'k1', Settle::failed(ToolError::internal()));
    $failed = $guards->reserve('personal:2', 'k1', 'notes.save', str_repeat('a', 64));
    expect($failed->kind)->toBe(ReservedKind::ReplayError)->and($failed->error?->kind)->toBe(ToolErrorCode::Internal);
    $guards->reserve('personal:3', 'k1', 'notes.save', str_repeat('a', 64));
    $guards->settle('personal:3', 'k1', Settle::free());
    expect($guards->reserve('personal:3', 'k1', 'notes.save', str_repeat('a', 64))->kind)->toBe(ReservedKind::Fresh);
    // The table keeps digests only, the arguments' keyed with the application key.
    $row = DB::table(McpTables::IDEMPOTENCY)->first();
    expect($row->principal_key)->toBe(hash('sha256', 'personal:1'))
        ->and($row->key_hash)->toBe(hash('sha256', 'k1'))
        ->and($row->args_digest)->not->toBe(str_repeat('a', 64));
    // A day later the key is free again.
    $this->travel(24)->hours();
    expect($guards->reserve('personal:1', 'k1', 'notes.drop', str_repeat('c', 64))->kind)->toBe(ReservedKind::Fresh);
});

it('refuses idempotency keys without an application key', function (): void {
    config(['app.key' => '']);
    expect(fn () => new McpGuards()->reserve('personal:1', 'k1', 'notes.save', str_repeat('a', 64)))
        ->toThrow(ToolError::class);
});

it('seals confirm claims and spends a nonce once', function (): void {
    $guards = new McpGuards;
    $claims = new ConfirmClaims(ConfirmClaims::KIND, 'personal:1', 'notes.drop', str_repeat('a', 64), str_repeat('d', 64), $guards->clock() + 900, 'nonce-1');
    $sealed = $guards->seal($claims);
    expect($sealed)->not->toContain('notes.drop')
        ->and($guards->open($sealed)?->toArray())->toBe($claims->toArray())
        ->and($guards->open(substr_replace($sealed, $sealed[40] === 'A' ? 'B' : 'A', 40, 1)))->toBeNull()
        ->and($guards->open(Crypt::encryptString('{"kind":"other"}')))->toBeNull()
        ->and($guards->open('not sealed'))->toBeNull()
        ->and($guards->spendOnce('nonce-1', $guards->clock() + 900))->toBeTrue()
        ->and($guards->spendOnce('nonce-1', $guards->clock() + 900))->toBeFalse()
        ->and(Cache::has('xkmcp:confirm:nonce-1'))->toBeFalse();
});
