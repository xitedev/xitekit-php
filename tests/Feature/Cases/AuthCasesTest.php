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
})->with(['login-throttle', 'account-enumeration', 'sign-up-link', 'password-change']);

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
    'an Inertia sign-up sent home' => ['inertia-sign-up-home', 'sign-up-link', 'member: register-e: location'],
]);

it('breaks an auth case whose step or expected entry it does not check yet', function (): void {
    $deviceOf = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->deviceOf = 'member';
    }));
    $cookies = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->setCookies = 'loose';
    }));
    $mail = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->effects = (object) ['sms' => []];
    }));
    $phone = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/input.json", function (stdClass $input): void {
        $input->auth->identifier = 'phone';
    }));
    $as = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->as = 'member';
    }));
    foreach ([$deviceOf, $cookies, $mail, $phone, $as] as $dir) {
        expect(fn () => AuthCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
    }
});

it('keeps auth and resource cases apart', function (): void {
    expect(fn () => ResourceCases::problems(new CaseApp, authCase('login-throttle')))->toThrow(MalformedCase::class)
        ->and(fn () => AuthCases::problems(new CaseApp, authCase('../access/page-form-errors')))->toThrow(MalformedCase::class);
});
