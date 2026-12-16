<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\AuthCases;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function authCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes the auth case', function (string $name): void {
    expect(AuthCases::problems(new CaseApp, authCase($name)))->toBe([]);
})->with(['login-throttle', 'account-enumeration', 'sign-up-link', 'password-change', 'two-factor-challenge', 'two-factor-expiry', 'two-factor-attempt-cap', 'two-factor-throttle', 'two-factor-no-bypass', 'two-factor-settings-actions', 'two-factor-enrollment-guard', 'two-factor-shared-lock', 'two-factor-remember-device', 'two-factor-setup', 'phone-enumeration']);

it('catches an auth fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", AuthCases::problems(new CaseApp($control), authCase($name))))->toContain($problem);
})->with([
    'a login without its limit' => ['no-login-throttle', 'login-throttle', 'member: correct-refused: status 200, expected 429'],
    'a correct password before the limit' => ['password-before-limit', 'login-throttle', 'member: correct-refused: status 200, expected 429'],
    'session cookies without Secure' => ['insecure-cookies', 'login-throttle', 'member: login-clears: setCookies: cookie'],
    'a reset request that names the account' => ['forgot-tells', 'account-enumeration', 'member: forgot-unknown: answers 422'],
    'a mailed link on the forged host' => ['link-from-host', 'sign-up-link', 'member: register-a2: effects.mail: the link http://evil.example/'],
    'a sign-up link past its lifetime' => ['link-never-ends', 'sign-up-link', 'member: finish-expired: status 200, expected 422'],
    'a cacheable link page' => ['link-cacheable', 'sign-up-link', 'member: open-a1: '],
    'a sign-up answer showing the link' => ['link-echo', 'sign-up-link', 'the answer carries the mailed link linkA1'],
    'a reset link mailed to a pending sign-up' => ['reset-for-pending', 'sign-up-link', 'member: forgot-pending: effects.mail: the fake recorded'],
    'a pending email told apart on reset' => ['pending-reset-told', 'sign-up-link', 'member: finish-reset-unknown: answers'],
    'a password change without the current password' => ['password-no-current-check', 'password-change', 'member: after-wrong-current: /props/errors/current_password is missing'],
    'a password change that stores nothing' => ['password-keeps-old', 'password-change', 'member: login-old-password: status 200, expected 422'],
    'a password change that keeps the history' => ['password-keeps-history', 'password-change', 'member: after-change: /clearHistory'],
    'a password that skips the challenge' => ['two-factor-skipped', 'two-factor-challenge', 'member: login: redirect "/dashboard", expected "/two-factor-challenge"'],
    'a TOTP step taken twice' => ['code-replay', 'two-factor-challenge', 'member: code-replayed: status 200, expected 422'],
    'a challenge without its attempt cap' => ['no-attempt-cap', 'two-factor-attempt-cap', 'member: valid-after-cap-replayed: status 200, expected 422'],
    'codes without the per-actor limit' => ['no-actor-throttle', 'two-factor-throttle', 'member: valid-throttled: status 200, expected 429'],
    'a challenge past its lifetime' => ['challenge-no-expiry', 'two-factor-expiry', 'member: code-late: status 200, expected 422'],
    'a remember-me session without the guard' => ['no-two-factor-guard', 'two-factor-no-bypass', 'member: home-after-second-restart: /clearHistory is missing'],
    'a required actor not confined' => ['not-confined', 'two-factor-enrollment-guard', 'member: home-confined: status 200, expected 302'],
    'a setup without its confirm cap' => ['no-attempt-cap', 'two-factor-enrollment-guard', 'member: confirm-b-capped: status 200, expected 409'],
    'old recovery codes kept on regenerate' => ['codes-kept', 'two-factor-settings-actions', 'member: old-recovery-code: status 200, expected 422'],
    'remembered devices kept on new recovery codes' => ['devices-kept', 'two-factor-remember-device', 'member: login-after-codes: redirect "/dashboard", expected "/two-factor-challenge"'],
    'a remembered device past its expiry' => ['device-no-expiry', 'two-factor-remember-device', 'member: login-expired: redirect "/dashboard", expected "/two-factor-challenge"'],
    'remember-device never offered' => ['device-ignored', 'two-factor-remember-device', 'member: code-remember: remember-device cookie: 0 lines set __Host-xk_device, not one'],
    'a sign-up that tells a known number' => ['sign-up-tells', 'phone-enumeration', 'member: register-known: status 422, expected 200'],
    'a code request that tells an unknown number' => ['code-login-tells', 'phone-enumeration', 'member: code-login-unknown: status 422, expected 200'],
    'a phone login that tells an unknown number' => ['login-phone-tells', 'phone-enumeration', 'member: login-unknown: body {"errors":{"phone":["No account has this number."]}}'],
    'codes without the daily cap' => ['no-daily-cap', 'phone-enumeration', 'member: effects.sms: the sender recorded'],
    'an Inertia sign-up sent home' => ['inertia-sign-up-home', 'sign-up-link', 'member: register-e: location'],
]);

it('breaks an auth case whose step or expected entry it does not check yet', function (): void {
    $deviceOf = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->deviceOf = 'member';
    }));
    $cookies = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->setCookies = 'loose';
    }));
    $as = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->as = 'member';
    }));
    $uri = editedCase('two-factor-challenge', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[7]->factor->uri = 'uriA';
    }));
    $jarSubmit = editedCase('two-factor-challenge', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[14]->jarFrom = 'login';
    }));
    $headAs = editedCase('two-factor-challenge', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[5]->headAs = 'nowhere';
    }));
    foreach ([$deviceOf, $cookies, $as, $uri, $jarSubmit, $headAs] as $dir) {
        expect(fn () => AuthCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
    }
});

it('keeps auth and resource cases apart', function (): void {
    expect(fn () => ResourceCases::problems(new CaseApp, authCase('login-throttle')))->toThrow(MalformedCase::class)
        ->and(fn () => AuthCases::problems(new CaseApp, authCase('../access/page-form-errors')))->toThrow(MalformedCase::class);
});
