<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\CaseFailed;
use Xite\Xitekit\Testing\Cases\Jar;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Requests;
use Xite\Xitekit\Testing\Cases\ResourceCase;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function adapterCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes access/page-form-errors', function (): void {
    expect(ResourceCases::problems(new CaseApp, adapterCase('page-form-errors')))->toBe([]);
});

it('passes access/rate-limited-submit', function (): void {
    expect(ResourceCases::problems(new CaseApp, adapterCase('rate-limited-submit')))->toBe([]);
});

it('catches a form that echoes a password back', function (): void {
    expect(fn () => ResourceCases::assertPasses(new CaseApp('echoes-input'), adapterCase('page-form-errors')))
        ->toThrow(CaseFailed::class, 'leak');
});

it('catches a form without its submit limit', function (): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp('no-throttle'), adapterCase('rate-limited-submit'))))
        ->toContain('save-json-client: status 422, expected 429');
});

/** A copy of a spec case in a temporary directory, changed by `$edit`. */
function editedCase(string $name, Closure $edit): string
{
    $dir = sys_get_temp_dir().'/xk-case-'.bin2hex(random_bytes(6));
    mkdir($dir);
    foreach (glob(adapterCase($name).'/*') ?: [] as $file) {
        copy($file, $dir.'/'.basename($file));
    }
    $edit($dir);

    return $dir;
}

function editJson(string $path, Closure $edit): void
{
    $value = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    $edit($value);
    file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

it('breaks a case whose step, expected entry, effects or subject it does not check yet', function (): void {
    $stepKey = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->tamper = 'values';
    }));
    $effects = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->effects = (object) ['db' => (object) ['users' => []]];
    }));
    $subject = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/case.json", function (stdClass $case): void {
        $case->subject = 'detail';
    }));
    foreach ([$stepKey, $effects, $subject] as $dir) {
        expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
    }
});

it('sends exactly the step headers, with the forged and cookieless variants', function (): void {
    (new CaseApp)->start(ResourceCase::load(adapterCase('page-form-errors')));
    Route::match(['GET', 'POST', 'OPTIONS'], '/_case/echo', fn (Request $request) => response()->json(array_map(
        fn (array $values) => $values[0] ?? null,
        Arr::except($request->headers->all(), ['host', 'cookie', 'content-length']),
    )));
    $jar = new Jar;
    $jar->take(['a=1; path=/']);
    $send = fn (array $step) => json_decode(Requests::send((object) ['url' => '/_case/echo', ...$step], $jar, null, 'http://localhost')->body, true);
    expect($send(['method' => 'GET', 'headers' => (object) ['X-Inertia' => 'true']]))
        ->toBe(['x-inertia' => 'true', 'x-inertia-version' => '', 'sec-fetch-site' => 'same-origin']);
    expect($send(['method' => 'OPTIONS', 'headers' => (object) ['Origin' => 'null']]))->toBe(['origin' => 'null']);
    expect($send(['method' => 'POST', 'body' => (object) [], 'csrf' => 'wrong', 'headers' => (object) ['Accept' => 'application/json']]))
        ->toMatchArray(['sec-fetch-site' => 'cross-site', 'x-csrf-token' => Requests::WRONG_CSRF_TOKEN, 'content-type' => 'application/json']);
});
