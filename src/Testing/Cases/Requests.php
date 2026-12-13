<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\Store;
use Inertia\Inertia;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a case step through the running application's HTTP kernel, as a browser of the actor
 * would: a fresh request each time, with only the jar's cookies carrying state.
 */
final class Requests
{
    /** D225: the token a `csrf: "wrong"` step sends. */
    public const string WRONG_CSRF_TOKEN = 'xitekit-wrong-csrf-token';

    /** The locale and default guard of the first request, restored before each one. */
    private static ?string $locale = null;

    private static ?string $guard = null;

    private function __construct() {}

    /**
     * The answer to `$step` sent with the cookies of `$jar`. Without `headers`, a step under
     * `/_xk/` (or a `GET` of the table case's `$tablePage`) is a plain-JSON call with
     * `X-Xitekit: 1`, any other an Inertia visit; with `headers` exactly those go out. Every
     * request claims `Sec-Fetch-Site: same-origin` but a forged one (`csrf`) and a cookieless
     * one (`anonymous`), which claim a cross-site sender and carry no token or a wrong one.
     */
    public static function send(stdClass $step, Jar $jar, ?string $tablePage, string $origin, ?Jar $anonymousJar = null): Answer
    {
        $url = is_string($step->url ?? null) ? $step->url : throw new MalformedCase('a step without `url`');
        $method = is_string($step->method ?? null) ? $step->method : 'GET';
        if (! in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
            throw new MalformedCase("step method {$method}");
        }
        if (property_exists($step, 'multipart') && property_exists($step, 'body')) {
            throw new MalformedCase('a step sends `body` or `multipart`, not both');
        }
        /** @var array<string, string> $headers */
        $headers = [];
        $declared = $step->headers ?? null;
        if ($method === 'OPTIONS') {
            if (isset($step->body) || isset($step->multipart)) {
                throw new MalformedCase('an OPTIONS step sends no body');
            }
            // D126: a preflight sends exactly its headers, without body or cookie.
            foreach ($declared instanceof stdClass ? get_object_vars($declared) : [] as $name => $value) {
                $headers[(string) $name] = is_string($value) ? $value : '';
            }

            return self::handle($method, $origin.$url, $headers, [], null);
        }
        if ($declared instanceof stdClass) {
            foreach (get_object_vars($declared) as $name => $value) {
                $headers[(string) $name] = is_string($value) ? $value : '';
            }
            $inertia = array_any(array_keys($headers), static fn (string $name): bool => strcasecmp($name, 'X-Inertia') === 0 && $headers[$name] === 'true');
            if ($inertia && $method === 'GET') {
                $headers['X-Inertia-Version'] = '';
            }
        } elseif (str_starts_with($url, '/_xk/') || ($method === 'GET' && $tablePage !== null && explode('?', $url, 2)[0] === $tablePage)) {
            $headers['Accept'] = 'application/json';
            $headers['X-Xitekit'] = '1';
        } else {
            $headers['X-Inertia'] = 'true';
            $headers['X-Inertia-Version'] = '';
            $headers['Accept'] = 'text/html, application/xhtml+xml';
        }
        $content = null;
        $multipart = null;
        if (property_exists($step, 'body')) {
            $headers['Content-Type'] = 'application/json';
            $content = (string) json_encode($step->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } elseif (property_exists($step, 'multipart')) {
            if ($method !== 'POST') {
                // PHP parses a multipart body for a POST only: anything else would pass here only.
                throw new MalformedCase('this runner sends `multipart` on POST steps only');
            }
            $multipart = Multipart::of($step->multipart);
            $headers['Content-Type'] = Multipart::contentType();
            $content = $multipart->body;
        }
        $headers['Sec-Fetch-Site'] ??= 'same-origin';
        $cookies = $jar;
        if (($step->anonymous ?? null) === true) {
            $headers['Sec-Fetch-Site'] = 'cross-site';
            $cookies = $anonymousJar ?? new Jar;
        }
        $csrf = $step->csrf ?? null;
        if ($csrf === 'absent') {
            $headers['Sec-Fetch-Site'] = 'cross-site';
        } elseif ($csrf === 'wrong') {
            $headers['Sec-Fetch-Site'] = 'cross-site';
            $headers['X-XSRF-TOKEN'] = self::WRONG_CSRF_TOKEN;
            $headers['X-CSRF-TOKEN'] = self::WRONG_CSRF_TOKEN;
        } elseif ($csrf !== null) {
            throw new MalformedCase('unknown `csrf` value (D225)');
        }

        return self::handle($method, $origin.$url, $headers, self::cookies($cookies->header()), $content, $multipart);
    }

    /**
     * One request through the kernel, after dropping what a PHP process would not carry over
     * from the previous request: the auth guards' users, the session's attributes, queued
     * cookies.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $cookieValues
     */
    public static function handle(string $method, string $uri, array $headers, array $cookieValues, ?string $content, ?Multipart $multipart = null): Answer
    {
        $app = Container::getInstance();
        $auth = $app->make('auth');
        $auth->forgetGuards();
        $session = $app->make('session');
        $store = $session->driver();
        assert($store instanceof Store);
        $store->flush();
        $store->setId(null);
        $app->forgetScopedInstances();
        $app->make('translator')->setLocale(self::$locale ??= self::text(config('app.locale'), 'en'));
        $app->make('config')->set('auth.defaults.guard', self::$guard ??= self::text(config('auth.defaults.guard'), 'web'));
        Inertia::flushShared();
        $cookies = $app->make('cookie');
        $cookies->flushQueuedCookies();
        // PHP parses a multipart body only for a real request: hand over what it would read.
        $files = [];
        $temporary = [];
        $names = array_map(static fn (array $part): string => $part['name'], $multipart === null ? [] : $multipart->parts);
        if (count($names) !== count(array_unique($names))) {
            throw new MalformedCase('two multipart parts of one name: PHP keeps only the last');
        }
        foreach ($multipart === null ? [] : $multipart->parts as $part) {
            $path = tempnam(sys_get_temp_dir(), 'xk-case-');
            if ($path === false || file_put_contents($path, $part['bytes']) === false) {
                throw new RuntimeException('a multipart part could not be written to a temporary file');
            }
            $temporary[] = $path;
            $files[$part['name']] = new UploadedFile($path, $part['filename'], $part['mime'], UPLOAD_ERR_OK, true);
        }
        try {
            return self::through($uri, $method, $headers, $cookieValues, $content, $multipart, $files);
        } finally {
            foreach ($temporary as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $cookieValues
     * @param  array<string, UploadedFile>  $files
     */
    private static function through(string $uri, string $method, array $headers, array $cookieValues, ?string $content, ?Multipart $multipart, array $files): Answer
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
        }
        if ($content !== null) {
            $server['CONTENT_LENGTH'] = (string) strlen($content);
        }
        $base = SymfonyRequest::create($uri, $method, $multipart === null ? [] : $multipart->fields, $cookieValues, $files, $server, $content);
        // `create` adds browser-like defaults; a step sends exactly its own headers.
        foreach (['Accept', 'Accept-Language', 'Accept-Charset', 'User-Agent'] as $default) {
            if (! array_any(array_keys($headers), static fn (string $name): bool => strcasecmp($name, $default) === 0)) {
                $base->headers->remove($default);
                $base->server->remove('HTTP_'.strtoupper(str_replace('-', '_', $default)));
            }
        }
        $request = Request::createFromBase($base);
        $kernel = Container::getInstance()->make(Kernel::class);
        $response = $kernel->handle($request);
        $body = self::body($response);
        $kernel->terminate($request, $response);
        $lines = [];
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            foreach (is_array($values) ? $values : [] as $value) {
                $lines[] = [(string) $name, is_string($value) ? $value : ''];
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $lines[] = ['Set-Cookie', (string) $cookie];
        }

        return new Answer($response->getStatusCode(), $lines, $method === 'HEAD' ? '' : $body);
    }

    /**
     * The `Cookie` header as PHP reads it: `name=value` pairs, values percent-decoded.
     *
     * @return array<string, string>
     */
    private static function cookies(?string $header): array
    {
        $cookies = [];
        foreach ($header === null ? [] : explode(';', $header) as $pair) {
            if (! str_contains($pair, '=')) {
                continue;
            }
            [$name, $value] = explode('=', trim($pair), 2);
            $cookies[$name] ??= urldecode($value);
        }

        return $cookies;
    }

    private static function text(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function body(Response $response): string
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            ob_start();
            $response->sendContent();

            return (string) ob_get_clean();
        }

        return (string) $response->getContent();
    }
}
