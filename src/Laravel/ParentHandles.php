<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Core\ValidationError;

/**
 * Child forms (D73, D131, D166): the `parent` handle that binds a child form to the form that
 * opened it.
 *
 * A form whose `async_select` fields offer `create` / `edit` refs gets one handle per ref from
 * {@see issue()}. The renderer sends it back only in the `X-Xitekit-Parent` header on every
 * call to the child form's own endpoints, and the child's handlers read it with
 * {@see resolve()} (load, save) or {@see resolveCall()} (options, resolve, validate, generate,
 * upload).
 *
 * A handle is self-contained, so nothing is stored per handle: it is the binding (parent form
 * id, field, `create` or `edit`, child form id, parent record or one load of a parent that
 * creates, depth) sealed with AES-256-GCM under a key derived from the application key, the
 * signed-in actor and a per-login secret kept in the session. It carries no identifier in
 * clear, cannot be changed without failing, and stops resolving when the login session ends:
 * the provider replaces the per-login secret at every sign-in and sign-out.
 *
 * Order of checks in a child handler (D73 item 5): `400` without `X-Xitekit`, session and
 * CSRF, the throttle (count a refused handle toward it), the child form's ability (`403`),
 * then {@see resolve()} (the handle, then the parent through the closure you give it), then
 * the child record by `key` through the actor's scope (`404`), then validation and side
 * effects. A handle that does not resolve gets one answer whatever the cause:
 * {@see refuseLoad()} for every call but the save, {@see refuseSave()} for the save; never a
 * `409`, never a retry without the header.
 *
 * Use a server-side session driver (`database`, `redis`): with the `cookie` driver a replayed
 * older cookie brings a revoked per-login secret back. A handle holds at most 256 characters,
 * about 140 bytes for the parent form id, the field name, the child form id and a string
 * record key together; a binding that does not fit fails when the form is built.
 *
 * Behind a front end that folds repeated headers into one value (`a, b`) a repeated header is
 * refused by the handle alphabet; one that keeps a single value has it judged on its own.
 *
 * The handle is not a credential: it tells the child where it was opened from and narrows
 * what it may do, never widens it. Answers to calls that carry the header are exactly
 * `no-store` ({@see Http\Middleware\SecurityHeaders}). Never log the header.
 */
final class ParentHandles
{
    /** The deepest child level (D73 item 2): a form loaded at this depth offers no `create` / `edit` ref. */
    public const int MAX_DEPTH = 3;

    /** The message of a refused child save (D73 item 7). */
    public const string REFUSED_MESSAGE = 'This form is out of date. Close it and open it again from its parent.';

    private const string SESSION_KEY = 'xitekit.parent';

    /** Stands in for a missing per-login secret on resolve; nothing is ever sealed with it. */
    private const string NO_SECRET = '-';

    private const int VERSION = 1;

    private const string AAD = 'xitekit parent handle v1';

    private const string CIPHER = 'aes-256-gcm';

    private const int NONCE = 12;

    private const int TAG = 16;

    private function __construct() {}

    /**
     * `$form` with a `parent` handle on every `create` and `edit` ref of its fields, bound to
     * the signed-in actor, this login session, the form, the field, the ref, the child form and
     * the form's model key (or, for a form that creates, this one load). `$openedBy` is the
     * context `$form` itself was loaded with ({@see resolve()}), null for a root form: it sets
     * the depth, and a form at {@see MAX_DEPTH} loses its refs instead.
     *
     * Call it on every build of a form that offers child refs, after the actor's abilities
     * have trimmed the refs it may not use (a ref the actor may not open is absent, not
     * handled).
     *
     * @throws LogicException without a session, a signed-in actor or an application key, when a
     *                        binding does not fit a handle, or when `$openedBy` is null on a call that
     *                        carries `X-Xitekit-Parent`
     */
    #[\NoDiscard]
    public static function issue(Request $request, Form $form, ?ParentContext $openedBy = null): Form
    {
        if ($openedBy === null && $request->headers->has(Protocol::PARENT_HEADER)) {
            // A child built as a root would reset the depth: pass what `resolve()` found.
            throw new LogicException('this call carries X-Xitekit-Parent: pass the resolved context to ParentHandles::issue()');
        }
        if ($openedBy !== null && ($openedBy->depth < 1 || $openedBy->depth > self::MAX_DEPTH || $openedBy->childForm !== $form->id)) {
            throw new LogicException('ParentHandles::issue(): the context was not resolved for this child form');
        }
        $depth = $openedBy->depth ?? 0;
        $fields = array_filter($form->fields(), static fn ($field): bool => $field->formRefs() !== []);
        if ($fields === []) {
            return $form;
        }
        if ($depth >= self::MAX_DEPTH) {
            foreach ($fields as $field) {
                $form = $form->withFieldReplaced($field->without('create')->without('edit'));
            }

            return $form;
        }
        $key = self::sealingKey(self::actor($request), self::loginSecret($request, true) ?? throw new LogicException('a parent handle needs a per-login secret'));
        $load = random_bytes(16);
        $parentKey = $form->modelKey();
        foreach ($fields as $field) {
            $replaced = $field;
            foreach ($field->formRefs() as $which => $ref) {
                $context = new ParentContext(
                    $form->id,
                    $field->name,
                    $which === 'edit' ? ChildRef::Edit : ChildRef::Create,
                    $ref->form,
                    $parentKey === null ? null : Key::of($parentKey),
                    $depth + 1,
                );
                $handle = self::seal($key, self::encode($context, $load));
                if (! Validate::parentHandle($handle)) {
                    throw new LogicException('a parent handle is longer than 256 characters: shorten the form ids, the field name or the key');
                }
                $replaced = $replaced->with($which, (clone $ref)->parent($handle));
            }
            $form = $form->withFieldReplaced($replaced);
        }

        return $form;
    }

    /**
     * Reads the `X-Xitekit-Parent` header of a load (`GET {endpoint}`, `$hasKey` when it sent
     * `key`) or a save (`POST {endpoint}` creates, `PUT {endpoint}/{key}` has a key) of child
     * form `$childForm`, and checks it (D73 items 5 and 7): sealed for this actor in this login
     * session, naming `$childForm`, a `create` handle on a call without key, an `edit` handle on
     * a call with one, a depth within {@see MAX_DEPTH}, and a single header. Then `$reach`
     * re-checks the parent on every call: the actor's ability for the parent form and its
     * field, and for a parent record, that record through the actor's scope. A parent `$reach`
     * cannot see refuses the handle like every other failure: return false (a `404` or `403`
     * it throws, as {@see Records::reach()} does, refuses it too). A call without a signed-in
     * actor or a session refuses any handle.
     *
     * @param  Closure(ParentContext): bool  $reach
     *
     * @throws LogicException without a session, a signed-in actor or an application key
     */
    #[\NoDiscard]
    public static function resolve(Request $request, string $childForm, bool $hasKey, Closure $reach): ParentCheck
    {
        return self::check($request, $childForm, $hasKey, $reach);
    }

    /**
     * {@see resolve()} for the child form's other calls (D166 item 1): `GET
     * {endpoint}/options/{field}` and `POST {endpoint}/resolve`, `/validate`,
     * `/generate/{field}` and `/upload/{field}`. A live `create` or `edit` handle is accepted
     * alike; every other check is {@see resolve()}'s. A call that carries a child `key` needs an
     * `edit` handle ({@see ParentContext::allowsKey()}) and still reaches that record through
     * the child form's own scope (D223, D224). Answer a refused handle with {@see refuseLoad()}.
     *
     * @param  Closure(ParentContext): bool  $reach
     *
     * @throws LogicException without a session, a signed-in actor or an application key
     */
    #[\NoDiscard]
    public static function resolveCall(Request $request, string $childForm, Closure $reach): ParentCheck
    {
        return self::check($request, $childForm, null, $reach);
    }

    /**
     * The answer to a child call but the save whose handle does not resolve: the bare `404`,
     * the same for every reason (D73 item 7).
     */
    #[\NoDiscard]
    public static function refuseLoad(): NotFoundHttpException
    {
        return new NotFoundHttpException;
    }

    /**
     * The answer to a child save whose handle does not resolve: `422` with
     * {@see REFUSED_MESSAGE} under `$key` (the child form's id: the form alert of D27), never a
     * `409`.
     */
    #[\NoDiscard]
    public static function refuseSave(string $key): HttpResponseException
    {
        return new HttpResponseException(new JsonResponse(ValidationError::of($key, self::REFUSED_MESSAGE), 422));
    }

    /**
     * The answer of a child save that carried a resolved handle: D73 item 8 requires `model`
     * with `key` and `label`, so the parent field can take the record back.
     *
     * @throws LogicException when `$save` has no model with a label
     */
    #[\NoDiscard]
    public static function saved(SaveResponse $save): SaveResponse
    {
        $model = $save->toArray()['model'] ?? null;
        if (! is_array($model) || ! is_string($model['label'] ?? null)) {
            throw new LogicException('a child form save answers `model` with `key` and `label` (D73)');
        }

        return $save;
    }

    /**
     * Replaces the per-login secret, so every handle of the previous login session stops
     * resolving. The provider calls it at each sign-in and sign-out; call it too when an
     * impersonation starts or ends.
     */
    public static function endLogin(Session $session): void
    {
        $session->put(self::SESSION_KEY, self::encodeBase64(random_bytes(32)));
    }

    /** @param Closure(ParentContext): bool $reach */
    private static function check(Request $request, string $childForm, ?bool $hasKey, Closure $reach): ParentCheck
    {
        $sent = $request->headers->all(strtolower(Protocol::PARENT_HEADER));
        if ($sent === []) {
            return ParentCheck::absent();
        }
        $first = $sent[0] ?? null;
        $handle = is_string($first) ? $first : '';
        $actor = self::actorOf($request);
        if ($actor === null || ! $request->hasSession()) {
            // The same work as any other refusal.
            self::open(self::sealingKey(self::NO_SECRET, self::NO_SECRET), $handle);

            return ParentCheck::refused();
        }
        $key = self::sealingKey($actor, self::loginSecret($request, false) ?? self::NO_SECRET);
        $opened = self::open($key, $handle);
        $context = $opened === null ? null : self::decode($opened);
        if ($context === null
            || count($sent) !== 1
            || $context->childForm !== $childForm
            || $context->depth < 1 || $context->depth > self::MAX_DEPTH
            || ($hasKey !== null && ($context->ref === ChildRef::Edit) !== $hasKey)) {
            return ParentCheck::refused();
        }
        try {
            $reached = $reach($context) === true;
        } catch (NotFoundHttpException|AccessDeniedHttpException|ModelNotFoundException|AuthorizationException) {
            $reached = false;
        }

        return $reached ? ParentCheck::resolved($context) : ParentCheck::refused();
    }

    /** The signed-in actor as text, typed so `1` and `"1"` differ and two providers never match. */
    private static function actor(Request $request): string
    {
        return self::actorOf($request) ?? throw new LogicException('a parent handle needs a signed-in actor with an int or string auth identifier');
    }

    private static function actorOf(Request $request): ?string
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
     * so two concurrent first loads of such a session may leave one load's handles dead).
     */
    private static function loginSecret(Request $request, bool $create): ?string
    {
        if (! $request->hasSession()) {
            throw new LogicException('a parent handle needs a session');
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

    /** HMAC-SHA256 of the actor and the per-login secret under the application key. */
    private static function sealingKey(string $actor, string $secret): string
    {
        try {
            $appKey = Container::getInstance()->make(Encrypter::class)->getKey();
        } catch (MissingAppKeyException) {
            $appKey = '';
        }
        if ($appKey === '') {
            throw new LogicException('parent handles need APP_KEY');
        }
        $message = '';
        foreach ([self::AAD, $actor, $secret] as $part) {
            $message .= pack('N', strlen($part)).$part;
        }

        return hash_hmac('sha256', $message, $appKey, true);
    }

    private static function encode(ParentContext $context, string $load): string
    {
        $depth = $context->depth;
        if ($depth < 1 || $depth > self::MAX_DEPTH) {
            throw new LogicException('a parent handle has a depth of 1 to '.self::MAX_DEPTH);
        }
        $out = chr(self::VERSION).chr($depth).chr($context->ref->value)
            .self::text($context->parentForm).self::text($context->field).self::text($context->childForm);
        $key = $context->parentKey?->value;

        return $out.match (true) {
            $key === null => chr(0).$load,
            is_int($key) => chr(1).pack('J', $key),
            default => chr(2).self::text($key),
        };
    }

    private static function text(string $text): string
    {
        if (strlen($text) > 255) {
            throw new LogicException('a parent handle: an id, name or key is over 255 bytes');
        }

        return chr(strlen($text)).$text;
    }

    private static function decode(string $bytes): ?ParentContext
    {
        $at = 0;
        $take = static function (int $length) use ($bytes, &$at): ?string {
            if ($length < 0 || $at + $length > strlen($bytes)) {
                return null;
            }
            $part = substr($bytes, $at, $length);
            $at += $length;

            return $part;
        };
        $byte = static fn (): ?int => ($one = $take(1)) === null ? null : ord($one);
        $text = static function () use ($take, $byte): ?string {
            $length = $byte();

            return $length === null ? null : $take($length);
        };
        if ($byte() !== self::VERSION) {
            return null;
        }
        $depth = $byte();
        $ref = ChildRef::tryFrom($byte() ?? -1);
        $parentForm = $text();
        $field = $text();
        $childForm = $text();
        $parentKey = match ($byte()) {
            0 => $take(16) === null ? false : null,
            1 => ($packed = $take(8)) === null ? false : self::key(unpack('J', $packed)[1] ?? null),
            2 => ($string = $text()) === null ? false : self::key($string),
            default => false,
        };
        if ($depth === null || $ref === null || $parentForm === null || $field === null || $childForm === null
            || $parentKey === false || $at !== strlen($bytes)) {
            return null;
        }

        return new ParentContext($parentForm, $field, $ref, $childForm, $parentKey, $depth);
    }

    private static function key(mixed $value): Key|false
    {
        return (is_int($value) || is_string($value)) && Key::problem($value) === null ? Key::of($value) : false;
    }

    private static function seal(string $key, string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE);
        $tag = '';
        $sealed = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::AAD, self::TAG);
        if ($sealed === false) {
            throw new LogicException('sealing a parent handle failed');
        }

        return self::encodeBase64($nonce.$sealed.$tag);
    }

    /**
     * The plaintext of `$handle`, or null. A malformed handle still runs one AES-GCM
     * decryption, so a format failure does not answer measurably faster than a MAC failure.
     */
    private static function open(string $key, string $handle): ?string
    {
        $bytes = Validate::parentHandle($handle) ? self::decodeBase64($handle) : null;
        $wellFormed = $bytes !== null && strlen($bytes) > self::NONCE + self::TAG;
        $sealed = $wellFormed ? $bytes : str_repeat("\0", self::NONCE + self::TAG + 32);
        $opened = openssl_decrypt(
            substr($sealed, self::NONCE, -self::TAG),
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            substr($sealed, 0, self::NONCE),
            substr($sealed, -self::TAG),
            self::AAD,
        );

        return $wellFormed && is_string($opened) ? $opened : null;
    }

    private static function encodeBase64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Unpadded URL-safe base64 in its one canonical spelling, or null. */
    private static function decodeBase64(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1 || strlen($text) % 4 === 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return is_string($bytes) && self::encodeBase64($bytes) === $text ? $bytes : null;
    }
}
