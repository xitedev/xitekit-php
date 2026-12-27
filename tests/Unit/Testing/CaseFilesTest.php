<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\CaseChecks;
use Xite\Xitekit\Testing\Cases\CaseFiles;
use Xite\Xitekit\Testing\Cases\Jar;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Secrets;
use Xite\Xitekit\Tests\Support\Spec;

/** A validator that refuses only documents with an `unknown` or `xkUnknownKey` key. */
function cfRefuses(): CaseChecks
{
    return new class implements CaseChecks
    {
        public function validate(string $schema, mixed $document): ?string
        {
            return $document instanceof stdClass && (property_exists($document, 'unknown') || property_exists($document, 'xkUnknownKey'))
                ? 'unknown key'
                : null;
        }
    };
}

/** The spec's own schemas through the test harness validator. */
function cfSpec(): CaseChecks
{
    return new class implements CaseChecks
    {
        public function validate(string $schema, mixed $document): ?string
        {
            $errors = Spec::errors(basename($schema, '.schema.json'), null, $document);

            return $errors === [] ? null : implode('; ', $errors);
        }
    };
}

/** @param array<string, mixed> $files */
function cfDir(array $files = []): string
{
    $dir = sys_get_temp_dir().'/xk-case-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $all = [
        'case.json' => ['actors' => ['a']],
        'input.json' => new stdClass,
        'actor.json' => new stdClass,
        'request.json' => ['steps' => [['id' => 'one'], ['id' => 'two']]],
        'expected.a.protocol.json' => ['steps' => [['id' => 'one'], ['id' => 'two']]],
        ...$files,
    ];
    foreach ($all as $name => $value) {
        if ($value !== null) {
            file_put_contents("{$dir}/{$name}", is_string($value) ? $value : json_encode($value));
        }
    }

    return $dir;
}

it('checks the case files before running (D139)', function (): void {
    expect(CaseFiles::problems(cfRefuses(), cfDir()))->toBe([]);
    foreach ([
        'case.json' => ['actors' => ['a'], 'unknown' => 1],
        'input.json' => ['unknown' => 1],
        'actor.json' => ['unknown' => 1],
        'request.json' => ['steps' => [['id' => 'one'], ['id' => 'two']], 'unknown' => 1],
        'expected.a.protocol.json' => ['steps' => [['id' => 'one'], ['id' => 'two']], 'unknown' => 1],
    ] as $name => $bad) {
        $problems = CaseFiles::problems(cfRefuses(), cfDir([$name => $bad]));
        expect(array_any($problems, fn (string $p): bool => str_starts_with($p, $name)))->toBeTrue($name.': '.implode('; ', $problems));
    }
    expect(CaseFiles::problems(cfRefuses(), cfDir(['expected.a.protocol.json' => ['steps' => [['id' => 'two'], ['id' => 'one']]]])))
        ->toContain('expected.a.protocol.json: the steps ["two","one"] do not align with request.json ["one","two"]');
    expect(CaseFiles::problems(cfRefuses(), cfDir(['expected.b.protocol.json' => ['steps' => [['id' => 'one'], ['id' => 'two']]]])))
        ->toContain('expected.b.protocol.json: `b` is not an actor of case.json');
    expect(CaseFiles::problems(cfRefuses(), cfDir(['expected.a.protocol.json' => null])))
        ->toContain('expected.a.protocol.json is missing');
    expect(CaseFiles::problems(cfRefuses(), cfDir(['request.json' => '{'])))
        ->toContain('request.json is not JSON');
});

it('refuses a validator that accepts unknown keys (D139)', function (): void {
    $acceptsAll = new class implements CaseChecks
    {
        public function validate(string $schema, mixed $document): ?string
        {
            return null;
        }
    };
    expect(CaseFiles::validatorProblems(cfRefuses()))->toBe([])
        ->and(CaseFiles::validatorProblems($acceptsAll))->toHaveCount(5)
        ->and(fn () => CaseFiles::assertValid($acceptsAll, cfDir()))->toThrow(MalformedCase::class, 'accepts an unknown key');
});

it('passes every spec access case and keeps the schemas closed', function (string $dir): void {
    expect(CaseFiles::validatorProblems(cfSpec()))->toBe([])
        ->and(CaseFiles::problems(cfSpec(), $dir))->toBe([]);
    CaseFiles::assertValid(cfSpec(), $dir);
})->with(function (): array {
    $dirs = glob(Spec::dir().'/fixtures/access/*', GLOB_ONLYDIR) ?: [];
    expect(count($dirs))->toBeGreaterThanOrEqual(59);

    return array_combine(array_map(basename(...), $dirs), array_map(fn (string $d): array => [$d], $dirs));
});

it('reports a case with its since and the spec version (D139)', function (): void {
    expect(CaseFiles::report('access/x', (object) ['since' => '1.0.0'], ['a: one', 'b: two']))
        ->toBe("access/x (since 1.0.0; spec 1.11.0):\na: one\nb: two");
});

it('keeps only persistent cookies over a restart', function (): void {
    $jar = new Jar;
    $jar->take(['session=s1; Path=/; HttpOnly', 'remember_web=r1; Path=/; Max-Age=600']);
    expect($jar->header())->toBe('session=s1; remember_web=r1');
    $jar->restart();
    expect($jar->header())->toBe('remember_web=r1');
    $jar->take(['remember_web=; Max-Age=0']);
    expect($jar->header())->toBeNull();
});

it('replaces, clears and with keepCleared keeps cookies (D161)', function (): void {
    $jar = new Jar;
    $jar->take(['a=1', 'b=2; Expires=Fri, 04 Dec 2026 14:00:00 GMT']);
    $jar->take(['a=3']);
    expect($jar->header())->toBe('b=2; a=3');
    $jar->take(['b=; Expires=Thu, 01 Jan 1970 00:00:00 GMT'], keepCleared: true);
    expect($jar->header())->toBe('b=2; a=3');
    $jar->take(['b=x; Max-Age=-1', 'no-pair']);
    expect($jar->header())->toBe('a=3');
});

it('collects submitted secrets from known fields', function (): void {
    $body = json_decode('{"values": {"email": "a@b.c", "password": "Synthetic-1", "code": "123456", "recovery_code": "", "remember": false, "list": [{"token": "abcd"}, {"token": "abc"}]}}');
    expect(Secrets::submitted($body))->toBe(['Synthetic-1', '123456', 'abcd']);
});

it('clears only on an in-range Max-Age of 0 or less, as an i64 parse reads it', function (string $age, bool $cleared): void {
    $jar = new Jar;
    $jar->take(['a=1']);
    $jar->take(["a=2; Max-Age={$age}"]);
    expect($jar->header())->toBe($cleared ? null : 'a=2');
})->with([
    'zero' => ['0', true],
    'plus zero' => ['+0', true],
    'minus zero' => ['-0', true],
    'zeros' => ['000', true],
    'negative' => ['-1', true],
    'min' => ['-9223372036854775808', true],
    'below min' => ['-9223372036854775809', false],
    'huge negative' => ['-99999999999999999999', false],
    'positive' => ['600', false],
    'huge positive' => ['99999999999999999999', false],
    'not a number' => ['1e3', false],
    'padded' => ["\u{00A0}0 ", true],
]);

it('reports a missing case directory as missing files', function (): void {
    $problems = CaseFiles::problems(cfRefuses(), sys_get_temp_dir().'/xk-no-such-case-dir');
    expect($problems)->toContain('case.json is missing')->toContain('request.json is missing')
        ->and(CaseFiles::report('x', new stdClass, ['p']))->toStartWith('x (since ?; spec ');
});

it('aligns a request file that is JSON null', function (): void {
    expect(CaseFiles::problems(cfRefuses(), cfDir(['request.json' => 'null'])))
        ->toContain('expected.a.protocol.json: the steps ["one","two"] do not align with request.json []');
});
