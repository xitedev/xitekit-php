<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Date;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\ErrorPage\ErrorProps;
use Xite\Xitekit\Core\Table\ExportFile;
use Xite\Xitekit\Core\Table\ExportFormat;
use Xite\Xitekit\Core\Table\ExportName;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/** An export call that passed the checks of {@see Export::request()} (D245). */
final readonly class ExportRequest
{
    /**
     * @param  TableQuery  $query  the table query read as on the data call, from the first row
     * @param  bool  $selection  only the rows of the actor's current server selection: read each selected key again through the scope and the query
     */
    public function __construct(public ExportFormat $format, public TableQuery $query, public bool $selection, public ExportName $name) {}

    /**
     * D245 item 6: `$total` rows (counted in the same scope, query and selection before any
     * byte) within the table's `maxRows`; else a `422` with the message under `export`.
     *
     * @throws HttpResponseException
     */
    public function checkCount(Table $table, int $total): void
    {
        $export = $table->sentExport() ?? throw new LogicException('the table sends no export to the actor');
        if ($total <= $export->rowLimit()) {
            return;
        }
        $answer = new JsonResponse(['message' => ErrorProps::genericMessage(422), 'errors' => ['export' => [$export->tooManyMessage()]]], 422);
        ExactHeaderBag::cacheControl($answer, 'no-store');

        throw new HttpResponseException($answer);
    }

    /** The file to write the rows into ({@see ExportFile::of()}). */
    public function file(Table $table): ExportFile
    {
        return ExportFile::of($table, $this->format);
    }

    /**
     * The `200` answer with the file: its `Content-Type`, `Content-Disposition: attachment` with
     * the cleaned name, `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`.
     */
    public function answer(ExportFile $file): Response
    {
        $answer = new Response($file->finish(), 200, [
            'Content-Type' => $this->format->contentType(),
            'Content-Disposition' => $this->name->contentDisposition(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        ExactHeaderBag::cacheControl($answer, 'no-store');

        return $answer;
    }

    /**
     * D245 item 8: the audit record of a served export of `$rows` rows, for the application's
     * audit log: the applied filters, search and sort as `meta` reports them (the query never
     * applies a masked, hidden or secret key), the selection and the time.
     *
     * @return array{actor: string, tenant: ?string, table: string, format: string, rows: int, filters: array<array-key, mixed>, search: mixed, sort: string, selection: bool, at: string}
     */
    public function audit(Table $table, string $actor, ?string $tenant, int $rows): array
    {
        $meta = $this->query->meta($rows)->toArray();

        return ['actor' => $actor, 'tenant' => $tenant, 'table' => $table->id, 'format' => $this->format->value, 'rows' => $rows,
            'filters' => (array) ($meta['filters'] ?? []), 'search' => $meta['search'] ?? null, 'sort' => is_string($meta['sort'] ?? null) ? $meta['sort'] : '',
            'selection' => $this->selection, 'at' => Date::now()->utc()->format('Y-m-d\TH:i:s\Z')];
    }
}
