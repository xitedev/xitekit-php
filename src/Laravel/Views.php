<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Table\IgnoredParam;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableView;
use Xite\Xitekit\Core\Table\ViewRefusal;
use Xite\Xitekit\Core\Table\ViewRequest;
use Xite\Xitekit\Core\Table\ViewSaveResponse;
use Xite\Xitekit\Core\Table\ViewState;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\Http\BareRefusal;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Views\StoredView;
use Xite\Xitekit\Laravel\Views\ViewConflict;
use Xite\Xitekit\Laravel\Views\ViewOwner;
use Xite\Xitekit\Laravel\Views\ViewStore;

/**
 * D246: the view endpoints `{endpoint}/views` and `{endpoint}/views/{id}`. Route both paths for
 * every method to {@see self::answer()} behind the session, CSRF (`419` on the writes) and the
 * table's own ability and scope (`403` / `404` as its data call), the table authorized for the
 * actor:
 *
 * ```php
 * Route::any('/_xk/table/items/views/{id?}', fn (Request $request, ?string $id = null) =>
 *     Views::answer($request, $items->authorize($abilities), new ViewOwner('user', (string) $user->id, $tenant), $store, $id));
 * ```
 *
 * Every answer is exactly `Cache-Control: no-store`; refusals are bare (`400`, `404`, `405`).
 * Put the actor's default view into the table schema with {@see self::defaultState()}.
 */
final class Views
{
    /** A larger body is refused before it is parsed: a valid one is well under it. */
    public const int MAX_BODY_BYTES = 65536;

    private function __construct() {}

    public static function answer(Request $request, Table $table, ViewOwner $owner, ViewStore $store, ?string $id = null): Response
    {
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1') {
            return new BareRefusal(400);
        }
        $views = $table->viewsSpec();
        if ($views === null) {
            return new BareRefusal(404);
        }
        $method = $request->getMethod();
        if ($id === null) {
            return match ($method) {
                'GET' => self::json(['items' => array_map(static fn (StoredView $view): array => $view->answer($table)->toArray(), $store->all($owner, $table->id))]),
                'POST' => self::create($request, $table, $owner, $store, $views->limit()),
                default => new BareRefusal(405),
            };
        }
        if (! ViewState::isId($id)) {
            return new BareRefusal(404);
        }

        return match ($method) {
            'GET' => ($view = $store->find($owner, $table->id, $id)) === null ? new BareRefusal(404) : self::json($view->answer($table)->toArray()),
            'PUT' => self::update($request, $table, $owner, $store, $id),
            'DELETE' => $store->delete($owner, $table->id, $id) ? self::noContent() : new BareRefusal(404),
            default => new BareRefusal(405),
        };
    }

    /**
     * The state of the owner's default view of `$table` as stored (empty without one): pass it
     * to `TableViews::defaultState()`, which reduces it for the actor.
     *
     * @return list<array{string, string}>
     */
    public static function defaultState(ViewStore $store, ViewOwner $owner, string $table): array
    {
        return array_find($store->all($owner, $table), static fn (StoredView $view): bool => $view->default)->state ?? [];
    }

    private static function create(Request $request, Table $table, ViewOwner $owner, ViewStore $store, int $max): Response
    {
        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return new BareRefusal(413);
        }
        try {
            $save = ViewRequest::save(self::body($request));
        } catch (ViewRefusal $refusal) {
            return self::refused($refusal);
        }
        $reduced = ViewState::reduce($table, $save->state ?? []);
        $view = new StoredView(ViewState::newId(), (string) $save->name, $save->default ?? false, $reduced->kept);
        $conflict = $store->create($owner, $table->id, $view, $max);
        if ($conflict !== null) {
            return self::conflict($conflict, $table);
        }

        return self::json(self::saved($view->answer($table), $reduced->ignored), 201);
    }

    private static function update(Request $request, Table $table, ViewOwner $owner, ViewStore $store, string $id): Response
    {
        if ($store->find($owner, $table->id, $id) === null) {
            return new BareRefusal(404);
        }
        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return new BareRefusal(413);
        }
        try {
            $update = ViewRequest::update(self::body($request));
        } catch (ViewRefusal $refusal) {
            return self::refused($refusal);
        }
        $reduced = $update->state === null ? null : ViewState::reduce($table, $update->state);
        $changed = $store->update($owner, $table->id, $id, $update->name, $reduced?->kept, $update->default);
        if ($changed === null) {
            return new BareRefusal(404);
        }
        if ($changed instanceof ViewConflict) {
            return self::conflict($changed, $table);
        }

        return self::json(self::saved($changed->answer($table), $reduced->ignored ?? []));
    }

    /**
     * @param  list<IgnoredParam>  $ignored
     * @return array<string, mixed>
     */
    private static function saved(TableView $view, array $ignored): array
    {
        return new ViewSaveResponse($view, $ignored)->toArray();
    }

    private static function body(Request $request): mixed
    {
        $content = $request->getContent();

        return json_validate($content, 64) ? json_decode($content, false, 64) : null;
    }

    private static function refused(ViewRefusal $refusal): Response
    {
        return $refusal->errors === null ? new BareRefusal(400) : self::json($refusal->errors->toArray(), 422);
    }

    private static function conflict(ViewConflict $conflict, Table $table): Response
    {
        $message = match ($conflict) {
            ViewConflict::NameTaken => ViewState::NAME_TAKEN_MESSAGE,
            ViewConflict::Limit => $table->viewsSpec()?->limitMessage() ?? '',
        };

        return self::json(ValidationError::of('name', $message)->toArray(), 422);
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        $answer = new JsonResponse($body, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        ExactHeaderBag::cacheControl($answer, 'no-store');

        return $answer;
    }

    private static function noContent(): Response
    {
        $answer = new Response('', 204);
        ExactHeaderBag::cacheControl($answer, 'no-store');

        return $answer;
    }
}
