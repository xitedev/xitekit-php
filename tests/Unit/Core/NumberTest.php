<?php

declare(strict_types=1);

use Brick\Math\BigDecimal;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\UnsafeNumber;

it('checks free-form JSON for unsafe numbers', function (): void {
    Number::checkJson(['a' => [1, -2, '1.5', null, true], 'o' => (object) ['n' => Number::MAX_SAFE_INTEGER]]);
    expect(fn () => Number::checkJson(['a' => [1.5]]))->toThrow(UnsafeNumber::class)
        ->and(fn () => Number::checkJson(9007199254740992))->toThrow(UnsafeNumber::class)
        ->and(fn () => Number::checkJson((object) ['x' => 1.0]))->toThrow(UnsafeNumber::class);
});

it('gives every figure one encoding', function (string $decimal, int|string $figure): void {
    expect(Number::figure(BigDecimal::of($decimal)))->toBe($figure);
})->with([
    ['-0.00', 0],
    ['12.50', '12.5'],
    ['-0.5', '-0.5'],
    ['128.0', 128],
    ['9007199254740991.5', '9007199254740991.5'],
]);

it('refuses an unsafe integer figure', function (): void {
    expect(fn () => Number::figure('9007199254740992'))->toThrow(UnsafeNumber::class);
});

it('knows canonical decimal strings', function (): void {
    foreach (['3.75', '-0.5', '0.1', '12345.678'] as $good) {
        expect(Number::isCanonicalDecimal($good))->toBeTrue($good);
    }
    foreach (['128', '128.0', '3.750', '1.5e3', '+1.5', '01.5', '.5', '1.', '-0', '1,5', '-0.0'] as $bad) {
        expect(Number::isCanonicalDecimal($bad))->toBeFalse($bad);
    }
});
