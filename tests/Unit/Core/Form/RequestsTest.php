<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\GenerateRequest;
use Xite\Xitekit\Core\Form\GenerateResponse;
use Xite\Xitekit\Core\Form\InputType;
use Xite\Xitekit\Core\Form\LoadRequest;
use Xite\Xitekit\Core\Form\OptionsRequest;
use Xite\Xitekit\Core\Form\OptionsResponse;
use Xite\Xitekit\Core\Form\ResolveDependent;
use Xite\Xitekit\Core\Form\ResolveRequest;
use Xite\Xitekit\Core\Form\ResolveResponse;
use Xite\Xitekit\Core\Form\Translations;
use Xite\Xitekit\Core\Form\ValidateRefusal;
use Xite\Xitekit\Core\Form\ValidateRequest;
use Xite\Xitekit\Core\Form\ValidateResponse;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Tests\Support\Spec;

function rqProductForm(): Form
{
    return Form::make('product', '/products')
        ->field(Field::text('sku'))
        ->field(Field::text('price')->readonly())
        ->field(Field::text('cost')->visibleIf(false))
        ->field(Field::text('phone')->masked(Mask::partial(4)))
        ->field(Field::password('secret')->confirmation());
}

/** @return array<string, mixed> */
function rqObject(string $json): array
{
    $decoded = CanonicalJson::decode($json);

    return get_object_vars($decoded);
}

function rqWire(mixed $value): mixed
{
    return CanonicalJson::decode(CanonicalJson::encode($value));
}

describe('request bodies', function (): void {
    it('reads the spec shapes of validate, resolve and generate', function (string $def, string $file, bool $valid): void {
        $body = Spec::read("fixtures/form/defs/{$def}/".($valid ? 'valid' : 'invalid')."/{$file}");
        $read = match ($def) {
            'validateRequest' => ValidateRequest::read($body),
            'resolveRequest' => ResolveRequest::read($body),
            'generateRequest' => GenerateRequest::read($body),
        };
        if ($valid) {
            expect($read)->not->toBeInstanceOf(ValidateRefusal::class);
        } else {
            expect($read)->toBe(str_starts_with($file, 'key-') ? ValidateRefusal::UnknownRecord : ValidateRefusal::Malformed);
        }
    })->with(function (): array {
        $cases = [];
        foreach (['validateRequest', 'resolveRequest', 'generateRequest'] as $def) {
            foreach (['valid' => true, 'invalid' => false] as $dir => $valid) {
                foreach (Spec::files("fixtures/form/defs/{$def}/{$dir}") as $file) {
                    $cases["{$def}/{$dir}/".basename($file)] = [$def, basename($file), $valid];
                }
            }
        }

        return $cases;
    });

    it('refuses malformed bodies and bad keys', function (string $body, ?ValidateRefusal $refusal): void {
        $read = ValidateRequest::read($body);
        $refusal === null ? expect($read)->toBeInstanceOf(ValidateRequest::class) : expect($read)->toBe($refusal);
    })->with([
        'no key' => ['{"values": {}, "field": "sku"}', null],
        'string key' => ['{"values": {}, "field": "sku", "key": "a-1"}', null],
        'object key' => ['{"values": {}, "field": "sku", "key": {"id": 1}}', ValidateRefusal::UnknownRecord],
        'null key' => ['{"values": {}, "field": "sku", "key": null}', ValidateRefusal::UnknownRecord],
        'empty key' => ['{"values": {}, "field": "sku", "key": ""}', ValidateRefusal::UnknownRecord],
        'unsafe key' => ['{"values": {}, "field": "sku", "key": 9007199254740992}', ValidateRefusal::UnknownRecord],
        'float key' => ['{"values": {}, "field": "sku", "key": 1.5}', ValidateRefusal::UnknownRecord],
        'extra member' => ['{"values": {}, "field": "sku", "extra": 1}', ValidateRefusal::Malformed],
        'values a list' => ['{"values": [], "field": "sku"}', ValidateRefusal::Malformed],
        'no field' => ['{"values": {}}', ValidateRefusal::Malformed],
        'bad field' => ['{"values": {}, "field": "a-b"}', ValidateRefusal::Malformed],
        'malformed before key' => ['{"field": "sku", "key": ".."}', ValidateRefusal::Malformed],
        'not json' => ['not json', ValidateRefusal::Malformed],
        'a list' => ['[]', ValidateRefusal::Malformed],
        'bad utf-8' => ["{\"values\": {}, \"field\": \"sku\", \"x\": \"\xff\"}", ValidateRefusal::Malformed],
    ]);

    it('drops a key unread on create forms', function (): void {
        $read = ValidateRequest::readIgnoringKey('{"values": {}, "field": "sku", "key": ".."}');
        expect($read)->toBeInstanceOf(ValidateRequest::class)
            ->and($read instanceof ValidateRequest ? $read->key : 'x')->toBeNull();
        $resolve = ResolveRequest::readIgnoringKey('{"values": {}, "changed": "sku", "key": {}}');
        expect($resolve)->toBeInstanceOf(ResolveRequest::class);
        expect(ResolveRequest::read('{"values": {}, "changed": "sku", "key": 7}'))
            ->toBeInstanceOf(ResolveRequest::class)
            ->and(ResolveRequest::read('{"values": {}, "changed": "sku", "key": 7}')->key)->toEqual(Key::of(7));
    });
});

describe('validate', function (): void {
    it('validates only what the save writes', function (): void {
        $form = rqProductForm();
        $request = static fn (string $field): ValidateRequest => ValidateRequest::of([], $field);
        expect($request('sku')->target($form))->not->toBeNull()
            ->and($request('secret')->target($form))->not->toBeNull();
        foreach (['price', 'cost', 'phone', 'unknown'] as $skipped) {
            expect($request($skipped)->target($form))->toBeNull();
        }
        $gated = Form::make('product', '/products')
            ->field(Field::text('a')->disabled())
            ->field(Field::text('b')->can('products.price'));
        expect($request('a')->target($gated))->toBeNull()
            ->and($request('b')->target($gated))->toBeNull();
    });

    it('lets rules see stored values for fields the save ignores', function (): void {
        $sent = rqObject('{"sku": "A-2", "price": "1", "cost": "0", "phone": "+380", "secret": "x", "secret_confirmation": "x", "sku_confirmation": "y", "other": 1}');
        $stored = ['sku' => 'A-1', 'price' => '9', 'phone' => '+1555'];
        expect(ValidateRequest::of($sent, 'sku')->valuesForRules(rqProductForm(), $stored))
            ->toBe(['sku' => 'A-2', 'price' => '9', 'phone' => '+1555', 'secret' => 'x', 'secret_confirmation' => 'x'])
            ->and(ValidateRequest::of([], 'sku')->valuesForRules(rqProductForm(), $stored)['sku'])->toBe('A-1');
    });

    it('merges translations per locale', function (): void {
        $form = Form::make('post', '/posts')->field(Field::text('title')->translatable(['en', 'uk']));
        $sent = rqObject('{"title": {"en": "New", "de": "Neu"}}');
        $stored = ['title' => ['en' => 'Old', 'uk' => 'Старе', 'fr' => 'Vieux']];
        expect(rqWire(ValidateRequest::of($sent, 'title')->valuesForRules($form, $stored)))
            ->toEqual(CanonicalJson::decode('{"title": {"en": "New", "uk": "Старе", "fr": "Vieux"}}'));
    });

    it('keeps the stored children a group does not write', function (): void {
        $form = Form::make('customer', '/customers')->authorize([])
            ->field(Field::group('address', [Field::text('street'), Field::text('note')->can('addr.note')]));
        $sent = rqObject('{"address": {"street": "New", "note": "forged"}}');
        $stored = ['address' => (object) ['street' => 'Old', 'note' => 'kept']];
        expect(rqWire(ValidateRequest::of($sent, 'address')->valuesForRules($form, $stored)))
            ->toEqual(CanonicalJson::decode('{"address": {"street": "New", "note": "kept"}}'));
    });

    it('answers only the errors of the target and its written children', function (): void {
        $error = (new ValidationError)
            ->error('sku', 'Taken.')
            ->error('price', 'Too low.')
            ->error('skus', 'Other.')
            ->error('lines.0.sku', 'Required.')
            ->error('lines.0.cost', 'Hidden.')
            ->error('lines.1.cost', 'Hidden.');
        expect(ValidateResponse::forField('sku', $error)->toArray()['errors'])->toEqual((object) ['sku' => ['Taken.']]);
        $form = Form::make('order', '/orders')->authorize([])
            ->field(Field::repeater('lines', [Field::text('sku'), Field::number('cost')->can('lines.cost')]));
        $lines = $form->fieldNamed('lines');
        expect(ValidateResponse::forTarget($lines, $error)->toArray()['errors'])->toEqual((object) ['lines.0.sku' => ['Required.']])
            ->and(ValidateResponse::valid()->toArray()['errors'])->toEqual(new stdClass);
        foreach ([ValidateResponse::valid(), ValidateResponse::forField('sku', $error)] as $response) {
            expect(Spec::errors('form', 'validateResponse', rqWire($response)))->toBe([]);
        }
    });
});

describe('resolve', function (): void {
    function rqShippingForm(): Form
    {
        return Form::make('order', '/orders')
            ->field(Field::select('kind', [SelectOption::of('pickup', 'Pickup'), SelectOption::of('courier', 'Courier')]))
            ->field(Field::text('address')->dependsOn(['kind']))
            ->field(Field::text('discount_note')->dependsOn(['kind']))
            ->field(Field::text('cost')->dependsOn(['kind', 'margin']))
            ->field(Field::text('margin')->masked(Mask::partial(2)))
            ->field(Field::text('internal')->dependsOn(['kind'])->can('orders.internal'))
            ->field(Field::text('locked')->readonly());
    }

    it('answers dependents of the changed input', function (): void {
        $answer = ResolveRequest::of(['kind' => 'courier'], 'kind')->answer(rqShippingForm(), [
            ResolveDependent::of('address')->patch('Main st'),
            ResolveDependent::of('discount_note')->displayIf('kind', false)->patch('x'),
            ResolveDependent::of('address')->patch('twice'),
            ResolveDependent::of('cost')->patch('1'),
            ResolveDependent::of('internal')->patch('secret'),
            ResolveDependent::of('kind')->patch('pickup'),
            ResolveDependent::of('unknown')->patch('x'),
        ]);
        expect(rqWire($answer))->toEqual(CanonicalJson::decode('{"fields": [
            {"name": "address", "type": "text", "dependsOn": ["kind"]},
            {"name": "discount_note", "type": "text", "dependsOn": ["kind"], "visible": false}
        ], "values": {"address": "Main st", "discount_note": null}}'));
        expect(Spec::errors('form', 'resolveResponse', rqWire($answer)))->toBe([]);
    });

    it('answers nothing for an input the actor may not change', function (string $changed): void {
        $answer = ResolveRequest::of([], $changed)->answer(rqShippingForm(), [ResolveDependent::of('address')->patch('x')]);
        expect(rqWire($answer))->toEqual(CanonicalJson::decode('{"fields": [], "values": {}}'));
    })->with(['locked', 'margin', 'internal', 'unknown']);

    it('reads stored values for inputs the actor only sees', function (): void {
        $sent = rqObject('{"kind": "courier", "locked": "forged", "margin": "9", "address": "A"}');
        expect(ResolveRequest::of($sent, 'kind')->valuesForRules(rqShippingForm(), ['locked' => 'stored', 'margin' => '1']))
            ->toBe(['kind' => 'courier', 'address' => 'A', 'locked' => 'stored']);
    });

    it('sends a non-geographic phone patch the field refuses as null', function (): void {
        $form = Form::make('contact', '/contacts')
            ->field(Field::select('kind', [SelectOption::of('a', 'A')]))
            ->field(Field::phone('phone')->dependsOn(['kind']));
        $answer = ResolveRequest::of(['kind' => 'a'], 'kind')->answer($form, [ResolveDependent::of('phone')->patch(Phone::nonGeographic('+80012345678'))]);
        expect($answer->values)->toBe(['phone' => null]);
    });

    it('leaves out upload patches other than kept media or upload tokens (D69)', function (mixed $patch, bool $kept): void {
        $form = Form::make('docs', '/docs')
            ->field(Field::select('kind', [SelectOption::of('a', 'A')]))
            ->field(Field::file('doc')->multiple()->existing([Media::of(1, '/m/1')])->dependsOn(['kind']));
        $answer = ResolveRequest::of(['kind' => 'a'], 'kind')->answer($form, [ResolveDependent::of('doc')->patch($patch)]);
        expect(array_key_exists('doc', $answer->values))->toBe($kept);
        expect(Spec::errors('form', 'resolveResponse', rqWire($answer)))->toBe([]);
    })->with([
        'kept media' => [[['id' => 1]], true],
        'kept token' => [[['token' => 'tmp.example.upload-0001']], true],
        'outside existing' => [[['id' => 9]], false],
        'single item on a list' => [['id' => 1], false],
        'malformed token' => [[['token' => 'x']], false],
    ]);

    it('sends a stray phone inside a group or repeater patch as null (D114)', function (): void {
        $form = Form::make('contact', '/contacts')
            ->field(Field::select('kind', [SelectOption::of('a', 'A')]))
            ->field(Field::group('office', [Field::phone('tel'), Field::text('room')]))
            ->field(Field::repeater('people', [Field::phone('tel')]));
        $stray = Phone::nonGeographic('+80012345678');
        $answer = ResolveResponse::forForm($form, ['office', 'people'], [
            'office' => ['tel' => $stray, 'room' => '12'],
            'people' => [['tel' => $stray], ['tel' => null]],
        ]);
        $wire = rqWire($answer);
        expect($wire->values->office->tel)->toBeNull()
            ->and($wire->values->office->room)->toBe('12')
            ->and($wire->values->people[0]->tel)->toBeNull()
            ->and(Spec::errors('form', 'resolveResponse', $wire))->toBe([])
            ->and(Field::group('office', [Field::phone('tel')])->strayNonGeographic(['tel' => $stray]))->toBeTrue()
            ->and(Field::repeater('people', [Field::group('g', [Field::phone('tel')])])->strayNonGeographic([['g' => ['tel' => $stray]]]))->toBeTrue()
            ->and(Field::group('office', [Field::phone('tel')->nonGeographic()])->strayNonGeographic(['tel' => $stray]))->toBeFalse();
    });

    it('keeps a token and leaves out a list on a single file patch (D69)', function (mixed $patch, bool $kept): void {
        $form = Form::make('docs', '/docs')
            ->field(Field::select('kind', [SelectOption::of('a', 'A')]))
            ->field(Field::file('doc')->existing([Media::of(1, '/m/1')])->dependsOn(['kind']));
        $answer = ResolveRequest::of(['kind' => 'a'], 'kind')->answer($form, [ResolveDependent::of('doc')->patch($patch)]);
        expect(array_key_exists('doc', $answer->values))->toBe($kept);
    })->with([
        'token' => [['token' => 'tmp.example.upload-0001'], true],
        'list' => [[['id' => 1]], false],
    ]);

    it('checks the spec fixtures of the answer', function (): void {
        expect(Spec::errors('form', 'resolveResponse', rqWire(ResolveResponse::empty())))->toBe([]);
    });
});

describe('options', function (): void {
    it('reads the query leniently', function (): void {
        $request = OptionsRequest::parse('search=%20mo%01d%20&limit=25&cursor=abc&values[brand_id]=3&values[tags][]=new&values[tags][]=sale&values[bad-name]=1&other=1');
        expect($request->search)->toBe('mo d')
            ->and($request->limit())->toBe(25)
            ->and($request->cursor)->toBe('abc')
            ->and($request->values)->toBe(['brand_id' => '3', 'tags' => ['new', 'sale']])
            ->and($request->value('brand_id'))->toBe('3')
            ->and($request->list('tags'))->toBe(['new', 'sale'])
            ->and($request->list('brand_id'))->toBe(['3'])
            ->and($request->hasInvalidValues())->toBeFalse()
            ->and($request->keyRefused())->toBeFalse();
    });

    it('clamps the limit', function (string $limit, int $read): void {
        expect(OptionsRequest::parse("limit={$limit}")->limit())->toBe($read);
    })->with([['0', 20], ['-5', 20], ['abc', 20], ['', 20], ['1', 1], ['100', 100], ['101', 100], ['0007', 7], ['99999999999999999999', 100]]);

    it('drops a bad cursor', function (string $cursor): void {
        expect(OptionsRequest::parse("cursor={$cursor}")->cursor)->toBeNull();
    })->with(['', '%01x', str_repeat('a', 513)]);

    it('marks invalid dependency values', function (string $query): void {
        $request = OptionsRequest::parse($query);
        expect($request->hasInvalidValues())->toBeTrue()
            ->and($request->value('brand_id'))->toBeNull();
    })->with([
        'control' => 'values[brand_id]=a%00b',
        'too long' => 'values[brand_id]='.str_repeat('a', 256),
        'list too long' => implode('&', array_fill(0, 101, 'values[brand_id][]=1')),
        'invalid then valid' => 'values[brand_id]=%01&values[brand_id]=3',
    ]);

    it('reads at most 50 value names', function (): void {
        $pairs = implode('&', array_map(static fn (int $i): string => "values[v{$i}]=1", range(1, 60)));
        expect(OptionsRequest::parse($pairs)->values)->toHaveCount(50);
    });

    it('reads one key and refuses the rest', function (string $query, mixed $key, bool $refused): void {
        $request = OptionsRequest::parse($query);
        expect($request->key)->toEqual($key)->and($request->keyRefused())->toBe($refused)
            ->and($request->withoutKey()->keyRefused())->toBeFalse();
    })->with([
        'int' => ['key=12', Key::of(12), false],
        'string' => ['key=a-1', Key::of('a-1'), false],
        'dot dot' => ['key=..', null, true],
        'slash' => ['key=a%2Fb', null, true],
        'twice' => ['key=1&key=1', null, true],
        'bracketed' => ['key[]=1', null, true],
        'none' => ['search=x', null, false],
    ]);

    it('lets a source read only the dependency values the actor may give', function (): void {
        $form = Form::make('item', '/items')
            ->field(Field::select('brand_id', [SelectOption::of(3, 'Three')]))
            ->field(Field::select('region', [SelectOption::of('eu', 'EU')])->readonly())
            ->field(Field::text('note')->masked(Mask::partial(2)))
            ->field(Field::boolean('active'))
            ->field(Field::asyncSelect('model_id', 'models')->dependsOn(['brand_id', 'region', 'note', 'active', 'missing']));
        $field = $form->optionsField('models');
        expect($field)->not->toBeNull();
        $request = OptionsRequest::parse('values[brand_id]=3&values[region]=us&values[note]=x&values[active]=1');
        $read = $request->forField($form, $field, ['region' => 'eu', 'active' => true]);
        expect($read->values)->toEqual(['active' => '1', 'brand_id' => '3', 'region' => 'eu'])
            ->and($read->flag('active'))->toBeTrue()
            ->and($read->hasInvalidValues())->toBeTrue();
        $notOffered = OptionsRequest::parse('values[brand_id]=4')->forField($form, $field, []);
        expect($notOffered->hasInvalidValues())->toBeTrue()
            ->and($notOffered->value('brand_id'))->toBeNull();
        expect(OptionsRequest::parse('values[brand_id]=3')->valuesForOptions($form, $field, ['region' => 'eu']))
            ->toBe(['brand_id' => '3', 'region' => 'eu']);
    });

    it('serves only visible unmasked async selects and filters', function (): void {
        $form = Form::make('item', '/items')
            ->field(Field::asyncSelect('a', 'brands')->can('items.brand'))
            ->field(Field::asyncSelect('b', 'models')->visible(false))
            ->field(Field::asyncSelect('c', 'parts'))
            ->field(Field::file('photo'))
            ->field(Field::text('photo_note'));
        expect($form->optionsField('brands'))->toBeNull()
            ->and($form->optionsField('models'))->toBeNull()
            ->and($form->optionsField('parts')?->name)->toBe('c')
            ->and($form->uploadField('photo')?->name)->toBe('photo')
            ->and($form->uploadField('photo_note'))->toBeNull();
    });

    it('writes pages the spec accepts', function (): void {
        $page = OptionsResponse::page([SelectOption::of(1, 'One'), SelectOption::of('b', 'B')], 'next');
        $last = OptionsResponse::last([]);
        expect(Spec::errors('options', null, rqWire($page)))->toBe([])
            ->and(rqWire($last))->toEqual(Spec::json('fixtures/options/valid/last.json'))
            ->and(fn () => OptionsResponse::page([], str_repeat('a', 513)))->toThrow(InvalidArgumentException::class);
        expect(Spec::errors('options', 'request', Spec::json('fixtures/options/defs/request/valid/dependency-values.json')))->toBe([]);
    });
});

describe('generate', function (): void {
    function rqSlugForm(): Form
    {
        return Form::make('post', '/posts')
            ->field(Field::text('title'))
            ->field(Field::text('slug')->generator('slug')->maxLength(20))
            ->field(Field::text('code')->generator('slug')->readonly())
            ->field(Field::text('secret')->sensitive())
            ->field(Field::text('token')->inputType(InputType::Hidden));
    }

    it('serves only written text inputs with a generator', function (): void {
        $request = GenerateRequest::of([]);
        expect($request->target(rqSlugForm(), 'slug')?->name)->toBe('slug')
            ->and($request->target(rqSlugForm(), 'code'))->toBeNull()
            ->and($request->target(rqSlugForm(), 'title'))->toBeNull();
    });

    it('reads only what the actor sees in clear', function (): void {
        $request = GenerateRequest::of(['title' => 'Hello', 'secret' => 'x', 'token' => 't']);
        $values = $request->valuesForGenerator(rqSlugForm(), ['secret' => 'stored', 'code' => 'c']);
        expect($values)->toBe(['title' => 'Hello', 'code' => 'c'])
            ->and($request->input(rqSlugForm(), $values, 'title'))->toBe('Hello')
            ->and(fn () => $request->input(rqSlugForm(), $values, 'secret'))->toThrow(ValidationError::class)
            ->and(fn () => GenerateRequest::of(['title' => " \u{00A0}"])->input(rqSlugForm(), [], 'title'))->toThrow(ValidationError::class);
    });

    it('answers values within the field length', function (): void {
        $slug = rqSlugForm()->fieldNamed('slug');
        $answer = GenerateResponse::forField($slug, 'hello');
        expect(Spec::errors('form', 'generateResponse', rqWire($answer)))->toBe([])
            ->and(print_r($answer, true))->not->toContain('hello')
            ->and(fn () => GenerateResponse::forField($slug, str_repeat('a', 21)))->toThrow(InvalidArgumentException::class)
            ->and(GenerateRequest::uniqueValue('a', ['a', 'a-2']))->toBe('a-3')
            ->and(GenerateRequest::uniqueValue('b', ['a']))->toBe('b');
    });
});

describe('load', function (): void {
    it('reads key and fill values', function (): void {
        $request = LoadRequest::parse('key=5&fill[name]=A%01b&fill[tags][]=x&fill[tags][]=y&fill[bad-name]=1&fill[note]=1&fill[note][]=2');
        expect($request->key)->toEqual(Key::of(5))
            ->and($request->fill)->toBe(['name' => 'Ab', 'note' => ['2'], 'tags' => ['x', 'y']])
            ->and(LoadRequest::sentKey('key=..'))->toBeTrue()
            ->and(LoadRequest::parse('key=..')->key)->toBeNull()
            ->and(LoadRequest::sentKey('fill[key]=1'))->toBeFalse();
    });

    it('prefills only inputs the actor may change in clear', function (): void {
        $form = Form::make('item', '/items')
            ->field(Field::text('name'))
            ->field(Field::text('locked')->readonly())
            ->field(Field::password('pass'))
            ->field(Field::money('price', 'UAH'))
            ->field(Field::text('title')->translatable(['en']))
            ->field(Field::text('gated')->can('items.gated'));
        $request = LoadRequest::parse('fill[name]=a&fill[locked]=b&fill[pass]=c&fill[price]=1&fill[title]=t&fill[gated]=g&fill[unknown]=u');
        expect($request->fillFor($form))->toBe(['name' => 'a']);
    });
});

describe('translations', function (): void {
    it('cleans sent translations per locale', function (): void {
        $tags = Field::tags('labels')->translatable(['en', 'uk']);
        expect(Translations::sent($tags, ['labels' => (object) ['en' => [' a ', 'a', ''], 'de' => 'x']]))->toBe(['en' => ['a']])
            ->and(Translations::sent($tags, []))->toBeNull()
            ->and(Translations::sent(Field::tags('labels'), ['labels' => 'x']))->toBeNull();
        $title = Field::text('title')->translatable(['en', 'uk']);
        expect(Translations::sent($title, ['title' => (object) ['uk' => null, 'en' => 'Hi']]))->toBe(['en' => 'Hi', 'uk' => '']);
    });

    it('refuses translations of the wrong shape', function (Field $field, mixed $value, string $key, string $message): void {
        try {
            Translations::sent($field, [$field->name => $value]);
            $this->fail('no error');
        } catch (ValidationError $error) {
            expect($error->errors())->toBe([$key => [$message]]);
        }
    })->with([
        'not an object' => [Field::text('t')->translatable(['en']), 'x', 't', Translations::VALUE_MESSAGE],
        'a number' => [Field::text('t')->translatable(['en']), (object) ['en' => 1], 't.en', Translations::TEXT_MESSAGE],
        'control' => [Field::text('t')->translatable(['en']), (object) ['en' => "a\u{0007}"], 't.en', Translations::CONTROL_MESSAGE],
        'pairs' => [Field::keyValue('kv')->translatable(['en']), (object) ['en' => (object) ['a' => 1]], 'kv.en', Translations::PAIRS_MESSAGE],
        'option' => [Field::select('s', [SelectOption::of('a', 'A')])->translatable(['en']), (object) ['en' => 'b'], 's.en', Translations::OPTION_MESSAGE],
        'list item' => [Field::tags('l')->translatable(['en']), (object) ['en' => [1]], 'l.en.0', 'Must be a text.'],
    ]);

    it('takes a sent list as no object (review)', function (): void {
        $title = Field::text('title')->translatable(['en']);
        expect(fn () => Translations::sent($title, ['title' => []]))->toThrow(ValidationError::class)
            ->and(fn () => Translations::sent(Field::keyValue('kv')->translatable(['en']), ['kv' => (object) ['en' => []]]))->toThrow(ValidationError::class);
        $form = Form::make('post', '/posts')->field($title)
            ->field(Field::repeater('lines', [Field::text('sku')]));
        expect(rqWire(ValidateRequest::of(['title' => [], 'lines' => [[]]], 'title')->valuesForRules($form, ['title' => (object) ['en' => 'Old']])))
            ->toEqual(CanonicalJson::decode('{"title": [], "lines": [[]]}'));
    });

    it('summarizes translation errors by the first key, not the sent order (review)', function (): void {
        try {
            Translations::sent(Field::text('t')->translatable(['en', 'uk']), ['t' => (object) ['uk' => 1, 'en' => "a\u{0007}"]]);
            $this->fail('no error');
        } catch (ValidationError $error) {
            expect($error->toArray()['message'])->toBe(Translations::CONTROL_MESSAGE);
        }
        expect(fn () => Translations::sent(Field::select('s', [SelectOption::of(1, 'One')])->translatable(['en']), ['s' => (object) ['en' => 1.0]]))
            ->toThrow(ValidationError::class);
    });

    it('never prefills a translatable field (review)', function (): void {
        $form = Form::make('item', '/items')->field(Field::text('title')->translatable(null));
        expect(LoadRequest::parse('fill[title]=x')->fillFor($form))->toBe([]);
    });

    it('shows stored translations in the field shape', function (): void {
        $field = Field::tags('labels')->translatable(['en', 'uk']);
        expect(rqWire(Translations::value($field, ['en' => ['a', 1], 'fr' => ['x']])))
            ->toEqual(CanonicalJson::decode('{"en": ["a"], "uk": []}'))
            ->and(Translations::isEmpty(new stdClass))->toBeTrue()
            ->and(Translations::isEmpty(0))->toBeFalse();
    });

    it('cleans string lists (D60)', function (): void {
        $closed = Field::tags('t')->suggestions(['a', 'b'])->allowCreate(false)->maxItems(1);
        expect(Field::textList('l')->stringList([' x ', 'x', '']))->toBe(['x', 'x'])
            ->and(Field::tags('t')->stringList(null))->toBe([])
            ->and(fn () => Field::tags('t')->stringList('x'))->toThrow(ValidationError::class);
        try {
            $closed->stringList(['a', 'c', 'b']);
            $this->fail('no error');
        } catch (ValidationError $error) {
            expect($error->errors())->toBe(['t.1' => ['Is not one of the offered labels.'], 't' => ['At most 1 item.']]);
        }
    });
});
