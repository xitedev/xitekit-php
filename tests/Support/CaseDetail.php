<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Detail\ActivityBlock;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Core\Detail\ComponentBlock;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\DetailSection;
use Xite\Xitekit\Core\Detail\FieldsBlock;
use Xite\Xitekit\Core\Detail\MediaBlock;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Laravel\ActivityPaging;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\Calls;
use Xite\Xitekit\Laravel\CursorLifetime;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\SignedMedia;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The case detail page (`input.detail`): the record inside the actor's scope, its `fields`,
 * `media` and `component` blocks or its sections (D165, D212), and the header meta and status
 * (D183, D185), every value from the columns the actor may see, masked ones masked.
 *
 * Controls: `blocks-unfiltered` (every column raw, every block), `header-unfiltered` (status
 * without its `see`), `header-masked-status` (status over a masked column), `enum-value-as-label`,
 * `enum-masked-with-label`, `percent-as-fraction`, `cells-plain` (formatted items as text),
 * `refusal-with-body`, `unscoped`; activity: `ability-after-record`, `every-block`, `no-see`,
 * `unmasked`, `cursor-any-record`, `cursor-any-block`, `cursor-no-expiry`, `trusts-block-cursor`,
 * `unseen-block-tells`, `unknown-block-not-found`; widget reorder: `rows-any-record`,
 * `record-unchecked`, `moves-across-records`, `ability-first`, `no-see`, `unscoped`.
 */
final readonly class CaseDetail
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $url = (string) $this->spec()->url;
        Route::middleware(['web', 'auth'])->get(str_replace('{key}', '{detailKey}', $url), fn (Request $request, string $detailKey): Response => $this->page($request, $detailKey));
        $prefixes = [];
        foreach ($this->activityBlocks() as $block) {
            $template = (string) $block->url;
            $prefixes[substr($template, 0, (int) strrpos($template, '/'))] = true;
        }
        foreach ($this->spec()->widgets ?? [] as $widget) {
            if (($widget->features->reorder ?? false) === true) {
                Route::middleware(['web', 'auth'])->post(str_replace('{key}', '{detailKey}', (string) $widget->endpoint).'/reorder',
                    fn (Request $request, string $detailKey): Response => $this->widgetReorder($request, $detailKey, $widget));
            }
        }
        foreach (array_keys($prefixes) as $prefix) {
            Route::middleware(['web', 'auth'])->get(str_replace('{key}', '{detailKey}', (string) $prefix).'/{block}',
                fn (Request $request, string $detailKey, string $block): Response => $this->older($request, $detailKey, $block));
        }
    }

    /**
     * The activity blocks of the page: `activity`, then `activities` (D157).
     *
     * @return list<stdClass>
     */
    private function activityBlocks(): array
    {
        $spec = $this->spec();

        return [...(isset($spec->activity) ? [$spec->activity] : []), ...($spec->activities ?? [])];
    }

    /** Whether the actor may see activity block `$block` (D157 `see`). */
    private function seesBlock(CaseActor $actor, stdClass $block): bool
    {
        return $this->control === 'every-block' || $this->can($actor, $block->see ?? null);
    }

    /** Whether the actor holds the page ability (D157; none declared: every actor). */
    private function mayOpen(CaseActor $actor): bool
    {
        return $this->can($actor, $this->spec()->ability ?? null);
    }

    /**
     * The columns whose changes the actor may read in the history: declared, not hidden and
     * not masked. An entry about any other column is left out.
     *
     * @return list<string>
     */
    private function readable(CaseActor $actor): array
    {
        $names = [];
        foreach ($this->case->input->table->columns ?? [] as $column) {
            $hidden = $this->control !== 'no-see' && ! $this->can($actor, $column->see ?? null);
            $sensitive = $column->sensitive ?? null;
            $masked = $this->control !== 'unmasked' && $sensitive instanceof stdClass
                && ! (is_string($sensitive->unmask ?? null) && $this->can($actor, $sensitive->unmask));
            if (! $hidden && ! $masked) {
                $names[] = (string) $column->name;
            }
        }

        return $names;
    }

    /**
     * The loader of block `$block` of record `$id`: entries older than the keyset `at|id`,
     * newest first, about readable columns (or none). The case's few events are read whole and
     * cut here; an application puts the filter, the keyset and the limit in SQL.
     *
     * @param  list<string>  $readable
     * @return Closure(?string, int): list<array{string, ActivityEntry}>
     */
    private static function entries(stdClass $block, array $readable, int $id): Closure
    {
        return static function (?string $after, int $limit) use ($block, $readable, $id): array {
            $keyset = null;
            if ($after !== null) {
                $parts = explode('|', $after, 2);
                // A keyset that does not read is the end of the list, never the newest entries.
                if (count($parts) !== 2 || preg_match('/^[0-9]+$/D', $parts[1]) !== 1) {
                    return [];
                }
                $keyset = [$parts[0], (int) $parts[1]];
            }
            $out = [];
            $rows = DB::connection(CaseApp::CONNECTION)->table((string) $block->table)->where((string) $block->foreignKey, $id)
                ->orderByDesc('at')->orderByDesc('id')->get();
            foreach ($rows as $row) {
                $at = (string) $row->at;
                $event = (int) $row->id;
                if ($keyset !== null && [$at, $event] >= $keyset) {
                    continue;
                }
                if ($row->field !== null && ! in_array($row->field, $readable, true)) {
                    continue;
                }
                $out[] = ["{$at}|{$event}", ActivityEntry::make($at, (string) $row->text)];
                if (count($out) === $limit) {
                    break;
                }
            }

            return $out;
        };
    }

    private function paging(Request $request, int $id, stdClass $block): ActivityPaging
    {
        // The record is associated data of the cursor; the broken control seals every record as 1.
        $record = $this->control === 'cursor-any-record' ? 1 : $id;
        $minutes = $this->spec()->cursorMinutes ?? null;
        $lifetime = match (true) {
            $this->control === 'cursor-no-expiry' => CursorLifetime::minutes(CursorLifetime::MAX_MINUTES),
            is_int($minutes) => CursorLifetime::minutes($minutes),
            default => CursorLifetime::default(),
        };

        return ActivityPaging::for($request, (string) $record, (string) $block->id, str_replace('{key}', (string) $record, (string) $block->url))
            ->pageSize((int) $block->pageSize)->cursorLifetime($lifetime);
    }

    /**
     * `GET {activity.url}?cursor=`: `400` without `X-Xitekit` first, then a bare `403` without
     * the page ability, a bare `404` outside the scope, a bare `404` for a block the actor may
     * not see or an unknown one, then the page.
     */
    private function older(Request $request, string $key, string $blockId): Response
    {
        $cursor = ActivityPaging::request($request);
        $actor = $this->actor($request);
        if ($this->control !== 'ability-after-record' && ! $this->mayOpen($actor)) {
            return $this->refuse(403);
        }
        $record = $this->reach($actor, $key);
        if ($record === null) {
            return $this->refuse(404);
        }
        if ($this->control === 'ability-after-record' && ! $this->mayOpen($actor)) {
            return $this->refuse(403);
        }
        $id = (int) $record->{(string) $this->case->input->resource->key};
        $known = array_find($this->activityBlocks(), static fn (stdClass $block): bool => $block->id === $blockId);
        if ($known === null && $this->control === 'unknown-block-not-found') {
            abort(404);
        }
        $readable = $this->readable($actor);
        if ($known !== null && ! $this->seesBlock($actor, $known)) {
            if ($this->control === 'trusts-block-cursor') {
                // Broken: a cursor this block issued opens it, whatever the actor may see now.
                $opened = false;
                $load = self::entries($known, $readable, $id);
                $answer = $this->paging($request, $id, $known)->answer($cursor, true, static function (?string $after, int $limit) use (&$opened, $load): array {
                    $opened = true;

                    return $load($after, $limit);
                });
                if ($opened) {
                    return $answer;
                }
            }
            if ($this->control === 'unseen-block-tells') {
                $refusal = Answers::refusal(404);
                $refusal->headers->set('X-Block', 'hidden');

                return $refusal;
            }
        }
        if ($known === null || ! $this->seesBlock($actor, $known)) {
            return $this->refuse(404);
        }
        if ($this->control === 'cursor-any-block') {
            // Broken: a cursor that opens for any block of the record continues this block's list.
            foreach ($this->activityBlocks() as $issuer) {
                $opened = false;
                $load = self::entries($known, $readable, $id);
                $answer = $this->paging($request, $id, $issuer)->answer($cursor, true, static function (?string $after, int $limit) use (&$opened, $load): array {
                    $opened = true;

                    return $load($after, $limit);
                });
                if ($opened) {
                    return $answer;
                }
            }
        }

        return $this->paging($request, $id, $known)->answer($cursor, true, self::entries($known, $readable, $id));
    }

    /**
     * `POST {widget.endpoint}/reorder` of a detail page's table widget (D92 item 2, D144): the
     * `400`s, then the record through the actor's scope and every named row among that
     * record's rows inside the scope (one `404` for the whole call), then the widget's `see` and
     * the reorder ability (`403`); `up` and `down` move among the record's rows in the scope.
     */
    private function widgetReorder(Request $request, string $key, stdClass $widget): Response
    {
        $actor = $this->actor($request);
        $keyColumn = (string) $this->case->input->resource->key;
        $record = $this->control === 'record-unchecked'
            ? (preg_match('/^(0|[1-9][0-9]{0,17})$/D', $key) === 1 ? (object) [$keyColumn => (int) $key] : null)
            : $this->reach($actor, $key);
        $foreignKey = (string) $widget->foreignKey;
        $ofRecord = static fn (Builder $rows): Builder => $record === null ? $rows->whereRaw('0 = 1') : $rows->where($foreignKey, $record->{$keyColumn});
        $narrow = $this->control === 'rows-any-record' && $record !== null ? null : $ofRecord;
        $allowed = ($this->control === 'no-see' || $this->can($actor, $widget->see ?? null))
            && $this->can($actor, $this->case->input->table->reorder->ability ?? throw new LogicException('a reorder without an ability'));
        if (! $allowed && $this->control === 'ability-first') {
            abort(403);
        }
        $tables = new CaseTables($this->app, $this->case, $this->control);
        $table = (new CaseDashboard($this->app, $this->case, $this->control))->widgetTable($widget, str_replace('{key}', $key, (string) $widget->endpoint));
        [$reorder] = Calls::reorder($request, $table, $tables->scope($actor, $narrow));
        if ($record === null) {
            abort(404);
        }
        if (! $allowed) {
            abort(403);
        }
        $tables->moveRows($actor, $reorder, $this->control === 'moves-across-records' ? null : $narrow);

        return response()->noContent();
    }

    private function spec(): stdClass
    {
        return $this->case->input->detail;
    }

    private function actor(Request $request): CaseActor
    {
        return $this->app->actorOf($request) ?? abort(403);
    }

    /** Whether the actor holds `$ability`; none declared (null) allows. */
    private function can(CaseActor $actor, mixed $ability): bool
    {
        return $ability === null || in_array(is_string($ability) ? $ability : throw new LogicException('an ability is not a string'), $actor->abilities, true);
    }

    /** The stored value column `$name` reads (its `source`, else its own name). */
    private function stored(stdClass $record, string $name): mixed
    {
        $source = (string) ($this->column($name)->source ?? $name);

        return property_exists($record, $source) ? $record->{$source} : throw new LogicException("the record has no `{$source}`");
    }

    /** A declared enum label, or a mistake in the case. */
    private static function label(stdClass $column, string $value): string
    {
        $label = $column->labels->{$value} ?? null;

        return is_string($label) ? $label : throw new LogicException("no label for `{$value}`");
    }

    /**
     * The record `$key` inside the actor's scope; null for one out of reach, unknown or not in
     * its canonical form.
     */
    private function reach(CaseActor $actor, string $key): ?stdClass
    {
        if (preg_match('/^(0|[1-9][0-9]{0,17})$/D', $key) !== 1) {
            return null;
        }
        $row = $this->app->scoped($this->case->input, $actor)->where((string) $this->case->input->resource->key, (int) $key)->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function column(string $name): ?stdClass
    {
        return array_find($this->case->input->table->columns ?? [], static fn (stdClass $column): bool => $column->name === $name);
    }

    /**
     * How the actor gets column `$name`: null when hidden (or no column), else the mask it
     * gets it under (null mask: plain), as `[$mask]`.
     *
     * @return array{?Mask}|null
     */
    private function shown(CaseActor $actor, string $name): ?array
    {
        $column = $this->column($name);
        if ($column === null) {
            return null;
        }
        if ($this->control === 'blocks-unfiltered') {
            return [null];
        }
        if (! $this->can($actor, $column->see ?? null)) {
            return null;
        }
        $sensitive = $column->sensitive ?? null;
        if ($sensitive instanceof stdClass && ! (is_string($sensitive->unmask ?? null) && $this->can($actor, $sensitive->unmask))) {
            return [Mask::fromWire($sensitive->mask)];
        }

        return [null];
    }

    /** D165, D183: a fields block item, a section item and a header meta item are built alike. */
    private function item(CaseActor $actor, stdClass $record, string $name): ?DetailItem
    {
        $shown = $this->shown($actor, $name);
        if ($shown === null) {
            return null;
        }
        $column = $this->column($name) ?? throw new LogicException("no column {$name}");
        $value = $this->stored($record, $name);
        [$mask] = $shown;
        $format = $column->format ?? null;
        $cell = match (true) {
            $value === null => Cell::null(),
            $mask !== null && $this->control === 'enum-masked-with-label' && $format === 'enum' => Cell::masked((string) $mask->apply($value))->text(self::label($column, (string) $value)),
            $mask !== null => Cell::masked((string) $mask->apply($value)),
            default => $this->formatted($column, $value, $record),
        };

        return DetailItem::make($name, (string) ($column->title ?? $name), $cell);
    }

    /** D181, D182, D198, D206: a formatted item is the table cell of its format. */
    private function formatted(stdClass $column, int|string $value, stdClass $record): Cell
    {
        $text = (string) $value;
        if ($this->control === 'cells-plain') {
            return Cell::of($text);
        }

        return match ($column->format ?? null) {
            'money' => Cell::money(Money::parse($text, (string) $record->{(string) $column->currency}), CaseTables::moneyText($text, (string) $record->{(string) $column->currency})),
            'phone' => CaseTables::phoneCell($text),
            'date' => Cell::of($text)->format(TextFormat::Date),
            'datetime' => Cell::of($text)->format(TextFormat::Datetime),
            'number' => Cell::of(Number::figure($text))->format(TextFormat::Number),
            'percent' => Cell::of($this->control === 'percent-as-fraction' ? (string) ((float) $text / 100) : Number::figure($text))->format(TextFormat::Percent),
            'time' => Cell::of($text)->format(TextFormat::Time),
            'email' => Cell::of($text)->format(TextFormat::Email),
            'uuid' => Cell::of(strtolower($text))->format(TextFormat::Uuid),
            'boolean' => Cell::of(match ($value) {
                1 => true,
                0 => false,
                default => throw new LogicException('a boolean stored as 1 or 0'),
            })->format(TextFormat::Boolean),
            'enum' => Cell::of($value)->text($this->control === 'enum-value-as-label' ? $text : self::label($column, $text))->format(TextFormat::Enum),
            'id' => Cell::of(is_int($value) && $value >= 0 ? $value : throw new LogicException('a non-negative id'))->format(TextFormat::Id),
            null => Cell::of($value),
            default => throw new LogicException("the workbench formats no `{$column->format}` item"),
        };
    }

    /** `GET {detail.url}`: the record's page; a `404` outside the scope. */
    private function page(Request $request, string $key): Response
    {
        $actor = $this->actor($request);
        // D157: the page ability first, before the record is looked up.
        if ($this->control !== 'ability-after-record' && ! $this->mayOpen($actor)) {
            return $this->refuse(403);
        }
        $record = $this->reach($actor, $key);
        if ($record === null) {
            return $this->refuse(404);
        }
        if ($this->control === 'ability-after-record' && ! $this->mayOpen($actor)) {
            return $this->refuse(403);
        }
        $spec = $this->spec();
        $id = (int) $record->{(string) $this->case->input->resource->key};
        $detail = Detail::make((string) $spec->id, (string) $record->{(string) $spec->title}, str_replace('{key}', (string) $id, (string) $spec->endpoint), $id);
        $sectioned = isset($spec->sections);
        foreach ($sectioned ? $spec->sections : ($spec->blocks ?? []) as $block) {
            if ($this->control !== 'blocks-unfiltered' && ! $this->can($actor, $block->see ?? null)) {
                continue;
            }
            if ($sectioned) {
                $section = DetailSection::make((string) $block->id)->title((string) $block->title);
                $items = $this->items($actor, $record, $block->fields);
                if ($items !== []) {
                    $detail->section($section->item(...$items));
                }

                continue;
            }
            $built = match ($block->type) {
                'fields' => ($items = $this->items($actor, $record, $block->fields)) === [] ? null : FieldsBlock::make((string) $block->id)->title((string) $block->title)->item(...$items),
                'media' => $this->mediaBlock($actor, $block, $id, $request),
                'component' => ComponentBlock::make((string) $block->id, (string) $block->component)->title((string) $block->title)->props($this->props($actor, $record, $block->props)),
                default => throw new LogicException("the workbench builds no `{$block->type}` detail block"),
            };
            if ($built !== null) {
                $detail->block($built);
            }
        }
        $meta = $this->items($actor, $record, $spec->meta ?? []);
        if ($meta !== []) {
            $detail->meta(...$meta);
        }
        $status = $this->status($actor, $record);
        if ($status !== null) {
            $detail->status($status);
        }
        $readable = $this->readable($actor);
        foreach ($this->activityBlocks() as $block) {
            if ($this->seesBlock($actor, $block)) {
                $detail->block($this->paging($request, $id, $block)->block(
                    ActivityBlock::make((string) $block->id)->title((string) $block->title),
                    self::entries($block, $readable, $id),
                ));
            }
        }

        $page = Pages::render(Page::detail($detail->authorize($actor->abilities)))->toResponse($request);

        // D211: a page of a signed media case is exactly `no-store` (control `signed-cacheable`: stored privately).
        if (! isset($this->case->input->media->signed)) {
            return $page;
        }

        return $this->control === 'signed-cacheable' ? ExactHeaderBag::cacheControl($page, 'private, max-age=600') : SignedMedia::answer($page);
    }

    /** A bare refusal (D157), or the framework's `{message}` under `refusal-with-body`. */
    private function refuse(int $status): Response
    {
        return $this->control === 'refusal-with-body' ? new JsonResponse(['message' => 'Refused'], $status) : Answers::refusal($status);
    }

    /**
     * @param  list<string>  $names
     * @return list<DetailItem>
     */
    private function items(CaseActor $actor, stdClass $record, array $names): array
    {
        return array_values(array_filter(array_map(fn (string $name): ?DetailItem => $this->item($actor, $record, $name), $names)));
    }

    /**
     * The record's own files, to an actor holding the block's `see` and `media.see`; absent when there are none. In a
     * signed case each URL is signed for this actor and login session (D211; control
     * `blocks-unsigned` sends the endpoint URL with a dead `?expires=0`).
     */
    private function mediaBlock(CaseActor $actor, stdClass $block, int $id, Request $request): ?MediaBlock
    {
        $media = $this->case->input->media;
        if ($this->control !== 'blocks-unfiltered' && ! $this->can($actor, $media->see ?? null)) {
            return null;
        }
        $signer = isset($media->signed) && $this->control !== 'blocks-unsigned' ? CaseMedia::signer($media) : null;
        $items = [];
        foreach (DB::connection(CaseApp::CONNECTION)->table((string) $media->table)->where((string) $media->foreignKey, $id)->orderBy('id')->get() as $file) {
            $path = str_replace('{id}', (string) $file->id, (string) $media->url);
            $items[] = Media::of((int) $file->id, $signer?->url($request, $path) ?? (isset($media->signed) ? $path.'?expires=0' : $path), name: (string) $file->name, mime: (string) $file->mime);
        }

        return $items === [] ? null : MediaBlock::make((string) $block->id)->title((string) $block->title)->item(...$items);
    }

    /**
     * A component block's props: the stored values of the columns the actor gets plain.
     *
     * @return array<string, mixed>
     */
    private function props(CaseActor $actor, stdClass $record, stdClass $props): array
    {
        $out = [];
        foreach (get_object_vars($props) as $prop => $column) {
            if ($this->shown($actor, (string) $column) === [null]) {
                $out[(string) $prop] = $this->stored($record, (string) $column);
            }
        }

        return $out;
    }

    /**
     * D183: the header status is the status column's badge behind its `see` and the column's;
     * D185: a badge has no masked form, so a status the actor gets masked is left out.
     */
    private function status(CaseActor $actor, stdClass $record): ?Badge
    {
        $status = $this->spec()->status ?? null;
        if (! $status instanceof stdClass) {
            return null;
        }
        $name = (string) $status->column;
        $shown = $this->shown($actor, $name);
        $may = ($this->control === 'header-unfiltered' || $this->can($actor, $status->see ?? null))
            && $shown !== null && ($shown === [null] || $this->control === 'header-masked-status');
        $text = $record->{$name};
        if (! $may || ! is_string($text) || $text === '') {
            return null;
        }

        return Badge::of($text, is_string($status->colors->{$text} ?? null) ? $status->colors->{$text} : null);
    }
}
