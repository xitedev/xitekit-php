<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Xite\Xitekit\Laravel\MediaRedirect;
use Xite\Xitekit\Laravel\TemporaryOverrides;
use Xite\Xitekit\Laravel\VerifiedMedia;

function redirectRequest(string $method = 'GET'): Request
{
    $request = Request::create('https://app.example.test/media/1', $method);
    $request->server->set('QUERY_STRING', 'expires=1796385900&signature=abcDEF123');

    return $request;
}

beforeEach(function (): void {
    Date::setTestNow('2026-12-04T12:00:00Z');
    $this->now = 1796385600;
    $this->signed = new VerifiedMedia($this->now + 300);
});

afterEach(function (): void {
    Date::setTestNow();
});

it('redirects to the temporary URL with no body, no-store and no-referrer (D143)', function (string $method): void {
    $seen = [];
    $answer = MediaRedirect::seconds(60)->answer(redirectRequest($method), $this->signed, 'image/svg+xml', 'logo.svg', function (int $expires, TemporaryOverrides $overrides) use (&$seen): string {
        $seen = [$expires, $overrides];

        return "https://files.example.net/m/3/logo.svg?e={$expires}";
    });
    expect($answer?->getStatusCode())->toBe(302)
        ->and($answer?->getContent())->toBe('')
        ->and($answer?->headers->get('Location'))->toBe('https://files.example.net/m/3/logo.svg?e='.($this->now + 60))
        ->and($answer?->headers->get('Cache-Control'))->toBe('no-store')
        ->and($answer?->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($seen[0])->toBe($this->now + 60)
        ->and($seen[1])->toEqual(new TemporaryOverrides('attachment; filename="logo.svg"', 'image/svg+xml'))
        ->and($seen[1]->s3())->toBe(['ResponseContentType' => 'image/svg+xml', 'ResponseCacheControl' => 'no-store', 'ResponseContentDisposition' => 'attachment; filename="logo.svg"']);
})->with(['GET', 'HEAD']);

it('clamps the lifetime to a minute and to a second before the signed URL ends', function (): void {
    $expiresFor = function (int $seconds, int $left): int {
        $got = 0;
        MediaRedirect::seconds($seconds)->answer(redirectRequest(), new VerifiedMedia($this->now + $left), 'image/png', 'a.png', function (int $expires, TemporaryOverrides $overrides) use (&$got): string {
            $got = $expires;
            expect($overrides->contentDisposition)->toBeNull();

            return 'https://files.example.net/a.png';
        });

        return $got - $this->now;
    };
    expect($expiresFor(600, 300))->toBe(60)
        ->and($expiresFor(0, 300))->toBe(1)
        ->and($expiresFor(60, 30))->toBe(29);
});

it('streams instead for other methods and a signed URL with a second or less left', function (string $method, int $left): void {
    $answer = MediaRedirect::seconds(60)->answer(redirectRequest($method), new VerifiedMedia($this->now + $left), 'image/png', 'a.png', fn (): string => 'https://files.example.net/a.png');
    expect($answer)->toBeNull();
})->with([['POST', 300], ['GET', 1], ['GET', 0]]);

it('refuses a failing storage without its message', function (): void {
    expect(fn () => MediaRedirect::seconds(60)->answer(redirectRequest(), $this->signed, 'image/png', 'a.png', fn (): string => throw new RuntimeException('bucket s3://secret-bucket/a.png')))
        ->toThrow(RuntimeException::class, 'MediaRedirect: the storage issued no temporary URL');
});

it('refuses a broken stored type', function (): void {
    expect(fn () => MediaRedirect::seconds(60)->answer(redirectRequest(), $this->signed, 'Image/PNG', 'a.png', fn (): string => 'https://files.example.net/a.png'))
        ->toThrow(RuntimeException::class);
});

it('refuses a temporary URL that is not foreign https without the grant', function (string $url, string $problem): void {
    expect(MediaRedirect::locationProblem($url, 'app.example.test', 'expires=1765000300&signature=abcDEF123'))->toBe($problem);
})->with([
    ['http://storage.test/m/1', 'is not an absolute https URL'],
    ['/m/1', 'is not an absolute https URL'],
    ['https://u:p@storage.test/m/1', 'has no host or carries userinfo'],
    ['https://storage.test/m/1#x', 'has a fragment or a character outside printable ASCII'],
    ['https://storage.test/m/ 1', 'has a fragment or a character outside printable ASCII'],
    ['https://APP.example.test/m/1', "is on the app's own host"],
    ['https://app.example.test:443/m/1', "is on the app's own host"],
    ['https://app.example.test./m/1', "is on the app's own host"],
    ['https://:443/m/1', 'has no host or carries userinfo'],
    ['https://storage.test/m/1?g=%61bcDEF123', "repeats a value of the request's query"],
    ['https://storage.test/m/1?g=abcDEF123', "repeats a value of the request's query"],
    ['https://storage.test/m/1?e=1765000300', "repeats a value of the request's query"],
]);

it('accepts a foreign https URL', function (): void {
    expect(MediaRedirect::locationProblem('https://storage.test/m/1/a.png?expires=1765000060&sig=zz', 'app.example.test', 'expires=1765000300&signature=abcDEF123'))->toBeNull();
});

it('refuses a temporary URL on the app host when answering', function (): void {
    expect(fn () => MediaRedirect::seconds(60)->answer(redirectRequest(), $this->signed, 'image/png', 'a.png', fn (): string => 'https://app.example.test/a.png'))
        ->toThrow(RuntimeException::class, "MediaRedirect: the temporary URL is on the app's own host");
});

it('refuses a storage answer that is no string as a failed one', function (): void {
    expect(fn () => MediaRedirect::seconds(60)->answer(redirectRequest(), $this->signed, 'image/png', 'a.png', fn (): ?string => null))
        ->toThrow(RuntimeException::class, 'MediaRedirect: the storage issued no temporary URL');
});

it('streams a POST that asks to be read as a GET', function (): void {
    $request = redirectRequest('POST');
    $request->headers->set('X-HTTP-Method-Override', 'GET');
    Request::enableHttpMethodParameterOverride();
    expect(MediaRedirect::seconds(60)->answer($request, $this->signed, 'image/png', 'a.png', fn (): string => 'https://files.example.net/a.png'))->toBeNull();
});
