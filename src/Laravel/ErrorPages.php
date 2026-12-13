<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use Xite\Xitekit\Core\ErrorPage\ErrorProps;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Laravel\Http\Middleware\HandleXitekitRequests;

/**
 * The answers of HTTP errors (registered by {@see XitekitServiceProvider} as the exception
 * handler's final response callback):
 *
 * - **Page `GET`s** (an Inertia visit or a full page load, `GET` or `HEAD`, not a plain-JSON
 *   call): every error answer (400 to 599) becomes the Inertia page `XitekitError` (D127) with
 *   `status`, a generic plain-text `message` (or {@see messageUsing()}'s), `retryAfter` on
 *   `429`/`503` from `Retry-After`, and `reference` from {@see referenceUsing()} when it is an
 *   opaque support id. Never the error's own text, so no exception, query or trace text reaches
 *   the page, debug mode included.
 * - **JSON answers** (plain-JSON calls and any request answered with JSON): an error body keeps
 *   only `message` (and `errors` on a `422`); a `5xx` says `Server Error`. Laravel's debug
 *   output (exception class, file, line, trace) never leaves the server.
 * - Everything else (redirects, `X-Inertia-Location`, failed submits) is left alone.
 */
final class ErrorPages
{
    /** @var (Closure(int, Request): ?string)|null */
    private static ?Closure $message = null;

    /** @var (Closure(Request): ?string)|null */
    private static ?Closure $reference = null;

    private function __construct() {}

    /**
     * The message of a status (null: the generic one): server-localized plain text that says
     * nothing about the failure; generic on a `5xx`.
     *
     * @param  (Closure(int, Request): ?string)|null  $message
     */
    public static function messageUsing(?Closure $message): void
    {
        self::$message = $message;
    }

    /**
     * The support id of a request, such as a request id the server generated (never a client
     * header taken as is).
     *
     * @param  (Closure(Request): ?string)|null  $reference
     */
    public static function referenceUsing(?Closure $reference): void
    {
        self::$reference = $reference;
    }

    public static function respond(Response $response, Throwable $error, Request $request): Response
    {
        $status = $response->getStatusCode();
        if ($status < 400 || $status > 599 || $response->headers->has('X-Inertia-Location')) {
            return $response;
        }
        $client = Client::of($request);
        $pageGet = in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && $client !== Client::Json
            && ! ($client === Client::Document && $request->expectsJson());
        if (! $pageGet) {
            // Any other client gets a bare body: Laravel's debug page (trace, SQL) never leaves.
            return self::json($response, $status, $error);
        }
        try {
            return self::page($response, $request, $status);
        } catch (Throwable $failed) {
            report($failed);

            return self::withHeadersOf(new JsonResponse(['message' => ErrorProps::genericMessage($status)], $status), $response);
        }
    }

    /** Seconds of a `Retry-After` (seconds or an HTTP-date, rounded up), 1 to a day; null when unreadable. */
    public static function retryAfterSeconds(string $value, int $nowMillis): ?int
    {
        $value = trim($value);
        if (preg_match('/^\d+$/D', $value) === 1) {
            $seconds = strlen($value) > 9 ? ErrorProps::MAX_RETRY_AFTER : (int) $value;
        } else {
            $at = \DateTimeImmutable::createFromFormat(\DATE_RFC7231, $value, new \DateTimeZone('UTC'));
            if ($at === false) {
                return null;
            }
            $seconds = (int) ceil(max(0, $at->getTimestamp() * 1000 - $nowMillis) / 1000);
        }

        return max(1, min(ErrorProps::MAX_RETRY_AFTER, $seconds));
    }

    /**
     * Whether the message of `$error` is the app's own words: a validation or authentication
     * refusal, or an HTTP error the app raised itself (`abort()`, a policy denial). Laravel's
     * conversions (a model not found names its class and key) and the router's `404`/`405`
     * texts say what exists, so they give way to the generic message.
     */
    private static function ownMessage(Throwable $error, int $status): bool
    {
        if ($status === 404 || $status === 405) {
            return false;
        }

        return match (true) {
            $error instanceof ValidationException, $error instanceof AuthenticationException => true,
            $error instanceof HttpExceptionInterface => $error->getPrevious() === null || $error->getPrevious() instanceof AuthorizationException,
            default => false,
        };
    }

    private static function json(Response $response, int $status, Throwable $error): Response
    {
        $body = json_decode((string) $response->getContent(), true);
        $message = self::ownMessage($error, $status) && is_array($body) && is_string($body['message'] ?? null) && $body['message'] !== '' && Validate::plainText($body['message'])
            ? $body['message']
            : ErrorProps::genericMessage($status);
        $clean = ['message' => $status >= 500 ? ErrorProps::genericMessage($status) : $message];
        if ($status === 422 && is_array($body) && is_array($body['errors'] ?? null)) {
            $clean['errors'] = (object) $body['errors'];
        }
        if (is_array($body) && $body === $clean) {
            return $response;
        }

        return self::withHeadersOf(new JsonResponse($clean, $status), $response);
    }

    private static function page(Response $response, Request $request, int $status): Response
    {
        // Requests that never reached the Inertia middleware (an unknown URL, a global
        // middleware's refusal) still get the app's root view and a localHref page url.
        Inertia::setRootView(HandleXitekitRequests::rootViewName());
        Inertia::resolveUrlUsing(HandleXitekitRequests::pageUrl(...));
        $message = self::$message === null ? null : (self::$message)($status, $request);
        if ($message === null || $message === '' || ! Validate::plainText($message) || mb_strlen($message) > 500) {
            $message = ErrorProps::genericMessage($status);
        }
        $props = ErrorProps::make($status, $message);
        $retry = $response->headers->get('Retry-After');
        if (($status === 429 || $status === 503) && $retry !== null) {
            $seconds = self::retryAfterSeconds($retry, (int) Date::now()->getTimestampMs());
            if ($seconds !== null) {
                $props->retryAfter($seconds);
            }
        }
        $reference = self::$reference === null ? null : (self::$reference)($request);
        if ($reference !== null && ErrorProps::isReference($reference)) {
            $props->reference($reference);
        }
        $wire = $props->toArray();
        if (Pages::hasResolver()) {
            try {
                $wire['xk'] = Pages::sharedFor($request)->toArray();
            } catch (Throwable) {
                // An error page never fails on the shared props: it goes out without them.
            }
        }
        $shared = Inertia::getShared();
        Inertia::flushShared();
        try {
            $page = Inertia::render(ErrorProps::COMPONENT, $wire)
                ->with('errors', Inertia::always((object) []))
                ->toResponse($request);
        } finally {
            if (is_array($shared)) {
                Inertia::share($shared);
            }
        }
        $page->setStatusCode($status);

        return self::withHeadersOf($page, $response);
    }

    private static function withHeadersOf(Response $answer, Response $original): Response
    {
        foreach ($original->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $lower = strtolower((string) $name);
            if (in_array($lower, ['content-type', 'content-length', 'cache-control', 'date'], true) || $answer->headers->has((string) $name)) {
                continue;
            }
            $answer->headers->set((string) $name, array_values(array_filter(is_array($values) ? $values : [], is_string(...))));
        }
        foreach ($original->headers->getCookies() as $cookie) {
            $answer->headers->setCookie($cookie);
        }

        return $answer;
    }
}
