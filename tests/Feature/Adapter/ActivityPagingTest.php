<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Xite\Xitekit\Core\Detail\ActivityBlock;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Laravel\ActivityCursor;
use Xite\Xitekit\Laravel\ActivityPaging;
use Xite\Xitekit\Laravel\CursorLifetime;
use Xite\Xitekit\Laravel\Sealing;

/** A signed-in request of user `$id` in login session `$store`, with `$query`. */
function activityRequest(Store $store, int $id = 7, string $query = ''): Request
{
    $request = Request::create('/_xk/detail/items.show/12/activity/history'.($query === '' ? '' : '?'.$query));
    $request->headers->set('X-Xitekit', '1');
    $request->setLaravelSession($store);
    $request->setUserResolver(fn () => new GenericUser(['id' => $id]));

    return $request;
}

function signedInStore(): Store
{
    $store = new Store('case', new ArraySessionHandler(10));
    Sealing::endLogin($store);

    return $store;
}

/**
 * Entries `$count` down to 1, newest first, keyset = number; `$hidden` numbers are hidden.
 *
 * @param  list<int>  $hidden
 */
function activityLoader(int $count, array $hidden = [], ?int &$calls = null): Closure
{
    $calls = 0;

    return static function (?string $after, int $limit) use ($count, $hidden, &$calls): array {
        $calls++;
        $out = [];
        for ($n = $after === null ? $count : (int) $after - 1; $n >= 1 && count($out) < $limit; $n--) {
            $entry = ActivityEntry::make('2026-11-01T09:00:00Z', "Entry {$n}");
            $out[] = [(string) $n, in_array($n, $hidden, true) ? $entry->visibleIf(false) : $entry];
        }

        return $out;
    };
}

function historyPaging(Request $request, string $record = '12', string $block = 'history'): ActivityPaging
{
    return ActivityPaging::for($request, $record, $block, "/_xk/detail/items.show/{$record}/activity/{$block}")->pageSize(2);
}

/** @return array{items: list<array<string, string>>, cursor: ?string} */
function pageOf(ActivityPaging $paging, Request $request, Closure $load): array
{
    $answer = $paging->answer(ActivityPaging::request($request), true, $load);
    expect($answer->headers->get('Cache-Control'))->toBe('no-store');

    return json_decode((string) $answer->getContent(), true);
}

function texts(array $page): array
{
    return array_column($page['items'], 'text');
}

beforeEach(function (): void {
    $this->travelTo('2026-12-04 12:00:00');
});

it('pages a block with a cursor that continues after the last entry sent', function (): void {
    $store = signedInStore();
    $block = historyPaging(activityRequest($store))->block(ActivityBlock::make('history')->title('History'), activityLoader(5))->toWire();
    expect(array_column($block['items'], 'text'))->toBe(['Entry 5', 'Entry 4'])
        ->and($block['url'])->toBe('/_xk/detail/items.show/12/activity/history');
    $page = pageOf(historyPaging(activityRequest($store)), activityRequest($store, query: 'cursor='.$block['cursor']), activityLoader(5));
    expect(texts($page))->toBe(['Entry 3', 'Entry 2']);
    $last = pageOf(historyPaging(activityRequest($store)), activityRequest($store, query: 'cursor='.$page['cursor']), activityLoader(5));
    expect(texts($last))->toBe(['Entry 1'])->and($last['cursor'])->toBeNull();
});

it('opens a cursor only for its actor, login, record, block and lifetime', function (): void {
    $store = signedInStore();
    $cursor = historyPaging(activityRequest($store))->block(ActivityBlock::make('history'), activityLoader(5))->toWire()['cursor'];
    $end = ['items' => [], 'cursor' => null];
    $with = fn (Store $store, int $id = 7) => activityRequest($store, $id, 'cursor='.$cursor);
    expect(pageOf(historyPaging(activityRequest(signedInStore(), 8)), $with($store, 8), activityLoader(5)))->toBe($end)
        ->and(pageOf(historyPaging(activityRequest($store), '13'), $with($store), activityLoader(5)))->toBe($end)
        ->and(pageOf(historyPaging(activityRequest($store), '12', 'notes'), $with($store), activityLoader(5)))->toBe($end)
        ->and(pageOf(historyPaging(activityRequest($store)), activityRequest($store, query: 'cursor=v1.forged0000'), activityLoader(5)))->toBe($end);
    $other = new Store('case', new ArraySessionHandler(10));
    $other->put('xitekit.login_secret', $store->get('xitekit.login_secret'));
    Sealing::endLogin($store);
    expect(pageOf(historyPaging(activityRequest($store)), $with($store), activityLoader(5)))->toBe($end)
        ->and(texts(pageOf(historyPaging(activityRequest($other)), $with($other), activityLoader(5))))->toBe(['Entry 3', 'Entry 2']);
    $this->travel(59)->minutes();
    expect(texts(pageOf(historyPaging(activityRequest($other)), $with($other), activityLoader(5))))->toBe(['Entry 3', 'Entry 2']);
    $this->travel(1)->minutes();
    expect(pageOf(historyPaging(activityRequest($other)), $with($other), activityLoader(5)))->toBe($end);
});

it('honours a shorter cursor lifetime and refuses one over a day (D161)', function (): void {
    $store = signedInStore();
    $paging = fn () => historyPaging(activityRequest($store))->cursorLifetime(CursorLifetime::minutes(30));
    $cursor = $paging()->block(ActivityBlock::make('history'), activityLoader(5))->toWire()['cursor'];
    $this->travel(29)->minutes();
    expect(texts(pageOf($paging(), activityRequest($store, query: 'cursor='.$cursor), activityLoader(5))))->toBe(['Entry 3', 'Entry 2']);
    $this->travel(2)->minutes();
    expect(pageOf($paging(), activityRequest($store, query: 'cursor='.$cursor), activityLoader(5))['items'])->toBe([])
        ->and(fn () => CursorLifetime::minutes(1441))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CursorLifetime::minutes(0))->toThrow(InvalidArgumentException::class);
});

it('skips hidden entries and stops after the load budget with a cursor after the last scanned', function (): void {
    $store = signedInStore();
    $block = historyPaging(activityRequest($store))->block(ActivityBlock::make('history'), activityLoader(6, [5, 4]))->toWire();
    expect(array_column($block['items'], 'text'))->toBe(['Entry 6', 'Entry 3']);
    $calls = 0;
    $sparse = historyPaging(activityRequest($store))->block(ActivityBlock::make('history'), activityLoader(100, range(1, 99), $calls))->toWire();
    expect(array_column($sparse['items'], 'text'))->toBe(['Entry 100'])
        ->and($calls)->toBe(ActivityPaging::MAX_LOADS)
        ->and($sparse['cursor'] ?? null)->toBeString();
});

it('pages nothing without a per-login secret and refuses calls without the header', function (): void {
    $bare = new Store('case', new ArraySessionHandler(10));
    $block = historyPaging(activityRequest($bare))->block(ActivityBlock::make('history'), activityLoader(5))->toWire();
    expect(array_column($block['items'], 'text'))->toBe(['Entry 5', 'Entry 4'])
        ->and($block)->not->toHaveKey('cursor');
    $plain = activityRequest($bare);
    $plain->headers->remove('X-Xitekit');
    $inertia = activityRequest($bare);
    $inertia->headers->set('X-Inertia', 'true');
    expect(fn () => ActivityPaging::request($plain))->toThrow(BadRequestHttpException::class)
        ->and(fn () => ActivityPaging::request($inertia))->toThrow(BadRequestHttpException::class)
        ->and(print_r(ActivityPaging::request(activityRequest($bare, query: 'cursor=abcdef')), true))->not->toContain('abcdef')
        ->and(fn () => ActivityPaging::for(activityRequest($bare), '12', 'history', '/items/12/history'))->toThrow(InvalidArgumentException::class);
    $hidden = historyPaging(activityRequest($bare))->answer(new ActivityCursor(null), false, activityLoader(5));
    expect($hidden->getStatusCode())->toBe(404)->and($hidden->getContent())->toBe('');
});

it('ends at a short batch without another loader call', function (): void {
    $store = signedInStore();
    $calls = 0;
    $block = historyPaging(activityRequest($store))->block(ActivityBlock::make('history'), activityLoader(2, [], $calls))->toWire();
    expect(array_column($block['items'], 'text'))->toBe(['Entry 2', 'Entry 1'])
        ->and($block)->not->toHaveKey('cursor')
        ->and($calls)->toBe(1);
    $hidden = historyPaging(activityRequest($store))->block(ActivityBlock::make('history'), activityLoader(2, [1, 2], $calls))->toWire();
    expect($hidden['items'] ?? [])->toBe([])->and($hidden)->not->toHaveKey('cursor')->and($calls)->toBe(1);
});
