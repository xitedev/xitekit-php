<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

it('passes the change-log case', function (): void {
    expect(ResourceCases::problems(new CaseApp, Spec::dir().'/fixtures/access/change-log'))->toBe([]);
});

it('catches a change-log fault', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), Spec::dir().'/fixtures/access/change-log')))->toContain($problem);
})->with([
    'entries outside the scope' => ['unscoped', 'manager: entry-out-of-scope: leak: the body leaks `Gamma Tool`'],
    'unmasked sensitive fields' => ['unmasked', 'manager: entry-sensitive: leak: the body leaks `5.00`'],
]);
