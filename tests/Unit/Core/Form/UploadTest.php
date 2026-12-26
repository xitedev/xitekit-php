<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\SentFile;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Core\Form\UploadResponse;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Tests\Support\Spec;

const UP_TOKEN = 'tmp.example.upload-0001';
const UP_OTHER = 'tmp.example.upload-0002';

function upWire(mixed $value): mixed
{
    return CanonicalJson::decode(CanonicalJson::encode($value));
}

/** @return array<string, mixed> */
function upValues(string $json): array
{
    return get_object_vars(CanonicalJson::decode($json));
}

function upGallery(): Field
{
    return Field::mediaGallery('gallery', 'photos')->existing([
        Media::of(7, '/media/7'),
        Media::of('b-2', '/media/b-2'),
    ])->maxFiles(3);
}

describe('rules', function (): void {
    it('checks tokens as the spec does', function (string $file, bool $valid): void {
        expect(Upload::isToken(Spec::json($file)))->toBe($valid);
    })->with(function (): array {
        $cases = [];
        foreach (['valid' => true, 'invalid' => false] as $dir => $valid) {
            foreach (Spec::files("fixtures/upload/defs/token/{$dir}") as $file) {
                $cases[basename($file)] = ["fixtures/upload/defs/token/{$dir}/".basename($file), $valid];
            }
        }

        return $cases;
    });

    it('cleans client file names', function (string $client, ?string $name): void {
        expect(Upload::fileName($client))->toBe($name);
    })->with([
        ['photo.png', 'photo.png'],
        ['C:\\Users\\a\\photo.png', 'photo.png'],
        ['../../etc/passwd', 'passwd'],
        ['..hidden', 'hidden'],
        ["a\u{0000}b\nc.txt", 'abc.txt'],
        ['dir/', null],
        ['...', null],
        ["\xff.png", null],
    ]);

    it('checks names and types', function (): void {
        expect(Upload::isFileName('.env'))->toBeFalse()
            ->and(Upload::isFileName('a/b'))->toBeFalse()
            ->and(Upload::isFileName('фото.jpg'))->toBeTrue()
            ->and(Upload::isMime('image/svg+xml'))->toBeTrue()
            ->and(Upload::isMime('Image/png'))->toBeFalse()
            ->and(Upload::isMime('image'))->toBeFalse();
    });
});

describe('answers', function (): void {
    it('writes the spec shape and hides the token from dumps', function (): void {
        $answer = UploadResponse::of(UP_TOKEN)->name('photo.png')->mime('image/png')->size(20480);
        expect(upWire($answer))->toEqual(Spec::json('fixtures/upload/valid/image.json'))
            ->and(Spec::errors('upload', null, upWire(UploadResponse::of(UP_TOKEN))))->toBe([])
            ->and(print_r($answer, true))->not->toContain(UP_TOKEN)
            ->and(var_export(SentFile::upload('a', UP_TOKEN), true))->not->toContain(UP_TOKEN);
    });

    it('refuses what the spec refuses', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'short token' => [fn () => UploadResponse::of('short')],
        'slash token' => [fn () => UploadResponse::of('tmp/example/upload-0001')],
        'dotfile' => [fn () => UploadResponse::of(UP_TOKEN)->name('.htaccess')],
        'traversal' => [fn () => UploadResponse::of(UP_TOKEN)->name('../a')],
        'uppercase mime' => [fn () => UploadResponse::of(UP_TOKEN)->mime('Image/PNG')],
        'negative size' => [fn () => UploadResponse::of(UP_TOKEN)->size(-1)],
        'unsafe size' => [fn () => UploadResponse::of(UP_TOKEN)->size(2 ** 53)],
    ]);
});

describe('sent files', function (): void {
    it('reads kept ids as stored and new tokens', function (): void {
        $files = Upload::sentFiles(upGallery(), upValues('{"gallery": [{"id": "7"}, {"token": "'.UP_TOKEN.'"}, {"id": "b-2"}]}'));
        expect($files)->toHaveCount(3)
            ->and($files[0]->kept)->toEqual(Key::of(7))
            ->and($files[0]->key)->toBe('gallery.0')
            ->and($files[1]->isNew())->toBeTrue()
            ->and($files[1]->token())->toBe(UP_TOKEN)
            ->and($files[2]->kept)->toEqual(Key::of('b-2'));
    });

    it('leaves the field alone when the save does not write it', function (Field $field): void {
        expect(Upload::sentFiles($field, ['photo' => 'anything']))->toBeNull();
    })->with([
        'readonly' => [Field::file('photo')->readonly()],
        'disabled' => [Field::file('photo')->disabled()],
        'gated' => [Field::file('photo')->can('items.photo')],
        'hidden by displayIf' => [Field::file('photo')->visible(false)],
    ]);

    it('refuses a field that is no upload', function (): void {
        expect(fn () => Upload::sentFiles(Field::text('photo'), ['photo' => null]))->toThrow(InvalidArgumentException::class);
    });

    it('refuses bad values with one key per item', function (Field $field, string $json, array $errors): void {
        try {
            Upload::sentFiles($field, upValues($json));
            $this->fail('no error');
        } catch (ValidationError $error) {
            expect($error->errors())->toBe($errors);
        }
    })->with([
        'unknown id' => [upGallery(), '{"gallery": [{"id": 8}]}', ['gallery.0' => [Upload::FILE_ITEM_MESSAGE]]],
        'other field id' => [Field::file('photo'), '{"photo": {"id": 7}}', ['photo' => [Upload::FILE_ITEM_MESSAGE]]],
        'both members' => [upGallery(), '{"gallery": [{"id": 7, "token": "x"}]}', ['gallery.0' => [Upload::FILE_ITEM_MESSAGE]]],
        'bare string' => [upGallery(), '{"gallery": ["'.UP_TOKEN.'"]}', ['gallery.0' => [Upload::FILE_ITEM_MESSAGE]]],
        'object for a list' => [upGallery(), '{"gallery": {"id": 7}}', ['gallery' => [Upload::FILE_VALUE_MESSAGE]]],
        'list for one' => [Field::file('photo'), '{"photo": []}', ['photo' => [Upload::FILE_VALUE_MESSAGE]]],
        'too many' => [upGallery(), '{"gallery": [{"id": 7}, {"id": "b-2"}, {"token": "'.UP_TOKEN.'"}, {"token": "'.UP_OTHER.'"}]}', ['gallery' => [Upload::TOO_MANY_FILES_MESSAGE]]],
        'repeated id' => [upGallery(), '{"gallery": [{"id": 7}, {"id": "7"}]}', ['gallery' => [Upload::REPEATED_FILE_MESSAGE]]],
        'repeated token' => [upGallery(), '{"gallery": [{"token": "'.UP_TOKEN.'"}, {"token": "'.UP_TOKEN.'"}]}', ['gallery' => [Upload::REPEATED_FILE_MESSAGE]]],
        'required' => [Field::file('photo')->required(), '{"photo": null}', ['photo' => [Upload::FILE_REQUIRED_MESSAGE]]],
    ]);
});

describe('command parameters', function (): void {
    it('sends the parameter form of a bulk action', function (): void {
        $command = Command::bulk('publish', 'Publish')->icon('i-lucide-zap')->description('Publish selected items.')->confirm('Publish selected items?')
            ->size(6)->realtime()
            ->fields([Field::date('publish_at')->withTime(), Field::text('note')->can('items.note')])
            ->authorize(HeldPermissions::of([]));
        $wire = upWire($command->toWire());
        $fixture = Spec::json('fixtures/command/valid/bulk.json');
        expect($wire->fields)->toEqual($fixture->fields)
            ->and(Spec::errors('command', null, $wire))->toBe([]);
    });

    it('refuses parameter fields that break the contract', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'row command' => [fn () => Command::rowAction('a', 'A')->icon('i-lucide-zap')->fields([Field::text('x')])],
        'group' => [fn () => Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([Field::group('g', [Field::text('x')])])],
        'upload' => [fn () => Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([Field::file('f')])],
        'not a field' => [fn () => Command::bulk('a', 'A')->icon('i-lucide-zap')->fields(['x'])],
    ]);

    it('refuses a field depending on a password (D112)', function (): void {
        $command = Command::bulk('publish', 'Publish')->icon('i-lucide-zap')->fields([
            Field::password('current_password')->currentPassword(),
            Field::date('publish_at')->withTime()->dependsOn(['current_password']),
        ]);
        expect(fn () => $command->toWire())->toThrow(InvalidPayload::class, 'D112');
        expect(fn () => Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([Field::password('current_password')->autocomplete('off')])->toWire())->toThrow(InvalidPayload::class, 'D51');
    });

    it('fails closed on an unresolved gate and drops a gated field from references', function (): void {
        expect(fn () => Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([Field::text('x')->can('p')])->toWire())
            ->toThrow(UnresolvedPermission::class);
        $wire = Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([Field::text('secret_note')->can('p')->notSecret(), Field::text('y')->dependsOn(['secret_note'])])
            ->authorize(HeldPermissions::of([]))->toWire();
        expect(upWire($wire['fields']))->toEqual(CanonicalJson::decode('[{"name": "y", "type": "text"}]'));
    });

    it('never lets one copy resolve the gates of another (review)', function (): void {
        $field = Field::text('x')->can('p');
        $command = Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([$field]);
        (clone $command)->authorize(HeldPermissions::of(['p']));
        $field->authorize(['p']);
        expect(fn () => $command->toWire())->toThrow(UnresolvedPermission::class);
    });

    it('confirms an action by default only without a parameter form (D87)', function (): void {
        expect(Command::bulk('a', 'A')->icon('i-lucide-zap')->confirms())->toBeTrue()
            ->and(Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([Field::text('x')])->confirms())->toBeFalse()
            ->and(Command::bulk('a', 'A')->icon('i-lucide-zap')->fields([])->confirms())->toBeTrue();
    });
});
