<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Form\SaveStatus;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\PageFormAnswers;

/**
 * Route middleware for the submit endpoint of a page-mode form (every `auth.*` and `profile.*`
 * preset, and any `mode: page` form), so submits answer as D20, D22 and D26 require. Name it
 * with {@see self::at()}, {@see self::saves()} or {@see self::command()}:
 * `Route::post('/login', ...)->middleware([FormValues::class, PageForm::at('/login')])`, outside
 * guards such as `guest` and `auth`.
 *
 * A redirect from the handler becomes `303 See Other` for an Inertia visit, and `200` with
 * `{"redirect": target}` (auth presets, commands) or `{"status", "redirect"}` (a save) for any
 * other client. The target must be same-origin and not the endpoint itself (unless it is the
 * form's page); any other redirect becomes `500 {"message": "Server Error"}`, so an off-site
 * target never reaches the client. A failed submit (validation or a rate limit) is rendered
 * by {@see PageFormAnswers}: `303` back to the page with the errors flashed for an Inertia
 * visit (never the input), `422`/`429` JSON for any other client.
 */
final class PageForm
{
    public const string ATTRIBUTE = 'xitekit.page_form';

    /** The error key of a throttled Inertia submit unless named (D27): `email`. */
    public const string THROTTLE_FIELD = 'email';

    /** The page form of an auth or profile preset at `$page`. */
    public static function at(string $page, string $throttleField = self::THROTTLE_FIELD): string
    {
        return self::spec($page, 'auth', $throttleField);
    }

    /** A page form without a preset: a JSON client gets `saveResponse` with `$status` (D22). */
    public static function saves(string $page, SaveStatus $status, string $throttleField = self::THROTTLE_FIELD): string
    {
        return self::spec($page, 'save-'.$status->value, $throttleField);
    }

    /** A row or global command whose handler only redirects; `$back` shows the table. */
    public static function command(string $back, string $throttleField = self::THROTTLE_FIELD): string
    {
        return self::spec($back, 'command', $throttleField);
    }

    public function handle(Request $request, Closure $next, string $page = '', string $answer = 'auth', string $throttleField = self::THROTTLE_FIELD): Response
    {
        self::checked($page, $answer, $throttleField);
        $page = rawurldecode($page);
        $request->attributes->set(self::ATTRIBUTE, ['page' => $page, 'throttle' => $throttleField]);
        $inertia = Client::of($request) === Client::Inertia;
        $endpoint = $request->getPathInfo();
        $response = $next($request);
        assert($response instanceof Response);
        // After the handler, which may have forced the scheme or root of generated URLs.
        $origins = array_unique([$request->getSchemeAndHttpHost(), rtrim(url()->to('/'), '/')]);
        $allowed = static fn (string $location): ?string => self::allowed(self::target($location, $origins), $endpoint, $page);
        // Inertia's own answers to a redirect it cannot follow by XHR: a fragment (409
        // X-Inertia-Redirect) or an external visit (409 X-Inertia-Location).
        if ($response->getStatusCode() === 409) {
            foreach (['X-Inertia-Redirect', 'X-Inertia-Location'] as $header) {
                if ($response->headers->has($header)) {
                    $target = $allowed((string) $response->headers->get($header));
                    if ($target === null) {
                        return self::refused();
                    }
                    $response->headers->set($header, $target);
                }
            }

            return $response;
        }
        // A `201` with a `Location` counts too: Inertia turns any of Symfony's redirects
        // (`isRedirect()`, `201` included) with a fragment into its own `409` after this runs.
        if ($response->getStatusCode() === 201 && $response->headers->has('Location')) {
            $target = $allowed((string) $response->headers->get('Location'));
            if ($target === null) {
                return self::refused();
            }
            $response->headers->set('Location', $target);

            return $response;
        }
        if (! in_array($response->getStatusCode(), [301, 302, 303, 307, 308], true)) {
            return $response;
        }
        $target = $allowed((string) $response->headers->get('Location'));
        if ($target === null) {
            return self::refused();
        }
        if ($inertia) {
            $response->setStatusCode(303);
            $response->headers->set('Location', $target);
            $response->headers->remove('Retry-After');

            return $response;
        }
        $body = str_starts_with($answer, 'save-')
            ? ['status' => substr($answer, 5), 'redirect' => $target]
            : ['redirect' => $target];
        $json = new JsonResponse($body, 200);
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (! in_array(strtolower($name), ['location', 'content-type', 'content-length', 'cache-control', 'date'], true)) {
                $kept = [];
                foreach (is_array($values) ? $values : [] as $value) {
                    if (is_string($value)) {
                        $kept[] = $value;
                    }
                }
                $json->headers->set((string) $name, $kept);
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $json->headers->setCookie($cookie);
        }

        return $json;
    }

    /**
     * The page and throttle key a failed submit of `$request` goes back with, when it passed a
     * page form.
     *
     * @return array{page: string, throttle: string}|null
     */
    public static function of(Request $request): ?array
    {
        $settings = $request->attributes->get(self::ATTRIBUTE);

        return is_array($settings) && is_string($settings['page'] ?? null) && is_string($settings['throttle'] ?? null)
            ? ['page' => $settings['page'], 'throttle' => $settings['throttle']]
            : null;
    }

    /**
     * A same-origin `localHref` from a `Location`: as given, or one of `$origins` (the request's
     * and the URL generator's root) followed by one (`/` when only the origin is given).
     *
     * @param  list<string>|array<int, string>  $origins
     */
    private static function target(string $location, array $origins): ?string
    {
        foreach ($origins as $origin) {
            if ($location === $origin) {
                $location = '/';
                break;
            }
            if (str_starts_with($location, $origin) && in_array(substr($location, strlen($origin), 1), ['/', '?', '#'], true)) {
                $location = substr($location, strlen($origin));
                $location = str_starts_with($location, '/') ? $location : '/'.$location;
                break;
            }
        }

        return Href::isLocal($location) ? $location : null;
    }

    /** `$target` unless it is the endpoint itself (other than the form's own page). */
    private static function allowed(?string $target, string $endpoint, string $page): ?string
    {
        if ($target === null) {
            return null;
        }
        $path = substr($target, 0, strcspn($target, '?#'));

        return $path === $endpoint && $target !== $page ? null : $target;
    }

    private static function refused(): JsonResponse
    {
        // The target is not logged: a redirect URL may carry a grant or token.
        report(new \RuntimeException('xitekit PageForm refused a redirect to another origin or to the submit endpoint itself'));

        return new JsonResponse(['message' => 'Server Error'], 500);
    }

    private static function spec(string $page, string $answer, string $throttleField): string
    {
        self::checked(rawurlencode($page), $answer, $throttleField);

        return self::class.':'.rawurlencode($page).','.$answer.','.$throttleField;
    }

    private static function checked(string $encodedPage, string $answer, string $throttleField): void
    {
        $page = rawurldecode($encodedPage);
        if (! Href::isLocal($page)) {
            throw new InvalidArgumentException("PageForm: `{$page}` is not a same-origin page (localHref, D25)");
        }
        if (! in_array($answer, ['auth', 'command', 'save-created', 'save-updated', 'save-submitted'], true)) {
            throw new InvalidArgumentException("PageForm: unknown answer `{$answer}`");
        }
        if (! Validate::path($throttleField)) {
            throw new InvalidArgumentException("PageForm: `{$throttleField}` is not a field path");
        }
    }
}
