<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Xite\Xitekit\Laravel\Events\PasswordChanged;
use Xite\Xitekit\Laravel\Phone\PhoneAccounts;
use Xite\Xitekit\Laravel\Phone\PhoneNumber;

/** @internal the phone accounts of the case app */
final class CasePhoneAccounts extends PhoneAccounts
{
    public function accepts(PhoneNumber $number): bool
    {
        return str_starts_with($number->e164, ['UA' => '+380', 'PL' => '+48'][$number->country] ?? "\0");
    }

    public function find(PhoneNumber $number): ?Authenticatable
    {
        return CaseAccount::query()->where('phone', $number->e164)->first();
    }

    public function create(PhoneNumber $number, array $fields, #[\SensitiveParameter] ?string $password): ?Authenticatable
    {
        return DB::connection(CaseApp::CONNECTION)->transaction(function () use ($number, $fields, $password): ?Authenticatable {
            if ($this->find($number) !== null) {
                return null;
            }
            $id = DB::connection(CaseApp::CONNECTION)->table('users')->insertGetId([
                'name' => is_string($fields['name'] ?? null) ? $fields['name'] : '',
                'phone' => $number->e164,
                'password_hash' => Hash::make((string) $password),
                'updated_at' => Carbon::now()->toIso8601String(),
            ]);

            return CaseAccount::query()->find($id);
        });
    }

    public function resetPassword(Authenticatable $user, #[\SensitiveParameter] string $password): void
    {
        assert($user instanceof CaseAccount);
        $user->forceFill(['password_hash' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
        event(new PasswordChanged($user, true));
    }

    public function changeNumber(Authenticatable $user, PhoneNumber $to): bool
    {
        assert($user instanceof CaseAccount);

        return DB::connection(CaseApp::CONNECTION)->transaction(function () use ($user, $to): bool {
            if ($this->find($to) !== null) {
                return false;
            }
            $user->forceFill(['phone' => $to->e164])->save();

            return true;
        });
    }
}
