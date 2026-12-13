<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\ReorderRequest;
use Xite\Xitekit\Core\Table\RevealRequest;
use Xite\Xitekit\Core\Table\RunId;
use Xite\Xitekit\Core\Table\RunRequest;
use Xite\Xitekit\Core\Table\SelectionRequest;
use Xite\Xitekit\Core\Table\Table;

/**
 * The request readers of the table calls under the protocol prefix, each in the spec's order
 * (documented per reader): the `X-Xitekit` header (`400`), the table's own refusal (`404`) and
 * the body (`400` with the call's fixed message, never the body), then every key through the
 * actor's {@see Scope}. Pass the table as declared for the resource, whatever this actor may
 * do: an actor without an ability gets the handler's `403`, not a reader's `404`.
 */
final class Calls
{
    private function __construct() {}

    /**
     * The body of `POST {endpoint}/selection`, in this order: the header (`400`), `404` for a table without a selection target
     * (not selectable and no bulk action the actor sees); keys outside the scope are dropped
     * silently, so the answer is the same as for keys that do not exist. Then store the
     * request's effect on the `SelectedRows` of this table id and actor (never keyed by
     * `Referer`) and answer `SelectedRows::selection()` of the rows in scope.
     *
     * @param  Scope<mixed>  $scope
     */
    public static function selection(Request $request, Table $table, Scope $scope): SelectionRequest
    {
        self::requireHeader($request);
        if (! $table->hasSelection()) {
            throw new NotFoundHttpException;
        }
        try {
            $select = SelectionRequest::fromJson(self::body($request, 'The selection request is invalid.'));
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('The selection request is invalid.');
        }
        $reached = array_map(static fn (Reached $row): int|string => $row->key->value, Records::reachPresent($scope, $select->keys));

        return $select->retain(static fn (Key $key): bool => in_array($key->value, $reached, true));
    }

    /**
     * The body of `POST {endpoint}/reorder` with every row it names (D34, D52), in this order:
     * the header (`400`), the body (`400`), a table without row ordering (`404`; `sortableRows`
     * never depends on the actor), then `404` for the whole call when one key is outside the
     * scope. Then check the reorder ability (`403`), move the rows and answer `204`.
     *
     * @param  Scope<T>  $scope
     * @return array{ReorderRequest, list<Reached<T>>}
     *
     * @template T
     */
    public static function reorder(Request $request, Table $table, Scope $scope): array
    {
        self::requireHeader($request);
        try {
            $reorder = ReorderRequest::fromJson(self::body($request, 'The reorder request is invalid.'));
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('The reorder request is invalid.');
        }
        if ($table->orderColumn() === null) {
            throw new NotFoundHttpException;
        }

        return [$reorder, Records::reachAll($scope, $reorder->keys)];
    }

    /**
     * The body of `POST {endpoint}/reveal` (§6a.5), in this order: the header (`400`), the body
     * (`400`), a column that is not a revealable masked column of `$table` (`404`), the row
     * through the actor's scope (`404`). Then check the reveal right (`403`) and answer with
     * {@see Reveal::answer()}, which writes the audit entry before the value goes out. Pass the
     * table as declared for the resource, its column masked and `revealable` whoever asks (see
     * {@see Reveal}); its `see` gates authorized for the actor.
     *
     * @param  Scope<T>  $scope
     * @return Reveal<T>
     *
     * @template T
     */
    public static function reveal(Request $request, Table $table, Scope $scope): Reveal
    {
        self::requireHeader($request);
        try {
            $reveal = RevealRequest::fromJson(self::body($request, 'The reveal request is invalid.'));
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('The reveal request is invalid.');
        }
        if ($table->revealableColumn($reveal->column) === null) {
            throw new NotFoundHttpException;
        }

        return Reveal::of($reveal, Records::reach($scope, $reveal->key));
    }

    /**
     * The body of `POST {endpoint}/actions/{key}` (§8.3.1), in this order: the header (`400`), a
     * bulk action `$key` the table does not offer (`404`), the body (`400`; `keys`, `filter` and
     * other extra keys are dropped). Then check the action's ability (`403`) and its `fields`
     * (`422`), and run over the selection stored for this table and actor, never rows the body
     * names, each through the actor's scope and the per-row policy (a refused row counts as
     * failed). Pass the table as declared: an actor without the ability gets the `403`.
     *
     * @return array{Command, RunRequest}
     */
    public static function run(Request $request, Table $table, string $key): array
    {
        self::requireHeader($request);
        $action = $table->bulkAction($key) ?? throw new NotFoundHttpException;
        try {
            $run = RunRequest::fromJson(self::body($request, 'The run request is invalid.'));
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('The run request is invalid.');
        }

        return [$action, $run];
    }

    /**
     * The run id of `GET {endpoint}/actions/runs/{runId}`: the header (`400`), then `404` for a
     * table without bulk actions or an id that is not a run id. Then look the run up for this
     * table, actor and login session (`404` for anyone else's, alike with an unknown one) and
     * answer its `RunProgress` with `no-store`.
     */
    public static function runId(Request $request, Table $table, string $runId): RunId
    {
        self::requireHeader($request);
        if (! $table->hasBulkActions()) {
            throw new NotFoundHttpException;
        }

        return RunId::tryFrom($runId) ?? throw new NotFoundHttpException;
    }

    private static function requireHeader(Request $request): void
    {
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1') {
            throw new BadRequestHttpException('Bad Request');
        }
    }

    /** The JSON body with objects as `stdClass`; anything else is a `400` with `$message`. */
    private static function body(Request $request, string $message): mixed
    {
        try {
            return json_decode($request->getContent(), false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BadRequestHttpException($message);
        }
    }
}
