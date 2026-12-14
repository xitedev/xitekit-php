<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Xite\Xitekit\Laravel\Sealing;
use Xite\Xitekit\Laravel\SignedMedia;
use Xite\Xitekit\Laravel\VerifiedMedia;

/** A request for the raw `$target` (path and query exactly as sent) of `$user` in `$store`. */
function signedRequest(string $target, ?Store $store, ?GenericUser $user, string $method = 'GET', string $host = 'app.example.test'): Request
{
    $request = Request::create("https://{$host}/", $method);
    [, $query] = array_pad(explode('?', $target, 2), 2, '');
    $request->server->set('REQUEST_URI', $target);
    $request->server->set('QUERY_STRING', $query);
    $request = Request::createFromBase($request->duplicate(server: $request->server->all()));
    if ($store !== null) {
        $request->setLaravelSession($store);
    }
    $request->setUserResolver(fn () => $user);

    return $request;
}

beforeEach(function (): void {
    Date::setTestNow('2026-12-04T12:00:00Z');
    $this->store = new Store('media', new ArraySessionHandler(10));
    $this->alice = new GenericUser(['id' => 1]);
    $this->signer = SignedMedia::minutes(5);
    $this->url = $this->signer->url(signedRequest('/_xk/form/items.edit', $this->store, $this->alice), '/media/1');
});

afterEach(function (): void {
    Date::setTestNow();
});

it('issues a URL with exactly expires and an unpadded 256-bit signature', function (): void {
    expect($this->url)->toMatch('~^/media/1\?expires=1796385900&signature=[A-Za-z0-9_-]{43}$~D');
    expect($this->signer->verified(signedRequest($this->url, $this->store, $this->alice)))->toEqual(new VerifiedMedia(1796385900));
});

it('clamps the lifetime to 1 to 15 minutes (D171)', function (int $minutes, int $seconds): void {
    $url = SignedMedia::minutes($minutes)->url(signedRequest('/', $this->store, $this->alice), '/media/1');
    expect($url)->toStartWith('/media/1?expires='.(1796385600 + $seconds).'&');
})->with([[20, 900], [15, 900], [0, 60], [-3, 60], [5, 300]]);

it('serves a URL until its expiry and refuses it from then on', function (): void {
    Date::setTestNow('2026-12-04T12:04:59Z');
    expect($this->signer->verified(signedRequest($this->url, $this->store, $this->alice)))->not->toBeNull();
    Date::setTestNow('2026-12-04T12:05:00Z');
    expect($this->signer->verified(signedRequest($this->url, $this->store, $this->alice)))->toBeNull();
});

it('refuses a URL living longer than the verifying signer allows', function (): void {
    $long = SignedMedia::minutes(15)->url(signedRequest('/', $this->store, $this->alice), '/media/1');
    expect($this->signer->verified(signedRequest($long, $this->store, $this->alice)))->toBeNull()
        ->and(SignedMedia::minutes(15)->verified(signedRequest($long, $this->store, $this->alice)))->not->toBeNull();
});

it('refuses every altered target (D134)', function (Closure $alter): void {
    expect($this->signer->verified(signedRequest($alter($this->url), $this->store, $this->alice)))->toBeNull();
})->with([
    'another media' => [fn (string $url): string => str_replace('/media/1?', '/media/2?', $url)],
    'the path written otherwise' => [fn (string $url): string => str_replace('/media/1?', '/media/%31?', $url)],
    'a changed expiry' => [fn (string $url): string => preg_replace('/expires=(\d+)/', 'expires=1796385800', $url)],
    'a zero-led expiry' => [fn (string $url): string => str_replace('expires=', 'expires=0', $url)],
    'a truncated signature' => [fn (string $url): string => substr($url, 0, -1)],
    'an extra parameter' => [fn (string $url): string => $url.'&x=1'],
    'a repeated signature' => [fn (string $url): string => $url.'&'.explode('&', $url)[1]],
    'the parameters swapped' => [fn (string $url): string => '/media/1?'.implode('&', array_reverse(explode('&', explode('?', $url)[1])))],
    'no query' => [fn (string $url): string => '/media/1'],
]);

it('binds a URL to the actor, the login session, the session and the host', function (): void {
    expect($this->signer->verified(signedRequest($this->url, $this->store, new GenericUser(['id' => 2]))))->toBeNull()
        ->and($this->signer->verified(signedRequest($this->url, $this->store, new GenericUser(['id' => '1']))))->toBeNull()
        ->and($this->signer->verified(signedRequest($this->url, $this->store, null)))->toBeNull()
        ->and($this->signer->verified(signedRequest($this->url, null, $this->alice)))->toBeNull()
        ->and($this->signer->verified(signedRequest($this->url, new Store('media', new ArraySessionHandler(10)), $this->alice)))->toBeNull()
        ->and($this->signer->verified(signedRequest($this->url, $this->store, $this->alice, host: 'other.example.test')))->toBeNull();
    Sealing::endLogin($this->store);
    expect($this->signer->verified(signedRequest($this->url, $this->store, $this->alice)))->toBeNull();
});

it('issues only plain local paths for a signed-in actor', function (string $path): void {
    expect(fn () => $this->signer->url(signedRequest('/', $this->store, $this->alice), $path))->toThrow(InvalidArgumentException::class);
})->with(['media/1', '//evil.example.test/1', '/media/1?x=1', '/media/1#x', '/media\\1', '/media/ 1', "/media/\u{e9}", '']);

it('issues nothing without a signed-in actor', function (): void {
    expect(fn () => $this->signer->url(signedRequest('/', $this->store, null), '/media/1'))->toThrow(LogicException::class);
});

it('serves a verified URL with Referrer-Policy no-referrer, ranges included (D217)', function (): void {
    $request = signedRequest($this->url, $this->store, $this->alice);
    $signed = $this->signer->verified($request);
    assert($signed instanceof VerifiedMedia);
    $whole = SignedMedia::file($request, $signed, '0123456789', 'text/plain', 'a.txt');
    expect($whole->getStatusCode())->toBe(200)
        ->and($whole->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($whole->headers->get('Cache-Control'))->toBe('no-store');
    $request->headers->set('Range', 'bytes=7-200');
    $part = SignedMedia::file($request, $signed, '0123456789', 'text/plain', 'a.txt');
    expect($part->getStatusCode())->toBe(206)
        ->and($part->headers->get('Content-Range'))->toBe('bytes 7-9/10')
        ->and($part->headers->get('Referrer-Policy'))->toBe('no-referrer');
});

it('marks an answer carrying signed URLs no-store (D134 item 4)', function (): void {
    expect(SignedMedia::answer(new JsonResponse(['url' => $this->url]))->headers->get('Cache-Control'))->toBe('no-store');
});

it('refuses a target whose query the server reports otherwise (a rewrite)', function (): void {
    $request = signedRequest($this->url, $this->store, $this->alice);
    $request->server->set('QUERY_STRING', explode('?', $this->url)[1].'&x=1');
    expect($this->signer->verified($request))->toBeNull();
});

it('refuses a request with a malformed Host as any other', function (): void {
    $request = signedRequest($this->url, $this->store, $this->alice);
    $request->headers->set('Host', 'bad host');
    expect($this->signer->verified($request))->toBeNull();
});

it('answers a proof past its expiry with the bare 404', function (): void {
    $request = signedRequest($this->url, $this->store, $this->alice);
    $answer = SignedMedia::file($request, new VerifiedMedia(1796385600), '0123', 'text/plain', 'a.txt');
    expect($answer->getStatusCode())->toBe(404)
        ->and($answer->getContent())->toBe('');
});

it('issues nothing without a session', function (): void {
    expect(fn () => $this->signer->url(signedRequest('/', null, $this->alice), '/media/1'))->toThrow(LogicException::class);
});
