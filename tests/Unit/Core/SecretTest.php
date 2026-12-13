<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\Gate;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Secret;
use Xite\Xitekit\Core\SecretName;

it('tells secret names', function (string $name): void {
    expect(SecretName::looks($name))->toBeTrue();
})->with([
    'password', 'password_hash', 'current_password', 'client_secret', 'apiKey', 'api_key', 'X-Api-Key',
    'accessToken', 'refresh_token', 'filter[accessToken]', 'user.password', 'PRIVATE_KEY', 'privateKey',
    'otp', 'two_factor_secret', 'recovery_codes', 'sessionId', 'webhook_secret', 'token', 'credentials',
    'APIToken', 'HTTPPassword', 'SECRETKEY', 'accesstoken', 'password2', 'cvv2', 'dbPassword', 'pin_code',
    'jwt', 'authorization', 'verification_code', 'two_factor_code', 'card_number', 'stripe_key',
    'license_key', 'ssh_keys', 'salt',
]);

it('lets ordinary names through', function (string $name): void {
    expect(SecretName::looks($name))->toBeFalse();
})->with([
    'name', 'email', 'tokenizer', 'secretary', 'keyboard', 'key', 'api', 'monkey', 'passenger', 'status',
    'created_at', 'session', 'sort_key', 'public_key', 'idempotency_key', 'key_id', 'tokenized',
    'Tokenizer', 'secretaries', 'compass', 'spinner', 'keys', '',
]);

it('never serializes a secret', function (): void {
    $secret = new Secret('hunter2');

    expect(fn () => json_encode([$secret], JSON_THROW_ON_ERROR))->toThrow(LogicException::class)
        ->and(fn () => serialize($secret))->toThrow(LogicException::class)
        ->and((string) $secret)->toBe('[redacted]')
        ->and(print_r($secret, true))->not->toContain('hunter2')
        ->and(var_export($secret, true))->not->toContain('hunter2')
        ->and(print_r((array) $secret, true))->not->toContain('hunter2')
        ->and($secret->expose())->toBe('hunter2');
});

it('resolves gates before they are read', function (): void {
    $gate = new Gate;
    $gate->require('items.view');

    expect(fn () => $gate->check())->toThrow(UnresolvedPermission::class)
        ->and($gate->isVisible())->toBeFalse();

    $gate->authorize(HeldPermissions::of(['items.view']));
    expect($gate->check())->toBeTrue();

    $hidden = new Gate;
    $hidden->require('items.view');
    $hidden->authorize(HeldPermissions::of(fn (string $code): bool => false));
    expect($hidden->check())->toBeFalse();
});
