<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;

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

    /** @internal tests */
    public static function forgetResolver(): void
    {
        self::$resolver = null;
    }

    /** The Inertia response of `$page` for the current request. */
    public static function render(Page $page, ?Request $request = null): Response
    {
        $request ??= request();
        if (! $page->carriesShared()) {
            $page = $page->shared(self::sharedFor($request));
        }
        if (! $page->hasErrors()) {
            $page = $page->errors(self::sessionErrors($request));
        }
        $props = $page->toProps();
        $errors = $props['errors'] ?? (object) [];
        unset($props['errors']);

        Inertia::flushShared();
        Inertia::encryptHistory(true);

        return Inertia::render($page->component(), $props)->with('errors', Inertia::always($errors));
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

        return $bag instanceof MessageBag ? self::joined($bag->messages()) : [];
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
}
