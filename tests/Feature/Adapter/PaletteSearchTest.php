<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Xite\Xitekit\Core\Palette\PaletteModule;
use Xite\Xitekit\Core\Palette\PaletteResponse;
use Xite\Xitekit\Core\Palette\PaletteResult;
use Xite\Xitekit\Core\Palette\PaletteSettings;
use Xite\Xitekit\Laravel\CursorLifetime;
use Xite\Xitekit\Laravel\PaletteSearch;
use Xite\Xitekit\Laravel\Sealing;

function paletteStore(): Store
{
    $store = new Store('case', new ArraySessionHandler(10));
    Sealing::endLogin($store);

    return $store;
}

function paletteCall(Store $store, string $query, int $id = 7): Request
{
    $request = Request::create('/_xk/palette?'.$query);
    $request->headers->set('X-Xitekit', '1');
    $request->setLaravelSession($store);
    $request->setUserResolver(fn () => new GenericUser(['id' => $id]));

    return $request;
}

function itemsModule(string ...$ids): PaletteModule
{
    return PaletteModule::make('items', 'Items')->result(...array_map(static fn (string $id): PaletteResult => PaletteResult::link($id, "Item {$id}", "/items/{$id}"), $ids));
}

/** The cursor of the `items` module answered for `$query`. */
function firstCursor(Store $store, string $query = 'q=bolt', ?CursorLifetime $lifetime = null): string
{
    $search = PaletteSearch::request(paletteCall($store, $query), PaletteSettings::search(), $lifetime);
    $answer = json_decode((string) $search?->answer(PaletteResponse::empty()->module($search->nextPage(itemsModule('1', '2'), '2')))->getContent(), true);

    return $answer['modules'][0]['cursor'];
}

beforeEach(function (): void {
    $this->travelTo('2026-12-04 12:00:00');
});

it('refuses a call without the header or under Inertia', function (): void {
    $plain = paletteCall(paletteStore(), 'q=bolt');
    $plain->headers->remove('X-Xitekit');
    $inertia = paletteCall(paletteStore(), 'q=bolt');
    $inertia->headers->set('X-Inertia', 'true');
    expect(fn () => PaletteSearch::request($plain, PaletteSettings::search()))->toThrow(BadRequestHttpException::class)
        ->and(fn () => PaletteSearch::request($inertia, PaletteSettings::search()))->toThrow(BadRequestHttpException::class);
});

it('reads no search outside the contract or while search is off', function (string $query): void {
    expect(PaletteSearch::request(paletteCall(paletteStore(), $query), PaletteSettings::search()))->toBeNull();
})->with(['', 'q=a', 'q=%20%20', 'q=%01ab', 'q=bolt&module=items', 'q=bolt&cursor=abc', 'q=bolt&module=items&cursor=abc']);

it('answers nothing while search is off and empty answers are no-store', function (): void {
    expect(PaletteSearch::request(paletteCall(paletteStore(), 'q=bolt'), PaletteSettings::off()))->toBeNull()
        ->and(PaletteSearch::empty()->headers->get('Cache-Control'))->toBe('no-store')
        ->and(PaletteSearch::empty()->getContent())->toBe('{"modules":[]}');
});

it('opens a cursor only for its actor, login, module, term and lifetime', function (): void {
    $store = paletteStore();
    $cursor = firstCursor($store);
    $next = PaletteSearch::request(paletteCall($store, 'q=bolt&module=items&cursor='.$cursor), PaletteSettings::search());
    expect($next?->wants('items'))->toBeTrue()
        ->and($next?->wants('other'))->toBeFalse()
        ->and($next?->after('items'))->toBe('2')
        ->and($next?->after('other'))->toBeNull()
        ->and(print_r($next, true))->not->toContain('bolt');
    $open = fn (Store $store, string $query, int $id = 7) => PaletteSearch::request(paletteCall($store, $query, $id), PaletteSettings::search());
    expect($open($store, 'q=bolt&module=items&cursor='.$cursor, 8))->toBeNull()
        ->and($open($store, 'q=olt&module=items&cursor='.$cursor))->toBeNull()
        ->and($open($store, 'q=Bolt&module=items&cursor='.$cursor))->toBeNull()
        ->and($open($store, 'q=bolt&module=other&cursor='.$cursor))->toBeNull()
        ->and($open($store, 'q=bolt&module=items&cursor='.$cursor.'x'))->toBeNull();
    $this->travel(59)->minutes();
    expect($open($store, 'q=bolt&module=items&cursor='.$cursor))->not->toBeNull();
    $this->travel(1)->minutes();
    expect($open($store, 'q=bolt&module=items&cursor='.$cursor))->toBeNull();
    $fresh = firstCursor($store);
    Sealing::endLogin($store);
    expect($open($store, 'q=bolt&module=items&cursor='.$fresh))->toBeNull();
});

it('honours a shorter cursor lifetime', function (): void {
    $store = paletteStore();
    $lifetime = CursorLifetime::minutes(30);
    $cursor = firstCursor($store, 'q=bolt', $lifetime);
    $this->travel(31)->minutes();
    expect(PaletteSearch::request(paletteCall($store, 'q=bolt&module=items&cursor='.$cursor), PaletteSettings::search(), $lifetime))->toBeNull();
});

it('keeps only the asked module on a next page and refuses cursors it did not seal', function (): void {
    $store = paletteStore();
    $next = PaletteSearch::request(paletteCall($store, 'q=bolt&module=items&cursor='.firstCursor($store)), PaletteSettings::search());
    assert($next instanceof PaletteSearch);
    $answer = $next->answer(PaletteResponse::empty()->module(itemsModule('3'), PaletteModule::make('other', 'Other')->result(PaletteResult::link('9', 'Nine', '/other/9'))));
    expect(json_decode((string) $answer->getContent(), true)['modules'])->toHaveCount(1)
        ->and($answer->headers->get('Cache-Control'))->toBe('no-store')
        ->and(fn () => $next->answer(PaletteResponse::empty()->module(itemsModule('3')->cursor('handmade'))))->toThrow(LogicException::class)
        ->and(fn () => $next->nextPage(itemsModule('3'), ''))->toThrow(LogicException::class);
});

it('pages nothing without a per-login secret', function (): void {
    $bare = new Store('case', new ArraySessionHandler(10));
    $search = PaletteSearch::request(paletteCall($bare, 'q=bolt'), PaletteSettings::search());
    assert($search instanceof PaletteSearch);
    $wire = json_decode((string) $search->answer(PaletteResponse::empty()->module($search->nextPage(itemsModule('1'), '1')))->getContent(), true);
    expect($wire['modules'][0])->not->toHaveKey('cursor');
});
