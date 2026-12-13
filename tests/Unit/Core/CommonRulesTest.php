<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Tests\Support\Spec;

/**
 * Verdicts of every fixture under `fixtures/common/defs/<def>/` by `$accepts`.
 *
 * @param  callable(mixed): bool  $accepts
 * @return list<string> fixtures where the verdict differs
 */
function commonVerdicts(string $def, callable $accepts): array
{
    $wrong = [];
    foreach (['valid' => true, 'invalid' => false] as $dir => $valid) {
        $files = Spec::files("fixtures/common/defs/{$def}/{$dir}");
        expect($files)->not->toBeEmpty();
        foreach ($files as $file) {
            if ($accepts(Spec::json($file)) !== $valid) {
                $wrong[] = $file;
            }
        }
    }

    return $wrong;
}

it('checks keys like the schema', function (): void {
    expect(commonVerdicts('key', static fn (mixed $v): bool => (is_int($v) || is_string($v)) && Key::problem($v) === null))->toBe([]);
});

it('checks links like the schema', function (string $def, Closure $check): void {
    expect(commonVerdicts($def, static fn (mixed $v): bool => is_string($v) && $check($v)))->toBe([]);
})->with([
    'href' => ['href', Href::isHref(...)],
    'localHref' => ['localHref', Href::isLocal(...)],
    'navHref' => ['navHref', Href::isNav(...)],
    'endpoint' => ['endpoint', Validate::endpoint(...)],
    'cssClass' => ['cssClass', Validate::cssClass(...)],
    'parentHandle' => ['parentHandle', Validate::parentHandle(...)],
]);

it('reads masks like the schema', function (): void {
    expect(commonVerdicts('mask', static function (mixed $v): bool {
        try {
            Mask::fromWire($v);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }))->toBe([]);
});

it('reads keys from URLs', function (string $text, int|string|null $key): void {
    expect(Key::fromUrl($text)?->value)->toBe($key);
})->with([
    ['12', 12],
    ['-7', -7],
    ['0', 0],
    ['012', '012'],
    ['-0', '-0'],
    ['9007199254740991', 9007199254740991],
    ['9007199254740992', '9007199254740992'],
    ['abc', 'abc'],
    ['..', null],
    ['.', null],
    ['a/b', null],
    ['a\\b', null],
    ["a\x00", null],
    ["a\u{85}", null],
    ['', null],
    [str_repeat('x', 192), null],
    ["\xC3", null],
]);

it('refuses unsafe integer keys', function (): void {
    expect(Key::problem(9007199254740992))->not->toBeNull()
        ->and(fn () => Key::of('..'))->toThrow(InvalidArgumentException::class)
        ->and(Key::of(5)->jsonSerialize())->toBe(5);
});

it('encodes local targets and segments', function (): void {
    expect(Href::encodeLocal('/a b/ü?q=1 2#f'))->toBe('/a%20b/%C3%BC?q=1%202#f')
        ->and(Href::encodeLocal('/a%2Fb'))->toBe('/a%2Fb')
        ->and(Href::isLocal(Href::encodeLocal('/x/../y')))->toBeFalse()
        ->and(Href::pathSegment('a/b c'))->toBe('a%2Fb%20c')
        ->and(Href::pathSegment('..'))->toBeNull()
        ->and(Href::encodeUriComponent("a b&c/é!~*'()"))->toBe("a%20b%26c%2F%C3%A9!~*'()")
        ->and(Href::targetProblem('/items', '12'))->toBeNull()
        ->and(Href::targetProblem('/items', '..'))->toContain('D25');
});

it('checks names, identifiers and tokens', function (): void {
    expect(Validate::name('row_1'))->toBeTrue()
        ->and(Validate::name('1row'))->toBeFalse()
        ->and(Validate::identifier('a.b-c_d'))->toBeTrue()
        ->and(Validate::identifier('A'))->toBeFalse()
        ->and(Validate::path('a.b_c'))->toBeTrue()
        ->and(Validate::path('a..b'))->toBeFalse()
        ->and(Validate::sortExpression('-name,created_at,team.name'))->toBeTrue()
        ->and(Validate::sortExpression('name,'))->toBeFalse()
        ->and(Validate::commandKey('bulk-delete'))->toBeTrue()
        ->and(Validate::commandKey('Bulk'))->toBeFalse()
        ->and(Validate::attrName('data-id'))->toBeTrue()
        ->and(Validate::attrName('onClick'))->toBeFalse()
        ->and(Validate::attrName('STYLE'))->toBeFalse()
        ->and(Validate::colorToken('red-500'))->toBeTrue()
        ->and(Validate::icon('lucide:arrow-left'))->toBeTrue()
        ->and(Validate::icon('lucide::x'))->toBeFalse()
        ->and(Validate::componentName('Chart2'))->toBeTrue()
        ->and(Validate::title(''))->toBeFalse()
        ->and(Validate::title(str_repeat('я', 4000)))->toBeTrue()
        ->and(Validate::title(str_repeat('я', 4001)))->toBeFalse();
});
