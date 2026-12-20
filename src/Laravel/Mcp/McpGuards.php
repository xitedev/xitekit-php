<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;
use Xite\Xitekit\Core\Mcp\ConfirmClaims;
use Xite\Xitekit\Core\Mcp\Guards;
use Xite\Xitekit\Core\Mcp\Reserved;
use Xite\Xitekit\Core\Mcp\Settle;
use Xite\Xitekit\Core\Mcp\SettleKind;
use Xite\Xitekit\Core\Mcp\ToolError;

/**
 * The write guards on Laravel: idempotency keys in the MCP idempotency table (principal and key
 * kept as SHA-256 keys, the arguments' digest keyed with the application key), confirm tokens
 * sealed with the application's encrypter, spent confirm tokens in the cache store (shared and
 * durable across processes: Redis or the database in production).
 */
final readonly class McpGuards implements Guards
{
    public function __construct(private McpDatabase $db = new McpDatabase) {}

    public function reserve(string $principal, string $key, string $tool, string $argsSha256): Reserved
    {
        $digest = self::keyed($argsSha256);
        $principalKey = hash('sha256', $principal);
        $keyHash = hash('sha256', $key);
        $now = McpTokens::clock();

        return $this->guarded(function () use ($principalKey, $keyHash, $tool, $digest, $now): Reserved {
            // Expired keys of the principal go first, so an old key can be used again. An
            // unsettled key is kept like any other for its whole life: its outcome is unknown.
            $this->db->table(McpTables::IDEMPOTENCY)->where('principal_key', $principalKey)
                ->where('created_at', '<=', $now - McpTokens::KEY_HOURS * 3600)->delete();
            try {
                // The insert is the lock: of two concurrent calls with one key, one reserves it.
                // The nested transaction (a savepoint) keeps a unique violation from aborting
                // the caller's transaction.
                $this->db->transaction(fn (): bool => $this->db->table(McpTables::IDEMPOTENCY)->insert([
                    'principal_key' => $principalKey, 'key_hash' => $keyHash, 'tool' => $tool,
                    'args_digest' => $digest, 'state' => 'running', 'created_at' => $now,
                ]));

                return Reserved::fresh();
            } catch (UniqueConstraintViolationException) {
            }
            $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::IDEMPOTENCY)
                ->where('principal_key', $principalKey)->where('key_hash', $keyHash)->first());
            if ($row === null) {
                // Freed between the insert and the read: the caller may retry.
                return Reserved::running();
            }
            if (($row->tool ?? null) !== $tool || ! is_string($row->args_digest ?? null) || ! hash_equals($row->args_digest, $digest)) {
                return Reserved::mismatch();
            }
            $outcome = is_string($row->outcome ?? null) ? $row->outcome : null;

            return match ($row->state ?? null) {
                'answer' => $outcome === null ? Reserved::running() : Reserved::replay(json_decode($outcome, false, 512, JSON_THROW_ON_ERROR)),
                'failed' => $outcome === null ? Reserved::running() : Reserved::replayError(ToolError::fromArray(self::storedError($outcome))),
                default => Reserved::running(),
            };
        });
    }

    public function settle(string $principal, string $key, Settle $outcome): void
    {
        $rows = fn () => $this->db->table(McpTables::IDEMPOTENCY)->where('principal_key', hash('sha256', $principal))
            ->where('key_hash', hash('sha256', $key))->where('state', 'running');
        $this->guarded(fn (): int => match ($outcome->kind) {
            SettleKind::Answer => $rows()->update(['state' => 'answer', 'outcome' => self::json($outcome->answer)]),
            SettleKind::Failed => $rows()->update(['state' => 'failed', 'outcome' => self::json($outcome->error?->toArray())]),
            SettleKind::Free => $rows()->delete(),
        });
    }

    public function seal(ConfirmClaims $claims): string
    {
        return $this->guarded(static fn (): string => Crypt::encryptString(self::json($claims->toArray())));
    }

    public function open(string $sealed): ?ConfirmClaims
    {
        try {
            $data = json_decode(Crypt::decryptString($sealed), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        return is_array($data) ? ConfirmClaims::fromArray($data) : null;
    }

    public function spendOnce(string $nonce, int $expiresAt): bool
    {
        // Kept past the expiry by two minutes: clock skew never replays a token.
        $seconds = max(0, $expiresAt - $this->clock()) + 120;

        return $this->guarded(static fn (): bool => Cache::add('xkmcp:confirm:'.hash('sha256', $nonce), true, $seconds));
    }

    public function clock(): int
    {
        return McpTokens::clock();
    }

    /** The arguments' digest keyed with the application key, so the stored digest of low-entropy arguments cannot be guessed from the table. */
    private static function keyed(string $argsSha256): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            Log::error('xitekit: APP_KEY is not set, so MCP idempotency keys are refused');

            throw ToolError::internal();
        }

        return hash_hmac('sha256', "xkmcp-idempotency:{$argsSha256}", $key);
    }

    /** @return array<string, mixed> */
    private static function storedError(string $outcome): array
    {
        $error = json_decode($outcome, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($error)) {
            throw new JsonException('a stored MCP error is not an object');
        }

        /** @var array<string, mixed> $error */
        return $error;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Runs storage work; a failure is logged without its details and answered as `internal`.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(callable $work): mixed
    {
        try {
            return $this->db->run($work(...));
        } catch (ToolError $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::error('xitekit: MCP guard storage failed ('.$error::class.')');

            throw ToolError::internal();
        }
    }
}
