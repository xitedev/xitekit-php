<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Tamper;

it('makes the altered forms of a signed URL like the reference runner (D134)', function (string $mode, array $forms): void {
    expect(Tamper::forms('c', 's', '/m/1?expires=9z&signature=Zq', $mode))->toBe($forms);
})->with([
    'values' => ['values', ['/m/1?expires=0z&signature=Zq', '/m/1?expires=9z&signature=Aq']],
    'truncate' => ['truncate', ['/m/1?expires=9z&signature=Z']],
    'append' => ['append', ['/m/1?expires=9z&signature=Zq&x=1']],
    'repeat' => ['repeat', [
        '/m/1?expires=9z&signature=Zq&expires=0z',
        '/m/1?expires=0z&expires=9z&signature=Zq',
        '/m/1?expires=9z&signature=Zq&expires=9z',
        '/m/1?expires=9z&signature=Zq&signature=Aq',
        '/m/1?expires=9z&signature=Aq&signature=Zq',
        '/m/1?expires=9z&signature=Zq&signature=Zq',
    ]],
]);

it('moves the first character of a value one on', function (): void {
    expect(Tamper::forms('c', 's', '/m?a=1&b=y&c=Y&d=-x&e=&f', 'values'))->toBe([
        '/m?a=2&b=y&c=Y&d=-x&e=&f',
        '/m?a=1&b=z&c=Y&d=-x&e=&f',
        '/m?a=1&b=y&c=Z&d=-x&e=&f',
        '/m?a=1&b=y&c=Y&d=0x&e=&f',
        '/m?a=1&b=y&c=Y&d=-x&e=0&f',
        '/m?a=1&b=y&c=Y&d=-x&e=&f=0',
    ]);
});

it('refuses an unknown mode and a URL without a query', function (mixed $mode, string $url): void {
    expect(fn () => Tamper::forms('c', 's', $url, $mode))->toThrow(MalformedCase::class);
})->with([['shuffle', '/m?a=1'], [null, '/m?a=1'], ['values', '/m'], ['values', '/m?']]);
