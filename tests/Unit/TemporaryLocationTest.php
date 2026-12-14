<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\TemporaryLocation;

function locationRule(array $extra = []): stdClass
{
    return (object) [...['origin' => 'https://storage.test', 'path' => '/m/1/a.svg', 'expiresParam' => 'expires', 'dispositionParam' => 'rcd', 'maxSeconds' => 60], ...$extra];
}

it('accepts a temporary storage URL (D143)', function (): void {
    $location = 'https://storage.test/m/1/a.svg?expires=1060&rcd=attachment%3B%20filename%3D%22a.svg%22&sig=z';
    expect(TemporaryLocation::problems('s', locationRule(['disposition' => 'attachment; filename="a.svg"']), $location, '/media/1?expires=2000&signature=abcd', 1000))->toBe([]);
});

it('finds what is wrong with a temporary storage URL', function (string $location, array $extra, string $problem): void {
    expect(implode("\n", TemporaryLocation::problems('s', locationRule($extra), $location, '/media/1?expires=2000&signature=abcd', 1000)))->toContain($problem);
})->with([
    ['/m/1/a.svg?expires=1060', [], 'is not an absolute URL'],
    ['https://u@storage.test/m/1/a.svg?expires=1060', [], 'carries userinfo or a fragment'],
    ['https://other.test/m/1/a.svg?expires=1060', [], 'is not on the storage origin'],
    ['https://storage.test/m/2/a.svg?expires=1060', [], 'Location path "/m/2/a.svg"'],
    ['https://storage.test/m/1/a.svg?expires=1061', [], 'is not after the case time 1000 and at most 60 s after it'],
    ['https://storage.test/m/1/a.svg?expires=1000', [], 'is not after the case time'],
    ['https://storage.test/m/1/a.svg?expires=01050', [], 'is not after the case time'],
    ['https://storage.test/m/1/a.svg?expires=1050&expires=1050', [], 'carries expires 2 times'],
    ['https://storage.test/m/1/a.svg?e%78pires=1050', [], 'carries expires 0 times'],
    ['https://storage.test/m/1/a.svg?expires=1050', ['disposition' => 'attachment'], 'expected exactly ["attachment"]'],
    ['https://storage.test/m/1/a.svg?expires=1050&rcd=inline', [], 'expected none'],
    ['https://storage.test/m/1/a.svg?expires=1050&s=abcd', [], 'repeats "abcd"'],
]);

it('reports a missing Location and breaks on a malformed rule', function (): void {
    expect(TemporaryLocation::problems('s', locationRule(), null, '/m', 1000))->toBe(['s: no Location for temporaryLocation'])
        ->and(fn () => TemporaryLocation::problems('s', (object) ['origin' => 'https://storage.test'], 'x', '/m', 1))->toThrow(MalformedCase::class)
        ->and(fn () => TemporaryLocation::problems('s', locationRule(['extra' => 1]), 'x', '/m', 1))->toThrow(MalformedCase::class);
});

it('decodes an invalid byte of the request query apart from a plain `?`', function (): void {
    expect(TemporaryLocation::problems('s', locationRule(), 'https://storage.test/m/1/a.svg?expires=1050&q=x?', '/media/1?v=%FF', 1000))->toBe([]);
});
