<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\SentFile;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Core\Form\UploadResponse;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * Uploads of `file` and `media_gallery` fields (D69, D128, D154): `POST {endpoint}/upload/{name}`
 * ({@see receive()}) stores the file as a temporary upload and answers a token; the save names it
 * in the field value, {@see sent()} reads and resolves the value, and {@see consume()} takes the
 * tokens, once, right before the save writes.
 *
 * A token is `{id}.{secret}`: 22 and 43 characters of `Str::random()` (`random_bytes()`), so
 * the secret holds about 256 bits. The cache keeps the upload under `xk_upload:{id}` with the
 * SHA-256 of the secret, compared in constant time, and its bindings: the signed-in actor (user
 * class and auth identifier), the login session, the form id and the field name. The login
 * session is a random id kept in the session and forgotten on every `Login`, `Logout` and
 * `CurrentDeviceLogout` event (the service provider listens), so a token never outlives the sign-in
 * it was issued under. The id half shows in cache keys; the secret never does. A token never goes
 * into a log, URL, `Location`, toast or message.
 *
 * Use a server-side session driver (`database`, `redis`): the pending list does not fit a
 * cookie, and a replayed cookie would bring an ended login session back. The pending cap
 * ({@see maxPending()}, {@see MAX_PENDING} by default) is read and written with the session,
 * without a lock, so parallel uploads can pass it by a few: it bounds abandoned uploads, it is not
 * a quota. Two first uploads of one session racing each other may mint two login ids; the token
 * of the losing one then never resolves (fail closed): upload again.
 *
 * **Single use.** {@see consume()} claims each upload with `Cache::add()` of a used marker (an
 * atomic insert on every store, a unique key on `database`) before it removes the upload; only the
 * save whose claim lands owns it, so two concurrent saves cannot both attach a token, and a claimed
 * upload never resolves again. When one token of a save is already gone, the uploads that
 * save took are put back and it is refused: a failed save consumes nothing. Pass the files of
 * every upload field of the save to one {@see consume()} call, inside the save's transaction, and
 * use a cache shared by every server process (`database`, `redis`; never `array`).
 *
 * **Files.** The upload is stored in {@see DIRECTORY} on the disk you name (the default disk
 * otherwise) under a random name, never one derived from the client's. Use a disk that is not
 * served publicly. After {@see consume()} the file is yours: move it to the media storage
 * ({@see PendingUpload::$path}). Abandoned uploads are reclaimed by {@see prune()}: schedule it.
 *
 * Order on an upload (D128): `400` without `X-Xitekit` (the global middleware), `404` for a
 * field that is not an upload field of the form built for the actor, `403` without the save
 * ability, for a readonly or disabled field or a guest, `422` for the file, then `201` with
 * `no-store` exactly. An actor who may not load the form at all is refused before, as its load is.
 *
 * Order on a save: session and CSRF (middleware), the record through the scope, the ability, the
 * lock, then {@see sent()} with the other values' validation (one `422` for all), then
 * {@see consume()} and the write.
 */
final class Uploads
{
    /** How long an upload resolves after it is received, in seconds. */
    public const int TTL = 12 * 60 * 60;

    /** The default and the most pending uploads per login session, form and field (D69 item 3). */
    public const int MAX_PENDING = 20;

    /** The directory of temporary uploads on the upload disk. */
    public const string DIRECTORY = 'xitekit-uploads';

    /**
     * The message of every token that does not resolve (D69 item 8, D128): unknown, malformed,
     * expired, used, or bound to another actor, login session, form or field; the `en` text of
     * the catalog key `form.validation.upload_invalid`.
     */
    public const string REFUSED_MESSAGE = 'The uploaded file is no longer available. Upload it again.';

    public const string PARTS_MESSAGE = 'Send exactly one file.';

    public const string TYPE_MESSAGE = 'This type of file is not accepted.';

    public const string SIZE_MESSAGE = 'The file is too large.';

    public const string PENDING_MESSAGE = 'Too many files are waiting. Save the form first.';

    /** @internal the session key of the login session's uploads */
    public const string SESSION_KEY = 'xitekit.uploads';

    private const string CACHE_PREFIX = 'xk_upload:';

    private const string USED_PREFIX = 'xk_upload_used:';

    private int $maxPending = self::MAX_PENDING;

    private ?string $disk = null;

    private bool $guests = false;

    private function __construct() {}

    /** Uploads of the signed-in actor of each request. */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Pending uploads kept per login session, form and field (D69 item 3, D154 item 2), clamped
     * to 1..{@see MAX_PENDING}. Only accepted uploads take a place; a save that attaches tokens
     * frees theirs, a refused save none.
     */
    public function maxPending(int $most): self
    {
        $this->maxPending = max(1, min($most, self::MAX_PENDING));

        return $this;
    }

    /** Keep temporary uploads on the configured disk `$disk`. */
    public function disk(string $disk): self
    {
        $this->disk = $disk;

        return $this;
    }

    /** Accept uploads of a guest (D69 item 2: refused unless the application opts in). */
    public function allowGuests(): self
    {
        $this->guests = true;

        return $this;
    }

    /**
     * `POST {endpoint}/upload/{name}`: check, store and answer one file. `$form` is the form
     * built for this actor (fields it may not see are absent), `$maySave` whether the actor holds
     * the form's save ability (the same gate as the save, never `true`).
     *
     * - `404` when `$name` is not an upload field of `$form`;
     * - `403` without `$maySave`, for a readonly or disabled field, or a guest: after the `404`,
     *   before the body is read or anything stored;
     * - `422` under `$name` when the body is not exactly one part `file` holding one file, the
     *   type detected from the content (for an `.ext` entry, the client name's end) matches no
     *   `accept` entry, the file is over `maxSize` (exactly `maxSize` passes), or the field already
     *   has {@see maxPending()} pending uploads in this login session and form;
     * - else `201` with the token, the cleaned base name, the detected type and the size, and
     *   `Cache-Control: no-store` exactly.
     *
     * @throws HttpResponseException for every refusal
     */
    public function receive(Request $request, Form $form, string $name, bool $maySave): JsonResponse
    {
        $field = $form->uploadField($name) ?? throw new HttpResponseException(Answers::refusal(404));
        $actor = self::actor($request);
        if (! $maySave || $field->flag('readonly') || $field->flag('disabled') || ($actor === null && ! $this->guests)) {
            throw new HttpResponseException(Answers::refusal(403));
        }
        $refuse = static fn (string $message): HttpResponseException => new HttpResponseException(
            new JsonResponse(ValidationError::of($name, $message)->message($message), 422),
        );
        $files = $request->allFiles();
        $file = $files['file'] ?? null;
        // Exactly one part, `file` (D69 item 1): no text part beside it. Two parts both named
        // `file` reach PHP as the last one only.
        if (count($files) !== 1 || $request->request->count() !== 0 || ! $file instanceof UploadedFile || ! $file->isValid()) {
            throw $refuse(self::PARTS_MESSAGE);
        }
        $detected = self::detected($file);
        if (! self::accepts($field, $file, $detected)) {
            throw $refuse(self::TYPE_MESSAGE);
        }
        $size = (int) $file->getSize();
        $most = $field->get('maxSize');
        if (is_int($most) && $size > $most) {
            throw $refuse(self::SIZE_MESSAGE);
        }

        $session = $request->session();
        $login = self::login($session, (string) $actor);
        $now = Date::now()->getTimestamp();
        $scope = self::scope($form->id, $name);
        // A place whose upload a save already took (its session write lost to this one's) is free.
        $login['pending'] = array_values(array_filter(
            $login['pending'],
            static fn (array $pending): bool => $pending['expires'] > $now
                && ($pending['scope'] !== $scope || Cache::has(self::CACHE_PREFIX.$pending['id'])),
        ));
        if (count(array_filter($login['pending'], static fn (array $pending): bool => $pending['scope'] === $scope)) >= $this->maxPending) {
            $session->put(self::SESSION_KEY, $login);
            throw $refuse(self::PENDING_MESSAGE);
        }

        $disk = $this->disk === null ? Storage::disk() : Storage::disk($this->disk);
        $path = $disk->putFileAs(self::DIRECTORY, $file, Str::random(40));
        if (! is_string($path)) {
            throw new \RuntimeException('the upload could not be stored');
        }
        $id = Str::random(22);
        $secret = Str::random(43);
        $expires = $now + self::TTL;
        $fileName = Upload::fileName((string) $file->getClientOriginalName());
        $cached = Cache::put(self::CACHE_PREFIX.$id, [
            'secret' => hash('sha256', $secret),
            'actor' => (string) $actor,
            'login' => $login['id'],
            'form' => $form->id,
            'field' => $name,
            'disk' => $this->disk,
            'path' => $path,
            'name' => $fileName,
            'mime' => $detected,
            'size' => $size,
            'expires' => $expires,
        ], self::TTL);
        if (! $cached) {
            $disk->delete($path);

            throw new \RuntimeException('the upload could not be kept in the cache');
        }
        $login['pending'][] = ['scope' => $scope, 'id' => $id, 'expires' => $expires];
        $session->put(self::SESSION_KEY, $login);

        $answer = UploadResponse::of("{$id}.{$secret}")->size($size);
        if ($fileName !== null) {
            $answer->name($fileName);
        }
        if ($detected !== null && Upload::isMime($detected)) {
            $answer->mime($detected);
        }
        // The token is a credential of this login session: no cache keeps it (D128 item 2).
        $response = new JsonResponse($answer, 201);
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /**
     * What a save sent for the upload field `$name` of `$form` (the form built for this actor and
     * record, with the field's stored media as `existing`), resolved without consuming anything
     * (D69 item 8). Null when the save leaves the media alone: no upload field sent to the actor,
     * absent from `$values`, readonly or disabled.
     *
     * The items keep the sent order: a {@see SentFile} kept id stays attached, a
     * {@see PendingUpload} is attached once {@see consume()}d, and every stored media of the field
     * not listed is detached. A token that does not resolve is refused under its item's key with
     * {@see REFUSED_MESSAGE}, every one looked up whatever the others give.
     *
     * @param  array<string, mixed>  $values
     * @return list<SentFile|PendingUpload>|null
     *
     * @throws ValidationError the shape errors of {@see Upload::sentFiles()} and the unresolved
     *                         tokens: merge it with the other values' errors
     */
    public function sent(Request $request, Form $form, string $name, #[\SensitiveParameter] array $values): ?array
    {
        $field = $form->uploadField($name);
        if ($field === null) {
            return null;
        }
        $items = Upload::sentFiles($field, $values);
        if ($items === null) {
            return null;
        }
        $actor = self::actor($request);
        $login = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $loginId = is_array($login) && ($login['actor'] ?? null) === (string) $actor && is_string($login['id'] ?? null) ? $login['id'] : null;
        $now = Date::now()->getTimestamp();
        $errors = new ValidationError;
        $resolved = [];
        foreach ($items as $item) {
            $token = $item->token();
            if ($token === null) {
                $resolved[] = $item;

                continue;
            }
            [$id, $secret] = Upload::isToken($token) && substr_count($token, '.') === 1 ? explode('.', $token, 2) : ['-', ''];
            $stored = $actor === null && ! $this->guests ? null : self::stored($id);
            $same = $stored !== null && hash_equals($stored['secret'], hash('sha256', $secret));
            $bound = $stored !== null && $loginId !== null
                && hash_equals($stored['login'], $loginId)
                && $stored['actor'] === (string) $actor
                && $stored['form'] === $form->id
                && $stored['field'] === $name
                && $stored['expires'] > $now;
            if ($stored !== null && $same && $bound) {
                $resolved[] = new PendingUpload($item->key, $id, $stored['disk'], $stored['path'], $stored['name'], $stored['mime'], $stored['size'], $stored['expires']);
            } else {
                $errors->error($item->key, self::REFUSED_MESSAGE);
            }
        }
        if (! $errors->isEmpty()) {
            throw $errors;
        }

        return $resolved;
    }

    /**
     * Take the uploads among `$files`, once (D69 item 5): right before the save writes, inside
     * its transaction, after every check that can still refuse it, with the files of every upload
     * field of the save in one call. If one is already gone (another save took it, or it expired),
     * the ones this call took are put back and the save is refused under that item's key.
     *
     * @param  iterable<SentFile|PendingUpload>  $files
     *
     * @throws HttpResponseException the `422` above
     */
    public function consume(Request $request, iterable $files): void
    {
        $uploads = [];
        foreach ($files as $file) {
            if ($file instanceof PendingUpload) {
                $uploads[] = $file;
            }
        }
        $taken = [];
        $errors = new ValidationError;
        $now = Date::now()->getTimestamp();
        try {
            foreach ($uploads as $upload) {
                $stored = self::stored($upload->id);
                // The claim is the atomic step: only the save whose `add` lands owns the upload.
                if ($stored !== null && $stored['expires'] > $now && Cache::add(self::USED_PREFIX.$upload->id, true, $stored['expires'] - $now)) {
                    Cache::forget(self::CACHE_PREFIX.$upload->id);
                    $taken[] = [$upload, $stored];
                } else {
                    $errors->error($upload->key, self::REFUSED_MESSAGE);
                }
            }
        } catch (Throwable $failure) {
            self::putBack($taken, $now);

            throw $failure;
        }
        if (! $errors->isEmpty()) {
            self::putBack($taken, $now);

            throw new HttpResponseException(new JsonResponse($errors, 422));
        }
        if ($request->hasSession()) {
            $login = $request->session()->get(self::SESSION_KEY);
            if (is_array($login) && is_array($login['pending'] ?? null)) {
                $ids = array_map(static fn (PendingUpload $upload): string => $upload->id, $uploads);
                $login['pending'] = array_values(array_filter($login['pending'], static fn (mixed $pending): bool => is_array($pending) && ! in_array($pending['id'] ?? null, $ids, true)));
                $request->session()->put(self::SESSION_KEY, $login);
            }
        }
    }

    /**
     * Delete the temporary uploads older than {@see TTL} from {@see DIRECTORY} of `$disk` (the
     * default disk with null) and answer how many went. Schedule it, hourly for example; an
     * upload consumed and not moved by its save goes too.
     */
    public static function prune(?string $disk = null): int
    {
        $storage = $disk === null ? Storage::disk() : Storage::disk($disk);
        $before = Date::now()->getTimestamp() - self::TTL;
        $deleted = 0;
        foreach ($storage->files(self::DIRECTORY) as $path) {
            try {
                if ($storage->lastModified($path) <= $before && $storage->delete($path)) {
                    $deleted++;
                }
            } catch (Throwable) {
                // Gone between the listing and now (a parallel prune, a save that moved it).
            }
        }

        return $deleted;
    }

    /**
     * Put back the uploads a refused or failed {@see consume()} took, and lift their claims.
     *
     * @param  list<array{PendingUpload, array<string, mixed>&array{expires: int}}>  $taken
     */
    private static function putBack(array $taken, int $now): void
    {
        foreach ($taken as [$upload, $stored]) {
            Cache::forget(self::USED_PREFIX.$upload->id);
            if ($stored['expires'] > $now) {
                Cache::put(self::CACHE_PREFIX.$upload->id, $stored, $stored['expires'] - $now);
            }
        }
    }

    /** End the login session's uploads: its tokens never resolve again (called on sign-in and out). */
    public static function endLogin(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * The upload under `$id` as stored, or null (unknown, expired, unreadable).
     *
     * @return array{secret: string, actor: string, login: string, form: string, field: string, disk: ?string, path: string, name: ?string, mime: ?string, size: int, expires: int}|null
     */
    private static function stored(string $id): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{22}$/D', $id) !== 1) {
            return null;
        }
        try {
            $stored = Cache::has(self::USED_PREFIX.$id) ? null : Cache::get(self::CACHE_PREFIX.$id);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($stored)) {
            return null;
        }
        foreach (['secret', 'actor', 'login', 'form', 'field', 'path'] as $text) {
            if (! is_string($stored[$text] ?? null)) {
                return null;
            }
        }
        if (! is_int($stored['size'] ?? null) || ! is_int($stored['expires'] ?? null)) {
            return null;
        }
        foreach (['disk', 'name', 'mime'] as $optional) {
            if (! is_string($stored[$optional] ?? null) && ($stored[$optional] ?? null) !== null) {
                return null;
            }
        }

        /** @var array{secret: string, actor: string, login: string, form: string, field: string, disk: ?string, path: string, name: ?string, mime: ?string, size: int, expires: int} $stored */
        return $stored;
    }

    /**
     * The login session's uploads for `$actor`: a new login id when there is none or it belongs
     * to another actor.
     *
     * @return array{actor: string, id: string, pending: list<array{scope: string, id: string, expires: int}>}
     */
    private static function login(Session $session, string $actor): array
    {
        $login = $session->get(self::SESSION_KEY);
        if (is_array($login) && ($login['actor'] ?? null) === $actor && is_string($login['id'] ?? null) && is_array($login['pending'] ?? null)) {
            $pending = [];
            foreach ($login['pending'] as $item) {
                if (is_array($item) && is_string($item['scope'] ?? null) && is_string($item['id'] ?? null) && is_int($item['expires'] ?? null)) {
                    $pending[] = ['scope' => $item['scope'], 'id' => $item['id'], 'expires' => $item['expires']];
                }
            }

            return ['actor' => $actor, 'id' => $login['id'], 'pending' => $pending];
        }

        return ['actor' => $actor, 'id' => Str::random(40), 'pending' => []];
    }

    private static function scope(string $form, string $field): string
    {
        return $form."\0".$field;
    }

    /** The type detected from the file's content, lowercase; null when none is. */
    private static function detected(UploadedFile $file): ?string
    {
        $mime = $file->getMimeType();

        return is_string($mime) && $mime !== '' ? strtolower($mime) : null;
    }

    /** Whether the file matches an `accept` entry of `$field` (none: every file). */
    private static function accepts(Field $field, UploadedFile $file, ?string $detected): bool
    {
        $accept = $field->get('accept');
        if (! is_array($accept) || $accept === []) {
            return true;
        }
        $name = strtolower((string) $file->getClientOriginalName());
        foreach ($accept as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            if (str_starts_with($entry, '.')) {
                if (str_ends_with($name, strtolower($entry))) {
                    return true;
                }

                continue;
            }
            if ($detected === null) {
                continue;
            }
            if (str_ends_with($entry, '/*') ? str_starts_with($detected, substr($entry, 0, -1)) : $detected === $entry) {
                return true;
            }
        }

        return false;
    }

    /** The signed-in actor as text (user class and typed identifier), as {@see Runs} keeps it. */
    private static function actor(Request $request): ?string
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $user::class.'#i:'.$id : (is_string($id) ? $user::class.'#s:'.$id : null);
    }
}
