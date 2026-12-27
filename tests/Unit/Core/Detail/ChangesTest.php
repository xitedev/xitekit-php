<?php

declare(strict_types=1);

use Xite\Xitekit\Core\ChangeLog\ChangeLog;
use Xite\Xitekit\Core\Detail\ChangeEvent;
use Xite\Xitekit\Core\Detail\ChangeItem;
use Xite\Xitekit\Core\Detail\ChangesBlock;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\FieldsBlock;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Tests\Support\Spec;

/** A page as the client reads it, checked against the schema. */
function chPage(Detail $detail): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($detail->toArray()));
    expect(Spec::errors('detail', null, $value))->toBe([]);

    return $value;
}

function chEntry(ChangesBlock ...$blocks): Detail
{
    return Detail::make('change-log.show', 'Item #3', '/_xk/change-log/7', 7)->block(...$blocks);
}

describe('changes block (D249)', function (): void {
    it('rebuilds the changes fixtures', function (): void {
        $updated = Detail::make('change-log.show', 'Item #3', '/_xk/change-log/7', 7)->block(
            FieldsBlock::make('entry')->title('Entry')->item(
                DetailItem::make('at', 'Time', Cell::of('2026-12-01T10:00:00Z')->format(TextFormat::Datetime)),
                DetailItem::make('event', 'Event', Cell::of('updated')->text('Updated')),
            ),
            ChangesBlock::make('changes', ChangeEvent::Updated)->title('Changes')->item(
                ChangeItem::shown('name', 'Name', 'Alpha', 'Alpha Widget'),
                ChangeItem::shown('note', 'Note', null, 'Fragile'),
                ChangeItem::masked('price', 'Price'),
            ),
        );
        $created = chEntry(ChangesBlock::make('changes', ChangeEvent::Created)->title('Changes')
            ->item(ChangeItem::shown('name', 'Name', 'ignored', 'Alpha')));
        $deleted = chEntry(ChangesBlock::make('changes', ChangeEvent::Deleted)->title('Changes'));

        expect(chPage($updated))->toEqual(Spec::json('fixtures/detail/valid/blocks-changes.json'))
            ->and(chPage($created))->toEqual(Spec::json('fixtures/detail/valid/blocks-changes-created.json'))
            ->and(chPage($deleted))->toEqual(Spec::json('fixtures/detail/valid/blocks-changes-deleted-empty.json'));
    });

    it('drops the old value of a created entry and the new value of a deleted one', function (): void {
        $item = ChangeItem::shown('name', 'Name', 'Old', 'New');

        expect($item->toWire(ChangeEvent::Created))->toBe(['name' => 'name', 'label' => 'Name', 'new' => 'New'])
            ->and($item->toWire(ChangeEvent::Deleted))->toBe(['name' => 'name', 'label' => 'Name', 'old' => 'Old'])
            ->and(ChangeItem::masked('price', 'Price')->toWire(ChangeEvent::Updated))->toBe(['name' => 'price', 'label' => 'Price', 'masked' => true]);
    });

    it('refuses duplicates, too many items, long values and shown secrets', function (): void {
        $block = ChangesBlock::make('changes', ChangeEvent::Updated)->item(ChangeItem::shown('name', 'Name', 'a', 'b'));
        $many = ChangesBlock::make('changes', ChangeEvent::Updated);
        foreach (range(1, ChangeLog::MAX_ITEMS) as $i) {
            $many->item(ChangeItem::masked("f{$i}", "F{$i}"));
        }

        expect(fn () => $block->item(ChangeItem::masked('name', 'Name')))->toThrow(InvalidArgumentException::class, 'twice')
            ->and(fn () => $many->item(ChangeItem::masked('extra', 'Extra')))->toThrow(InvalidArgumentException::class, 'at most 200')
            ->and(fn () => ChangeItem::shown('note', 'Note', null, str_repeat('a', 1001)))->toThrow(InvalidArgumentException::class, '1000')
            ->and(fn () => ChangesBlock::make('changes', ChangeEvent::Updated)->item(ChangeItem::shown('api_key', 'API key', null, 'x')))
            ->toThrow(InvalidArgumentException::class, 'secret');

        $kept = ChangesBlock::make('changes', ChangeEvent::Updated)->item(ChangeItem::masked('a', 'A'));
        expect(fn () => $kept->item(ChangeItem::masked('b', 'B'), ChangeItem::shown('token', 'Token', null, 'x')))->toThrow(InvalidArgumentException::class, 'secret');
        $kept->item(ChangeItem::masked('b', 'B'));
        ChangeItem::shown('note', 'Note', null, str_repeat('é', 1000));
        ChangesBlock::make('changes', ChangeEvent::Updated)->item(ChangeItem::masked('password', 'Password'));
    });

    it('lints a repeated changed field', function (): void {
        $fixture = Spec::json('fixtures/detail/invalid/changes-duplicate-field.json');

        expect(implode('; ', Lint::problems('detail', $fixture, [])))->toContain('listed twice (D249)');
    });
});

describe('change log rules (D249, D250)', function (): void {
    it('accepts own-event and log names of the spec pattern', function (): void {
        expect(ChangeLog::ownName('a'))->toBeTrue()
            ->and(ChangeLog::ownName('price_checked'))->toBeTrue()
            ->and(ChangeLog::ownName('a'.str_repeat('b', 63)))->toBeTrue()
            ->and(ChangeLog::ownName('a'.str_repeat('b', 64)))->toBeFalse();
        foreach (['', '_a', '1a', 'é', 'aé', 'A', 'a-b', 'a b', "published\n"] as $name) {
            expect(ChangeLog::ownName($name))->toBeFalse();
        }
    });

    it('follows the secret name vectors', function (object $vector): void {
        expect(ChangeLog::secret($vector->input->name))->toBe($vector->expected);
    })->with(function (): array {
        $case = Spec::json('fixtures/change-log-secret/names/case.json');
        expect(count($case->vectors))->toBeGreaterThan(20);
        $out = [];
        foreach ($case->vectors as $index => $vector) {
            $out[sprintf('%02d %s', $index, $vector->input->name)] = [$vector];
        }

        return $out;
    });

    it('writes display text', function (mixed $value, ?string $text): void {
        expect(ChangeLog::text($value))->toBe($text);
    })->with([
        'null' => [null, null],
        'string' => ['Alpha', 'Alpha'],
        'true' => [true, 'true'],
        'int' => [12, '12'],
        'float' => [1.5, '1.5'],
        'list' => [[1, 'a'], '[1,"a"]'],
        'object sorted' => [(object) ['b' => 1, 'a' => ['z' => null]], '{"a":{"z":null},"b":1}'],
        'cut' => [str_repeat('ж', 1001), str_repeat('ж', 999).'…'],
        'kept at the limit' => [str_repeat('ж', 1000), str_repeat('ж', 1000)],
    ]);

    it('drops secret members at any depth', function (): void {
        $value = ['name' => 'a', 'api_token' => 't', 'nested' => (object) ['password' => 'p', 'keep' => [1, 2]]];

        expect(ChangeLog::json(ChangeLog::withoutSecrets($value)))->toBe('{"name":"a","nested":{"keep":[1,2]}}')
            ->and(ChangeLog::withoutSecrets([1, 2]))->toBe([1, 2])
            ->and(ChangeLog::storedJson([(object) ['token' => 't', 'a' => 1], ['12' => 'x', 'pin' => '1']]))->toBe('[{"a":1},{"12":"x"}]');
    });

    it('drops secret members behind JsonSerializable', function (): void {
        $value = new ArrayObject(['a' => 1, 'password' => 'x']);
        $wrapped = new class($value) implements JsonSerializable
        {
            public function __construct(private ArrayObject $inner) {}

            public function jsonSerialize(): mixed
            {
                return ['inner' => $this->inner->getArrayCopy(), 'api_key' => 'k'];
            }
        };

        expect(ChangeLog::storedJson($wrapped))->toBe('{"inner":{"a":1}}');
    });

    it('refuses text that is not UTF-8', function (): void {
        expect(fn () => ChangeLog::text("\xC3\x28"))->toThrow(JsonException::class);
    });

    it('lower-cases beyond ASCII as the other backends do', function (): void {
        expect(ChangeLog::secret("\u{212A}EY_ID"))->toBeFalse()
            ->and(ChangeLog::secret("TO\u{212A}EN"))->toBeTrue();
    });

    it('cuts astral text by code points and sorts keys by UTF-16 units', function (): void {
        expect(ChangeLog::text(str_repeat("\u{1F600}", 1001)))->toBe(str_repeat("\u{1F600}", 999).'…')
            ->and(ChangeLog::json((object) ["\u{FF5E}" => 1, "\u{1F600}" => 2]))->toBe("{\"\u{1F600}\":2,\"\u{FF5E}\":1}")
            ->and(ChangeLog::text([]))->toBe('[]')
            ->and(ChangeLog::text(new stdClass))->toBe('{}');
    });
});
