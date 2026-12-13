<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Multipart;

it('builds the synthetic files of the fixtures doc', function (): void {
    expect(strlen(Multipart::file('png')))->toBe(70)
        ->and(md5(Multipart::file('png')))->toBe(md5(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true)))
        ->and(Multipart::file('png', 80))->toBe(Multipart::file('png').str_repeat("\0", 10))
        ->and(Multipart::file('text', 30))->toBe("xitekit synthetic file\nxitekit")
        ->and(Multipart::file('html', 5))->toBe('<!doc')
        ->and(fn () => Multipart::file('exe'))->toThrow(MalformedCase::class);
});

it('frames text fields, then the parts with their declared names and types', function (): void {
    $body = Multipart::of(json_decode('{"fields": {"note": "Hi"}, "parts": [{"name": "file", "filename": "a.svg", "kind": "svg-script", "mime": "image/png"}]}'));
    $boundary = Multipart::BOUNDARY;
    expect($body->body)->toBe("--{$boundary}\r\nContent-Disposition: form-data; name=\"note\"\r\n\r\nHi\r\n"
        ."--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.svg\"\r\nContent-Type: image/png\r\n\r\n"
        .Multipart::file('svg-script')."\r\n--{$boundary}--\r\n")
        ->and($body->fields)->toBe(['note' => 'Hi'])
        ->and($body->parts[0]['mime'])->toBe('image/png')
        ->and(fn () => Multipart::of(json_decode('{"parts": [{"name": "f\"x", "filename": "a", "kind": "png"}]}')))->toThrow(MalformedCase::class)
        ->and(fn () => Multipart::of(json_decode('{"fields": {"a": 1}}')))->toThrow(MalformedCase::class);
});
