<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\Detail\ActivityBlock;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Core\Detail\ActivityPage;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * "Load more" of an activity block (D99, D157, D161): the embedded first page and
 * `GET {url}?cursor=`.
 *
 * The cursor is the handler's own keyset value (time and id) of the last entry sent, sealed
 * with AES-256-GCM under a key bound to the signed-in actor and the login session, with the
 * record, the block and the URL as associated data and its issue time under the MAC: it opens
 * only for the same actor, login session, record, block and URL, within its lifetime, and the
 * client never sees the keyset in clear.
 *
 * The loader `$load(?string $after, int $limit)` returns up to `$limit` entries of the record
 * older than the keyset value `$after` (null: from the newest), newest first by a stable key,
 * as a list of `[string $keyset, ActivityEntry $entry]` (keyset not empty, at most about 340
 * bytes); an empty list is the end. Filter in the query: load only what the actor may see,
 * inside the actor's scope. An entry still hidden (`visibleIf(false)`, or a `can()` resolved
 * with `authorize()`) is skipped and more are loaded in its place, at most
 * {@see MAX_LOADS} times per page.
 */
final class ActivityPaging
{
    /** Default entries per page, embedded or loaded. */
    public const int PAGE_SIZE = 20;

    /** Most loader calls for one page; past it the page goes out short with a cursor after the last entry scanned. */
    public const int MAX_LOADS = 10;

    private const string PURPOSE = 'xitekit activity cursor v2';

    private int $size = self::PAGE_SIZE;

    private CursorLifetime $lifetime;

    private function __construct(private readonly string $key, private readonly bool $canPage, private readonly string $aad, private readonly string $url)
    {
        $this->lifetime = CursorLifetime::default();
    }

    /**
     * Paging of block `$block` of record `$record` for the signed-in actor, loading older
     * entries from `$url` (a path under `/_xk/` without query, the same on the page and in the
     * endpoint). Use it on the page ({@see block()}) and in the endpoint ({@see answer()}) with
     * the same arguments. Without a per-login secret (none was minted at sign-in) the block
     * carries its first page only and the endpoint answers the end of the list.
     *
     * @throws LogicException without a signed-in actor, a session or `APP_KEY`
     * @throws InvalidArgumentException when `$url` is not a path under `/_xk/`
     */
    public static function for(Request $request, string $record, string $block, string $url): self
    {
        if (! Widget::isUrl($url)) {
            throw new InvalidArgumentException("activity paging: `{$url}` is not a path under /_xk/ for block `{$block}`");
        }
        $actor = Sealing::actorOf($request) ?? throw new LogicException('activity paging needs a signed-in actor with an int or string auth identifier');
        $secret = Sealing::loginSecret($request, false);
        // Without the secret a key is still derived, so a cursor costs one decryption either way.
        $key = Sealing::key(self::PURPOSE, $actor, $secret ?? Sealing::NO_SECRET);

        return new self($key, $secret !== null, Sealing::framed([self::PURPOSE, $record, $block, $url]), $url);
    }

    /**
     * The `GET {url}?cursor=` call, read before anything else: without `X-Xitekit: 1`, or with
     * `X-Inertia` (the call is plain JSON), it is `400`. Then answer in the spec's order (D157):
     * a bare `403` without the page ability (before the record), a bare `404` for a record out
     * of scope, a bare `404` for a block the actor may not see or an unknown one
     * ({@see Answers::refusal()}), and only then {@see answer()}.
     *
     * @throws BadRequestHttpException
     */
    public static function request(Request $request): ActivityCursor
    {
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1' || $request->headers->has('X-Inertia')) {
            throw new BadRequestHttpException('Bad Request');
        }

        return new ActivityCursor(ActivityPage::cursorOf(Tables::raw($request)));
    }

    /** Entries per page, embedded or loaded, clamped to 1 to 100. */
    public function pageSize(int $size): self
    {
        $this->size = max(1, min(ActivityBlock::MAX_ENTRIES, $size));

        return $this;
    }

    /** How long a cursor opens (D161); set the same lifetime on the page and in the endpoint. */
    public function cursorLifetime(CursorLifetime $lifetime): self
    {
        $this->lifetime = $lifetime;

        return $this;
    }

    /**
     * `$block` with its newest entries, and, when older ones exist, `url` with a sealed cursor
     * after the last of them. Add no entries to `$block` yourself.
     *
     * @param  Closure(?string, int): iterable<array{string, ActivityEntry}>  $load
     */
    public function block(ActivityBlock $block, Closure $load): ActivityBlock
    {
        [$entries, $next] = $this->collect(null, $load);
        $block->entry(...$entries);
        $cursor = $this->seal($next);

        return $cursor === null ? $block : $block->older($this->url, $cursor);
    }

    /**
     * The `200` answer of `GET {url}?cursor=` (`activityPage`, D99) with exactly
     * `Cache-Control: no-store`. A missing, malformed, expired or foreign cursor is the end of
     * the list (`{items: [], cursor: null}`), never a 4xx and never another record's entries.
     * `$blockVisible` false (the actor may not see the block now) is the bare `404` of an
     * unknown block, before the cursor is looked at.
     *
     * @param  Closure(?string, int): iterable<array{string, ActivityEntry}>  $load
     */
    public function answer(ActivityCursor $cursor, bool $blockVisible, Closure $load): Response
    {
        if (! $blockVisible) {
            return Answers::refusal(404);
        }
        $after = $this->open($cursor);
        if ($after === null) {
            $page = ActivityPage::end();
        } else {
            [$entries, $next] = $this->collect($after, $load);
            $page = ActivityPage::of($entries, $this->seal($next));
        }
        $response = new JsonResponse($page->toArray());
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    private function open(ActivityCursor $cursor): ?string
    {
        $sealed = $cursor->sealed();
        $opened = $this->lifetime->open($this->key, $this->aad, $sealed, ActivityEntry::isCursor($sealed), Date::now()->getTimestamp());

        return $this->canPage && $opened !== null && $opened !== '' ? $opened : null;
    }

    private function seal(?string $next): ?string
    {
        if ($next === null || ! $this->canPage) {
            return null;
        }
        $sealed = CursorLifetime::seal($this->key, $this->aad, $next, Date::now()->getTimestamp());
        if (! ActivityEntry::isCursor($sealed)) {
            throw new LogicException('activity cursor: over 512 characters once sealed; shorten the keyset value');
        }

        return $sealed;
    }

    /**
     * Up to the page size of visible entries after `$after`, and where the next page starts:
     * after the last of them when a further visible entry exists, after the last entry scanned
     * when the load budget ran out first, null at the end.
     *
     * @param  Closure(?string, int): iterable<array{string, ActivityEntry}>  $load
     * @return array{list<ActivityEntry>, ?string}
     */
    private function collect(?string $after, Closure $load): array
    {
        $limit = $this->size + 1;
        /** @var list<array{string, ActivityEntry}> $kept */
        $kept = [];
        $exhausted = false;
        for ($loads = 0; $loads < self::MAX_LOADS && count($kept) < $limit; $loads++) {
            /** @var iterable<mixed> $batch loaders are app code: checked below at run time */
            $batch = $load($after, $limit);
            $seen = 0;
            foreach ($batch as $pair) {
                $seen++;
                [$keyset, $entry] = is_array($pair) && array_is_list($pair) && count($pair) === 2 ? $pair : [null, null];
                if (! is_string($keyset) || $keyset === '' || ! $entry instanceof ActivityEntry) {
                    throw new LogicException('activity paging: the loader returns [non-empty keyset, ActivityEntry] pairs');
                }
                if ($entry->gate()->check()) {
                    $kept[] = [$keyset, $entry];
                }
                $after = $keyset;
                if (count($kept) === $limit) {
                    break;
                }
            }
            if ($seen < $limit && count($kept) < $limit) {
                $exhausted = true;
                break;
            }
        }
        if (count($kept) > $this->size) {
            $kept = array_slice($kept, 0, $this->size);
            $next = $kept[$this->size - 1][0];
        } else {
            $next = $exhausted ? null : $after;
        }

        return [array_map(static fn (array $pair): ActivityEntry => $pair[1], $kept), $next];
    }
}
