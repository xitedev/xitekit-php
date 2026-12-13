<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Xite\Xitekit\Core\Notifications\NotificationSettings;
use Xite\Xitekit\Core\Notifications\NotificationsPage;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * The notifications inbox endpoints (§8.9, D75, D82, D104, D137, D156, D170):
 * `GET /_xk/notifications?page=`, the read calls and the actor's private channel.
 *
 * Build every page from the actor's own rows only (filter by owner in the query): a read of
 * another actor's id answers exactly like an unknown one ({@see Answers::refusal()} with
 * `404`, the same bytes and headers). Send `hasMore`, the `unreadCount` of every own row and
 * the badges on every page, the badges counted inside the actor's scope and limited with
 * {@see NotificationsPage::forMenu()}.
 */
final class Notifications
{
    /** The channel prefix of D137; the actor key follows it. */
    public const string CHANNEL_PREFIX = 'private-xk.notifications.';

    /** @var (Closure(Request): ?string)|null */
    private static ?Closure $keyResolver = null;

    private function __construct() {}

    /**
     * How {@see keyOf()} names the signed-in actor's channel key, for apps that compose keys
     * (`admin-7`) or whose identifiers are no channel keys; usually set in a service provider's
     * `boot()`. Return null for a request without an actor.
     *
     * @param  (Closure(Request): ?string)|null  $resolver  null restores the default
     */
    public static function resolveKeyUsing(?Closure $resolver): void
    {
        self::$keyResolver = $resolver;
    }

    /**
     * The page `GET /_xk/notifications?page=` asks for (D156): 1 without `page`.
     *
     * @throws HttpResponseException a bare `400` for a `page` that is no decimal from 1 without
     *                               leading zeros (`0`, `02`, `-1`, `two`, empty) or a repeated one
     */
    public static function page(Request $request): int
    {
        return NotificationsPage::pageOf(Tables::raw($request)) ?? throw new HttpResponseException(Answers::refusal(400));
    }

    /** The `200` answer of `GET /_xk/notifications`: `$page` as JSON with exactly `Cache-Control: no-store` (D75 item 4). */
    public static function answer(NotificationsPage $page): JsonResponse
    {
        $response = new JsonResponse($page->toArray());
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /** Whether `$key` may name a notifications channel: `[a-z0-9_-]{1,64}`, one channel segment. */
    public static function isChannelKey(string $key): bool
    {
        return preg_match('/^[a-z0-9_-]{1,64}$/D', $key) === 1;
    }

    /**
     * The wire channel of the actor with key `$key` (D137): `private-xk.notifications.{key}`.
     * Compose a key from guard and id with one fixed separator and no separator inside either
     * part (`admin-7`), so two actors never share a channel.
     *
     * @throws InvalidArgumentException when `$key` is no channel key
     */
    public static function channelOf(string $key): string
    {
        if (! self::isChannelKey($key)) {
            throw new InvalidArgumentException('notifications channel: the actor key is not `[a-z0-9_-]{1,64}`');
        }

        return self::CHANNEL_PREFIX.$key;
    }

    /**
     * `$settings` naming the actor's own channel (D170): share it only with that actor.
     *
     * @throws InvalidArgumentException when `$key` is no channel key
     */
    public static function settingsFor(NotificationSettings $settings, string $key): NotificationSettings
    {
        return (clone $settings)->channel(self::channelOf($key));
    }

    /**
     * Whether `$channel` (the raw `channel_name`) is exactly the channel of `$signedIn`, the
     * authenticated actor's key (null for a guest): any other actor, id form, suffix, case,
     * `presence-` or public form is refused (D82 item 4, D137).
     */
    public static function ownsChannel(string $channel, ?string $signedIn): bool
    {
        return $signedIn !== null && self::isChannelKey($signedIn) && hash_equals(self::CHANNEL_PREFIX.$signedIn, $channel);
    }

    /**
     * The signed-in actor's channel key: from {@see resolveKeyUsing()}, else the authenticated
     * user's int or string identifier; null when it is no channel key.
     */
    public static function keyOf(Request $request): ?string
    {
        if (self::$keyResolver !== null) {
            $key = (self::$keyResolver)($request);
        } else {
            $id = $request->user()?->getAuthIdentifier();
            $key = is_int($id) ? (string) $id : (is_string($id) ? $id : null);
        }

        return $key !== null && self::isChannelKey($key) ? $key : null;
    }
}
