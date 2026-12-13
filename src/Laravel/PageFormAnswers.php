<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;

/**
 * How failed submits and rate limits are answered (registered with the exception handler by
 * {@see XitekitServiceProvider}):
 *
 * - a failed submit behind {@see PageForm}: an Inertia visit gets `303 See Other` to the form's
 *   page with the errors flashed in the default bag, one message per key (D20, D23; several
 *   joined with a space), never the input; any other client gets `422` with
 *   `validation-error.schema.json`;
 * - a rate limit behind {@see PageForm}: an Inertia visit gets `303` back with the wait message
 *   under the form's throttle key (D26, D27), without `Retry-After`; any other client gets
 *   `429` with `Retry-After` and `{"message": "Too Many Attempts."}`;
 * - a rate limit on a plain-JSON call (`X-Xitekit: 1`, D50): `429` with `Retry-After` and the
 *   same body, whatever the `Accept`.
 *
 * Everything else keeps Laravel's rendering.
 */
final class PageFormAnswers
{
    public const string THROTTLE_BODY = 'Too Many Attempts.';

    /** @var (Closure(int): string)|null */
    private static ?Closure $throttleMessage = null;

    private function __construct() {}

    /**
     * The text of a throttled Inertia submit, from the seconds to wait. Never put the submitted
     * input in it.
     *
     * @param  Closure(int): string  $message
     */
    public static function throttleMessageUsing(Closure $message): void
    {
        self::$throttleMessage = $message;
    }

    public static function throttleMessage(int $seconds): string
    {
        if (self::$throttleMessage !== null) {
            return (self::$throttleMessage)($seconds);
        }

        return "Too many attempts. Please try again in {$seconds} ".($seconds === 1 ? 'second' : 'seconds').'.';
    }

    public static function invalid(ValidationException $exception, Request $request): ?Response
    {
        $form = PageForm::of($request);
        if ($form === null || $exception->response !== null) {
            return null;
        }
        if (Client::of($request) === Client::Inertia) {
            return self::back($request, $form['page'], Pages::joined($exception->errors()));
        }

        return new JsonResponse(['message' => $exception->getMessage(), 'errors' => (object) $exception->errors()], 422);
    }

    public static function throttled(TooManyRequestsHttpException $exception, Request $request): ?Response
    {
        $seconds = self::seconds($exception);
        $form = PageForm::of($request);
        if ($form !== null && Client::of($request) === Client::Inertia) {
            return self::back($request, $form['page'], [$form['throttle'] => self::throttleMessage($seconds)]);
        }
        if ($form === null && Client::of($request) !== Client::Json) {
            return null;
        }
        $response = new JsonResponse(['message' => self::THROTTLE_BODY], 429);
        foreach ($exception->getHeaders() as $name => $value) {
            if (str_starts_with(strtolower((string) $name), 'x-ratelimit-')) {
                $response->headers->set((string) $name, is_scalar($value) ? (string) $value : '');
            }
        }
        $response->headers->set('Retry-After', (string) $seconds);

        return $response;
    }

    /** Whole seconds to wait, at least 1. */
    private static function seconds(TooManyRequestsHttpException $exception): int
    {
        $headers = array_change_key_case($exception->getHeaders());
        $retry = $headers['retry-after'] ?? null;

        return is_numeric($retry) ? max(1, (int) ceil((float) $retry)) : 1;
    }

    /**
     * `303 See Other` to `$page` with `$errors` flashed in the default bag.
     *
     * @internal
     *
     * @param  array<string, string>  $errors
     */
    public static function back(Request $request, string $page, array $errors): RedirectResponse
    {
        $response = new RedirectResponse($page, 303);
        if ($request->hasSession()) {
            $bags = (new ViewErrorBag)->put('default', new MessageBag(array_map(static fn (string $message): array => [$message], $errors)));
            $request->session()->flash('errors', $bags);
        }

        return $response;
    }
}
