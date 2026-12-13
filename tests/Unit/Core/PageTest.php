<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\Robots;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableMeta;

function pageWire(array $props): object
{
    $decoded = CanonicalJson::decode(CanonicalJson::encode($props));
    assert($decoded instanceof stdClass);

    return $decoded;
}

it('sends a form page and puts an auth preset in the auth layout (D18)', function (): void {
    $page = Page::form(AuthForms::login());
    expect($page->component())->toBe('Xitekit')
        ->and($page->layoutKind())->toBe(LayoutKind::Auth);
    expect(fn () => $page->shared(SharedProps::guest('en'))->toProps())->toThrow(InvalidPayload::class, 'no dictionary row');
    $labelled = SharedProps::guest('en')->translation('auth.field.email', 'Email')->translation('auth.field.password', 'Password')->translation('auth.field.remember', 'Remember me');
    $wire = pageWire($page->shared($labelled)->toProps());
    expect($wire->schema->preset)->toBe('auth.login')
        ->and($wire->xk->layout->kind)->toBe('auth')
        ->and(isset($wire->data))->toBeFalse();
    $app = $labelled->layout(Layout::of(LayoutKind::App));
    expect(pageWire($page->shared($app)->toProps())->xk->layout->kind)->toBe('auth');
});

it('sends data on table pages only', function (): void {
    $table = Table::make('items')->column(Column::text('name'))->authorize([]);
    $data = TableData::of([], TableMeta::paginate(1, 25, 0));
    expect(array_keys(Page::table($table, $data)->toProps()))->toBe(['schema', 'data']);
    $dashboard = Dashboard::make('home')->authorize([]);
    expect(array_keys(Page::dashboard($dashboard)->toProps()))->toBe(['schema']);
});

it('reloads only data and errors (D33)', function (): void {
    $table = Table::make('items')->column(Column::text('name'))->authorize([]);
    $page = Page::table($table, TableData::of([], TableMeta::paginate(1, 25, 0)));
    $partial = $page->partial(['data']);
    expect(array_keys($partial))->toBe(['data', 'errors'])
        ->and($partial['errors'])->toEqual(new stdClass);
    expect(fn () => $page->partial(['schema']))->toThrow(InvalidPayload::class, 'not `schema`')
        ->and(fn () => $page->partial([]))->toThrow(InvalidPayload::class)
        ->and(fn () => Page::dashboard(Dashboard::make('home')->authorize([]))->partial(['data']))->toThrow(InvalidPayload::class, 'only a table page');
    expect(array_keys(Page::dashboard(Dashboard::make('home')->authorize([]))->partial(['data', 'errors'])))->toBe(['errors']);
});

it('drops error keys of inputs the actor is not sent (§6a.6)', function (): void {
    $form = Form::make('profile', '/_xk/form/profile')
        ->field(Field::text('name'))
        ->field(Field::text('salary')->can('people.salary'))
        ->authorize([]);
    $page = Page::form($form)->errors(['name' => 'Too long.', 'salary' => 'Too high.', 'salary_confirmation' => 'No match.']);
    expect($page->sentErrors())->toBe(['name' => 'Too long.'])
        ->and(pageWire($page->toProps())->errors)->toEqual((object) ['name' => 'Too long.']);
});

it('refuses a broken page', function (Closure $page, string $message): void {
    expect(fn () => $page()->toProps())->toThrow(InvalidPayload::class, $message);
})->with([
    'bad error key' => [fn () => Page::dashboard(Dashboard::make('home')->authorize([]))->errors(['items[0]' => 'x']), 'dotted path'],
    'empty message' => [fn () => Page::dashboard(Dashboard::make('home')->authorize([]))->errors(['name' => '']), 'has no message'],
    'indexed auth page' => [fn () => Page::form(AuthForms::login())->head(Head::make()->robots(Robots::Index)), 'robots'],
]);

it('lays the page head over the shared one and sends its chrome (D125)', function (): void {
    $shared = SharedProps::guest('en')->head(Head::make()->appName('Acme'));
    $wire = pageWire(Page::dashboard(Dashboard::make('home')->authorize([]))->head(Head::make()->title('Key figures'))->shared($shared)->toProps());
    expect($wire->xk->head->appName)->toBe('Acme')->and($wire->xk->head->title)->toBe('Key figures');
});
