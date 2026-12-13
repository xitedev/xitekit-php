<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Form\ConflictResponse;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormModel;
use Xite\Xitekit\Core\Form\SaveRequest;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Tests\Support\Spec;

function saveBody(string $json): mixed
{
    return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
}

it('reads a save body strictly', function (): void {
    $save = SaveRequest::fromJson(saveBody('{"values":{"name":"A"},"updatedAt":"2026-12-01T09:00:00Z","locked":{"token":"abcdefghijklmnop"}}'));
    expect($save->values)->toBe(['name' => 'A'])
        ->and($save->updatedAt)->toBe('2026-12-01T09:00:00Z')
        ->and($save->version)->toBeNull()
        ->and($save->locked)->toBe('abcdefghijklmnop')
        ->and(SaveRequest::fromJson(saveBody('{"values":{},"locked":{"token":"short"}}'))->locked)->toBe('');
    foreach (['[]', '{"values":[]}', '{"values":{},"other":1}', '{"values":{},"updatedAt":"yesterday"}', '{"values":{},"version":7}', '{"values":{},"updatedAt":null}', '{"values":{},"version":null}'] as $body) {
        expect(fn () => SaveRequest::fromJson(saveBody($body)))->toThrow(InvalidArgumentException::class);
    }
});

it('reads the spec shapes of a save body', function (string $dir, string $file): void {
    $body = saveBody(Spec::read("fixtures/form/defs/saveRequest/{$dir}/{$file}"));
    $dir === 'valid'
        ? expect(SaveRequest::fromJson($body))->toBeInstanceOf(SaveRequest::class)
        : expect(fn () => SaveRequest::fromJson($body))->toThrow(InvalidArgumentException::class);
})->with(function (): array {
    $cases = [];
    foreach (['valid', 'invalid'] as $dir) {
        foreach (Spec::files("fixtures/form/defs/saveRequest/{$dir}") as $file) {
            $cases["{$dir}/".basename($file)] = [$dir, basename($file)];
        }
    }

    return $cases;
});

it('reads any body leniently, with a malformed lock that never matches', function (): void {
    $odd = SaveRequest::read(saveBody('{"values":{"a":1},"updatedAt":5,"version":null}'));
    expect($odd->values)->toBe(['a' => 1])
        ->and($odd->updatedAt)->toBe("\0")
        ->and($odd->version)->toBe("\0")
        ->and($odd->conflicts(FormModel::of(1)->updatedAt('2026-12-01T09:00:00Z')))->toBeTrue()
        ->and(SaveRequest::read(null)->values)->toBe([])
        ->and(SaveRequest::read(saveBody('{"values":[1]}'))->values)->toBe([]);
});

it('compares the version, else the updatedAt, and conflicts on a missing lock', function (): void {
    $stored = FormModel::of(1)->updatedAt('2026-12-01T09:00:00Z');
    $versioned = FormModel::of(1)->updatedAt('2026-12-01T09:00:00Z')->version('v2');
    $save = SaveRequest::read(saveBody('{"values":{},"updatedAt":"2026-12-01T09:00:00Z"}'));
    expect($save->conflicts($stored))->toBeFalse()
        ->and($save->conflicts($versioned))->toBeTrue()
        ->and(SaveRequest::of([])->conflicts($stored))->toBeTrue()
        ->and(SaveRequest::of([])->conflicts(FormModel::of(1)))->toBeFalse();
});

it('writes only sent fields the save writes and runs the rules over the values as saved', function (): void {
    $form = Form::make('items.edit', '/_xk/form/items.edit')
        ->field(Field::text('name')->required())
        ->field(Field::text('status')->readonly())
        ->field(Field::phone('phone')->masked(Mask::phone(4)))
        ->field(Field::text('code')->can('items.code.see'))
        ->field(Field::text('note'))
        ->authorize([]);
    $stored = ['name' => 'Old', 'status' => 'draft', 'phone' => '+380501234567', 'code' => 'AC-1', 'note' => 'kept'];
    $save = SaveRequest::of(['name' => 'New', 'status' => 'published', 'phone' => '+12025550177', 'code' => 'X', 'team_id' => 20]);
    expect($save->valuesToWrite($form, $stored))->toBe(['name' => 'New'])
        ->and($save->valuesForRules($form, $stored))->toBe(['name' => 'New', 'status' => 'draft', 'phone' => '+380501234567', 'code' => 'AC-1', 'note' => 'kept']);
});

it('answers a conflict with the current lock, never values', function (): void {
    expect(ConflictResponse::make()->updatedAt('2026-12-04T12:00:00Z')->toArray())->toBe(['conflict' => true, 'updatedAt' => '2026-12-04T12:00:00Z'])
        ->and(ConflictResponse::make()->version('v3')->message('Changed.')->jsonSerialize())->toBe(['conflict' => true, 'message' => 'Changed.', 'version' => 'v3'])
        ->and(fn () => ConflictResponse::make()->updatedAt('now'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ConflictResponse::make()->message("\xff"))->toThrow(InvalidArgumentException::class);
});

it('leaves `modal` out of a modal form without options', function (): void {
    $form = Form::make('items.edit', '/_xk/form/items.edit')->modal()->field(Field::text('name'))->toArray();
    expect($form['mode'])->toBe('modal')->and($form)->not->toHaveKey('modal');
});
