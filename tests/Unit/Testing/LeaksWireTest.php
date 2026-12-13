<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\Answer;
use Xite\Xitekit\Testing\Cases\Leaks;
use Xite\Xitekit\Testing\Cases\Wire;

/** @param list<array{string, string}> $headers */
function lwWire(array $headers, int $status = 404, string $body = ''): Wire
{
    return Wire::of(new Answer($status, $headers, $body));
}

it('reads policy values but not their names in the leak scan', function (): void {
    $permissions = Leaks::scannedHeader('permissions-policy', 'camera=(), microphone=(), payment=(self "https://tenant-b.example")');
    expect($permissions)->not->toContain('phone')->toContain('tenant-b');
    $csp = Leaks::scannedHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'nonce-B0002xyz'; connect-src https://tenant-b.example");
    expect($csp)->not->toContain('B0002')->toContain('tenant-b');
});

it('decodes the usual encodings in the leak scan', function (string $sent): void {
    expect(array_any(Leaks::decoded($sent), fn (string $form): bool => str_contains($form, 'Bravo secret / B-0002')))->toBeTrue();
})->with([
    'json slash' => ['{"message":"Bravo secret \/ B-0002"}'],
    'json unicode' => ['{"message":"Bravo secret / B-0002"}'],
    'html attribute' => ['<div data-page="{&quot;t&quot;:&quot;Bravo secret &#x2F; B-0002&quot;}">'],
    'embedded json' => ['<script>x = {"t": "Bravo secret / B-0002"};</script>'],
    'percent' => ['/next?name=Bravo%20secret%20%2F%20B-0002'],
    'plus' => ['/next?name=Bravo+secret+%2F+B-0002'],
]);

it('finds needles in the body and headers, and refuses an empty needle', function (): void {
    $answer = new Answer(404, [['Location', '/x?n=Bravo%20Team'], ['Content-Type', 'application/json']], '{"message":"Not Found"}');
    expect(Leaks::problems($answer, ['Bravo Team'], []))->toBe(['the header `location` leaks `Bravo Team` (status 404)'])
        ->and(Leaks::problems($answer, ['Charlie'], []))->toBe([])
        ->and(Leaks::problems($answer, [''], []))->toBe(['an empty needle matches every response'])
        ->and(Leaks::decoded('{"message":"Not Found"}'))->each->not->toContain('Bravo');
});

it('leaves only meta.ignored out of the leak scan', function (): void {
    $body = json_decode('{"rows": [{"cells": {"name": {"v": "team_id"}}}],
        "meta": {"ignored": [{"param": "filter[team_id]"}], "filters": {"x": "team_id"}},
        "props": {"data": {"meta": {"ignored": [{"param": "filter[team_id]"}]}}}}');
    expect(Leaks::stripIgnored($body))->toBeTrue()
        ->and(json_encode($body))->toBe('{"rows":[{"cells":{"name":{"v":"team_id"}}}],"meta":{"filters":{"x":"team_id"}},"props":{"data":{"meta":{}}}}');
    $plain = json_decode('{"ignored": ["kept"], "message": "x"}');
    expect(Leaks::stripIgnored($plain))->toBeFalse();
    $answer = new Answer(200, [], '{"meta": {"ignored": [{"param": "filter[secret_col]"}]}, "rows": []}');
    expect(Leaks::problems($answer, ['secret_col'], []))->toBe([]);
});

it('catches a formatted number by its digits but not a mask', function (): void {
    $needles = ['+12025550143', 'AC-001'];
    expect(Leaks::digitLeak(json_decode('{"formatted": "+1 202 555 0143"}'), $needles))->toBe('+12025550143')
        ->and(Leaks::digitLeak(json_decode('{"v": "•••• •• 0143"}'), $needles))->toBeNull()
        ->and(Leaks::digitLeak(['+1 202 5', '55 0143'], $needles))->toBeNull()
        ->and(Leaks::digitLeak(json_decode('{"2025550143": 1}'), $needles))->toBe('+12025550143');
    $answer = new Answer(200, [], '{"phone": "+1 (202) 555-0143"}');
    expect(Leaks::problems($answer, [], ['+12025550143']))->toBe(['the body leaks the digits of `+12025550143` (status 200)']);
});

it('names what differs between twins (D156)', function (): void {
    $base = [['content-type', 'application/json'], ['vary', 'a']];
    expect(lwWire($base, body: '{}')->difference(lwWire($base, body: '{}')))->toBeNull()
        ->and(lwWire($base, 403)->difference(lwWire($base)))->toBe('status 403, its twin 404')
        ->and(lwWire([...$base, ['x-reason', 'owned']])->difference(lwWire($base)))->toBe('header x-reason')
        ->and(lwWire([...$base, ['vary', 'b']])->difference(lwWire($base)))->toBe('header vary')
        ->and(lwWire([['Vary', " a\t"], ['content-type', 'application/json']])->difference(lwWire($base)))->toBeNull()
        ->and(lwWire($base, body: '{ }')->difference(lwWire($base, body: '{}')))->toBe('the body')
        ->and(lwWire([['Date', 'x'], ['Set-Cookie', 'a=1']])->difference(lwWire([])))->toBeNull();
});

it('passes fresh request ids of one shape (D159)', function (array $mine, array $twin, bool $alike): void {
    expect(lwWire($mine)->difference(lwWire($twin)) === null)->toBe($alike);
})->with([
    'fresh' => [[['x-request-id', 'a1b2-c3']], [['x-request-id', 'z9y8-x7']], true],
    'none' => [[], [], true],
    'trace id' => [[['x-trace-id', 'Ab.12:x_y']], [['X-Trace-Id', 'Zz.98:q_r']], true],
    'equal' => [[['x-request-id', 'a1b2-c3']], [['x-request-id', 'a1b2-c3']], false],
    'separator moved' => [[['x-request-id', 'a1b2-c3']], [['x-request-id', 'a1b2c-3']], false],
    'longer' => [[['x-request-id', 'a1b2-c3']], [['x-request-id', 'a1b2-c34']], false],
    'other separator' => [[['x-request-id', 'req-1']], [['x-request-id', 'req_2']], false],
    'two lines' => [[['x-request-id', 'a1'], ['x-request-id', 'b2']], [['x-request-id', 'c3'], ['x-request-id', 'd4']], false],
    'one side' => [[['x-request-id', 'a1']], [], false],
    'too long' => [[['x-request-id', str_repeat('a', 129)]], [['x-request-id', str_repeat('b', 129)]], false],
    'max' => [[['x-request-id', str_repeat('a', 128)]], [['x-request-id', str_repeat('b', 128)]], true],
    'slash' => [[['x-request-id', 'a/1']], [['x-request-id', 'b/2']], false],
    'empty' => [[['x-request-id', '']], [['x-request-id', '']], false],
    'not ascii' => [[['x-request-id', "a\xff1"]], [['x-request-id', "b\xff2"]], false],
    'known limit' => [[['x-request-id', 'own-abcd']], [['x-request-id', 'unk-wxyz']], true],
    'correlation id compared' => [[['x-correlation-id', 'a1']], [['x-correlation-id', 'b2']], false],
    'server timing compared' => [[['server-timing', 'db;dur=1']], [['server-timing', 'db;dur=2']], false],
]);

it('fails a request id repeated across a case (D159)', function (): void {
    $one = lwWire([['x-request-id', 'aaaa']]);
    $other = lwWire([['x-request-id', 'bbbb']]);
    $again = lwWire([['X-Request-Id', 'aaaa']]);
    expect(Wire::repeatedRequestIds([['a', $one], ['b', $other]]))->toBe([])
        ->and(Wire::repeatedRequestIds([['a', $one], ['b', $other], ['c', $again]]))
        ->toBe(['c: x-request-id repeats the value of a: a request id is fresh']);
});

it('passes CSP nonces of one length and place (D159)', function (): void {
    $csp = 'content-security-policy';
    $a = "'nonce-AAAAAAAAAAAAAAAAAAAAAA=='";
    $b = "'nonce-bbbbbbbbbbbbbbbbbbbbbb=='";
    $line = fn (string $nonce, string $tail): string => "default-src 'self'; script-src {$nonce} 'strict-dynamic'; report-uri {$tail}";
    $pair = fn (string $mine, string $twin): ?string => lwWire([[$csp, $mine]])->difference(lwWire([[$csp, $twin]]));
    expect($pair($line($a, '/r'), $line($b, '/r')))->toBeNull()
        ->and(lwWire([['Content-Security-Policy-Report-Only', $line($a, '/r')]])->difference(lwWire([['content-security-policy-report-only', $line($b, '/r')]])))->toBeNull()
        ->and($pair($line($a, '/r'), $line("'nonce-bbbbbbbbbbbbbbbbbbbbbbbbb'", '/r')))->not->toBeNull()
        ->and($pair($line($a, '/r'), $line($b, '/s')))->not->toBeNull()
        ->and($pair("script-src {$a} 'self'", "script-src 'self' {$b}"))->not->toBeNull()
        ->and($pair("script-src 'nonce-abc'", "script-src 'nonce-xyz'"))->not->toBeNull()
        ->and(Wire::nonceSource("'nonce-AAAAAAAAAAAAAAAA"))->toBeNull()
        ->and(Wire::nonceSource("'nonce-AAAAAAAAAAAAAAA!'"))->toBeNull()
        ->and(Wire::nonceSource("'nonce-AAAAAAAAAAAAAAAA==='"))->toBeNull()
        ->and(Wire::nonceSource("'NONCE-AAAAAAAAAAAAAAAA'"))->toBe(["'NONCE-", 0])
        ->and($pair($line($a, '/r'), $line("'nonce-bbbbbbbbbbbbbbbbbbbbbbbb'", '/r')))->not->toBeNull()
        ->and($pair("script-src 'NONCE-AAAAAAAAAAAAAAAA'", "script-src 'nonce-bbbbbbbbbbbbbbbb'"))->not->toBeNull()
        ->and($pair("script-src 'nonce-AAAAAAAA+AAAAAAA'", "script-src 'nonce-bbbbbbbb-bbbbbbb'"))->toBeNull()
        ->and($pair("report-uri {$a}", "report-uri {$b}"))->not->toBeNull()
        ->and($pair("report-uri /r?a=1,{$a}", "report-uri /r?a=1,{$b}"))->not->toBeNull()
        ->and($pair("{$a} 'self'", "{$b} 'self'"))->not->toBeNull()
        ->and($pair("default-src 'none', script-src-elem {$a}", "default-src 'none', script-src-elem {$b}"))->toBeNull()
        ->and($pair("script-src {$a} 'self'", "script-src  {$b} 'self'"))->not->toBeNull()
        ->and(lwWire([[$csp, "default-src 'none'"], [$csp, "img-src 'self'"]])->difference(lwWire([[$csp, "default-src 'none'"]])))->not->toBeNull();
});

it('reads nonces once per answer from every CSP line', function (): void {
    expect(Wire::noncesIn([
        "script-src 'self' 'nonce-abc123'; style-src 'NONCE-abc123' 'nonce-def456'",
        "default-src 'self'; script-src 'nonce-ghi789', 'nonce-'",
    ]))->toBe(['abc123', 'def456', 'ghi789']);
});

it('scans a JSON body with a NUL-led key or invalid UTF-8', function (string $body): void {
    $answer = new Answer(200, [], $body);
    expect(Leaks::problems($answer, ['Abc'], []))->toBe(['the body leaks `Abc` (status 200)'])
        ->and(Leaks::problems($answer, [], ['+12025550143']))->toBe(['the body leaks the digits of `+12025550143` (status 200)']);
})->with([
    'nul key' => ['{"\u0000":1,"p":"Abc","q":"+1 202 555 0143"}'],
    'invalid utf-8' => ["{\"p\":\"A\\u0062c\",\"q\":\"+1 202 555 0143\",\"r\":\"\xff\"}"],
]);

it('strips meta.ignored from a body with a NUL-led key', function (): void {
    $answer = new Answer(200, [], '{"\u0000":1,"meta":{"ignored":[{"param":"filter[secret_col]"}]}}');
    expect(Leaks::problems($answer, ['secret_col'], []))->toBe([]);
});

it('fails closed on a body too deeply bracketed to scan', function (): void {
    $answer = new Answer(200, [], str_repeat('{', 200_000));
    $started = hrtime(true);
    expect(Leaks::problems($answer, ['Abc'], []))->toBe(['the body is too deeply bracketed to scan for leaks (status 200)'])
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(20.0);
});
