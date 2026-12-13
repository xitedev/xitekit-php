<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormModel;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Laravel\ChildRef;
use Xite\Xitekit\Laravel\ParentCheck;
use Xite\Xitekit\Laravel\ParentContext;
use Xite\Xitekit\Laravel\ParentHandles;

/** A request of `$user` in login session `$store`, with the handles in `X-Xitekit-Parent`. */
function parentRequest(Store $store, ?GenericUser $user, string ...$handles): Request
{
    $request = Request::create('/_xk/form/teams.create');
    if ($handles !== []) {
        $request->headers->set('X-Xitekit-Parent', $handles);
    }
    $request->setLaravelSession($store);
    $request->setUserResolver(fn () => $user);

    return $request;
}

/** The item form: a team field with `create` and `edit` refs; with `$key`, editing that item. */
function itemForm(int|string|null $key = 7): Form
{
    $form = Form::make('items.edit', '/_xk/form/items.edit')
        ->field(Field::asyncSelect('team_id', 'team_id')
            ->create(FormRef::to('teams.create'))
            ->edit(FormRef::to('teams.create')));

    return $key === null ? $form : $form->model(FormModel::of($key)->label('Item'));
}

/** @return array{create: string, edit: string} */
function handlesOf(Form $form): array
{
    $refs = $form->fieldNamed('team_id')?->formRefs() ?? [];

    return [
        'create' => (string) ($refs['create']->toArray()['parent'] ?? ''),
        'edit' => (string) ($refs['edit']->toArray()['parent'] ?? ''),
    ];
}

function resolvedBy(Request $request, bool $hasKey, ?Closure $reach = null, string $child = 'teams.create'): ParentCheck
{
    return ParentHandles::resolve($request, $child, $hasKey, $reach ?? fn (ParentContext $context): bool => true);
}

beforeEach(function (): void {
    $this->store = new Store('case', new ArraySessionHandler(10));
    $this->alice = new GenericUser(['id' => 1]);
});

it('seals one handle per ref, bound to the form, field, ref, child, record and depth (D73)', function (): void {
    $form = ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm());
    $handles = handlesOf($form);
    expect($handles['create'])->toMatch('/^[A-Za-z0-9_-]{22,256}$/')
        ->and($handles['create'])->not->toBe($handles['edit'])
        ->and($handles['create'])->not->toContain('items')->not->toContain('team');
    $created = resolvedBy(parentRequest($this->store, $this->alice, $handles['create']), false)->context;
    expect($created)->toEqual(new ParentContext('items.edit', 'team_id', ChildRef::Create, 'teams.create', Key::of(7), 1));
    $edited = resolvedBy(parentRequest($this->store, $this->alice, $handles['edit']), true)->context;
    expect($edited?->ref)->toBe(ChildRef::Edit)
        ->and($edited?->allowsKey(true))->toBeTrue()
        ->and($created?->allowsKey(true))->toBeFalse()
        ->and($created?->allowsKey(false))->toBeTrue();
    $stringKey = handlesOf(ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm('ord-9')));
    expect(resolvedBy(parentRequest($this->store, $this->alice, $stringKey['create']), false)->context?->parentKey?->value)->toBe('ord-9');
    $creating = handlesOf(ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm(null)));
    expect(resolvedBy(parentRequest($this->store, $this->alice, $creating['create']), false)->context?->parentKey)->toBeNull();
});

it('gives every load of a form that creates its own handle', function (): void {
    $one = handlesOf(ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm(null)));
    $two = handlesOf(ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm(null)));
    expect($one['create'])->not->toBe($two['create']);
});

it('refuses every handle that does not belong, alike (D73 item 7)', function (): void {
    $handles = handlesOf(ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm()));
    $create = $handles['create'];
    $tampered = substr($create, 0, -3).($create[-3] === 'A' ? 'B' : 'A').substr($create, -2);
    $refused = [
        'tampered' => resolvedBy(parentRequest($this->store, $this->alice, $tampered), false),
        'malformed' => resolvedBy(parentRequest($this->store, $this->alice, 'x'), false),
        'forged' => resolvedBy(parentRequest($this->store, $this->alice, 'forged-parent-handle-AAAAAAAAAAAA'), false),
        'padded' => resolvedBy(parentRequest($this->store, $this->alice, $create.'='), false),
        'twice' => resolvedBy(parentRequest($this->store, $this->alice, $create, $create), false),
        'other child' => resolvedBy(parentRequest($this->store, $this->alice, $create), false, null, 'regions.create'),
        'create with key' => resolvedBy(parentRequest($this->store, $this->alice, $create), true),
        'edit without key' => resolvedBy(parentRequest($this->store, $this->alice, $handles['edit']), false),
        'empty' => resolvedBy(parentRequest($this->store, $this->alice, ''), false),
        'forged first, then valid' => resolvedBy(parentRequest($this->store, $this->alice, 'forged-parent-handle-AAAAAAAAAAAA', $create), false),
        'same id, other user class' => resolvedBy(parentRequest($this->store, new class(['id' => 1]) extends GenericUser {}, $create), false),
        'no actor' => resolvedBy(parentRequest($this->store, null, $create), false),
        'parent throws 404' => resolvedBy(parentRequest($this->store, $this->alice, $create), false, fn (): bool => throw new NotFoundHttpException),
        'parent throws 403' => resolvedBy(parentRequest($this->store, $this->alice, $create), false, fn (): bool => throw new AuthorizationException),
        'call, parent out of reach' => ParentHandles::resolveCall(parentRequest($this->store, $this->alice, $create), 'teams.create', fn (): bool => false),
        'string id' => resolvedBy(parentRequest($this->store, new GenericUser(['id' => '1']), $create), false),
        'other login session' => resolvedBy(parentRequest(new Store('case', new ArraySessionHandler(10)), $this->alice, $create), false),
        'parent out of reach' => resolvedBy(parentRequest($this->store, $this->alice, $create), false, fn (): bool => false),
    ];
    foreach ($refused as $why => $check) {
        expect($check->isRefused())->toBeTrue($why)->and($check->context)->toBeNull($why);
    }
    expect(resolvedBy(parentRequest($this->store, new GenericUser(['id' => 2]), $create), false)->isRefused())->toBeTrue()
        ->and(ParentHandles::resolveCall(parentRequest($this->store, $this->alice, $create), 'teams.create', fn (): bool => true)->context)->not->toBeNull()
        ->and(ParentHandles::resolveCall(parentRequest($this->store, $this->alice, $handles['edit']), 'teams.create', fn (): bool => true)->context)->not->toBeNull()
        ->and(ParentHandles::resolveCall(parentRequest($this->store, $this->alice, $create), 'regions.create', fn (): bool => true)->isRefused())->toBeTrue();
});

it('refuses a handle on a call without a session', function (): void {
    $request = Request::create('/_xk/form/teams.create');
    $request->headers->set('X-Xitekit-Parent', 'forged-parent-handle-AAAAAAAAAAAA');
    $request->setUserResolver(fn () => $this->alice);
    expect(resolvedBy($request, false)->isRefused())->toBeTrue()
        ->and(resolvedBy(parentRequest($this->store, $this->alice), false)->isAbsent())->toBeTrue();
});

it('asks the parent only once the handle holds', function (): void {
    $asked = false;
    resolvedBy(parentRequest($this->store, $this->alice, 'forged-parent-handle-AAAAAAAAAAAA'), false, function () use (&$asked): bool {
        $asked = true;

        return true;
    });
    expect($asked)->toBeFalse();
});

it('ends every handle at each sign-in and sign-out', function (): void {
    $store = app('session.store');
    $handles = handlesOf(ParentHandles::issue(parentRequest($store, $this->alice), itemForm()));
    expect(resolvedBy(parentRequest($store, $this->alice, $handles['create']), false)->context)->not->toBeNull();
    event(new Login('web', $this->alice, false));
    expect(resolvedBy(parentRequest($store, $this->alice, $handles['create']), false)->isRefused())->toBeTrue();
    $again = handlesOf(ParentHandles::issue(parentRequest($store, $this->alice), itemForm()));
    event(new Logout('web', $this->alice));
    expect(resolvedBy(parentRequest($store, $this->alice, $again['create']), false)->isRefused())->toBeTrue();
});

it('counts the depth and drops the refs at depth 3 (D73 item 2)', function (): void {
    $request = parentRequest($this->store, $this->alice);
    $form = Form::make('teams.create', '/_xk/form/teams.create')
        ->field(Field::asyncSelect('team_id', 'team_id')->create(FormRef::to('teams.create'))->edit(FormRef::to('teams.create')));
    for ($depth = 1; $depth <= ParentHandles::MAX_DEPTH; $depth++) {
        $opened = $depth === 1 ? null : $context;
        $handle = handlesOf(ParentHandles::issue($depth === 1 ? $request : parentRequest($this->store, $this->alice, 'any-handle-sent-here-xx'), $form, $opened))['create'];
        $context = resolvedBy(parentRequest($this->store, $this->alice, $handle), false)->context;
        expect($context?->depth)->toBe($depth);
    }
    $last = ParentHandles::issue(parentRequest($this->store, $this->alice, 'any-handle-sent-here-xx'), $form, $context);
    expect($last->fieldNamed('team_id')?->formRefs())->toBe([]);
});

it('refuses to build a child as a root, or a binding a handle cannot hold', function (): void {
    expect(fn () => ParentHandles::issue(parentRequest($this->store, $this->alice, 'any-handle-sent-here-xx'), itemForm()))->toThrow(LogicException::class)
        ->and(fn () => ParentHandles::issue(parentRequest($this->store, null), itemForm()))->toThrow(LogicException::class)
        ->and(fn () => ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm(str_repeat('k', 150))))->toThrow(LogicException::class);
    $handle = handlesOf(ParentHandles::issue(parentRequest($this->store, $this->alice), itemForm()))['create'];
    $context = resolvedBy(parentRequest($this->store, $this->alice, $handle), false)->context;
    expect($context)->not->toBeNull()
        ->and(fn () => ParentHandles::issue(parentRequest($this->store, $this->alice, $handle), itemForm(), $context))->toThrow(LogicException::class, 'not resolved for this child form');
    $plain = Form::make('plain', '/_xk/form/plain')->field(Field::text('name'));
    expect(ParentHandles::issue(parentRequest($this->store, null), $plain))->toBe($plain);
});

it('answers refused calls alike and child saves with the model (D73 items 7, 8)', function (): void {
    expect(ParentHandles::refuseLoad()->getStatusCode())->toBe(404);
    $save = ParentHandles::refuseSave('teams.create');
    expect($save)->toBeInstanceOf(HttpResponseException::class)
        ->and($save->getResponse()->getStatusCode())->toBe(422)
        ->and($save->getResponse()->getContent())->toBe('{"errors":{"teams.create":["'.ParentHandles::REFUSED_MESSAGE.'"]}}');
    $saved = SaveResponse::created()->model(FormModel::of(3)->label('Team'));
    expect(ParentHandles::saved($saved))->toBe($saved)
        ->and(fn () => ParentHandles::saved(SaveResponse::created()))->toThrow(LogicException::class)
        ->and(fn () => ParentHandles::saved(SaveResponse::created()->model(FormModel::of(3))))->toThrow(LogicException::class);
});
