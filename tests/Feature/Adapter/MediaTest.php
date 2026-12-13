<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\MediaFile;
use Xite\Xitekit\Laravel\Media;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
    config(['session.driver' => 'array']);
    $files = [
        '1' => ['0123456789', 'text/plain', 'notes.txt'],
        '2' => ["\x89PNG-bytes", 'image/png', 'photo.png'],
        '3' => ['<svg/>', 'image/svg+xml', 'a"b\\c.svg'],
        '4' => ['<!doctype html>', 'text/html', 'notes.html'],
    ];
    Route::middleware('web')->get('/media/{id}', static function (Request $request, string $id) use ($files): Response {
        $file = $files[$id] ?? null;

        return $file === null ? Media::notFound() : Media::answer($request, ...$file);
    });
});

it('serves a stored file with the untrusted file headers', function (): void {
    $answer = $this->get('/media/1', ['Accept' => '*/*']);
    $answer->assertOk();
    expect($answer->getContent())->toBe('0123456789')
        ->and($answer->headers->get('Content-Type'))->toBe('text/plain')
        ->and($answer->headers->all('Content-Security-Policy'))->toBe(["sandbox; default-src 'none'"])
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($answer->headers->get('Cross-Origin-Resource-Policy'))->toBe('same-origin')
        ->and($answer->headers->get('Cache-Control'))->toBe('no-store')
        ->and($answer->headers->get('Content-Disposition'))->toBe('attachment; filename="notes.txt"')
        ->and($answer->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($answer->headers->has('ETag'))->toBeFalse();
});

it('serves raster images inline and everything else as an attachment', function (): void {
    expect($this->get('/media/2')->headers->has('Content-Disposition'))->toBeFalse()
        ->and($this->get('/media/3')->headers->get('Content-Disposition'))->toBe('attachment; filename="a_b_c.svg"');
});

it('answers HEAD with the same headers and no bytes', function (): void {
    $answer = $this->call('HEAD', '/media/1');
    $answer->assertOk();
    expect($answer->getContent())->toBe('')
        ->and($answer->headers->get('Content-Type'))->toBe('text/plain')
        ->and($answer->headers->has('Content-Range'))->toBeFalse();
});

it('serves one satisfiable range as a 206 part (D214, D218, D220)', function (string $range, string $part, string $contentRange): void {
    $answer = $this->get('/media/1', ['Range' => $range]);
    $answer->assertStatus(206);
    expect($answer->getContent())->toBe($part)
        ->and($answer->headers->get('Content-Range'))->toBe($contentRange)
        ->and($answer->headers->get('Cache-Control'))->toBe('no-store');
})->with([
    ['bytes=2-4', '234', 'bytes 2-4/10'],
    ['bytes=7-200', '789', 'bytes 7-9/10'],
    ['bytes=8-', '89', 'bytes 8-9/10'],
    ['bytes=-3', '789', 'bytes 7-9/10'],
    ['bytes=-100', '0123456789', 'bytes 0-9/10'],
]);

it('answers any other range with the whole file', function (string $range): void {
    $answer = $this->get('/media/1', ['Range' => $range]);
    $answer->assertOk();
    expect($answer->getContent())->toBe('0123456789')
        ->and($answer->headers->has('Content-Range'))->toBeFalse();
})->with(['bytes=0-1,5-6', 'bytes=9-0', 'bytes=10-20', 'bytes=-0', 'bytes= 1-3', 'Bytes=1-3', 'items=0-3', 'bytes=+1-3', 'bytes=-']);

it('answers a range with If-Range or on HEAD with the whole file', function (): void {
    $answer = $this->get('/media/1', ['Range' => 'bytes=0-3', 'If-Range' => '"x"']);
    $answer->assertOk();
    expect($answer->getContent())->toBe('0123456789');
    $head = $this->call('HEAD', '/media/1', [], [], [], ['HTTP_RANGE' => 'bytes=0-3']);
    expect($head->getStatusCode())->toBe(200)->and($head->headers->has('Content-Range'))->toBeFalse();
});

it('refuses with a bare 404 that tells nothing', function (): void {
    $answer = $this->get('/media/9', ['Range' => 'bytes=0-3']);
    $answer->assertNotFound();
    expect($answer->getContent())->toBe('')
        ->and($answer->headers->has('Content-Type'))->toBeFalse()
        ->and($answer->headers->has('Content-Range'))->toBeFalse()
        ->and($answer->headers->get('Cache-Control'))->toBe('no-store');
});

it('refuses a stored type that is no media type', function (string $mime): void {
    expect(fn () => Media::answer(Request::create('/media/1'), 'x', $mime, 'x'))->toThrow(InvalidArgumentException::class);
})->with(['', 'text', 'text/html; charset=utf-8', "text/html\r\nx: y", 'IMAGE/PNG', 'image/png ']);

it('keeps a name from breaking out of Content-Disposition', function (string $name, string $header): void {
    expect(Media::contentDisposition($name))->toBe($header);
})->with([
    ["a\r\n\"; filename=evil.html", 'attachment; filename="a_; filename=evil.html"'],
    ["\x07", 'attachment; filename="file"'],
    ['звіт.pdf', "attachment; filename=\"____.pdf\"; filename*=UTF-8''%D0%B7%D0%B2%D1%96%D1%82.pdf"],
    ["a\u{202E}gpj.exe", 'attachment; filename="agpj.exe"'],
    // Invalid UTF-8 is replaced before anything else reads the name.
    ["bad\xFF.txt", 'attachment; filename="bad?.txt"'],
]);

it('cuts a long name to 255 characters', function (): void {
    expect(strlen(Media::contentDisposition(str_repeat('x', 1000))))->toBe(strlen('attachment; filename=""') + 255);
});

it('keeps an HTML type exactly and states the length on GET and HEAD alike', function (): void {
    $get = $this->get('/media/4');
    $head = $this->call('HEAD', '/media/4');
    expect($get->headers->get('Content-Type'))->toBe('text/html')
        ->and($get->headers->get('Content-Length'))->toBe('15')
        ->and($head->headers->get('Content-Length'))->toBe('15')
        ->and($head->headers->get('Content-Type'))->toBe('text/html');
});

it('keeps no-store on an attachment for a client claiming old IE over HTTPS', function (): void {
    $answer = $this->call('GET', 'https://localhost/media/1', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/4.0 (compatible; MSIE 8.0; Windows NT 6.0)', 'HTTPS' => 'on']);
    expect($answer->headers->get('Cache-Control'))->toBe('no-store');
});

it('keeps the sandbox CSP alone beside the page headers', function (): void {
    $answer = $this->get('/media/3');
    expect($answer->headers->all('Content-Security-Policy'))->toBe(["sandbox; default-src 'none'"])
        ->and($answer->headers->has('X-Frame-Options'))->toBeTrue()
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('answers HEAD of an unknown id like GET, with nothing of a file', function (): void {
    $get = $this->get('/media/9');
    $head = $this->call('HEAD', '/media/9');
    expect($head->getStatusCode())->toBe(404);
    foreach (['Content-Type', 'Content-Disposition', 'Content-Length', 'Content-Range'] as $name) {
        expect($get->headers->has($name))->toBeFalse()->and($head->headers->has($name))->toBeFalse();
    }
    expect($head->headers->get('Cache-Control'))->toBe($get->headers->get('Cache-Control'));
});

it('answers several Range lines with the whole file', function (): void {
    $request = Request::create('/media/1');
    $request->headers->set('Range', ['bytes=0-1', 'bytes=2-3']);
    $answer = Media::answer($request, '0123456789', 'text/plain', 'a.txt');
    expect($answer->getStatusCode())->toBe(200);
});

it('ends an over-long range end at the last byte', function (): void {
    expect(Media::singleRange('bytes=2-99999999999999999999999', 10))->toBe([2, 9])
        ->and(Media::singleRange('bytes=99999999999999999999999-', 10))->toBeNull()
        ->and(Media::singleRange('bytes=0002-0004', 10))->toBe([2, 4]);
});

it('sends no default type or charset through the PHP SAPI', function (): void {
    $before = [ini_get('default_charset'), ini_get('default_mimetype')];
    try {
        ob_start();
        Media::notFound()->sendHeaders();
        (new MediaFile('x', 200, 'text/plain'))->sendHeaders();
        ob_end_clean();
        expect(ini_get('default_mimetype'))->toBe('')->and(ini_get('default_charset'))->toBe('');
    } finally {
        ini_set('default_charset', (string) $before[0]);
        ini_set('default_mimetype', (string) $before[1]);
    }
});
