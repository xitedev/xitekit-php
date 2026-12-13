<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Session\Session;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Http\Request;
use LogicException;

/**
 * Values sealed to the signed-in actor and the login session: parent handles (D73) and activity
 * cursors (D99). AES-256-GCM under a key derived from `APP_KEY`, a purpose, the actor and a
 * per-login secret the provider replaces at each sign-in and sign-out; what a value is bound to
 * besides goes in as associated data. Unpadded URL-safe base64 on the wire.
 *
 * @internal
 */
final class Sealing
{
    /** The secret a key is derived from without a per-login one: it never opens a real value. */
    public const string NO_SECRET = '-';

    private const string SESSION_KEY = 'xitekit.login_secret';

    private const string CIPHER = 'aes-256-gcm';

    private const int NONCE = 12;

    private const int TAG = 16;

    private function __construct() {}

    /** The signed-in actor as text, typed so `1` and `"1"` differ and two providers never match. */
    public static function actorOf(Request $request): ?string
    {
        $user = $request->user();
        $id = $user?->getAuthIdentifier();

        return match (true) {
            $user === null => null,
            is_int($id) => $user::class.'#i:'.$id,
            is_string($id) => $user::class.'#s:'.$id,
            default => null,
        };
    }

    /**
     * The per-login secret; with `$create`, a session without one gets one. The provider mints
     * it at sign-in; the lazy path is a fallback (sessions are written whole, last write wins,
     * so two concurrent first requests of such a session may leave one's values dead).
     *
     * @throws LogicException without a session
     */
    public static function loginSecret(Request $request, bool $create): ?string
    {
        if (! $request->hasSession()) {
            throw new LogicException('sealed values need a session');
        }
        $session = $request->session();
        $secret = $session->get(self::SESSION_KEY);
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }
        if (! $create) {
            return null;
        }
        self::endLogin($session);
        $secret = $session->get(self::SESSION_KEY);
        assert(is_string($secret));

        return $secret;
    }

    /** A new per-login secret: every value sealed under the old one stops opening. */
    public static function endLogin(Session $session): void
    {
        $session->put(self::SESSION_KEY, self::encode(random_bytes(32)));
    }

    /**
     * HMAC-SHA256 of the purpose, the actor and the per-login secret under the application key.
     *
     * @throws LogicException without `APP_KEY`
     */
    public static function key(string $purpose, string $actor, string $secret): string
    {
        try {
            $appKey = Container::getInstance()->make(Encrypter::class)->getKey();
        } catch (MissingAppKeyException) {
            $appKey = '';
        }
        if ($appKey === '') {
            throw new LogicException('sealed values need APP_KEY');
        }

        return hash_hmac('sha256', self::framed([$purpose, $actor, $secret]), $appKey, true);
    }

    /**
     * The parts, each led by its length, so no two lists frame alike.
     *
     * @param  list<string>  $parts
     */
    public static function framed(array $parts): string
    {
        $out = '';
        foreach ($parts as $part) {
            $out .= pack('N', strlen($part)).$part;
        }

        return $out;
    }

    public static function seal(string $key, string $aad, string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE);
        $tag = '';
        $sealed = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, self::TAG);
        if ($sealed === false) {
            throw new LogicException('sealing failed');
        }

        return self::encode($nonce.$sealed.$tag);
    }

    /**
     * The plaintext of `$text`, or null. A malformed value (`$wellFormed` false, or bad base64)
     * still runs one AES-GCM decryption, so a format failure does not answer measurably faster
     * than a MAC failure.
     */
    public static function open(string $key, string $aad, string $text, bool $wellFormed): ?string
    {
        $bytes = $wellFormed ? self::decode($text) : null;
        $wellFormed = $bytes !== null && strlen($bytes) > self::NONCE + self::TAG;
        $sealed = $wellFormed ? $bytes : str_repeat("\0", self::NONCE + self::TAG + 32);
        $opened = openssl_decrypt(
            substr($sealed, self::NONCE, -self::TAG),
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            substr($sealed, 0, self::NONCE),
            substr($sealed, -self::TAG),
            $aad,
        );

        return $wellFormed && is_string($opened) ? $opened : null;
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Unpadded URL-safe base64 in its one canonical spelling, or null. */
    private static function decode(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1 || strlen($text) % 4 === 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return is_string($bytes) && self::encode($bytes) === $text ? $bytes : null;
    }
}
