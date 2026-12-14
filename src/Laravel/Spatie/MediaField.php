<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileNameNotAllowed;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\MediaLibrary\MediaCollections\Exceptions\MimeTypeNotAllowed;
use Spatie\MediaLibrary\MediaCollections\File;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media as LibraryMedia;
use Spatie\MediaLibrary\Support\FileNamer\FileNamer;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Form\SentFile;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\PendingUpload;
use Xite\Xitekit\Laravel\SignedMedia;
use Xite\Xitekit\Laravel\Uploads;

/**
 * A `file` or `media_gallery` field backed by one collection of a `spatie/laravel-medialibrary`
 * owner, with D69 uploads ({@see Uploads}) attached on save. Install the library yourself: it is
 * suggested, not required.
 *
 * Show the collection with {@see existing()} (the field's `existing`, and the ids its value
 * starts from). On save:
 *
 * 1. {@see Uploads::sent()} reads the value and {@see check()} checks each new upload against
 *    the collection's rules as the library will: the type the upload's disk detects, the
 *    collection's `acceptsFile` and `acceptsMimeTypes`, the library's `max_file_size`, its
 *    disallowed and allowed extensions, and the number of files a `singleFile` /
 *    `onlyKeepLatest` collection keeps. Merge both errors into the save's one `422`.
 * 2. {@see Uploads::consume()} takes the uploads.
 * 3. In the owner's write transaction, {@see save()} detaches every media of the collection the
 *    value no longer lists, attaches the new files and stores the order the user gave.
 *
 * ```php
 * $article = Scopes::reach(new TeamArticles($team), $key) ?? abort(404);
 * $photos = MediaField::of($article, 'photos')->thumbnail('thumb');
 * $files = $uploads->sent($request, $form, 'photos', $values); // merge its ValidationError
 * if ($files !== null) {
 *     $photos->check($files);                                  // and this one
 *     DB::transaction(function () use ($uploads, $request, $files, $photos): void {
 *         $uploads->consume($request, $files);
 *         $photos->save($files);
 *     });
 * }
 * ```
 *
 * The owner is a {@see Reached} record: reached through the actor's scope, never a model the
 * request named and the handler looked up directly. Should the library still refuse a file after
 * {@see Uploads::consume()} (a custom file namer or sanitizer, a rule changed in between), the
 * save answers `422` under that item and the transaction rolls back; the tokens are spent, so the
 * user uploads again, and originals the library already wrote for earlier items stay on the
 * media disk until `media-library:clean`. Files of the media a save detaches are removed only
 * once its transaction commits, so a save that fails later keeps them. {@see save()} also refuses
 * a value over the collection's count without {@see check()}. Mirror the collection's rules in the field's `accept`
 * and `maxSize` so the upload call refuses most files first.
 */
final class MediaField
{
    /** The message of a value with more files than a `singleFile` / `onlyKeepLatest` collection keeps. */
    public const string COUNT_MESSAGE = 'Too many files.';

    /** Default lifetime of a temporary URL in seconds: it lands in page props and browser history. */
    public const int TEMPORARY_URL_TTL = 5 * 60;

    private ?string $thumbnail = null;

    private ?int $temporary = null;

    private function __construct(private readonly HasMedia&Model $owner, private readonly string $collection) {}

    /**
     * The `$collection` of `$owner`, a media owner reached through the actor's scope: derive it
     * from the reached record with {@see Reached::map()} when the scope reaches something else.
     * URLs are the library's public URLs; call {@see temporaryUrls()} for a private disk.
     *
     * @param  Reached<mixed>  $owner
     *
     * @throws InvalidArgumentException when the reached record is no Eloquent `HasMedia` model
     */
    public static function of(Reached $owner, string $collection): self
    {
        $model = $owner->record;
        if (! $model instanceof HasMedia || ! $model instanceof Model) {
            throw new InvalidArgumentException('MediaField: the reached record is an Eloquent model implementing HasMedia');
        }
        if (! $model->exists) {
            throw new InvalidArgumentException('MediaField: the owner is a stored model');
        }

        return new self($model, $collection);
    }

    /**
     * Show the `$conversion` as each item's thumbnail once the library generated it (conversions
     * run in jobs); until then an image shows itself and other files show no picture.
     */
    public function thumbnail(string $conversion): self
    {
        $field = clone $this;
        $field->thumbnail = $conversion;

        return $field;
    }

    /**
     * Temporary URLs of the disk that expire after `$seconds` (use {@see TEMPORARY_URL_TTL}), for
     * a collection on a private disk.
     *
     * These URLs bind no login session, so they do not meet D134 item 5 or D143 item 1 for media
     * an actor must be allowed to see: put {@see SignedMedia} URLs in the payload instead and
     * stream or redirect on the media route.
     */
    public function temporaryUrls(int $seconds): self
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('MediaField: a temporary URL lives at least one second');
        }
        $field = clone $this;
        $field->temporary = $seconds;

        return $field;
    }

    /**
     * The collection's media, in order, as field items: id, URL, thumbnail, file name, mime type
     * and size. Pass them to the field's `existing`, after the actor's view check. A stored file
     * name that is not plain text, or a type outside the spec's mime rule, is left out of its
     * item rather than sent.
     *
     * @return list<Media>
     *
     * @throws RuntimeException for a URL the spec's `href` check refuses (longer than 2048
     *                          characters, as a presigned URL with a session token can be, or an
     *                          unsafe scheme): an error rather than a broken link
     */
    public function existing(): array
    {
        $items = [];
        foreach ($this->media() as $media) {
            $url = $this->url($media, '');
            $mime = (string) $media->mime_type;
            $thumbnail = match (true) {
                $this->thumbnail === null => null,
                $media->hasGeneratedConversion($this->thumbnail) => $this->url($media, $this->thumbnail),
                str_starts_with($mime, 'image/') => $url,
                default => null,
            };
            $name = (string) $media->file_name;
            $items[] = Media::of(
                self::id($media),
                $url,
                $thumbnail,
                $name !== '' && Validate::plainText($name) ? $name : null,
                Upload::isMime($mime) ? $mime : null,
                max(0, (int) $media->size),
            );
        }

        return $items;
    }

    /**
     * Check each new upload of `$files` against the collection's rules, before
     * {@see Uploads::consume()}. Refusals go under the item's key with {@see Uploads::TYPE_MESSAGE},
     * {@see Uploads::SIZE_MESSAGE}, or {@see COUNT_MESSAGE} when the value lists more files than a
     * `singleFile` / `onlyKeepLatest` collection keeps (the library would drop the oldest ones the
     * user kept).
     *
     * @param  list<SentFile|PendingUpload>  $files  what {@see Uploads::sent()} answered
     *
     * @throws ValidationError the refused items: merge it with the other values' errors
     */
    public function check(array $files): void
    {
        $collection = $this->owner->getMediaCollection($this->collection);
        $maxSize = Config::integer('media-library.max_file_size');
        $errors = new ValidationError;
        $lastNew = null;
        foreach ($files as $upload) {
            if (! $upload instanceof PendingUpload) {
                continue;
            }
            $lastNew = $upload->key;
            $storage = Storage::disk($upload->disk ?? Config::string('filesystems.default'));
            if (! $storage->exists($upload->path)) {
                // Pruned since it was sent: as a token that no longer resolves.
                $errors->error($upload->key, Uploads::REFUSED_MESSAGE);

                continue;
            }
            $size = $storage->size($upload->path);
            if ($size > $maxSize) {
                $errors->error($upload->key, Uploads::SIZE_MESSAGE);

                continue;
            }
            $name = self::fileName($upload);
            $mime = self::mime($upload);
            $accepted = $name !== null && ($collection === null || (
                ($collection->acceptsFile)(new File($name, $size, $mime), $this->owner)
                && ($collection->acceptsMimeTypes === [] || in_array($mime, $collection->acceptsMimeTypes, true))
            ));
            if (! $accepted) {
                $errors->error($upload->key, Uploads::TYPE_MESSAGE);
            }
        }
        if ($lastNew !== null && $this->overLimit($files)) {
            $errors->error($lastNew, self::COUNT_MESSAGE);
        }
        if (! $errors->isEmpty()) {
            throw $errors;
        }
    }

    /**
     * Make the collection hold exactly `$files`, in their order: detach the media the value no
     * longer lists, attach each consumed upload (from its temporary file, under the client's file
     * name) and store the order when it changed. Run it in the owner's write transaction, after
     * {@see check()} and {@see Uploads::consume()}.
     *
     * @param  list<SentFile|PendingUpload>  $files
     * @return list<LibraryMedia> the collection after the save, in order
     *
     * @throws HttpResponseException a `422` under the item's key when the library still refuses
     *                               an upload (see the class docs)
     * @throws LogicException for a kept id that is not an integer, which {@see existing()} never
     *                        produces
     */
    public function save(array $files): array
    {
        $kept = [];
        $lastNew = null;
        foreach ($files as $index => $file) {
            if ($file instanceof SentFile) {
                $kept[$index] = self::keptId($file, $index);
            } else {
                $lastNew = $file;
            }
        }
        // The library would trim the oldest media, ones the user kept: refuse as check() does.
        if ($lastNew !== null && $this->overLimit($files)) {
            throw self::refused($lastNew, self::COUNT_MESSAGE);
        }
        $this->owner->load('media');
        // Detach first: a collection that keeps only its latest media trims the oldest when one
        // is attached, and those must be the ones the user dropped, not ones the user kept.
        $this->detach(array_values($kept));
        $ids = [];
        foreach ($files as $index => $file) {
            $ids[] = $file instanceof PendingUpload ? self::id($this->attach($file)) : $kept[$index];
        }
        $this->owner->load('media');
        $stored = array_map(self::id(...), $this->media());
        // Only ids of this collection are ordered (`setNewOrder` itself checks no owner), and a
        // kept media removed concurrently is gone: order what is left.
        $ids = array_values(array_filter($ids, static fn (int $id): bool => in_array($id, $stored, true)));
        if ($stored !== $ids && count($ids) > 1) {
            /** @var class-string<LibraryMedia> $class */
            $class = $this->owner->getMediaModel();
            $class::setNewOrder($ids, 1);
            $this->owner->load('media');
        }

        return $this->media();
    }

    /**
     * Delete the media of the collection not in `$kept`, and their files only once the
     * transaction commits: a save that rolls back keeps every file it kept (the library's own
     * delete removes them at once).
     *
     * @param  list<int>  $kept
     */
    private function detach(array $kept): void
    {
        foreach ($this->media() as $media) {
            if (in_array(self::id($media), $kept, true)) {
                continue;
            }
            $media->deleteQuietly();
            if (method_exists($media, 'isForceDeleting') && ! $media->isForceDeleting()) {
                continue;
            }
            $media->getConnection()->afterCommit(static function () use ($media): void {
                app(Filesystem::class)->removeAllFiles($media);
            });
        }
    }

    /** @param list<SentFile|PendingUpload> $files */
    private function overLimit(array $files): bool
    {
        $keep = $this->owner->getMediaCollection($this->collection)?->collectionSizeLimit;

        return is_int($keep) && $keep > 0 && count($files) > $keep;
    }

    /**
     * The type the upload call detected from the file's bytes; failing that, the type the disk
     * tells (the library's own reading, which cannot tell plain text in a temporary file without
     * an extension), else the empty type.
     */
    private static function mime(PendingUpload $upload): string
    {
        if ($upload->mime !== null && $upload->mime !== '') {
            return $upload->mime;
        }
        $mime = Storage::disk($upload->disk ?? Config::string('filesystems.default'))->mimeType($upload->path);

        return is_string($mime) ? $mime : '';
    }

    /** @return list<LibraryMedia> the collection, in its stored order */
    private function media(): array
    {
        $items = [];
        foreach ($this->owner->getMedia($this->collection) as $media) {
            if (! $media instanceof LibraryMedia) {
                throw new LogicException('MediaField: the library answered an item that is no media model');
            }
            $items[] = $media;
        }
        usort($items, static fn (LibraryMedia $a, LibraryMedia $b): int => (int) $a->order_column <=> (int) $b->order_column);

        return $items;
    }

    private function attach(PendingUpload $upload): LibraryMedia
    {
        $adder = $this->owner->addMediaFromDisk($upload->path, $upload->disk ?? Config::string('filesystems.default'));
        if ($upload->name !== null) {
            $adder->usingFileName($upload->name)->usingName(pathinfo($upload->name, PATHINFO_FILENAME));
        }
        $mime = self::mime($upload);
        if ($mime !== '') {
            // The library would read the type from the disk, which cannot tell every type of a
            // temporary file without an extension; its collection checks then see this one.
            $adder->withProperties(['mime_type' => $mime]);
        }
        try {
            return $adder->toMediaCollection($this->collection);
        } catch (FileIsTooBig) {
            throw self::refused($upload, Uploads::SIZE_MESSAGE);
        } catch (FileNameNotAllowed|FileUnacceptableForCollection|MimeTypeNotAllowed) {
            throw self::refused($upload, Uploads::TYPE_MESSAGE);
        }
    }

    private function url(LibraryMedia $media, string $conversion): string
    {
        $url = $this->temporary === null
            ? $media->getUrl($conversion)
            : $media->getTemporaryUrl(Date::now()->addSeconds($this->temporary), $conversion);
        if (! Href::isHref($url)) {
            throw new RuntimeException('MediaField: media '.self::id($media).' has a URL the href rule refuses');
        }

        return $url;
    }

    /**
     * The file name the library will store and check: cleaned by its default sanitizer, then
     * through the configured file namer; null when the sanitizer refuses it.
     */
    private static function fileName(PendingUpload $upload): ?string
    {
        try {
            $sanitized = app(FileAdder::class)->defaultSanitizer($upload->name ?? basename($upload->path));
        } catch (FileNameNotAllowed) {
            return null;
        }
        $namer = app(Config::string('media-library.file_namer'));
        $named = $namer instanceof FileNamer ? $namer->originalFileName($sanitized) : $sanitized;
        $extension = pathinfo($sanitized, PATHINFO_EXTENSION);

        return $extension !== '' ? "{$named}.{$extension}" : $named;
    }

    private static function id(LibraryMedia $media): int
    {
        $id = $media->getKey();
        if (is_int($id)) {
            return $id;
        }
        if (is_string($id) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $id) === 1) {
            return (int) $id;
        }

        throw new LogicException('MediaField: a media id is an integer');
    }

    private static function keptId(SentFile $file, int $index): int
    {
        if ($file->kept === null) {
            throw new LogicException("MediaField: item {$index} is an unresolved upload: pass what Uploads::sent() answered");
        }
        $id = $file->kept->value;
        if (is_int($id)) {
            return $id;
        }
        if (preg_match('/^(0|[1-9][0-9]{0,17})$/D', $id) === 1) {
            return (int) $id;
        }

        // Uploads::sent() only lets through ids of the field's existing, built from integers.
        throw new LogicException("MediaField: the kept media id at item {$index} is not an integer");
    }

    private static function refused(PendingUpload $upload, string $message): HttpResponseException
    {
        return new HttpResponseException(new JsonResponse(ValidationError::of($upload->key, $message), 422));
    }
}
