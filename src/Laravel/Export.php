<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Xite\Xitekit\Core\ErrorPage\ErrorProps;
use Xite\Xitekit\Core\Table\ExportFile;
use Xite\Xitekit\Core\Table\ExportFormat;
use Xite\Xitekit\Core\Table\ExportName;
use Xite\Xitekit\Core\Table\InvalidFilters;
use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * D245: `GET {endpoint}/export?format=csv|xlsx`. The handler runs the checks of item 3 in order
 * and only then writes a byte:
 *
 * 1. `X-Xitekit: 1` (`400`, answered first by the global `RequireXitekitHeader` middleware,
 *    before the session) and the session (`401`, the route's authentication);
 * 2. an unknown table (`404`) and the table's own ability and scope as for its data call: the
 *    application's, before it builds the table;
 * 3. {@see self::request()}: `404` without `export`, `403` without the export ability, `400` for
 *    a `format` the table does not offer, `429` over the actor's limit, then the query rules
 *    (`422` for an invalid filter value, never a file);
 * 4. {@see ExportRequest::checkCount()}: the rows in the same scope and query, `422` under
 *    `export` over `maxRows`;
 * 5. {@see ExportRequest::answer()} with the {@see ExportFile} of the
 *    rows, ordered by `$export->query->order($table, 'id')` ({@see TableOrder}), and
 *    {@see ExportRequest::audit()} into the application's audit log.
 *
 * ```php
 * $export = Export::request($request, $table->authorize($abilities), "user:{$user->id}:{$team}");
 * $rows = $scoped(); // the table's scope, filters and search under $export->query
 * $export->checkCount($table, (clone $rows)->count());
 * $file = $export->file($table);
 * $file->push(TableData::of($builtRows, $export->query->meta($total)));
 * audit($export->audit($table, $actor, $team, $file->rows()));
 * return $export->answer($file);
 * ```
 */
final class Export
{
    /** Exports one actor may start a minute unless the application passes another limit. */
    public const int PER_MINUTE = 10;

    private function __construct() {}

    /**
     * Reads the export call for `$table` as authorized for the actor (its own ability and scope
     * already checked), in the order of D245 item 3. `$actor` keys the rate limit of item 8, one
     * bucket per actor across every table: pass the user's type, id and tenant
     * (`"admin:7:acme"`), so two kinds of users or tenants never share one. `page` and
     * `perPage` are ignored; `selection=1` (only one, only `1`) limits the file to the actor's
     * current server selection.
     *
     * Every refusal is a JSON `{message}` (`errors` on the `422`) with exactly
     * `Cache-Control: no-store`.
     *
     * @throws HttpResponseException
     */
    public static function request(Request $request, Table $table, string $actor, int $perMinute = self::PER_MINUTE): ExportRequest
    {
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1') {
            throw self::refused(400);
        }
        $declared = $table->exportSpec();
        if ($declared === null) {
            throw self::refused(404);
        }
        if ($table->sentExport() === null) {
            throw self::refused(403);
        }
        $format = null;
        $selection = false;
        $selections = 0;
        $kept = [];
        $raw = Tables::raw($request);
        foreach ($raw === '' ? [] : explode('&', $raw) as $piece) {
            [$name] = explode('=', $piece, 2);
            $name = QueryString::decode($name);
            $value = QueryString::decode(explode('=', $piece, 2)[1] ?? '');
            match ($name) {
                'format' => $format = $format === null ? $value : '',
                'selection' => [$selections++, $selection = $value === '1'],
                'page', 'perPage' => null,
                default => $kept[] = $piece,
            };
        }
        $format = $format === null ? null : ExportFormat::tryFrom($format);
        if ($format === null || ! $declared->offers($format) || $selections > 1 || ($selections === 1 && ! $selection)) {
            throw self::refused(400);
        }
        if ($actor === '') {
            throw new InvalidArgumentException('an export needs the actor it limits');
        }
        $key = 'xitekit-export:'.hash('sha256', $actor);
        if (RateLimiter::hit($key, 60) > $perMinute) {
            $refusal = self::refused(429);
            $refusal->getResponse()->headers->set('Retry-After', (string) max(1, RateLimiter::availableIn($key)));

            throw $refusal;
        }
        try {
            $query = TableQuery::parseJson($table, implode('&', $kept));
        } catch (InvalidFilters $error) {
            $answer = new InvalidTableQuery($error)->render();
            ExactHeaderBag::cacheControl($answer, 'no-store');

            throw new HttpResponseException($answer);
        }
        $name = ExportName::of($declared->filenameBase() ?? $table->id, Date::now()->utc()->format('Y-m-d'), $format);

        return new ExportRequest($format, $query, $selection, $name);
    }

    /**
     * An export refusal: `{message}` with the status's generic message and exactly
     * `Cache-Control: no-store`. Answer an unknown table's export call (`404`) or a refused
     * table ability with it, as the checks of {@see self::request()} do.
     */
    public static function refusal(int $status): JsonResponse
    {
        $answer = new JsonResponse(['message' => ErrorProps::genericMessage($status)], $status);
        ExactHeaderBag::cacheControl($answer, 'no-store');

        return $answer;
    }

    private static function refused(int $status): HttpResponseException
    {
        return new HttpResponseException(self::refusal($status));
    }
}
