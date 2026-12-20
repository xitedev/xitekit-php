<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Notifications\Toast;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Laravel\DevMcp\PageRun;

/**
 * Renders xitekit pages as the `Xitekit` Inertia component (D16) with exactly the props of
 * `page.schema.json`: `schema`, `data` (table pages), `xk` and `errors`.
 *
 * `xk` comes from the page ({@see Page::shared()}) or from the resolver set with
 * {@see shareUsing()}, laid out for the page (D18 auth layout, page chrome and head). `errors`
 * is the page's bag, else the session's default bag (one message per key, several joined with
 * a space), always sent (`{}` without errors, D33) and without the keys of inputs the actor is
 * not sent (§6a.6). Props an application shares with Inertia are not sent with a xitekit page:
 * the page schema allows no other prop. History is encrypted (XIT-154).
 */
final class Pages
{
    /** The request attribute that marks a request answered with a xitekit page. */
    public const string RENDERED = '_xk_page';

    /** The session key of toasts flashed for the next page ({@see self::flash()}). */
    public const string FLASH = 'xitekit.notify';

    /** @var (Closure(Request): SharedProps)|null */
    private static ?Closure $resolver = null;

    private function __construct() {}

    /**
     * How every page gets its shared props: usually from a service provider's `boot()`.
     *
     * @param  Closure(Request): SharedProps  $resolver
     */
    public static function shareUsing(Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** The shared props for `$request`; throws when no resolver is set. */
    public static function sharedFor(Request $request): SharedProps
    {
        if (self::$resolver === null) {
            throw new LogicException('xitekit: no shared props; call Pages::shareUsing() in a service provider');
        }

        return (self::$resolver)($request);
    }

    public static function hasResolver(): bool
    {
        return self::$resolver !== null;
    }

    /**
     * Show a toast on the next page this session renders (`xk.notify`, D59): the answer of an
     * Inertia or document submit that redirects. Never flash for a JSON client, which shows its
     * own message: the toast would wait in the session for an unrelated later page.
     */
    public static function flash(Request $request, ToastType $type, string $message): void
    {
        Check::plainText($message, 'toast message');
        $flashed = $request->session()->get(self::FLASH);
        $toasts = is_array($flashed) ? array_values(array_filter($flashed, is_array(...))) : [];
        $toasts[] = ['type' => $type->value, 'message' => $message];
        $request->session()->put(self::FLASH, $toasts);
    }

    /** @return list<Toast> the toasts flashed since the last page render, which takes them */
    private static function flashed(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }
        $flashed = $request->session()->pull(self::FLASH);
        $toasts = [];
        foreach (is_array($flashed) ? $flashed : [] as $toast) {
            $type = is_array($toast) && is_string($toast['type'] ?? null) ? ToastType::tryFrom($toast['type']) : null;
            if ($type !== null && is_string($toast['message'] ?? null)) {
                $toasts[] = Toast::make('xk-'.Str::lower(Str::random(16)), $type, $toast['message']);
            }
        }

        return $toasts;
    }

    /** @internal tests */
    public static function forgetResolver(): void
    {
        self::$resolver = null;
    }

    private static function isPartialReload(Request $request, string $component): bool
    {
        return $request->headers->get('X-Inertia-Partial-Component') === $component
            && ($request->headers->has('X-Inertia-Partial-Data') || $request->headers->has('X-Inertia-Partial-Except'));
    }

    /** The Inertia response of `$page` for the current request. */
    public static function render(Page $page, ?Request $request = null): Response
    {
        $request ??= request();
        $request->attributes->set(self::RENDERED, true);
        if (! $page->carriesShared()) {
            $shared = self::sharedFor($request);
            // A partial reload sends no `xk`: the toasts wait for the next whole render.
            if (! self::isPartialReload($request, $page->component())) {
                $shared->toast(...self::flashed($request));
            }
            $page = $page->shared($shared);
        }
        if (! $page->hasErrors()) {
            $page = $page->errors(self::sessionErrors($request));
        }
        PageRun::capture($page);
        // A partial reload carries only `data` and `errors` (D33, `partialProps`); Inertia then
        // narrows them to what the request names.
        if (self::isPartialReload($request, $page->component())) {
            $props = $page->partial($page->hasData() ? ['data', 'errors'] : ['errors']);
        } else {
            $props = $page->toProps();
        }
        $errors = $props['errors'] ?? (object) [];
        unset($props['errors']);

        // The app's shared Inertia props are not sent with a xitekit page; they are restored for
        // any later render in the same request.
        $shared = Inertia::getShared();
        Inertia::flushShared();
        Inertia::encryptHistory(true);
        try {
            return Inertia::render($page->component(), $props)->with('errors', Inertia::always($errors));
        } finally {
            if (is_array($shared)) {
                Inertia::share($shared);
            }
        }
    }

    /**
     * The session's default error bag, one message per key (several joined with a space, D23).
     * Named bags are not read: a xitekit page has one bag (D51).
     *
     * @return array<string, string>
     */
    public static function sessionErrors(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }
        $bags = $request->session()->get('errors');
        if (! $bags instanceof ViewErrorBag || ! $bags->hasBag('default')) {
            return [];
        }
        $bag = $bags->getBag('default');

        if (! $bag instanceof MessageBag) {
            return [];
        }

        // A key outside the error-key pattern (a client-chosen array key, say) is dropped, not
        // allowed to break the page.
        return array_filter(
            self::joined($bag->messages()),
            static fn (string $message, string $key): bool => Validate::errorKey($key) && mb_check_encoding($message, 'UTF-8'),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * One message per key: the non-empty messages of each key joined with a space (D23).
     *
     * @param  array<array-key, mixed>  $messages
     * @return array<string, string>
     */
    public static function joined(array $messages): array
    {
        $errors = [];
        foreach ($messages as $key => $list) {
            $texts = array_filter(is_array($list) ? $list : [$list], static fn (mixed $text): bool => is_string($text) && $text !== '');
            if ($texts !== []) {
                $errors[(string) $key] = implode(' ', $texts);
            }
        }

        return $errors;
    }

    /**
     * Where to send a user after an auth step: the page they asked for before being sent to sign
     * in, else `$fallback`. Use it instead of `redirect()->intended()`, which sends back the
     * absolute `url.intended` Laravel remembered, whose origin came from the `Host` header of that
     * earlier request. This pulls (reads and forgets) it, keeps it only when its origin is this
     * request's, and returns the rest when it is a same-origin `localHref` (D25).
     * Under a sub-directory install the path includes the base path, as Laravel remembered it.
     * Throws when `$fallback` is not a same-origin path: that is a programming error.
     */
    public static function intended(Request $request, string $fallback): string
    {
        Check::localHref($fallback);
        if (! $request->hasSession()) {
            return $fallback;
        }
        $url = $request->session()->pull('url.intended');
        $origin = $request->getSchemeAndHttpHost();
        if (! is_string($url) || ! str_starts_with($url, $origin)) {
            return $fallback;
        }
        $rest = substr($url, strlen($origin));

        return str_starts_with($rest, '/') && Href::isLocal($rest) ? $rest : $fallback;
    }
}
