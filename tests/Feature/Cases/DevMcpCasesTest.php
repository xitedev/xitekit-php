<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\DevMcpCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

// D248 item 6 (a): page-schema of every leading GET step equals devSchema of its expected body.
// access/change-log (D249) waits for the change-log reader of XIT-575 part c.
const DEV_MCP_PENDING_CASES = ['change-log'];

afterEach(fn () => Pages::forgetResolver());

it('answers devSchema of the expected page for every access case', function (string $name): void {
    $userOf = static fn (CaseActor $actor) => Auth::getProvider()->retrieveById($actor->id);
    expect(DevMcpCases::problems(new CaseApp, Spec::dir().'/fixtures/access/'.$name, $userOf))->toBe([]);
})->with(array_values(array_diff(array_map(basename(...), glob(Spec::dir().'/fixtures/access/*', GLOB_ONLYDIR) ?: []), DEV_MCP_PENDING_CASES)));
