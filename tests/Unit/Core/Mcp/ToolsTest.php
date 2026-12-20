<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\Args;
use Xite\Xitekit\Core\Mcp\Caller;
use Xite\Xitekit\Core\Mcp\ConfirmClaims;
use Xite\Xitekit\Core\Mcp\Guards;
use Xite\Xitekit\Core\Mcp\Mode;
use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\Redact;
use Xite\Xitekit\Core\Mcp\Registry;
use Xite\Xitekit\Core\Mcp\RegistryError;
use Xite\Xitekit\Core\Mcp\Reserved;
use Xite\Xitekit\Core\Mcp\Settle;
use Xite\Xitekit\Core\Mcp\SettleKind;
use Xite\Xitekit\Core\Mcp\StepUp;
use Xite\Xitekit\Core\Mcp\TokenKind;
use Xite\Xitekit\Core\Mcp\TokenSecret;
use Xite\Xitekit\Core\Mcp\Tool;
use Xite\Xitekit\Core\Mcp\ToolError;
use Xite\Xitekit\Core\Mcp\ToolErrorCode;

final class MemoryGuards implements Guards
{
    /** @var array<string, array{tool: string, sha: string, outcome: ?Settle}> */
    public array $keys = [];

    /** @var array<string, true> */
    public array $spent = [];

    public int $time = 1_800_000_000;

    public function reserve(string $principal, string $key, string $tool, string $argsSha256): Reserved
    {
        $slot = "{$principal}|{$key}";
        $held = $this->keys[$slot] ?? null;
        if ($held === null) {
            $this->keys[$slot] = ['tool' => $tool, 'sha' => $argsSha256, 'outcome' => null];

            return Reserved::fresh();
        }
        if ($held['tool'] !== $tool || $held['sha'] !== $argsSha256) {
            return Reserved::mismatch();
        }

        return match ($held['outcome']?->kind) {
            null => Reserved::running(),
            SettleKind::Answer => Reserved::replay($held['outcome']->answer),
            SettleKind::Failed => Reserved::replayError($held['outcome']->error ?? ToolError::internal()),
            SettleKind::Free => Reserved::running(),
        };
    }

    public function settle(string $principal, string $key, Settle $outcome): void
    {
        $slot = "{$principal}|{$key}";
        if ($outcome->kind === SettleKind::Free) {
            unset($this->keys[$slot]);

            return;
        }
        $this->keys[$slot]['outcome'] = $outcome;
    }

    public function seal(ConfirmClaims $claims): string
    {
        $body = base64_encode(json_encode($claims->toArray(), JSON_THROW_ON_ERROR));

        return $body.'.'.hash_hmac('sha256', $body, 'test-key');
    }

    public function open(string $sealed): ?ConfirmClaims
    {
        [$body, $mac] = array_pad(explode('.', $sealed, 2), 2, '');
        if (! hash_equals(hash_hmac('sha256', $body, 'test-key'), $mac)) {
            return null;
        }
        $data = json_decode((string) base64_decode($body, true), true);

        return is_array($data) ? ConfirmClaims::fromArray($data) : null;
    }

    public function spendOnce(string $nonce, int $expiresAt): bool
    {
        if (isset($this->spent[$nonce])) {
            return false;
        }
        $this->spent[$nonce] = true;

        return true;
    }

    public function clock(): int
    {
        return $this->time;
    }
}

final class BrokenGuards implements Guards
{
    public function __construct(private readonly MemoryGuards $inner, private readonly string $breaks) {}

    public function reserve(string $principal, string $key, string $tool, string $argsSha256): Reserved
    {
        $this->breakIf('reserve');

        return $this->inner->reserve($principal, $key, $tool, $argsSha256);
    }

    public function settle(string $principal, string $key, Settle $outcome): void
    {
        $this->breakIf('settle');
        $this->inner->settle($principal, $key, $outcome);
    }

    public function seal(ConfirmClaims $claims): string
    {
        return $this->inner->seal($claims);
    }

    public function open(string $sealed): ?ConfirmClaims
    {
        return $this->inner->open($sealed);
    }

    public function spendOnce(string $nonce, int $expiresAt): bool
    {
        $this->breakIf('spend');

        return $this->inner->spendOnce($nonce, $expiresAt);
    }

    public function clock(): int
    {
        return $this->inner->clock();
    }

    private function breakIf(string $step): void
    {
        if ($step === $this->breaks) {
            throw new RuntimeException('redis at cache.internal refused');
        }
    }
}

final class ToolCtx
{
    public int $writes = 0;

    /** @var list<string> */
    public array $records = ['a', 'b'];
}

function mcpRegistry(): Registry
{
    return Registry::of(
        Tool::whoami('whoami', 'Who you are.', static fn (ToolCtx $ctx): array => ['id' => 1]),
        Tool::read('items_list', 'items.view', 'Lists items.', Args::make()->string('q', 'Search.', maxLength: 20)->integer('page', minimum: 1), static fn (ToolCtx $ctx, array $args): array => ['items' => $ctx->records, 'args' => $args]),
        Tool::write('items_add', 'items.manage', 'Adds an item.', Args::make()->string('name', required: true, minLength: 1), static function (ToolCtx $ctx, array $args, Mode $mode): array {
            if ($mode === Mode::Apply) {
                $ctx->writes++;
                $ctx->records[] = $args['name'];
            }

            return ['after' => $args['name'], 'applied' => $mode === Mode::Apply];
        }),
        Tool::destructive('items_clear', 'items.manage', 'Clears items.', Args::none(), static function (ToolCtx $ctx, array $args, Mode $mode): array {
            if ($mode === Mode::Apply) {
                $ctx->records = [];
            }

            return ['cleared' => $mode === Mode::Apply];
        }),
        Tool::twoStep('items_purge', 'items.manage', 'Purges items.', Args::make()->boolean('blocked'), static function (ToolCtx $ctx, array $args, Mode $mode): array {
            if ($mode === Mode::Apply) {
                $ctx->writes++;
                $ctx->records = [];

                return ['purged' => true];
            }

            return ['count' => count($ctx->records), 'blockers' => ($args['blocked'] ?? false) ? ['in use'] : []];
        }),
        Tool::write('items_fail', 'items.manage', 'Fails after writing.', Args::none(), static function (ToolCtx $ctx, array $args, Mode $mode): never {
            $ctx->writes++;

            throw new RuntimeException('database at db.internal:5432 refused password');
        }),
    );
}

/** @param list<string> $permissions */
function mcpCaller(Guards $guards, McpLevel $token = McpLevel::Full, McpMaxLevel $cap = McpMaxLevel::Full, array $permissions = ['items.view', 'items.manage'], ?Principal $principal = null): Caller
{
    return new Caller($principal ?? Principal::personal(5, 9), $token, $cap, static fn (string $permission): bool => in_array($permission, $permissions, true), $guards);
}

function mcpArgs(array $args): stdClass
{
    return json_decode(json_encode((object) $args, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
}

function mcpError(Closure $call): ToolError|StepUp
{
    try {
        $call();
    } catch (ToolError|StepUp $error) {
        return $error;
    }

    throw new LogicException('no refusal');
}

describe('MCP levels and secrets (D243 items 1 to 3)', function (): void {
    it('reads scopes and caps the level', function (): void {
        expect(McpLevel::fromScopes('offline_access mcp:read mcp:write'))->toBe(McpLevel::Write)
            ->and(McpLevel::fromScopes('mcp:admin openid'))->toBeNull()
            ->and(McpLevel::fromScopes('MCP:FULL'))->toBeNull()
            ->and(McpLevel::effective(McpLevel::Full, McpMaxLevel::Read))->toBe(McpLevel::Read)
            ->and(McpLevel::effective(McpLevel::Read, McpMaxLevel::Full))->toBe(McpLevel::Read)
            ->and(McpLevel::effective(McpLevel::Write, McpMaxLevel::None))->toBeNull()
            ->and(McpLevel::Full->scope())->toBe('mcp:full');
    });

    it('generates prefixed random secrets kept only as hashes', function (): void {
        $one = TokenSecret::generate(TokenKind::Personal);
        $two = TokenSecret::generate(TokenKind::Personal);

        expect($one->expose())->not->toBe($two->expose())
            ->and(TokenSecret::isShaped($one->expose(), TokenKind::Personal))->toBeTrue()
            ->and(TokenSecret::isShaped($one->expose(), TokenKind::Access))->toBeFalse()
            ->and(strlen($one->shownPrefix()))->toBe(14)
            ->and($one->hash())->toBe(hash('sha256', $one->expose()))
            ->and(print_r($one, true))->not->toContain($one->expose())
            ->and(fn () => serialize($one))->toThrow(LogicException::class)
            ->and(TokenKind::ofSecret(TokenSecret::generate(TokenKind::Refresh)->expose()))->toBe(TokenKind::Refresh)
            ->and(TokenKind::ofSecret('mcp-abc'))->toBeNull();
    });
});

describe('MCP registry and tools (D243 items 2 and 9)', function (): void {
    it('lists only permitted tools within the cap and the level', function (): void {
        $guards = new MemoryGuards;
        $names = static fn (Caller $caller): array => array_map(static fn (Tool $tool): string => $tool->name, mcpRegistry()->listed($caller));

        expect($names(mcpCaller($guards, McpLevel::Read)))->toBe(['items_list', 'whoami'])
            ->and($names(mcpCaller($guards, McpLevel::Full, permissions: [])))->toBe(['whoami'])
            ->and($names(mcpCaller($guards, McpLevel::Full, McpMaxLevel::Write)))->toBe(['items_add', 'items_fail', 'items_list', 'whoami']);
    });

    it('steps up within the cap and answers unknown otherwise', function (): void {
        $guards = new MemoryGuards;
        $registry = mcpRegistry();
        $stepUp = mcpError(fn () => $registry->call(mcpCaller($guards, McpLevel::Read), 'items_add', new ToolCtx, mcpArgs(['name' => 'x'])));

        expect($stepUp)->toBeInstanceOf(StepUp::class)
            ->and($stepUp->level)->toBe(McpLevel::Write)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards, McpLevel::Read, McpMaxLevel::Read), 'items_add', new ToolCtx, null))->getMessage())->toBe(ToolError::unknownTool()->getMessage())
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards, permissions: []), 'items_list', new ToolCtx, null))->getMessage())->toBe(ToolError::unknownTool()->getMessage())
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'nope', new ToolCtx, null))->getMessage())->toBe(ToolError::unknownTool()->getMessage());
    });

    it('parses arguments without echoing them', function (): void {
        $guards = new MemoryGuards;
        $registry = mcpRegistry();
        $ran = $registry->call(mcpCaller($guards), 'items_list', new ToolCtx, mcpArgs(['q' => 'pad', 'page' => 2]));
        $unknown = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_list', new ToolCtx, mcpArgs(['xkmcp_pat_secretkey' => 1])));

        expect($ran->value->args->q)->toBe('pad')
            ->and($unknown->kind)->toBe(ToolErrorCode::Invalid)
            ->and(json_encode($unknown->toArray()))->not->toContain('xkmcp')
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_list', new ToolCtx, mcpArgs(['page' => 0])))->kind)->toBe(ToolErrorCode::Invalid)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_list', new ToolCtx, mcpArgs(['page' => '2'])))->kind)->toBe(ToolErrorCode::Invalid)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_list', new ToolCtx, [1, 2]))->kind)->toBe(ToolErrorCode::Invalid)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_add', new ToolCtx, null))->kind)->toBe(ToolErrorCode::Invalid);
    });

    it('dry runs, applies and replays by idempotency key', function (): void {
        $guards = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();
        $dry = $registry->call(mcpCaller($guards), 'items_add', $ctx, mcpArgs(['name' => 'c', 'dry_run' => true]));
        $first = $registry->call(mcpCaller($guards), 'items_add', $ctx, mcpArgs(['name' => 'c', 'idempotency_key' => 'key-0123456789abcdef']));
        $again = $registry->call(mcpCaller($guards), 'items_add', $ctx, mcpArgs(['name' => 'c', 'idempotency_key' => 'key-0123456789abcdef']));
        $other = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_add', $ctx, mcpArgs(['name' => 'd', 'idempotency_key' => 'key-0123456789abcdef'])));
        $otherPrincipal = $registry->call(mcpCaller($guards, principal: Principal::grant(5, 9)), 'items_add', $ctx, mcpArgs(['name' => 'd', 'idempotency_key' => 'key-0123456789abcdef']));

        expect($dry->value->applied)->toBeFalse()
            ->and($first->replayed)->toBeFalse()
            ->and($again->replayed)->toBeTrue()
            ->and($ctx->writes)->toBe(2)
            ->and($other->kind)->toBe(ToolErrorCode::Conflict)
            ->and($otherPrincipal->replayed)->toBeFalse()
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_add', $ctx, mcpArgs(['name' => 'e', 'idempotency_key' => 'short'])))->kind)->toBe(ToolErrorCode::Invalid);
    });

    it('keeps a failure after a write for replay and hides its cause', function (): void {
        $guards = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();
        $first = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_fail', $ctx, mcpArgs(['idempotency_key' => 'fail-0123456789abcd'])));
        $again = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_fail', $ctx, mcpArgs(['idempotency_key' => 'fail-0123456789abcd'])));

        expect($first->kind)->toBe(ToolErrorCode::Internal)
            ->and($first->getMessage())->toBe('Internal error.')
            ->and(json_encode($first->toArray()))->not->toContain('db.internal')
            ->and($first->getPrevious())->toBeInstanceOf(RuntimeException::class)
            ->and($again->kind)->toBe(ToolErrorCode::Internal)
            ->and($ctx->writes)->toBe(1);
    });

    it('asks a destructive apply for confirm and a reason', function (): void {
        $guards = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();

        expect(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_clear', $ctx, mcpArgs([])))->kind)->toBe(ToolErrorCode::ConfirmRequired)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_clear', $ctx, mcpArgs(['confirm' => true, 'reason' => '   short   '])))->kind)->toBe(ToolErrorCode::ConfirmRequired)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_clear', $ctx, mcpArgs(['confirm' => true, 'reason' => str_repeat('x', 501)])))->kind)->toBe(ToolErrorCode::Invalid)
            ->and($registry->call(mcpCaller($guards), 'items_clear', $ctx, mcpArgs(['confirm' => true, 'reason' => 'clean up the test data']))->value->cleared)->toBeTrue()
            ->and($ctx->records)->toBe([]);
    });

    it('binds a two-step confirm token to the principal, the arguments and the preview', function (): void {
        $guards = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();
        $apply = static fn (string $token, ?Principal $principal = null, array $extra = []) => $registry->call(mcpCaller($guards, principal: $principal), 'items_purge', $ctx, mcpArgs(['confirm' => true, 'reason' => 'remove the old items', 'confirm_token' => $token] + $extra));
        $preview = $registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['dry_run' => true]));
        $token = $preview->value->confirm_token;
        $blocked = $registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['dry_run' => true, 'blocked' => true]));

        expect($preview->value->confirm_expires_in_seconds)->toBe(900)
            ->and(property_exists($blocked->value, 'confirm_token'))->toBeFalse()
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['confirm' => true, 'reason' => 'remove the old items'])))->kind)->toBe(ToolErrorCode::ConfirmRequired)
            ->and(mcpError(fn () => $apply($token, Principal::grant(5, 9)))->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and(mcpError(fn () => $apply($token, null, ['blocked' => false]))->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and(mcpError(fn () => $apply($token.'x'))->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and($ctx->writes)->toBe(0);

        $ctx->records[] = 'c';
        expect(mcpError(fn () => $apply($token))->kind)->toBe(ToolErrorCode::Conflict)
            ->and(mcpError(fn () => $apply($token))->kind)->toBe(ToolErrorCode::ConfirmInvalid);

        $fresh = $registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['dry_run' => true]))->value->confirm_token;
        $guards->time += 901;
        expect(mcpError(fn () => $apply($fresh))->kind)->toBe(ToolErrorCode::ConfirmInvalid);
        $guards->time -= 901;
        expect($apply($fresh)->value->purged)->toBeTrue()->and($ctx->writes)->toBe(1);
    });

    it('refuses bad registries', function (Closure $build, string $message): void {
        expect(fn () => $build())->toThrow(RegistryError::class, $message);
    })->with([
        'bad name' => [fn () => Registry::of(Tool::read('Items', 'p', 'd', Args::none(), static fn (): int => 1)), 'snake_case'],
        'duplicate' => [fn () => Registry::of(Tool::read('a', 'p', 'd', Args::none(), static fn (): int => 1), Tool::read('a', 'p', 'd', Args::none(), static fn (): int => 1)), 'two MCP tools'],
        'guard argument' => [fn () => Registry::of(Tool::destructive('a', 'p', 'd', Args::make()->string('reason'), static fn (): int => 1)), "guard's name"],
        'account security' => [fn () => Registry::of(Tool::twoStep('tokens_create', 'p', 'd', Args::none(), static fn (): int => 1)->accountSecurity()), 'did not allow'],
        'account security not two-step' => [fn () => Registry::allowing([Tool::write('tokens_create', 'p', 'd', Args::none(), static fn (): int => 1)->accountSecurity()], ['tokens_create']), 'two-step'],
        'allowed name of nothing' => [fn () => Registry::allowing([], ['tokens_create']), 'no account-security tool'],
    ]);

    it('takes an allowed account-security tool', function (): void {
        $registry = Registry::allowing([Tool::twoStep('tokens_create', 'p', 'd', Args::none(), static fn (): array => [])->accountSecurity()], ['tokens_create']);

        expect($registry->find('tokens_create'))->not->toBeNull();
    });

    it('describes arguments and annotations', function (): void {
        $purge = mcpRegistry()->find('items_purge');
        $list = mcpRegistry()->find('items_list');

        expect(array_keys((array) $purge?->inputSchema()['properties']))->toBe(['blocked', 'dry_run', 'idempotency_key', 'confirm', 'reason', 'confirm_token'])
            ->and($purge?->annotations())->toBe(['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false])
            ->and($list?->inputSchema()['additionalProperties'])->toBeFalse()
            ->and($list?->annotations()['readOnlyHint'])->toBeTrue();
    });
});

describe('MCP audit redaction (D243 item 10)', function (): void {
    it('keeps secrets and payloads out of the log', function (): void {
        $args = mcpArgs([
            'id' => 5, 'password' => 'hunter2',
            'nested' => ['Api_Key' => 'k', 'note' => 'ok', 'pasted' => 'use xkmcp_pat_AbCdEf here'],
            'items' => [['session_cookie' => 'c']],
            'content' => str_repeat('QUJD', 100),
            'idempotency_key' => 'abcdefghijklmnop', 'token_id' => 7, 'token_ids' => [7, 8],
            'session_id' => 's3cr3t-session', 'secret_id' => 's3cr3t', 'tokens' => ['ghp_abc'], 'used_tokens' => 1200,
            'key_prefix' => 'xkmcp_pat_Ab', 'auth' => 'Bearer abc', 'header' => 'BEARER abc', 'basic' => 'Basic dXNlcjpwYXNz',
            'pwd' => 'x', 'passphrase' => 'x', 'pin' => '1234', 'otp' => '123456', 'recovery_code' => 'abcd-efgh', 'csrf' => 'x',
            'signature' => 'x', 'dsn' => 'x', 'privateKey' => 'x', 'database' => 'postgres://user:pa55@db.example.test/app',
            'jwt' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl', 'xkmcp_pat_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' => 1,
            'keywords' => 'brake pads', 'website' => 'https://example.test/catalog', 'newpassword' => 'x', 'clientSecret' => 'x',
            'DBPassword' => 'x', 'access_token2' => 'x', 'password1' => 'x', 'api:key' => 'x', 'passcode' => 'x', 'totp' => 'x', 'sid' => 'x',
            'tokens_plain' => [1], 'cmd' => "curl -H 'Authorization: Bearer sk-abc'", 'tab' => "Bearer\tabc",
            'note' => 'old token mcp-AbCdEfGhIjKlMnOpQr here', 'repo' => 'https://ghp_xxx@github.com/acme/app',
            'hook' => 'https://hooks.example.test/x?token=abc&v=1', 'header2' => 'token=eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2ln,',
            'pem' => "-----BEGIN PRIVATE KEY-----\nMII...", 'basic_plan' => 'basic plan for small teams', 'page' => 'see the mcp-server docs',
        ]);
        $r = Redact::value($args);

        expect($r->id)->toBe(5)->and($r->token_id)->toBe(7)->and($r->token_ids)->toBe([7, 8])->and($r->used_tokens)->toBe(1200)
            ->and($r->idempotency_key)->toBe('abcdefghijklmnop')->and($r->keywords)->toBe('brake pads')
            ->and($r->website)->toBe('https://example.test/catalog')->and($r->basic_plan)->toBe('basic plan for small teams')
            ->and($r->page)->toBe('see the mcp-server docs')->and($r->nested->note)->toBe('ok')->and($r->content->bytes)->toBe(400)
            ->and($r->nested->Api_Key)->toBe(Redact::REDACTED)->and($r->nested->pasted)->toBe(Redact::REDACTED)
            ->and($r->items[0]->session_cookie)->toBe(Redact::REDACTED)->and($r->{Redact::REDACTED})->toBe(1)
            ->and(json_encode($r))->not->toContain('xkmcp_pat_A');
        foreach (['password', 'session_id', 'secret_id', 'tokens', 'key_prefix', 'auth', 'header', 'basic', 'pwd', 'passphrase', 'pin', 'otp',
            'recovery_code', 'csrf', 'signature', 'dsn', 'newpassword', 'clientSecret', 'DBPassword', 'access_token2', 'password1', 'api:key',
            'passcode', 'totp', 'sid', 'cmd', 'tab', 'note', 'repo', 'hook', 'header2', 'pem', 'tokens_plain', 'privateKey', 'database', 'jwt'] as $key) {
            expect($r->{$key})->toBe(Redact::REDACTED, $key);
        }
    });

    it('hashes canonically', function (): void {
        expect(Redact::canonicalSha256(mcpArgs(['a' => 1, 'b' => [1, ['y' => 2, 'x' => 1]]])))->toBe(Redact::canonicalSha256(mcpArgs(['b' => [1, ['x' => 1, 'y' => 2]], 'a' => 1])))
            ->and(Redact::canonicalSha256(mcpArgs(['a' => 1])))->not->toBe(Redact::canonicalSha256(mcpArgs(['a' => '1'])));
    });
});

describe('MCP guard denials', function (): void {
    it('answers unknown for every tool at cap none, whoami included', function (): void {
        $guards = new MemoryGuards;

        expect(mcpRegistry()->listed(mcpCaller($guards, cap: McpMaxLevel::None)))->toBe([])
            ->and(mcpError(fn () => mcpRegistry()->call(mcpCaller($guards, cap: McpMaxLevel::None), 'whoami', new ToolCtx, null))->getMessage())->toBe(ToolError::unknownTool()->getMessage());
    });

    it('never runs a found tool beyond the caller', function (): void {
        $guards = new MemoryGuards;
        $tool = mcpRegistry()->find('items_add');
        $ctx = new ToolCtx;

        expect(mcpError(fn () => $tool?->call(mcpCaller($guards, McpLevel::Read, McpMaxLevel::None, []), $ctx, mcpArgs(['name' => 'x'])))->getMessage())->toBe(ToolError::unknownTool()->getMessage())
            ->and(mcpError(fn () => $tool?->call(mcpCaller($guards, McpLevel::Read), $ctx, mcpArgs(['name' => 'x']))))->toBeInstanceOf(StepUp::class)
            ->and($ctx->writes)->toBe(0);
    });

    it('refuses guard arguments of another type, null included', function (mixed $value, string $name): void {
        $ctx = new ToolCtx;
        $error = mcpError(fn () => mcpRegistry()->call(mcpCaller(new MemoryGuards), 'items_add', $ctx, mcpArgs(['name' => 'x', $name => $value])));

        expect($error->kind)->toBe(ToolErrorCode::Invalid)->and($ctx->writes)->toBe(0);
    })->with([
        'dry_run null' => [null, 'dry_run'],
        'dry_run text' => ['true', 'dry_run'],
        'dry_run one' => [1, 'dry_run'],
        'key 15' => [str_repeat('k', 15), 'idempotency_key'],
        'key 65' => [str_repeat('k', 65), 'idempotency_key'],
        'key space' => ['key with a space 123', 'idempotency_key'],
        'key non-ascii' => ['ключ-0123456789abcdef', 'idempotency_key'],
    ]);

    it('refuses confirm null and a reason short after a Unicode trim', function (): void {
        $registry = mcpRegistry();
        $guards = new MemoryGuards;

        expect(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_clear', new ToolCtx, mcpArgs(['confirm' => null, 'reason' => 'a long enough reason'])))->kind)->toBe(ToolErrorCode::Invalid)
            ->and(mcpError(fn () => $registry->call(mcpCaller($guards), 'items_clear', new ToolCtx, mcpArgs(['confirm' => true, 'reason' => "\u{3000}123456789\u{3000}"])))->kind)->toBe(ToolErrorCode::ConfirmRequired);
    });

    it('answers a running key as a conflict and frees a key after a failure before the write', function (): void {
        $guards = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();
        $guards->reserve(Principal::personal(5, 9)->key(), 'held-0123456789abcd', 'items_add', Redact::canonicalSha256(mcpArgs(['name' => 'x'])));
        $running = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_add', $ctx, mcpArgs(['name' => 'x', 'idempotency_key' => 'held-0123456789abcd'])));
        $otherTool = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_fail', $ctx, mcpArgs(['idempotency_key' => 'held-0123456789abcd'])));
        $badToken = mcpError(fn () => $registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['confirm' => true, 'reason' => 'remove the old items', 'confirm_token' => 'forged', 'idempotency_key' => 'free-0123456789abcd'])));

        expect($running->kind)->toBe(ToolErrorCode::Conflict)
            ->and($otherTool->kind)->toBe(ToolErrorCode::Conflict)
            ->and($badToken->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and(array_key_exists(Principal::personal(5, 9)->key().'|free-0123456789abcd', $guards->keys))->toBeFalse()
            ->and($ctx->writes)->toBe(0);
    });

    it('turns a failing guard into an internal error and frees or keeps the key as the reference does', function (): void {
        $memory = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();
        $token = $registry->call(mcpCaller($memory), 'items_purge', $ctx, mcpArgs(['dry_run' => true]))->value->confirm_token;
        $args = mcpArgs(['confirm' => true, 'reason' => 'remove the old items', 'confirm_token' => $token, 'idempotency_key' => 'spend-0123456789abc']);
        $spend = mcpError(fn () => $registry->call(mcpCaller(new BrokenGuards($memory, 'spend')), 'items_purge', $ctx, $args));
        $reserve = mcpError(fn () => $registry->call(mcpCaller(new BrokenGuards($memory, 'reserve')), 'items_add', $ctx, mcpArgs(['name' => 'x', 'idempotency_key' => 'reserve-0123456789a'])));
        $settled = $registry->call(mcpCaller(new BrokenGuards($memory, 'settle')), 'items_add', $ctx, mcpArgs(['name' => 'y', 'idempotency_key' => 'settle-0123456789ab']));

        expect($spend->kind)->toBe(ToolErrorCode::Internal)
            ->and(json_encode($spend->toArray()))->not->toContain('cache.internal')
            ->and(array_key_exists(Principal::personal(5, 9)->key().'|spend-0123456789abc', $memory->keys))->toBeFalse()
            ->and($reserve->kind)->toBe(ToolErrorCode::Internal)
            ->and($settled->value->applied)->toBeTrue()
            ->and($ctx->writes)->toBe(1);
    });

    it('refuses confirm tokens of another tool, another kind or at expiry', function (): void {
        $guards = new MemoryGuards;
        $ctx = new ToolCtx;
        $registry = mcpRegistry();
        $apply = static fn (string $token) => mcpError(fn () => $registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['confirm' => true, 'reason' => 'remove the old items', 'confirm_token' => $token])));
        $claims = $guards->open($registry->call(mcpCaller($guards), 'items_purge', $ctx, mcpArgs(['dry_run' => true]))->value->confirm_token);
        assert($claims !== null);
        $forge = static fn (array $change): string => $guards->seal(ConfirmClaims::fromArray(array_merge($claims->toArray(), $change)) ?? throw new LogicException);

        expect($apply($forge(['tool' => 'items_clear']))->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and($apply($forge(['kind' => 'other']))->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and($apply($forge(['expires_at' => $guards->time]))->kind)->toBe(ToolErrorCode::ConfirmInvalid)
            ->and($ctx->writes)->toBe(0);
    });

    it('checks secret shapes and stored errors strictly', function (): void {
        $body = str_repeat('A', 43);

        expect(TokenSecret::isShaped('xkmcp_pat_'.$body, TokenKind::Personal))->toBeTrue()
            ->and(TokenSecret::isShaped('xkmcp_pat_'.substr($body, 1), TokenKind::Personal))->toBeFalse()
            ->and(TokenSecret::isShaped('xkmcp_pat_'.$body.'A', TokenKind::Personal))->toBeFalse()
            ->and(TokenSecret::isShaped('xkmcp_pat_'.$body."\n", TokenKind::Personal))->toBeFalse()
            ->and(ToolError::fromArray(['code' => 'nope', 'message' => 'x'])->kind)->toBe(ToolErrorCode::Internal)
            ->and(ToolError::fromArray(['code' => 'blocked'])->kind)->toBe(ToolErrorCode::Internal);
    });

    it('keeps secrets out of exports and array casts', function (): void {
        $secret = TokenSecret::generate(TokenKind::Personal);

        expect(var_export($secret, true))->not->toContain($secret->expose())
            ->and(print_r((array) $secret, true))->not->toContain($secret->expose())
            ->and(fn () => clone $secret)->toThrow(LogicException::class);
    });

    it('redacts other objects and bounds the scans', function (): void {
        $started = hrtime(true);
        $long = Redact::value(str_repeat('eyJ', 100_000).' '.str_repeat(' basic', 60_000));

        expect(Redact::value(new ArrayObject(['password' => 'hunter2']))->password)->toBe(Redact::REDACTED)
            ->and($long->bytes)->toBe(660_001)
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0)
            ->and(Redact::value(['note' => str_repeat('eyJ x ', 300)])->note)->toBe(str_repeat('eyJ x ', 300));
    });
});
