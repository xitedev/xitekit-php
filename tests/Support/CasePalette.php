<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Palette\PaletteModule;
use Xite\Xitekit\Core\Palette\PaletteRequest;
use Xite\Xitekit\Core\Palette\PaletteResponse;
use Xite\Xitekit\Core\Palette\PaletteResult;
use Xite\Xitekit\Core\Palette\PaletteSettings;
use Xite\Xitekit\Laravel\CursorLifetime;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\PaletteSearch;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The case palette (`input.palette`, D79, D105, D148, D161): `GET /_xk/palette`, `403` without
 * the palette ability (before the header check, as the reference), then for each module the actor may see the
 * first `pageSize` rows in its scope where a column it may match contains the term, by key. A
 * module with more rows in scope gets a sealed cursor holding the last key; a next page re-runs
 * the same scoped, unmasked search after that key.
 *
 * Controls: `unscoped`, `no-see`, `unmasked`, `wildcards` (the term as a LIKE pattern),
 * `no-palette-ability`, `page-size-ignored`, `more-unscoped` (whether more remain counted
 * outside the scope), `next-unmasked`, `next-unscoped`, `cacheable`, `own-term` (the handler
 * reads `q` itself), `cursor-no-expiry`.
 */
final readonly class CasePalette
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        Route::middleware(['web', 'auth'])->get('/_xk/palette', fn (Request $request): Response => $this->search($request));
    }

    private function search(Request $request): Response
    {
        $actor = $this->app->actorOf($request) ?? abort(403);
        $spec = $this->case->input->palette;
        if ($this->control !== 'no-palette-ability' && ! in_array($spec->ability, $actor->abilities, true)) {
            abort(403);
        }
        $settings = PaletteSettings::search(is_int($spec->minLength ?? null) ? $spec->minLength : null);
        $lifetime = CursorLifetime::minutes($this->control === 'cursor-no-expiry' ? CursorLifetime::MAX_MINUTES : (int) ($spec->cursorMinutes ?? 60));
        $search = PaletteSearch::request($request, $settings, $lifetime);
        $q = $this->control === 'own-term' ? PaletteRequest::parse(Tables::raw($request), 1)?->q : $search?->q();
        if ($q === null) {
            return PaletteSearch::empty();
        }
        $pageSize = $this->control === 'page-size-ignored' ? 50 : (int) ($spec->pageSize ?? 50);
        $key = (string) $this->case->input->resource->key;
        $answer = PaletteResponse::empty();
        foreach ($spec->modules as $module) {
            if (($search !== null && ! $search->wants((string) $module->id))
                || ($this->control !== 'no-see' && ! in_array($module->see, $actor->abilities, true))) {
                continue;
            }
            $after = $search?->after((string) $module->id);
            $columns = array_values(array_filter($module->search, fn (stdClass $column): bool => $this->control === 'unmasked'
                || ($this->control === 'next-unmasked' && $after !== null)
                || ! isset($column->unmask) || in_array($column->unmask, $actor->abilities, true)));
            // A module with nothing the actor may match has no results (an empty group would match every row).
            if ($columns === []) {
                continue;
            }
            $matching = function (Builder $rows) use ($columns, $q): Builder {
                return $rows->where(function (Builder $any) use ($columns, $q): void {
                    foreach ($columns as $column) {
                        $this->contains($any, (string) $column->column, $q);
                    }
                });
            };
            $rows = $matching($this->control === 'next-unscoped' && $after !== null
                ? DB::connection(CaseApp::CONNECTION)->table((string) $this->case->input->resource->table)
                : $this->app->scoped($this->case->input, $actor));
            if ($after !== null) {
                $rows->where($key, '>', (int) $after);
            }
            $found = $rows->orderBy($key)->limit($pageSize + 1)->get()->all();
            $more = count($found) > $pageSize;
            $found = array_slice($found, 0, $pageSize);
            if ($this->control === 'more-unscoped' && $found !== []) {
                $more = $matching(DB::connection(CaseApp::CONNECTION)->table((string) $this->case->input->resource->table))
                    ->where($key, '>', end($found)->{$key})->exists();
            }
            $built = PaletteModule::make((string) $module->id, (string) $module->title);
            foreach ($found as $row) {
                assert($row instanceof stdClass);
                $id = (string) $row->{$key};
                $result = PaletteResult::link($id, (string) $row->{$module->titleColumn}, str_replace('{key}', rawurlencode($id), (string) $module->url));
                $subtitle = isset($module->subtitleColumn) ? $row->{$module->subtitleColumn} : null;
                $built->result($subtitle === null ? $result : $result->subtitle((string) $subtitle));
            }
            if ($more && $found !== [] && $search !== null) {
                $last = end($found);
                assert($last instanceof stdClass);
                $built = $search->nextPage($built, (string) $last->{$key});
            }
            $answer->module($built);
        }
        if ($search === null) {
            $response = new JsonResponse($answer->toArray());
            ExactHeaderBag::cacheControl($response, 'no-store');
        } else {
            $response = $search->answer($answer);
        }
        if ($this->control === 'cacheable') {
            $response->headers->set('Cache-Control', 'private, max-age=60');
        }

        return $response;
    }

    /**
     * `$column` contains `$term` anywhere, ASCII case-insensitive, `%` and `_` plain characters.
     * SQLite's `lower()` folds ASCII only; on other databases fold the same way on both sides.
     */
    private function contains(Builder $any, string $column, string $term): void
    {
        $pattern = $this->control === 'wildcards' ? $term : strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $any->orWhereRaw('lower('.$any->getGrammar()->wrap($column).") like ? escape '!'", ['%'.strtolower($pattern).'%']);
    }
}
