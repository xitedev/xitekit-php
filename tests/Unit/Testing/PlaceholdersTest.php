<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Placeholders;

/** @param array<string, string|int> $captured */
function phStore(array $captured = []): Placeholders
{
    $store = new Placeholders('case', json_decode('{"vars": {"token": "never-issued", "link": "/admin/none", "key": "0"}}'));
    foreach ($captured as $name => $value) {
        $store->keep($name, $value);
    }

    return $store;
}

function phStep(string $json): stdClass
{
    return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
}

it('fills once, encodes URLs and keeps types (D126)', function (): void {
    $step = phStep('{"id": "s", "method": "POST", "url": "/_xk/x?t={{token}}&k={{key}}",
        "headers": {"X-Xitekit-Parent": "{{token}}"},
        "body": {"token": "{{token}}", "key": "{{key}}", "text": "a {{token}} b"}}');
    $filled = phStore()->step($step);
    expect($filled->url)->toBe('/_xk/x?t=never-issued&k=0')
        ->and($filled->body->key)->toBe('0');

    // A captured value wins; inside a URL it is encoded, inserted text is not rescanned, and a
    // whole-string body placeholder keeps the JSON type.
    $filled = phStore(['token' => 'a b/{{key}}', 'key' => 42])->step($step);
    expect($filled->url)->toBe('/_xk/x?t=a%20b%2F%7B%7Bkey%7D%7D&k=42')
        ->and($filled->headers->{'X-Xitekit-Parent'})->toBe('a b/{{key}}')
        ->and($filled->body->token)->toBe('a b/{{key}}')
        ->and($filled->body->key)->toBe(42)
        ->and($filled->body->text)->toBe('a a b/{{key}} b')
        ->and($step->url)->toBe('/_xk/x?t={{token}}&k={{key}}');

    // A whole-URL placeholder is inserted raw and must be a page link outside /_xk/.
    $link = phStep('{"id": "s", "method": "GET", "url": "{{link}}"}');
    expect(phStore()->step($link)->url)->toBe('/admin/none')
        ->and(phStore(['link' => '/admin/x?a=1#frag'])->step($link)->url)->toBe('/admin/x?a=1');
    foreach (['/_xk/form/x', '//evil.example/x', 'https://evil.example', '/a/../b', '/%5Fxk/form/x', '/%5fxk', '/_xk'] as $bad) {
        expect(phStore(['link' => $bad])->step($link))->toBeString($bad);
    }
    // A header value must stay visible ASCII.
    expect(phStore(['token' => "caf\u{e9}"])->step($step))->toContain('visible ASCII');
});

it('fills multipart fields and takes the query of queryFrom (D134)', function (): void {
    $store = phStore(['link' => '/media/1?expires=9&signature=abc', 'token' => 't']);
    $step = phStep('{"id": "m", "method": "POST", "url": "/_xk/upload", "multipart": {"fields": {"a": "x{{token}}"}}}');
    expect($store->step($step)->multipart->fields->a)->toBe('xt');

    $store->keep('token', '/media/2');
    $grant = phStep('{"id": "q", "method": "GET", "url": "{{token}}", "queryFrom": "link"}');
    expect($store->step($grant)->url)->toBe('/media/2?expires=9&signature=abc');

    expect(fn () => $store->step(phStep('{"id": "q", "url": "/x/{{token}}", "queryFrom": "link"}')))
        ->toThrow(MalformedCase::class, 'one placeholder');
    expect(fn () => $store->step(phStep('{"id": "q", "url": "{{token}}", "queryFrom": "link", "anonymous": true}')))
        ->toThrow(MalformedCase::class, 'one of tamper');
});

it('takes non-empty strings, safe integers and one header as captures', function (): void {
    $body = json_decode('{"s": "abc", "e": "", "i": 9007199254740991, "big": 9007199254740992, "f": 1.5, "b": true, "o": {}, "n": null, "a": ["x"]}');
    expect(Placeholders::capturedValue('/s', $body, true, []))->toBe('abc')
        ->and(Placeholders::capturedValue('/i', $body, true, []))->toBe(9007199254740991)
        ->and(Placeholders::capturedValue('/a/0', $body, true, []))->toBe('x');
    foreach (['/e', '/big', '/f', '/b', '/o', '/n', '/missing', '/a/1', '/a/01', 's'] as $refused) {
        expect(Placeholders::capturedValue($refused, $body, true, []))->toBeNull($refused);
    }
    expect(Placeholders::capturedValue('/s', null, false, []))->toBeNull()
        ->and(Placeholders::capturedValue('header:X-K', null, false, ['v']))->toBe('v')
        ->and(Placeholders::capturedValue('header:X-K', null, false, []))->toBeNull()
        ->and(Placeholders::capturedValue('header:X-K', null, false, ['v', 'w']))->toBeNull()
        ->and(Placeholders::capturedValue('header:X-K', null, false, [null]))->toBeNull()
        ->and(Placeholders::capturedValue('header:X-K', null, false, ['']))->toBeNull();
});

it('sends the value an as step captured, never its fallback (D151)', function (): void {
    $step = phStep('{"id": "use", "method": "POST", "url": "/_xk/x", "body": {"token": "{{token}}"}}');
    $store = phStore();
    $store->capturedByOthers('token');
    expect($store->step($step))->toContain('fallback is never sent');
    $store->keep('token', 'issued-to-peer');
    expect($store->step($step)->body->token)->toBe('issued-to-peer');
    // A name no `as` step captures still falls back.
    expect($store->step(phStep('{"id": "own", "method": "GET", "url": "/_xk/x?k={{key}}"}'))->url)->toBe('/_xk/x?k=0');
});

it('breaks the case on an undeclared, malformed or unclosed placeholder', function (string $url, string $message): void {
    expect(fn () => phStore()->step(phStep(json_encode(['id' => 's', 'url' => $url]))))
        ->toThrow(MalformedCase::class, $message);
})->with([
    'undeclared' => ['/x?{{other}}', 'not in vars'],
    'malformed' => ['/x?{{Bad}}', 'malformed placeholder'],
    'unclosed' => ['/x?{{token', 'without'],
]);

it('refuses captures of names outside vars and vars that are not strings', function (): void {
    expect(fn () => phStore()->keep('other', 'x'))->toThrow(MalformedCase::class, 'not in vars')
        ->and(fn () => new Placeholders('case', json_decode('{"vars": {"a": 1}}')))->toThrow(MalformedCase::class, 'not a string');
});

it('sends the code of a captured setup URI only (D155)', function (): void {
    $placeholders = new Placeholders('case', (object) ['vars' => (object) ['uriA' => 'otpauth://totp/x?secret=AAAAAAAA']]);
    $step = fn (): stdClass => json_decode('{"id":"confirm","factor":{"type":"totp","uri":"uriA","offset":0},"body":{"values":{"code":"TOTP"}}}');
    expect($placeholders->totp($step(), 59))->toBe('confirm: factor.uri uriA was never captured from /setup/otpauthUri');
    $secret = str_repeat('GEZDGNBVGY3TQOJQ', 2);
    $placeholders->keep('uriA', "otpauth://totp/x?secret={$secret}");
    $placeholders->keepSetup('uriA', null, false);
    expect($placeholders->totp($step(), 59))->toBeString();
    $placeholders->keepSetup('uriA', substr($secret, 0, -1).'A', true);
    expect($placeholders->totp($step(), 59))->toContain('its secret is not /setup/secret of its answer');
    $placeholders->keepSetup('uriA', $secret, true);
    $sent = $placeholders->totp($step(), 59);
    expect($sent)->toBeInstanceOf(stdClass::class)
        ->and($sent->body->values->code)->toBe('287082');
    $noMarker = $step();
    $noMarker->body->values->code = '123456';
    $wrong = json_decode('{"id":"w","factor":{"type":"wrong"},"body":{"values":{"code":"TOTP"}}}');
    $far = $step();
    $far->factor->offset = 2;
    expect($placeholders->totp($noMarker, 59))->toBeString()
        ->and($placeholders->totp($wrong, 59))->toBe($wrong)
        ->and($placeholders->totp($far, 59))->toBeString()
        ->and(Placeholders::setupCode("otpauth://totp/x?secret={$secret}&period=60", $secret, 59, 0))->toBe('period 60 is not 30')
        ->and(Placeholders::setupCode("otpauth://totp/x?secret={$secret}&secret={$secret}", $secret, 59, 0))->toBe('names `secret` twice')
        ->and(Placeholders::setupCode("otpauth://totp/x?secret={$secret}&digits=7", $secret, 59, 0))->toBe('digits 7 is neither 6 nor 8');
});
