<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\TwoFactor;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Xite\Xitekit\Core\Auth\TotpSecret;

/**
 * {@see TwoFactorStore} in the package's tables (publish the migrations with the tag
 * `xitekit-migrations`). Rows belong to an owner: the `$scope` (one per kind of account, such
 * as `users` and `admins`) and the actor's identifier, typed so `1` and `"1"` differ. The
 * secret is encrypted with the application key (previous keys still decrypt it).
 */
final readonly class DatabaseTwoFactorStore implements TwoFactorStore
{
    public const string TABLE = 'xitekit_two_factor';

    public const string CODES = 'xitekit_two_factor_recovery_codes';

    public const string DEVICES = 'xitekit_two_factor_devices';

    public function __construct(private string $scope = 'users', private ?string $connection = null)
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,31}$/D', $scope) !== 1) {
            throw new InvalidArgumentException('DatabaseTwoFactorStore: the scope is 1 to 32 lowercase letters, digits, `_`, `.` or `-`');
        }
    }

    public function enrollment(Authenticatable $user): ?Enrollment
    {
        $owner = $this->owner($user);
        $row = $this->table(self::TABLE)->where('owner', $owner)->first(['secret']);
        if ($row === null || ! is_string($row->secret ?? null)) {
            return null;
        }
        $secret = TotpSecret::fromBase32(Crypt::decryptString($row->secret));
        if ($secret === null) {
            throw new LogicException('DatabaseTwoFactorStore: a stored secret is not base32 of 160 bits or more');
        }

        return new Enrollment($secret, $this->table(self::CODES)->where('owner', $owner)->count());
    }

    public function enable(Authenticatable $user, TotpSecret $secret, int $acceptedStep, array $recoveryHashes): void
    {
        $owner = $this->owner($user);
        $this->db()->transaction(function () use ($owner, $secret, $acceptedStep, $recoveryHashes): void {
            $now = Carbon::now()->getTimestamp();
            $this->table(self::TABLE)->where('owner', $owner)->delete();
            $this->table(self::TABLE)->insert([
                'owner' => $owner,
                'secret' => Crypt::encryptString($secret->base32()),
                'last_step' => $acceptedStep,
                'created_at' => $now,
            ]);
            $this->table(self::CODES)->where('owner', $owner)->delete();
            $this->insertCodes($owner, $recoveryHashes);
            $this->table(self::DEVICES)->where('owner', $owner)->delete();
        });
    }

    public function disable(Authenticatable $user): void
    {
        $owner = $this->owner($user);
        $this->db()->transaction(function () use ($owner): void {
            foreach ([self::TABLE, self::CODES, self::DEVICES] as $table) {
                $this->table($table)->where('owner', $owner)->delete();
            }
        });
    }

    public function acceptStep(Authenticatable $user, int $step): bool
    {
        return $this->table(self::TABLE)
            ->where('owner', $this->owner($user))
            ->where(static fn (Builder $query) => $query->whereNull('last_step')->orWhere('last_step', '<', $step))
            ->update(['last_step' => $step]) === 1;
    }

    public function consumeRecoveryCode(Authenticatable $user, array $candidates): bool
    {
        if ($candidates === []) {
            return false;
        }

        return $this->table(self::CODES)->where('owner', $this->owner($user))->whereIn('hash', array_values(array_unique($candidates)))->delete() > 0;
    }

    public function replaceRecoveryCodes(Authenticatable $user, array $hashes): void
    {
        $owner = $this->owner($user);
        $this->db()->transaction(function () use ($owner, $hashes): void {
            $this->table(self::CODES)->where('owner', $owner)->delete();
            $this->insertCodes($owner, $hashes);
        });
    }

    /** The live devices kept per actor: a new one drops the oldest past this. */
    public const int DEVICES_PER_ACTOR = 10;

    public function rememberDevice(Authenticatable $user, string $tokenHash, int $expiresAt): void
    {
        $owner = $this->owner($user);
        $this->db()->transaction(function () use ($owner, $tokenHash, $expiresAt): void {
            $this->table(self::DEVICES)->where('owner', $owner)->where('expires_at', '<=', Carbon::now()->getTimestamp())->delete();
            $this->table(self::DEVICES)->insert(['owner' => $owner, 'token_hash' => $tokenHash, 'expires_at' => $expiresAt]);
            $kept = $this->table(self::DEVICES)->where('owner', $owner)
                ->orderByDesc('expires_at')->orderByDesc('token_hash')->limit(self::DEVICES_PER_ACTOR)->pluck('token_hash')->all();
            $this->table(self::DEVICES)->where('owner', $owner)->whereNotIn('token_hash', $kept)->delete();
        });
    }

    public function deviceRemembered(Authenticatable $user, string $tokenHash): bool
    {
        return $this->table(self::DEVICES)
            ->where('owner', $this->owner($user))
            ->where('token_hash', $tokenHash)
            ->where('expires_at', '>', Carbon::now()->getTimestamp())
            ->exists();
    }

    public function forgetDevices(Authenticatable $user): void
    {
        $this->table(self::DEVICES)->where('owner', $this->owner($user))->delete();
    }

    /** @param list<string> $hashes */
    private function insertCodes(string $owner, array $hashes): void
    {
        if ($hashes !== []) {
            $this->table(self::CODES)->insert(array_map(static fn (string $hash): array => ['owner' => $owner, 'hash' => $hash], array_values(array_unique($hashes))));
        }
    }

    private function owner(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        $typed = match (true) {
            is_int($id) => 'i:'.$id,
            is_string($id) && $id !== '' => 's:'.$id,
            default => throw new LogicException('DatabaseTwoFactorStore: the actor\'s identifier is not an integer or a non-empty string'),
        };

        return hash('sha256', $this->scope."\0".$typed);
    }

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function table(string $table): Builder
    {
        return $this->db()->table($table);
    }
}
