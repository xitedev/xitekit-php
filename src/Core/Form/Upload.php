<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use stdClass;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\ValidationError;

/**
 * Uploads (D69): the token and file-name rules, and the file items a save receives for a `file`
 * or `media_gallery` field.
 */
final class Upload
{
    public const int MAX_FILE_ITEMS = 1000;

    public const string FILE_ITEM_MESSAGE = "This file is not one of the field's files.";

    public const string TOO_MANY_FILES_MESSAGE = 'Too many files.';

    public const string REPEATED_FILE_MESSAGE = 'A file is listed twice.';

    public const string FILE_VALUE_MESSAGE = 'The files sent are not valid.';

    public const string FILE_REQUIRED_MESSAGE = 'Add a file.';

    private function __construct() {}

    /**
     * Why the value a form or resolve patch sends for upload `$field` breaks D69 items 6, 7 and
     * 9, if it does: `null` or one item for a single file; `null` or a list (never one bare
     * item) of at most `maxFiles` and 1000 items for a `multiple` file or a gallery; each item
     * exactly `{id}` of one of the field's `existing` media or `{token}` of the token shape (a
     * server may keep the uploads on the 303 of a failed submit, item 9); no item twice.
     *
     * @internal
     */
    public static function valueProblem(Field $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $list = $field->flag('multiple') || $field->type === FieldType::MediaGallery;
        if (is_array($value) !== $list) {
            return $list ? 'is one item, but the field takes a list' : 'is a list, but the field takes one file';
        }
        $items = $list ? $value : [$value];
        $most = $field->get('maxFiles');
        $most = is_int($most) ? min($most, self::MAX_FILE_ITEMS) : self::MAX_FILE_ITEMS;
        if (count($items) > $most) {
            return 'has more items than the field takes';
        }
        $existing = array_map(static fn (Media $media): string => (string) $media->id, $field->existingMedia());
        $seen = [];
        foreach ($items as $item) {
            $members = $item instanceof stdClass ? get_object_vars($item) : null;
            if ($members === null || count($members) !== 1) {
                return 'holds an item that is not exactly `{id}` or `{token}`';
            }
            if (array_key_exists('id', $members)) {
                $id = $members['id'];
                if (! (is_int($id) || is_string($id)) || ! in_array((string) $id, $existing, true)) {
                    return 'names an id outside `existing`';
                }
                $identity = "id:{$id}";
            } elseif (array_key_exists('token', $members)) {
                $token = $members['token'];
                if (! is_string($token) || ! self::isToken($token)) {
                    return 'holds a malformed upload token';
                }
                $identity = "token:{$token}";
            } else {
                return 'holds an item that is not exactly `{id}` or `{token}`';
            }
            if (isset($seen[$identity])) {
                return 'lists an item twice';
            }
            $seen[$identity] = true;
        }

        return null;
    }

    /** An upload token: 22 to 256 characters of `[A-Za-z0-9._~-]`. */
    public static function isToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{22,256}$/D', $token) === 1;
    }

    /** A base file name: 1 to 255 characters, no leading dot, no `/`, `\` or ASCII control. */
    public static function isFileName(string $name): bool
    {
        $length = Text::length($name);

        return Text::isUtf8($name)
            && $length >= 1 && $length <= 255
            && ! str_starts_with($name, '.')
            && preg_match('/[\/\\\\\x00-\x1F\x7F]/', $name) !== 1;
    }

    /**
     * The name to show for a client file name: its base name without ASCII controls and leading
     * dots, at most 255 characters; null when nothing usable is left.
     */
    public static function fileName(string $client): ?string
    {
        if (! Text::isUtf8($client)) {
            return null;
        }
        $slash = max((int) strrpos($client, '/'), (int) strrpos($client, '\\'));
        $base = str_contains($client, '/') || str_contains($client, '\\') ? substr($client, $slash + 1) : $client;
        $clean = mb_substr(ltrim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $base), '.'), 0, 255, 'UTF-8');

        return self::isFileName($clean) ? $clean : null;
    }

    /** A lowercase `type/subtype` of at most 255 characters. */
    public static function isMime(string $mime): bool
    {
        return strlen($mime) <= 255 && preg_match('/^[a-z]+\/[a-z0-9.+-]+$/D', $mime) === 1;
    }

    /**
     * The files a save receives for an upload field from the submitted `$values`: kept media
     * by the field's own `existing` ids (the stored key, never the sent form), new uploads by
     * token. Null when the save leaves the field alone (not sent, readonly, disabled or hidden).
     * Check each token against the token store bound to the session, form and field; an unusable
     * token answers one 422 under the item key, as an unknown id does.
     *
     * @param  array<string, mixed>  $values
     * @return list<SentFile>|null
     *
     * @throws ValidationError
     * @throws \InvalidArgumentException for a field that is no `file` or `media_gallery`
     */
    public static function sentFiles(Field $field, #[\SensitiveParameter] array $values): ?array
    {
        $name = $field->name;
        if (! $field->isUpload()) {
            throw new \InvalidArgumentException("field `{$name}` is no upload field");
        }
        if (! array_key_exists($name, $values)) {
            return null;
        }
        if ($field->flag('readonly') || $field->flag('disabled') || ! $field->isVisible() || $field->get('visible') === false) {
            return null;
        }
        $sent = $values[$name];
        $list = $field->type === FieldType::MediaGallery || $field->flag('multiple');
        if ($list && is_array($sent) && array_is_list($sent)) {
            $items = [];
            foreach ($sent as $index => $item) {
                $items[] = ["{$name}.{$index}", $item];
            }
        } elseif (! $list && $sent === null) {
            $items = [];
        } elseif (! $list && $sent instanceof stdClass) {
            $items = [[$name, $sent]];
        } else {
            throw ValidationError::of($name, self::FILE_VALUE_MESSAGE);
        }
        $most = $field->get('maxFiles');
        $most = is_int($most) ? min($most, self::MAX_FILE_ITEMS) : self::MAX_FILE_ITEMS;
        if (count($items) > $most) {
            throw ValidationError::of($name, self::TOO_MANY_FILES_MESSAGE);
        }
        $existing = [];
        foreach ($field->existingMedia() as $media) {
            $existing[(string) $media->id] = Key::of($media->id);
        }
        $errors = new ValidationError;
        $seen = [];
        $repeated = false;
        $files = [];
        foreach ($items as [$key, $item]) {
            $read = self::readItem($item);
            if ($read instanceof Key) {
                $read = $existing[self::keyText($read)] ?? null;
            }
            if ($read === null) {
                $errors->error($key, self::FILE_ITEM_MESSAGE);

                continue;
            }
            $identity = $read instanceof Key ? 'k:'.self::keyText($read) : 't:'.$read;
            $repeated = $repeated || isset($seen[$identity]);
            $seen[$identity] = true;
            $files[] = $read instanceof Key ? SentFile::kept($key, $read) : SentFile::upload($key, $read);
        }
        if ($repeated) {
            $errors->error($name, self::REPEATED_FILE_MESSAGE);
        }
        if (! $errors->isEmpty()) {
            throw $errors;
        }
        if ($field->flag('required') && $files === []) {
            throw ValidationError::of($name, self::FILE_REQUIRED_MESSAGE);
        }

        return $files;
    }

    /** A kept media id, a sent token text (not checked here), or null for anything else. */
    private static function readItem(mixed $item): Key|string|null
    {
        if (! $item instanceof stdClass) {
            return null;
        }
        $members = get_object_vars($item);
        if (count($members) !== 1) {
            return null;
        }
        if (array_key_exists('id', $members)) {
            $id = $members['id'];

            return (is_int($id) || is_string($id)) && Key::problem($id) === null ? Key::of($id) : null;
        }
        if (! array_key_exists('token', $members)) {
            return null;
        }

        return is_string($members['token']) ? $members['token'] : '';
    }

    private static function keyText(Key $key): string
    {
        return (string) $key->value;
    }
}
