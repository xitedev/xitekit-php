<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\Csp;
use Xite\Xitekit\Testing\Cases\Pointer;
use Xite\Xitekit\Testing\Cases\SetCookie;
use Xite\Xitekit\Testing\Cases\Unicode;

it('reads RFC 6901 pointers', function (string $pointer, bool $found, mixed $value): void {
    $doc = json_decode('{"a": {"0": 5, "": 6, "x/y": 7, "m~n": 8, "~1": 9}, "l": [10, 11], "s": "t"}');
    expect(Pointer::get($doc, $pointer))->toBe([$found, $value]);
})->with([
    'numeric key' => ['/a/0', true, 5],
    'empty key' => ['/a/', true, 6],
    'slash escape' => ['/a/x~1y', true, 7],
    'tilde escape' => ['/a/m~0n', true, 8],
    'decode order' => ['/a/~01', true, 9],
    'list' => ['/l/1', true, 11],
    'leading zero' => ['/l/01', false, null],
    'dash' => ['/l/-', false, null],
    'space' => ['/l/ 1', false, null],
    'past the end' => ['/l/2', false, null],
    'into a scalar' => ['/s/0', false, null],
    'no slash' => ['a', false, null],
]);

it('trims Unicode White_Space but keeps U+FEFF', function (): void {
    expect(Unicode::trim("\u{00A0}\u{3000}\u{0085} a b\x0C"))->toBe('a b')
        ->and(Unicode::trim("\u{FEFF}a"))->toBe("\u{FEFF}a")
        ->and(Unicode::trim(" \xFF "))->toBe("\xFF");
    $cookie = SetCookie::parse("\u{00A0}sid\u{00A0}=\u{3000}v ; Path=/");
    expect([$cookie->name, $cookie->value])->toBe(['sid', 'v'])
        ->and(Csp::strictProblems("\u{00A0}default-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'\u{3000}"))->toBe([]);
});
