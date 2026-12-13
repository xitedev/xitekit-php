<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Form\ClientRules;
use Xite\Xitekit\Core\Form\CreatedSecret;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\FieldType;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormModel;
use Xite\Xitekit\Core\Form\FormPage;
use Xite\Xitekit\Core\Form\FormStep;
use Xite\Xitekit\Core\Form\InputType;
use Xite\Xitekit\Core\Form\ModalOptions;
use Xite\Xitekit\Core\Form\ModalWidth;
use Xite\Xitekit\Core\Form\Nested;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\Form\SubmitMethod;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Tests\Support\Spec;

/** The form as the client reads it, checked against the vendored schema. */
function formWire(Form $form): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($form->toArray()));
    expect(Spec::errors('form', null, $value))->toBe([]);

    return $value;
}

function fieldWire(Field $field): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($field->toArray()));
    expect(Spec::errors('field', null, $value))->toBe([]);

    return $value;
}

function sameJson(mixed $actual, mixed $expected): void
{
    expect(CanonicalJson::encode($actual))->toBe(CanonicalJson::encode($expected));
}

function nameField(): Field
{
    return Field::text('name')->label('Name')->help('Shown in lists.')->required()->maxLength(120)
        ->rules(['required', 'max:120'])->size(6)->placeholder(null)->prepend(null)->translatable(null)
        ->disabled(false)->readonly(false)->visible(true)->class('')->dependsOn([])->attrs([]);
}

function brandField(): Field
{
    return Field::asyncSelect('brand_id', 'brand_id')->label('Brand')->required()->limit(20)->minInputLength(0)
        ->multiple(false)->nullable(false)->searchable()->tree(false)
        ->search(Search::fields('name'))
        ->selected([SelectOption::of(3, 'Acme')])
        ->create(FormRef::to('admin.brands.modal-form')->fill('name', '$q'))
        ->edit(null);
}

function linesForm(): Form
{
    return Form::make('admin.orders.create', '/_xk/form/admin.orders.create')
        ->title('Contact')
        ->can('save', true)
        ->page(FormPage::make()->back(null)->breadcrumbs([Breadcrumb::of('Home', '/'), Breadcrumb::of('New order')]))
        ->submit('Save', SubmitMethod::Post)
        ->fieldWithoutValue(Field::text('customer')->label('Customer')->required())
        ->field(Field::group('address', [Field::text('street')->label('Street')->required(), Field::text('city')->label('City')])->label('Address'))
        ->field(Field::repeater('lines', [
            Field::text('sku')->label('SKU')->required(),
            Field::number('qty')->label('Qty'),
            Field::money('price', 'USD')->label('Price'),
        ])->label('Lines')->minRows(1)->maxRows(20)->sortable()->addLabel('Add line'));
}

describe('field fixtures', function (): void {
    it('builds the spec field fixtures', function (string $fixture, Closure $build): void {
        sameJson(fieldWire($build()), Spec::json("fixtures/field/valid/{$fixture}.json"));
    })->with([
        'text' => ['text', fn (): Field => nameField()],
        'password' => ['password', fn (): Field => Field::password('password')->label('Password')->autocomplete('new-password')->confirmation()],
        'money' => ['money', fn (): Field => Field::money('price', 'UAH')->lazy()->min('0.00')->precision(2)->step('0.01')],
        'async select' => ['async-select', fn (): Field => brandField()],
        'decimal limits' => ['text-decimal-limits', fn (): Field => Field::number('price')->label('Price')->help('Shown in lists.')->required()
            ->min(0)->max('9999.99')->step('0.01')->rules([])->size(6)->placeholder(null)->prepend(null)->translatable(null)
            ->disabled(false)->readonly(false)->visible(true)->class('')->dependsOn([])->attrs([])],
    ]);
});

describe('form fixtures', function (): void {
    it('builds create.json', function (): void {
        $form = Form::make('admin.items.create-form', '/_xk/form/admin.items.create-form')
            ->title('Item')
            ->modal(ModalOptions::make()->closeOnEscape()->confirmDirtyClose()->maxWidth(ModalWidth::Xl2))
            ->can('save', true)
            ->submit('Save', SubmitMethod::Put)
            ->rulesClient('name', ['required'])
            ->field(nameField())
            ->field(brandField())
            ->field(Field::money('price', 'UAH')->lazy()->min('0.00')->precision(2)->step('0.01'))
            ->field(Field::phone('phone')->country('UA')->countries(['UA', 'US']))
            ->value('name', 'Alpha Widget')
            ->value('brand_id', 3)
            ->value('price', Money::of('12.50', 'UAH'))
            ->value('phone', new Phone('+380501234567', 'UA'));
        sameJson(formWire($form), Spec::json('fixtures/form/valid/create.json'));
    });

    it('builds group-repeater.json', function (): void {
        $form = linesForm()
            ->value('address', ['city' => 'Springfield', 'street' => '1 Main St'])
            ->value('lines', [['price' => Money::of('9.90', 'USD'), 'qty' => 2, 'sku' => 'A-1']]);
        sameJson(formWire($form), Spec::json('fixtures/form/valid/group-repeater.json'));
    });

    it('builds wizard.json', function (): void {
        $form = linesForm()
            ->step(FormStep::of('customer', 'Customer', ['customer', 'address']))
            ->step(FormStep::of('lines', 'Lines', ['lines'])->description('What was ordered.'));
        $wire = formWire($form);
        $expected = Spec::json('fixtures/form/valid/wizard.json');
        $wire->values = $expected->values;
        sameJson($wire, $expected);
    });
});

function plainForm(): Form
{
    return Form::make('admin.users.edit', '/_xk/form/admin.users');
}

describe('gates and hidden fields', function (): void {
    it('leaves a gated field out with its value, confirmation, rules, dependencies and fill sources', function (): void {
        $form = plainForm()
            ->field(Field::text('email')->confirmation()->can('users.email'))
            ->field(Field::text('nick')->rules(['required', 'same:email'])->dependsOn(['email'])->disableUntilDependenciesSet())
            ->field(Field::select('role', [SelectOption::of('a', 'A')])->can('users.email'))
            ->field(Field::asyncSelect('team', 'teams')->create(FormRef::to('teams.create')->fillFrom('role_id', 'role')))
            ->value('email', 'a@example.test')
            ->value('email_confirmation', 'a@example.test')
            ->rulesClient('email', ['required'])
            ->rulesClient('nick', ['required', 'min:2'])
            ->authorize([]);
        $wire = formWire($form);
        expect(array_map(fn (object $field): string => $field->name, $wire->fields))->toBe(['nick', 'team'])
            ->and(array_keys(get_object_vars($wire->values)))->toBe(['nick', 'team'])
            ->and($wire->fields[0]->rules)->toBe(['required'])
            ->and(property_exists($wire->fields[0], 'dependsOn'))->toBeFalse()
            ->and(property_exists($wire->fields[0], 'disableUntilDependenciesSet'))->toBeFalse()
            ->and(property_exists($wire->fields[1]->create, 'fillFrom'))->toBeFalse()
            ->and(array_keys(get_object_vars($wire->rulesClient)))->toBe(['nick']);
    });

    it('fails while a gate is unresolved', function (): void {
        plainForm()->field(Field::text('email')->can('users.email'))->toArray();
    })->throws(UnresolvedPermission::class);

    it('drops fill sources of invisible fields', function (): void {
        $form = plainForm()
            ->field(Field::select('role', [SelectOption::of('a', 'A')])->visible(false))
            ->field(Field::asyncSelect('team', 'teams')->create(FormRef::to('teams.create')->fillFrom('role_id', 'role')));
        expect(property_exists(formWire($form)->fields[1]->create, 'fillFrom'))->toBeFalse();
    });
});

describe('secrets and passwords', function (): void {
    it('never pre-fills a password input (D20)', function (): void {
        plainForm()->field(Field::password('password')->confirmation())->value('password_confirmation', 'hunter22')->toArray();
    })->throws(InvalidPayload::class, 'password input `password_confirmation` must not carry a value (D20)');

    it('drops password values for a form shown again', function (): void {
        $form = plainForm()->field(Field::password('password')->confirmation())->value('password', 'hunter22')->value('password_confirmation', 'hunter22');
        expect(formWire($form->withoutPasswordValues())->values)->toEqual(new stdClass)
            ->and(print_r($form, true))->not->toContain('hunter22');
    });

    it('refuses a value whose name looks like a secret', function (): void {
        plainForm()->field(Field::text('api_key'))->value('api_key', 'k-123')->toArray();
    })->throws(InvalidPayload::class, 'looks like a secret');

    it('sends a secret-looking name marked notSecret or masked', function (): void {
        $form = plainForm()
            ->field(Field::number('token_count')->notSecret())
            ->field(Field::text('api_key')->masked(Mask::partial(4)))
            ->value('token_count', 3)
            ->value('api_key', Mask::partial(4)->apply('abcdefgh1234'));
        expect(formWire($form)->values->token_count)->toBe(3);
    });

    it('refuses a secret inside an object value', function (): void {
        plainForm()->field(Field::keyValue('settings'))->value('settings', ['region' => 'eu', 'client_secret' => 's3'])->toArray();
    })->throws(InvalidPayload::class, '`settings.client_secret` looks like a secret');

    it('refuses a dependency on a password, sensitive or masked field (D112)', function (Field $source): void {
        plainForm()->field($source)->field(Field::asyncSelect('city', 'cities')->dependsOn([$source->name]))->toArray();
    })->throws(InvalidPayload::class, 'D112')->with([
        'password' => [Field::password('password')],
        'sensitive' => [Field::text('passport')->sensitive()],
        'masked' => [Field::text('iban')->masked(Mask::full())],
    ]);

    it('refuses a secret-looking fill source', function (): void {
        plainForm()
            ->field(Field::select('secret_level', [SelectOption::of(1, 'One')]))
            ->field(Field::asyncSelect('team', 'teams')->create(FormRef::to('teams.create')->fillFrom('level', 'secret_level')))
            ->toArray();
    })->throws(InvalidPayload::class, '`fillFrom` source');

    it('keeps a masked value to its mask string (D113)', function (): void {
        plainForm()->field(Field::text('iban')->masked(Mask::partial(4)))->value('iban', 'UA213223130000026007233566001')->toArray();
    })->throws(InvalidPayload::class, 'mask string');

    it('starts a masked field without a value', function (): void {
        expect(formWire(plainForm()->field(Field::text('iban')->masked(Mask::full())))->values->iban)->toBeNull();
    });

    it('refuses a masked field made editable again', function (): void {
        Field::text('iban')->masked(Mask::full())->readonly(false)->toArray();
    })->throws(InvalidPayload::class, 'needs a `mask` and `readonly: true`');

    it('refuses a value attribute on a password input (D20)', function (): void {
        Field::password('password')->attr('value', 'x')->toArray();
    })->throws(InvalidPayload::class, 'D20');

    it('refuses a trimmed password input', function (): void {
        Field::password('password')->trim()->toArray();
    })->throws(InvalidPayload::class, 'must not be trimmed');

    it('gives current_password its autocomplete (D51)', function (): void {
        expect(fieldWire(Field::password('current_password'))->autocomplete)->toBe('current-password');
        plainForm()->field(Field::text('current_password')->inputType(InputType::Password))->toArray();
    })->throws(InvalidPayload::class, 'D51');
});

describe('client rules (D84)', function (): void {
    it('refuses rules that reveal data', function (string $rule): void {
        expect(ClientRules::problem($rule))->toContain('reveals data');
        Field::text('code')->rules([$rule])->toArray();
    })->throws(InvalidPayload::class)->with(['in:a,b', 'not_in:x', 'regex:/^a$/', 'unique', 'exists:users,id']);

    it('refuses them whatever their case or space', function (): void {
        expect(ClientRules::problem('IN:a'))->toContain('reveals data')
            ->and(ClientRules::problem(' Unique '))->toContain('reveals data');
    });

    it('refuses them in rulesClient too', function (): void {
        plainForm()->field(Field::text('code'))->rulesClient('code', ['unique:codes'])->toArray();
    })->throws(InvalidPayload::class, 'reveals data');

    it('sends only the vocabulary', function (): void {
        expect(fieldWire(Field::text('a')->rules(['required', 'same:b', 'min:2']))->rules)->toBe(['required', 'min:2'])
            ->and(property_exists(fieldWire(Field::text('a')->rules(['same:b'])), 'rules'))->toBeFalse()
            ->and(fieldWire(Field::text('a')->rules([]))->rules)->toBe([]);
    });

    it('refuses malformed parameters', function (string $rule): void {
        expect(ClientRules::problem($rule))->toContain('malformed');
    })->with(['min', 'min:x', 'max:01', 'between:5,1', 'between:1', 'required:yes', 'min:9007199254740992']);

    it('accepts the vocabulary', function (string $rule): void {
        expect(ClientRules::isClientRule($rule))->toBeTrue();
    })->with(['required', 'min:0', 'max:-3', 'max:2.5', 'between:1,9', 'email', 'url', 'integer', 'numeric']);
});

describe('field keys', function (): void {
    it('refuses a key of another type', function (Closure $build): void {
        $build();
    })->throws(InvalidArgumentException::class)->with([
        'rows on text' => [fn () => Field::text('a')->rows(3)],
        'options on text' => [fn () => Field::text('a')->options([])],
        'mask on file' => [fn () => Field::file('a')->masked(Mask::full())],
        'placeholder on group' => [fn () => Field::group('a', [Field::text('b')])->placeholder('x')],
        'min on boolean' => [fn () => Field::boolean('a')->min(1)],
        'min on repeater' => [fn () => Field::repeater('a', [Field::text('b')])->min(1)],
        'minRows on group' => [fn () => Field::group('a', [Field::text('b')])->minRows(1)],
        'step on datetime' => [fn () => Field::date('a')->step('2026-01-01')],
        'zero step' => [fn () => Field::number('a')->step(0)],
        'non-canonical decimal' => [fn () => Field::number('a')->min('1.50')],
        'unsafe integer' => [fn () => Field::number('a')->max(PHP_INT_MAX)],
        'money bound as number' => [fn () => Field::money('a', 'UAH')->min(1)],
        'bad date' => [fn () => Field::date('a')->min('2026-02-30')],
        'keyless create' => [fn () => Field::asyncSelect('a', 'b')->create(FormRef::to('x')->keyless())],
        'on* attribute' => [fn () => Field::text('a')->attr('onclick', 'x')],
        'style attribute' => [fn () => Field::text('a')->attr('style', 'x')],
        'bad accept' => [fn () => Field::file('a', ['image'])],
        'bad locale' => [fn () => Field::text('a')->translatable(['EN'])],
        'twice a locale' => [fn () => Field::text('a')->translatable(['en', 'en'])],
        'empty radio' => [fn () => Field::radio('a', [])],
        'empty suggestion' => [fn () => Field::tags('a')->suggestions([''])],
        'bad rule' => [fn () => Field::text('a')->rules(['Max:3'])],
        'bad generator' => [fn () => Field::text('a')->generator('Slug')],
        'long addLabel on repeater' => [fn () => Field::repeater('a', [Field::text('b')])->addLabel(str_repeat('x', 65))],
        'bad component' => [fn () => Field::component('a', 'chart')],
        'bad name' => [fn () => Field::text('a-b')],
    ]);

    it('refuses translatable on a type without translations (D71)', function (): void {
        Field::password('a')->translatable(['en'])->toArray();
    })->throws(InvalidPayload::class, 'D71');

    it('refuses two existing media on a single file (D69)', function (): void {
        Field::file('a')->existing([Media::of(1, '/m/1'), Media::of(2, '/m/2')])->toArray();
    })->throws(InvalidPayload::class, 'D69');

    it('keeps upload values to existing media (D69)', function (): void {
        $field = Field::file('doc')->existing([Media::of(7, '/m/7')]);
        expect(formWire(plainForm()->field($field)->value('doc', ['id' => 7]))->values->doc->id)->toBe(7);
        plainForm()->field($field)->value('doc', ['id' => 8])->toArray();
    })->throws(InvalidPayload::class, 'outside `existing`');

    it('nulls a stored non-geographic phone the field does not accept (D114)', function (): void {
        $field = Field::phone('phone');
        $stored = Phone::nonGeographic('+80012345678');
        expect($field->sendablePhoneValue($stored))->toBeNull()
            ->and(Field::phone('p')->nonGeographic()->sendablePhoneValue($stored))->toBe($stored);
        plainForm()->field($field)->value('phone', $stored)->toArray();
    })->throws(InvalidPayload::class, 'D114');

    it('names two inputs once (D28)', function (): void {
        plainForm()->field(Field::password('password')->confirmation())->field(Field::text('password_confirmation'))->toArray();
    })->throws(InvalidPayload::class, 'D28');

    it('takes fill only from key-like fields (D73)', function (): void {
        plainForm()
            ->field(Field::text('title'))
            ->field(Field::asyncSelect('team', 'teams')->create(FormRef::to('teams.create')->fillFrom('name', 'title')))
            ->toArray();
    })->throws(InvalidPayload::class, 'D73');

    it('encodes a string model key into its update target', function (): void {
        $wire = formWire(plainForm()->model(FormModel::of('a b')->label('A B')->updatedAt('2026-01-02T03:04:05Z')->version('v.1'))->field(Field::text('name')));
        expect($wire->model)->toEqual((object) ['key' => 'a b', 'label' => 'A B', 'updatedAt' => '2026-01-02T03:04:05Z', 'version' => 'v.1']);
    });

    it('refuses an invalid model instant or version', function (Closure $build): void {
        $build();
    })->throws(InvalidArgumentException::class)->with([
        fn () => FormModel::of(1)->updatedAt('2026-01-02 03:04:05'),
        fn () => FormModel::of(1)->updatedAt('2026-13-02T03:04:05Z'),
        fn () => FormModel::of(1)->version('v 1'),
    ]);
});

describe('groups and repeaters (D121, D122)', function (): void {
    it('leaves out gated children and their values; a repeater with a gated child goes readonly', function (): void {
        $form = plainForm()
            ->field(Field::group('address', [Field::text('street'), Field::text('note')->can('addr.note')]))
            ->field(Field::repeater('lines', [Field::text('sku'), Field::number('cost')->can('lines.cost')]))
            ->value('address', ['street' => 'Main', 'note' => 'gate code 1234'])
            ->value('lines', [['sku' => 'A', 'cost' => 5]])
            ->authorize([]);
        $wire = formWire($form);
        expect(array_map(fn (object $field): string => $field->name, $wire->fields[0]->fields))->toBe(['street'])
            ->and($wire->values->address)->toEqual((object) ['street' => 'Main'])
            ->and($wire->values->lines)->toEqual([(object) ['sku' => 'A']])
            ->and($wire->fields[1]->readonly)->toBeTrue()
            ->and(CanonicalJson::encode($wire))->not->toContain('1234');
        expect($form->fieldNamed('lines')?->isWritten())->toBeFalse()
            ->and($form->fieldNamed('address')?->isWritten())->toBeTrue();
    });

    it('leaves out a group with no child left, with its value', function (): void {
        $form = plainForm()
            ->field(Field::text('name'))
            ->field(Field::group('secretive', [Field::text('a')->can('x')]))
            ->value('secretive', ['a' => 'hidden'])
            ->authorize([]);
        $wire = formWire($form);
        expect(array_map(fn (object $field): string => $field->name, $wire->fields))->toBe(['name'])
            ->and(property_exists($wire->values, 'secretive'))->toBeFalse();
        Field::group('g', [Field::text('a')->can('x')])->authorize([])->toArray();
    })->throws(InvalidPayload::class, 'no child left');

    it('refuses children a group or repeater does not hold', function (Field $field, string $message): void {
        expect($field->problem())->toContain($message);
    })->with([
        'password child' => [Field::group('g', [Field::password('pin')->notSecret()]), 'a password or hidden input'],
        'secret child' => [Field::group('g', [Field::text('api_token')]), 'looks like a secret'],
        'masked child' => [Field::group('g', [Field::text('a')->masked(Mask::full())]), '`masked`'],
        'dependent child' => [Field::group('g', [Field::text('a')->dependsOn(['b'])]), '`dependsOn`'],
        'file child' => [Field::group('g', [Field::file('a')]), 'does not hold'],
        'duplicate child' => [Field::group('g', [Field::text('a'), Field::text('a')]), 'two children'],
        'repeater in repeater' => [Field::repeater('r', [Field::group('g', [Field::repeater('i', [Field::text('a')])])]), 'no repeater inside a repeater'],
        'too deep' => [Field::group('a', [Field::group('b', [Field::group('c', [Field::group('d', [Field::text('e')])])])]), 'at most 3 levels'],
        'readonly child of an editable repeater' => [Field::repeater('r', [Field::text('a')->readonly()]), 'send the repeater readonly'],
        'min above max' => [Field::repeater('r', [Field::text('a')])->minRows(5)->maxRows(2), 'above its `max`'],
        'no child' => [Field::group('g', []), '1 to 50 fields'],
    ]);

    it('allows a readonly repeater with locked children', function (): void {
        expect(Field::repeater('r', [Field::text('a')->readonly()])->readonly()->problem())->toBeNull();
    });

    it('refuses values that do not fit the shape', function (mixed $value): void {
        linesForm()->value('lines', $value)->toArray();
    })->throws(InvalidPayload::class, 'D121')->with([
        'object' => [['sku' => 'A']],
        'row not an object' => [['A']],
        'unknown member' => [[['sku' => 'A', 'cost_price' => 1]]],
        'too many rows' => [array_fill(0, 21, ['sku' => 'A'])],
    ]);

    it('reports nested errors under dotted keys', function (): void {
        $lines = linesForm()->fieldNamed('lines');
        assert($lines instanceof Field);
        expect(Nested::errors($lines, [])?->errors())->toBe(['lines' => ['The Lines field needs at least 1 rows.']])
            ->and(Nested::errors($lines, [['sku' => ' '], 'x'])?->errors())->toBe([
                'lines.0.sku' => ['The SKU field is required.'],
                'lines.1' => ['Each row of Lines must be a group of values.'],
            ])
            ->and(Nested::errors($lines, [['sku' => 'A']]))->toBeNull()
            ->and(Nested::errors($lines, 'x')?->errors())->toBe(['lines' => ['The Lines field must be a list.']]);
    });
});

describe('wizard steps (D123)', function (): void {
    it('keeps the fields sent and drops below two steps', function (): void {
        $form = plainForm()
            ->field(Field::text('a'))->field(Field::text('b')->can('x'))->field(Field::text('c'))
            ->step(FormStep::of('one', 'One', ['a', 'b']))
            ->step(FormStep::of('two', 'Two', ['c']))
            ->authorize([]);
        expect(formWire($form)->steps)->toEqual([(object) ['id' => 'one', 'title' => 'One', 'fields' => ['a']], (object) ['id' => 'two', 'title' => 'Two', 'fields' => ['c']]]);
        $alone = plainForm()
            ->field(Field::text('a'))->field(Field::text('b')->can('x'))
            ->step(FormStep::of('one', 'One', ['a']))
            ->step(FormStep::of('two', 'Two', ['b']))
            ->authorize([]);
        expect(property_exists(formWire($alone), 'steps'))->toBeFalse();
    });

    it('names every top-level field once', function (): void {
        plainForm()->field(Field::text('a'))->field(Field::text('b'))
            ->step(FormStep::of('one', 'One', ['a']))
            ->step(FormStep::of('two', 'Two', ['a']))
            ->toArray();
    })->throws(InvalidPayload::class, 'D123');
});

describe('answers', function (): void {
    it('builds a 422 body', function (): void {
        $error = ValidationError::of('name', 'Required.')->error('lines.0.sku', 'Required.')->error('name', 'Too short.')->message('Fix it.');
        expect(Spec::errors('validation-error', null, CanonicalJson::decode(CanonicalJson::encode($error))))->toBe([])
            ->and($error->pageErrors())->toBe(['name' => 'Required. Too short.', 'lines.0.sku' => 'Required.']);
    });

    it('refuses a 422 body without errors or with a bracket key', function (ValidationError $error): void {
        $error->toArray();
    })->throws(InvalidPayload::class)->with([
        'empty' => [new ValidationError],
        'bracket key' => [ValidationError::of('items[0]', 'x')],
        'empty message' => [ValidationError::of('a', '')],
    ]);

    it('sends a created secret once and never dumps it', function (): void {
        $answer = SaveResponse::created()->model(FormModel::of(5)->label('Key 5'))->secret(CreatedSecret::of('API key', 'example-shown-once'))->redirectTo('/keys/5');
        $wire = CanonicalJson::decode(CanonicalJson::encode($answer->toArray()));
        expect($answer)->not->toBeInstanceOf(JsonSerializable::class);
        expect(Spec::errors('form', 'saveResponse', $wire))->toBe([])
            ->and($wire->secret->value)->toBe('example-shown-once')
            ->and($answer->hasSecret())->toBeTrue()
            ->and(print_r($answer, true))->not->toContain('example-shown')
            ->and(var_export(CreatedSecret::of('k', 'example-zz'), true))->not->toContain('example-zz');
    });

    it('refuses a created secret with spaces or a model without a label', function (Closure $build): void {
        $build();
    })->throws(InvalidArgumentException::class)->with([
        fn () => CreatedSecret::of('k', 'has space'),
        fn () => CreatedSecret::of('k', ''),
        fn () => SaveResponse::created()->model(FormModel::of(1)),
        fn () => SaveResponse::created()->redirectTo('https://example.test/x'),
    ]);
});

describe('review fixes', function (): void {
    it('refuses a gated field sent on its own', function (Field $field): void {
        $field->authorize([])->toArray();
    })->throws(InvalidPayload::class, 'hidden from this actor')->with([
        'can' => [Field::text('a')->can('hr')],
        'visibleIf' => [Field::text('a')->visibleIf(false)],
    ]);

    it('fails on its own while the gate is unresolved', function (): void {
        Field::text('a')->can('hr')->toArray();
    })->throws(UnresolvedPermission::class);

    it('refuses a non-geographic phone inside a group or repeater (D114)', function (string $type): void {
        $child = Field::phone('tel');
        $form = $type === 'group'
            ? plainForm()->field(Field::group('c', [$child]))->value('c', ['tel' => ['country' => null, 'number' => '+80012345678']])
            : plainForm()->field(Field::repeater('c', [$child]))->value('c', [['tel' => ['country' => null, 'number' => '+80012345678']]]);
        $form->toArray();
    })->throws(InvalidPayload::class, 'D114')->with(['group', 'repeater']);

    it('takes upload values of the upload shape only (D69)', function (mixed $value, bool $multiple): void {
        $field = Field::file('doc')->existing([Media::of(1, '/m/1')]);
        plainForm()->field($multiple ? $field->multiple() : $field)->value('doc', $value)->toArray();
    })->throws(InvalidPayload::class, 'D69')->with([
        'bare id' => [99, false],
        'bare string' => ['99', false],
        'nested list' => [[[['id' => 1]]], true],
        'extra member' => [['id' => 1, 'url' => '/other/secret.pdf'], false],
        'other member' => [['uuid' => 1], false],
        'object of items' => [['a' => ['id' => 1]], false],
        'list on a single file' => [[['id' => 1]], false],
        'malformed token' => [['token' => 'short'], false],
        'single item on a list' => [['id' => 1], true],
        'token twice' => [[['token' => 'tmp.example.upload-0001'], ['token' => 'tmp.example.upload-0001']], true],
        'twice' => [[['id' => 1], ['id' => 1]], true],
    ]);

    it('refuses upload items outside the token and id rules (D69)', function (string $type, mixed $value): void {
        $field = $type === 'gallery' ? Field::mediaGallery('doc', 'docs')->existing([Media::of(1, '/m/1')]) : Field::file('doc')->multiple()->existing([Media::of(1, '/m/1')]);
        expect(fn () => plainForm()->field($field)->value('doc', $value)->toArray())->toThrow(InvalidPayload::class, 'D69');
    })->with([
        'token of 21' => ['file', [['token' => str_repeat('a', 21)]]],
        'token of 257' => ['file', [['token' => str_repeat('a', 257)]]],
        'token with a newline' => ['file', [['token' => str_repeat('a', 22)."\n"]]],
        'token with a slash' => ['file', [['token' => str_repeat('a', 21).'/']]],
        'number token' => ['file', [['token' => 12345]]],
        'id and token' => ['file', [['id' => 1, 'token' => str_repeat('a', 22)]]],
        'null item' => ['file', [null]],
        'same id as text' => ['file', [['id' => 1], ['id' => '1']]],
        'bare item on a gallery' => ['gallery', ['id' => 1]],
        'over 1000' => ['file', array_map(static fn (int $i): array => ['token' => sprintf('tmp.example.upload-%04d', $i)], range(1, 1001))],
    ]);

    it('takes a gallery of kept media and tokens, and 1000 items without maxFiles (D69)', function (): void {
        $gallery = Field::mediaGallery('doc', 'docs')->existing([Media::of(1, '/m/1')]);
        expect(formWire(plainForm()->field($gallery)->value('doc', [['id' => 1], ['token' => 'tmp.example.upload-0001']]))->values->doc)->toHaveCount(2);
        $many = array_map(static fn (int $i): array => ['token' => sprintf('tmp.example.upload-%04d', $i)], range(1, 1000));
        expect(plainForm()->field(Field::file('doc')->multiple())->value('doc', $many)->toArray()['values'])->not->toBeNull();
    });

    it('still refuses secret-looking names around upload values', function (): void {
        $token = ['token' => 'tmp.example.upload-0001'];
        expect(fn () => plainForm()->field(Field::file('upload_token'))->value('upload_token', $token)->toArray())->toThrow(InvalidPayload::class)
            ->and(fn () => plainForm()->field(Field::text('doc'))->value('doc', $token)->toArray())->toThrow(InvalidPayload::class);
    });

    it('redacts kept upload tokens in dumps (D69 item 5)', function (): void {
        $form = plainForm()->field(Field::file('doc')->multiple())->value('doc', [['token' => 'tmp.example.upload-0001']]);
        expect(print_r($form, true))->not->toContain('tmp.example.upload-0001');
    });

    it('caps upload values at maxFiles (D69)', function (): void {
        $field = Field::file('doc')->multiple()->maxFiles(1)->existing([Media::of(1, '/m/1'), Media::of(2, '/m/2')]);
        expect(fn () => plainForm()->field($field)->value('doc', [['id' => 1], ['id' => 2]])->toArray())->toThrow(InvalidPayload::class, 'more items');
    });

    it('keeps upload tokens on the 303 of a failed submit (D69 item 9)', function (): void {
        $field = Field::file('doc')->multiple()->existing([Media::of(1, '/m/1')]);
        $wire = formWire(plainForm()->field($field)->value('doc', [['id' => 1], ['token' => 'tmp.example.upload-0001']]));
        expect($wire->values->doc[1]->token)->toBe('tmp.example.upload-0001')
            ->and(formWire(plainForm()->field(Field::file('doc'))->value('doc', ['token' => 'tmp.example.upload-0002']))->values->doc->token)->toBe('tmp.example.upload-0002');
    });

    it('sends kept media', function (): void {
        $field = Field::file('doc')->multiple()->existing([Media::of(1, '/m/1'), Media::of('b', '/m/b')]);
        $wire = formWire(plainForm()->field($field)->value('doc', [['id' => 1], ['id' => 'b']]));
        expect($wire->values->doc)->toHaveCount(2);
    });

    it('refuses fields without their required key', function (Field $field): void {
        expect($field->problem())->toContain('needs');
    })->with([
        'select' => [Field::of(FieldType::Select, 'a')],
        'radio' => [Field::of(FieldType::Radio, 'a')],
        'async' => [Field::of(FieldType::AsyncSelect, 'a')],
        'component' => [Field::of(FieldType::Component, 'a')],
    ]);

    it('honours notSecret on a nested child, and still scans the rest', function (): void {
        $form = plainForm()->field(Field::group('c', [Field::number('token_count')->notSecret(), Field::keyValue('meta')]))
            ->value('c', ['token_count' => 5]);
        expect(formWire($form)->values->c->token_count)->toBe(5);
        plainForm()->field(Field::group('c', [Field::number('token_count')->notSecret(), Field::keyValue('meta')]))
            ->value('c', ['token_count' => 5, 'meta' => ['api_key' => 'x']])->toArray();
    })->throws(InvalidPayload::class, '`c.meta.api_key` looks like a secret');

    it('refuses a confirmation or a value attribute on a masked field (D113)', function (Field $field): void {
        $field->toArray();
    })->throws(InvalidPayload::class)->with([
        'confirmation' => [Field::text('note')->masked(Mask::full())->confirmation()],
        'value attr' => [Field::text('note')->masked(Mask::full())->attr('value', 'raw')],
    ]);

    it('leaves out a rule list emptied by a hidden field', function (): void {
        $form = plainForm()->field(Field::number('salary')->can('hr'))->field(Field::number('bonus')->rules(['min:0', 'max:5'])->rules(['lte:salary']))->authorize([]);
        expect(property_exists(formWire($form)->fields[0], 'rules'))->toBeFalse();
    });

    it('refuses a revealing rule whoever looks', function (): void {
        plainForm()->field(Field::text('email')->can('hr'))->field(Field::text('login')->rules(['exists:users,email']))->authorize([])->toArray();
    })->throws(InvalidPayload::class, 'reveals data');

    it('refuses two existing media of one id', function (): void {
        Field::file('a')->multiple()->existing([Media::of(1, '/m/1'), Media::of('1', '/m/2')])->toArray();
    })->throws(InvalidPayload::class, 'share an id');
});
