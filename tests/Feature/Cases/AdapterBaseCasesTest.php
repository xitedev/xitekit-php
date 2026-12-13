<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\CaseFailed;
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
