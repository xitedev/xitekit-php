<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use Xite\Xitekit\Core\Table\InvalidFilters;
use Xite\Xitekit\Core\Table\InvalidSort;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableFeatures;
use Xite\Xitekit\Core\Table\TableQuery;

/**
 * The table query of a request, read from its raw query string against the table as the actor
 * sees it (authorize the table first).
 */
final class Tables
{
    private function __construct() {}

    /**
     * Page, page size, sort, search and typed filter values (a filter's `default` applied when
     * its parameter is missing, D36), with what was dropped in `ignored`. `include=` is read
     * only on a plain-JSON call without any `X-Inertia` header (D120, D188–D190): a visit
     * answers the props of a plain load and a document embeds no related rows.
     *
     * Invalid filter values are answered by client class (D48): a plain-JSON call gets
     * {@see InvalidTableQuery} (a `422` validation-error body, `{errors: {"filter.status": [..]}}`);
     * an Inertia visit or a document gets the query with each invalid filter dropped and
     * `invalid` set: render the page as usual with `Page::queryErrors($query)`, so the messages
     * go to `props.errors` of this answer only (nothing is flashed).
     *
     * @throws InvalidTableQuery
     */
    public static function query(Request $request, Table $table): TableQuery
    {
        $client = Client::of($request);
        $raw = self::raw($request);
        try {
            return $client === Client::Json && ! $request->headers->has('X-Inertia')
                ? TableQuery::parseJson($table, $raw)
                : TableQuery::parse($table, $raw);
        } catch (InvalidFilters $error) {
            if ($client !== Client::Json) {
                return $error->query;
            }

            throw new InvalidTableQuery($error);
        }
    }

    /**
     * {@see query()} for a lazy dashboard table widget: controls its `features` do not switch
     * on are ignored as `disabled`.
     *
     * @throws InvalidTableQuery
     */
    public static function widgetQuery(Request $request, Table $table, ?TableFeatures $features = null): TableQuery
    {
        try {
            return TableQuery::parseWidget($table, $features, self::raw($request));
        } catch (InvalidFilters $error) {
            throw new InvalidTableQuery($error);
        }
    }

    /**
     * {@see widgetQuery()} with a fixed sort such as `-qty`, applied whatever the query says
     * (a client `sort` is ignored as `disabled`).
     *
     * @throws InvalidTableQuery
     * @throws InvalidSort when `$sort` is not a sort the table may use (a mistake in the handler)
     */
    public static function widgetQuerySorted(Request $request, Table $table, ?TableFeatures $features, string $sort): TableQuery
    {
        try {
            return TableQuery::parseWidgetSorted($table, $features, $sort, self::raw($request));
        } catch (InvalidFilters $error) {
            throw new InvalidTableQuery($error);
        }
    }

    /** The query string as the client sent it: Laravel's own accessors re-encode and sort it. */
    public static function raw(Request $request): string
    {
        $raw = $request->server->get('QUERY_STRING', '');

        return is_string($raw) ? $raw : '';
    }
}
