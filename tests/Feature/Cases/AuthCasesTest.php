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
})->with(['login-throttle']);

it('catches an auth fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", AuthCases::problems(new CaseApp($control), authCase($name))))->toContain($problem);
})->with([
    'a login without its limit' => ['no-login-throttle', 'login-throttle', 'member: correct-refused: status 200, expected 429'],
    'a correct password before the limit' => ['password-before-limit', 'login-throttle', 'member: correct-refused: status 200, expected 429'],
    'session cookies without Secure' => ['insecure-cookies', 'login-throttle', 'member: login-clears: setCookies: cookie'],
]);

it('breaks an auth case whose step or expected entry it does not check yet', function (): void {
    $deviceOf = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->deviceOf = 'member';
    }));
    $cookies = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->setCookies = 'loose';
    }));
    $mail = editedCase('login-throttle', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->effects = (object) ['mail' => []];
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
