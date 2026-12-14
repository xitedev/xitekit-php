<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media as LibraryMedia;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Access\Scopes;
use Xite\Xitekit\Core\Form\SentFile;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\PendingUpload;
use Xite\Xitekit\Laravel\Spatie\MediaField;
use Xite\Xitekit\Laravel\Uploads;
use Xite\Xitekit\Testing\Cases\Multipart;
use Xite\Xitekit\Tests\Support\MediaArticle;

beforeEach(function (): void {
    $this->app->register(MediaLibraryServiceProvider::class);
    Storage::fake('local');
    Storage::fake('public');
    config(['filesystems.default' => 'local', 'media-library.disk_name' => 'public', 'media-library.queue_conversions_by_default' => false]);
    Schema::create('articles', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
    });
    (require dirname(__DIR__, 3).'/vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub')->up();
    MediaArticle::query()->insert([['id' => 1, 'team_id' => 10], ['id' => 2, 'team_id' => 20]]);
    // The articles of team 10.
    $this->reach = static fn (int $id): ?Reached => Scopes::reach(new class implements Scope
    {
        public function reach(Key $key): mixed
        {
            return MediaArticle::query()->where('team_id', 10)->find($key->value);
        }

        public function reachMany(array $keys): iterable
        {
            return [];
        }
    }, Key::of($id));
    $this->pending = static function (string $key, string $name, string $bytes, ?string $mime = null): PendingUpload {
        $path = Uploads::DIRECTORY.'/'.bin2hex(random_bytes(8));
        Storage::disk('local')->put($path, $bytes);

        return new PendingUpload($key, bin2hex(random_bytes(6)), null, $path, $name, $mime, strlen($bytes), time() + 600);
    };
    $this->png = static fn (): string => Multipart::file('png');
    $this->stored = function (string $collection, array $names, int $owner = 1): array {
        $article = MediaArticle::query()->findOrFail($owner);
        $ids = [];
        foreach ($names as $name) {
            Storage::disk('local')->put("seed/{$name}", str_ends_with($name, '.png') ? ($this->png)() : "synthetic text\n");
            $ids[] = $article->addMediaFromDisk("seed/{$name}", 'local')->toMediaCollection($collection)->getKey();
        }

        return $ids;
    };
    $this->field = fn (string $collection = 'photos'): MediaField => MediaField::of(($this->reach)(1), $collection);
    $this->ids = static fn (array $media): array => array_map(static fn (LibraryMedia $item): int => (int) $item->getKey(), $media);
});

it('lists the collection in order as field items', function (): void {
    [$first, $second] = ($this->stored)('photos', ['one.png', 'two.png']);
    [$note] = ($this->stored)('notes', ['readme.txt']);
    $items = ($this->field)()->thumbnail('thumb')->existing();
    expect(array_map(static fn (Media $item): array => $item->toArray(), $items))->toBe([
        ['id' => $first, 'url' => "/storage/{$first}/one.png", 'thumbnail' => "/storage/{$first}/one.png", 'name' => 'one.png', 'mime' => 'image/png', 'size' => strlen(($this->png)())],
        ['id' => $second, 'url' => "/storage/{$second}/two.png", 'thumbnail' => "/storage/{$second}/two.png", 'name' => 'two.png', 'mime' => 'image/png', 'size' => strlen(($this->png)())],
    ])
        // No thumbnail asked, or not an image: no picture.
        ->and(($this->field)()->existing()[0]->thumbnail)->toBeNull()
        ->and(($this->field)('notes')->thumbnail('thumb')->existing()[0]->thumbnail)->toBeNull()
        ->and(($this->field)('notes')->existing()[0]->id)->toBe($note);
});

it('takes its owner only from a reached Eloquent media owner', function (): void {
    expect(($this->reach)(2))->toBeNull()
        ->and(fn () => MediaField::of(($this->reach)(1)->map(static fn (MediaArticle $article): int => $article->id), 'photos'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->field)()->temporaryUrls(0))->toThrow(InvalidArgumentException::class);
});

it('checks new uploads against the collection rules before consuming', function (): void {
    $refused = function (string $collection, array $files): array {
        try {
            ($this->field)($collection)->check($files);
        } catch (ValidationError $error) {
            return $error->errors();
        }

        return [];
    };
    $png = ($this->png)();
    expect($refused('photos', [($this->pending)('photos.0', 'a.png', $png)]))->toBe([])
        // The type the disk detects from the bytes, whatever the name says.
        ->and($refused('photos', [($this->pending)('photos.0', 'a.png', "plain text\n")]))->toBe(['photos.0' => [Uploads::TYPE_MESSAGE]])
        // A disallowed extension anywhere in the name.
        ->and($refused('photos', [($this->pending)('photos.0', 'shell.php.png', $png)]))->toBe(['photos.0' => [Uploads::TYPE_MESSAGE]])
        ->and($refused('notes', [($this->pending)('notes', 'draft.txt', "text\n")]))->toBe(['notes' => [Uploads::TYPE_MESSAGE]])
        ->and($refused('notes', [($this->pending)('notes', 'final.txt', "text\n")]))->toBe([]);
    config(['media-library.max_file_size' => 10]);
    expect($refused('notes', [($this->pending)('notes', 'final.txt', "more than ten bytes\n")]))->toBe(['notes' => [Uploads::SIZE_MESSAGE]]);
    config(['media-library.max_file_size' => 1024 * 1024]);
    [$one, $two, $three] = ($this->stored)('photos', ['one.png', 'two.png', 'three.png']);
    $kept = static fn (string $key, int $id): SentFile => SentFile::kept($key, Key::of($id));
    // A fourth file would make the library drop one the user kept.
    expect($refused('photos', [$kept('photos.0', $one), $kept('photos.1', $two), $kept('photos.2', $three), ($this->pending)('photos.3', 'four.png', $png)]))
        ->toBe(['photos.3' => [MediaField::COUNT_MESSAGE]])
        ->and($refused('photos', [$kept('photos.0', $one), $kept('photos.1', $two), ($this->pending)('photos.2', 'four.png', $png)]))->toBe([])
        // Kept files alone are never counted against the collection.
        ->and($refused('photos', [$kept('photos.0', $one), $kept('photos.1', $two), $kept('photos.2', $three)]))->toBe([]);
});

it('saves exactly the sent files in the sent order', function (): void {
    [$one, $two, $three] = ($this->stored)('photos', ['one.png', 'two.png', 'three.png']);
    [$other] = ($this->stored)('notes', ['keep.txt']);
    $new = ($this->pending)('photos.1', 'new.png', ($this->png)());
    $saved = ($this->field)()->save([SentFile::kept('photos.0', Key::of($three)), $new, SentFile::kept('photos.2', Key::of($one))]);
    $ids = ($this->ids)($saved);
    expect($ids)->toHaveCount(3)
        ->and($ids[0])->toBe($three)
        ->and($ids[2])->toBe($one)
        ->and($saved[1]->file_name)->toBe('new.png')
        ->and($saved[1]->mime_type)->toBe('image/png')
        ->and(LibraryMedia::query()->find($two))->toBeNull()
        ->and(LibraryMedia::query()->find($other))->not->toBeNull()
        // The temporary upload moved into the media disk.
        ->and(Storage::disk('local')->exists($new->path))->toBeFalse()
        ->and(($this->ids)(array_values(MediaArticle::query()->findOrFail(1)->getMedia('photos')->all())))->toBe($ids);
    // An empty value clears the collection.
    expect(($this->field)()->save([]))->toBe([])
        ->and(LibraryMedia::query()->where('collection_name', 'photos')->count())->toBe(0);
});

it('answers 422 under the item when the library still refuses an upload', function (): void {
    $refusal = function (string $collection, PendingUpload $upload): array {
        try {
            ($this->field)($collection)->save([$upload]);
        } catch (HttpResponseException $exception) {
            return [$exception->getResponse()->getStatusCode(), json_decode((string) $exception->getResponse()->getContent(), true)];
        }

        return [];
    };
    expect($refusal('photos', ($this->pending)('photos.0', 'a.png', "plain text\n")))->toBe([422, ['errors' => ['photos.0' => [Uploads::TYPE_MESSAGE]]]])
        ->and($refusal('photos', ($this->pending)('photos.0', 'run.phar.png', ($this->png)())))->toBe([422, ['errors' => ['photos.0' => [Uploads::TYPE_MESSAGE]]]]);
    config(['media-library.max_file_size' => 10]);
    expect($refusal('notes', ($this->pending)('notes', 'final.txt', "more than ten bytes\n")))->toBe([422, ['errors' => ['notes' => [Uploads::SIZE_MESSAGE]]]]);
});

it('refuses a kept id that is no integer', function (): void {
    expect(fn () => ($this->field)()->save([SentFile::kept('photos.0', Key::of('abc'))]))->toThrow(LogicException::class);
});

it('never touches media of another owner or another collection', function (): void {
    [$one, $two] = ($this->stored)('photos', ['one.png', 'two.png']);
    [$note] = ($this->stored)('notes', ['note.txt']);
    [$foreign] = ($this->stored)('photos', ['theirs.png'], 2);
    $before = DB::table('media')->whereIn('id', [$note, $foreign])->orderBy('id')->get(['id', 'model_id', 'collection_name', 'order_column'])->map(static fn (object $row): array => (array) $row)->all();
    expect(($this->ids)(($this->field)()->save([
        SentFile::kept('photos.0', Key::of($foreign)),
        SentFile::kept('photos.1', Key::of($two)),
        SentFile::kept('photos.2', Key::of($note)),
        SentFile::kept('photos.3', Key::of($one)),
    ])))->toBe([$two, $one])
        ->and(DB::table('media')->whereIn('id', [$note, $foreign])->orderBy('id')->get(['id', 'model_id', 'collection_name', 'order_column'])->map(static fn (object $row): array => (array) $row)->all())->toBe($before)
        ->and(array_map(static fn (Media $item): int|string => $item->id, ($this->field)()->existing()))->toBe([$two, $one]);
    // A value of foreign ids only clears this collection alone.
    expect(($this->field)()->save([SentFile::kept('photos.0', Key::of($foreign))]))->toBe([])
        ->and(LibraryMedia::query()->find($foreign))->not->toBeNull()
        ->and(LibraryMedia::query()->find($note))->not->toBeNull();
});

it('keeps the files of detached media when the save rolls back', function (): void {
    [$one, $two] = ($this->stored)('photos', ['one.png', 'two.png']);
    $path = LibraryMedia::query()->findOrFail($two)->getPathRelativeToRoot();
    expect(Storage::disk('public')->exists($path))->toBeTrue();
    try {
        DB::transaction(fn () => ($this->field)()->save([SentFile::kept('photos.0', Key::of($one)), ($this->pending)('photos.1', 'a.png', "plain text\n")]));
    } catch (HttpResponseException) {
    }
    expect(LibraryMedia::query()->find($two))->not->toBeNull()
        ->and(Storage::disk('public')->exists($path))->toBeTrue();
    DB::transaction(fn () => ($this->field)()->save([SentFile::kept('photos.0', Key::of($one))]));
    expect(LibraryMedia::query()->find($two))->toBeNull()
        ->and(Storage::disk('public')->exists($path))->toBeFalse();
});

it('holds a single-file collection to one file, check or not', function (): void {
    [$cover] = ($this->stored)('cover', ['cover.png']);
    $new = fn (string $key) => ($this->pending)($key, 'next.png', ($this->png)());
    expect(fn () => ($this->field)('cover')->check([SentFile::kept('cover.0', Key::of($cover)), $new('cover.1')]))->toThrow(ValidationError::class);
    try {
        ($this->field)('cover')->save([SentFile::kept('cover.0', Key::of($cover)), $new('cover.1')]);
        $answer = null;
    } catch (HttpResponseException $exception) {
        $answer = json_decode((string) $exception->getResponse()->getContent(), true);
    }
    expect($answer)->toBe(['errors' => ['cover.1' => [MediaField::COUNT_MESSAGE]]])
        ->and(LibraryMedia::query()->find($cover))->not->toBeNull();
    $saved = ($this->field)('cover')->save([$new('cover')]);
    expect($saved)->toHaveCount(1)
        ->and($saved[0]->file_name)->toBe('next.png')
        ->and($saved[0]->name)->toBe('next')
        ->and(LibraryMedia::query()->find($cover))->toBeNull();
});

it('takes the type the upload call detected, which the disk cannot tell for plain text', function (): void {
    $text = ($this->pending)('notes', 'list.csv', "a,b\n", 'text/plain');
    ($this->field)('notes')->check([$text]);
    $saved = ($this->field)('notes')->save([$text]);
    expect($saved[0]->mime_type)->toBe('text/plain')
        ->and(($this->field)('notes')->existing()[0]->mime)->toBe('text/plain')
        ->and(fn () => ($this->field)()->check([($this->pending)('photos.0', 'a.png', "a,b\n", 'text/plain')]))->toThrow(ValidationError::class);
});

it('refuses an upload pruned since it was sent like a token that no longer resolves', function (): void {
    $upload = ($this->pending)('photos.0', 'a.png', ($this->png)());
    Storage::disk('local')->delete($upload->path);
    try {
        ($this->field)()->check([$upload]);
        $errors = [];
    } catch (ValidationError $error) {
        $errors = $error->errors();
    }
    expect($errors)->toBe(['photos.0' => [Uploads::REFUSED_MESSAGE]]);
});

it('refuses unresolved items and URLs the href rule refuses', function (): void {
    expect(fn () => ($this->field)()->save([SentFile::upload('photos.0', 'raw-token')]))->toThrow(LogicException::class);
    [$one] = ($this->stored)('photos', ['one.png']);
    config(['filesystems.disks.public.url' => 'javascript:alert(1)//']);
    Storage::forgetDisk('public');
    expect(fn () => ($this->field)()->existing())->toThrow(RuntimeException::class);
});
