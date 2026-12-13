<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Tests\Support\Spec;

it('re-encodes every spec fixture and dictionary to the same bytes', function (): void {
    $files = [...Spec::files('fixtures'), ...Spec::files('i18n')];
    expect(count($files))->toBeGreaterThan(2000);
    $drift = [];
    foreach ($files as $file) {
        $bytes = Spec::read($file);
        if (CanonicalJson::encode(CanonicalJson::decode($bytes)) !== $bytes) {
            $drift[] = $file;
        }
    }
    expect($drift)->toBe([]);
});

it('sorts keys by UTF-16 code units at every depth', function (): void {
    $value = ['b' => 1, 'a' => ['z' => true, '10' => null, '2' => 'x'], "\u{FF61}" => 0, "\u{1F600}" => 0];

    expect(CanonicalJson::encode($value))->toBe(<<<'JSON'
        {
          "a": {
            "10": null,
            "2": "x",
            "z": true
          },
          "b": 1,
          "😀": 0,
          "｡": 0
        }

        JSON);
});

it('keeps empty objects and lists apart', function (): void {
    expect(CanonicalJson::encode(['o' => new stdClass, 'l' => []]))->toBe("{\n  \"l\": [],\n  \"o\": {}\n}\n");
});

it('writes numbers like ECMAScript', function (int|float $number, string $text): void {
    expect(CanonicalJson::number($number))->toBe($text);
})->with([
    [1.0, '1'],
    [-0.0, '0'],
    [0.1, '0.1'],
    [1.5e-7, '1.5e-7'],
    [0.000001, '0.000001'],
    [1e21, '1e+21'],
    [1e20, '100000000000000000000'],
    [123456789012345680000.0, '123456789012345680000'],
    [-2.5, '-2.5'],
    [9007199254740993, '9007199254740993'],
    [5e-324, '5e-324'],
    [1.7976931348623157e308, '1.7976931348623157e+308'],
]);

it('escapes strings like JSON.stringify', function (): void {
    expect(CanonicalJson::encode("/é\u{2028}\x01\x7f\"\\\t<"))->toBe('"/é'."\u{2028}".'\u0001'."\x7f".'\"\\\\\t<"'."\n");
});

it('refuses values without a JSON form', function (mixed $value): void {
    CanonicalJson::encode($value);
})->throws(JsonException::class)->with([[NAN], [INF], ["\xC3"], [fopen('php://memory', 'r')]]);
