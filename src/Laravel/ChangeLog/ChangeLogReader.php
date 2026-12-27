<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Xite\Xitekit\Core\ChangeLog\ChangeLog;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Core\Detail\ChangeEvent;
use Xite\Xitekit\Core\Detail\ChangeItem;
use Xite\Xitekit\Core\Detail\ChangesBlock;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\FieldsBlock;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\FilterStrategy;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\InvalidTableQuery;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Tables;

/**
 * The change log of records (D249): the list page, its data call, the entry page and the
 * history of a record page, read from the spatie `activity_log` table (v5 layout, shared with
 * the Rust port), for one actor with the access of the moment.
 *
 * The application registers what it shows: per morph name the subject's read ability, its row
 * scope ({@see Reach}), its fields and optionally a stored scope snapshot; the causer store;
 * who reads the log and who reads unregistered entries. Every rule of D249 item 7 runs in the
 * SQL query, before paging and counting, so the page size, `total` and the last page say
 * nothing about hidden entries. Every answer, refusals included, is `Cache-Control: no-store`;
 * a refusal is bare and a hidden entry is the same `404` as an unknown one.
 *
 *     $log = ChangeLogReader::make(fn (User $user): bool => $user->can('changelog.view'))
 *         ->subject(ChangeLogSubject::model(Product::class, 'Product', fn (User $user): bool => $user->can('products.view'))
 *             ->reach(fn (User $user): Reach => Reach::team('team_id', $user->team_id))
 *             ->field(ChangeLogField::make('name', 'Name')));
 *
 *     Route::get('/change-log', fn (Request $request) => $log->index($request, $request->user()));
 *     Route::get('/_xk/table/change-log', fn (Request $request) => $log->index($request, $request->user()));
 *     Route::get('/change-log/{id}', fn (Request $request, string $id) => $log->show($request, $request->user(), $id));
 *
 * Own events, named logs and an entry reach (D250): {@see event()}, {@see log()},
 * {@see reach()}. Writing entries is the job of `HasChangeLog`: this class only reads, so a
 * Rust application's entries show here as well.
 */
final class ChangeLogReader
{
    /** The default URL of the list (D249 item 8); entries are at `{url}/{id}`. */
    public const string DEFAULT_URL = '/change-log';

    /** The default page size of the list. */
    public const int DEFAULT_PER_PAGE = 25;

    /** The spatie table. */
    public const string DEFAULT_TABLE = 'activity_log';

    /** The list's table id. */
    public const string TABLE_ID = 'change-log';

    /** The list's data endpoint (D249 item 8): route it to {@see index()} as well. */
    public const string ENDPOINT = '/_xk/table/change-log';

    /** The origins of D249 item 5, in their order. */
    public const array ORIGINS = ['ui', 'api', 'mcp', 'console', 'queue', 'system'];

    private const array TEXTS = [
        'ui.changes.title' => ['Changes', 'Зміни'],
        'ui.changes.entry' => ['Entry', 'Запис'],
        'ui.changes.causer.someone' => ['Someone', 'Хтось'],
        'ui.changes.causer.system' => ['System', 'Система'],
        'ui.changes.column.at' => ['Time', 'Час'],
        'ui.changes.column.causer' => ['By', 'Автор'],
        'ui.changes.column.event' => ['Event', 'Подія'],
        'ui.changes.column.fields' => ['Changed fields', 'Змінені поля'],
        'ui.changes.column.origin' => ['Source', 'Джерело'],
        'ui.changes.column.subject' => ['Record', 'Запис'],
        'ui.changes.event.created' => ['Created', 'Створено'],
        'ui.changes.event.deleted' => ['Deleted', 'Видалено'],
        'ui.changes.event.updated' => ['Updated', 'Змінено'],
        'ui.changes.filter.event' => ['Event', 'Подія'],
        'ui.changes.filter.log' => ['Log', 'Журнал'],
        'ui.changes.filter.origin' => ['Source', 'Джерело'],
        'ui.changes.filter.subject' => ['Record', 'Запис'],
        'ui.changes.filter.type' => ['Record type', 'Тип запису'],
        'ui.changes.origin.api' => ['API', 'API'],
        'ui.changes.origin.console' => ['Console', 'Консоль'],
        'ui.changes.origin.mcp' => ['MCP', 'MCP'],
        'ui.changes.origin.queue' => ['Queue', 'Черга'],
        'ui.changes.origin.system' => ['System', 'Система'],
        'ui.changes.origin.ui' => ['Interface', 'Інтерфейс'],
    ];

    private string $table = self::DEFAULT_TABLE;

    private string $url = self::DEFAULT_URL;

    private int $perPage = self::DEFAULT_PER_PAGE;

    private ?string $connection = null;

    private ?Closure $unregistered = null;

    /** @var list<ChangeLogSubject> */
    private array $subjects = [];

    private ?ChangeLogCausers $causers = null;

    /** @var list<array{string, string}> */
    private array $logs = [];

    /** @var list<array{string, string}> */
    private array $events = [];

    /** @var Closure(mixed): Reach|null */
    private ?Closure $reach = null;

    /** @param  Closure(mixed): bool  $ability */
    private function __construct(private readonly Closure $ability) {}

    /**
     * The change log of table `activity_log` at `/change-log`, read by actors `$ability` lets
     * through (the D249 default ability is `changelog.view`).
     *
     * @param  Closure(mixed): bool  $ability
     */
    public static function make(Closure $ability): self
    {
        return new self($ability);
    }

    /**
     * The activity table, `activity_log` by default.
     *
     * @throws InvalidArgumentException
     */
    public function table(string $table): self
    {
        $this->table = Check::name($table, 'change-log table');

        return $this;
    }

    /**
     * The list URL, `/change-log` by default: the routes are `GET {url}` and `GET {url}/{id}`.
     *
     * @throws InvalidArgumentException
     */
    public function url(string $url): self
    {
        $this->url = rtrim(Check::localHref($url), '/');

        return $this;
    }

    /**
     * Rows per page, 25 by default.
     *
     * @throws InvalidArgumentException
     */
    public function perPage(int $perPage): self
    {
        $this->perPage = Check::between($perPage, 1, 100, 'change-log perPage');

        return $this;
    }

    /** The database connection of the activity table and the registered tables; the default one by default. */
    public function connection(?string $connection): self
    {
        $this->connection = $connection;

        return $this;
    }

    /**
     * Who reads entries of unregistered types and of records gone without a matching
     * snapshot, every attribute masked (D249 item 7.2). Nobody without it.
     *
     * @param  Closure(mixed): bool  $ability
     */
    public function unregistered(Closure $ability): self
    {
        $this->unregistered = $ability;

        return $this;
    }

    /**
     * Register subjects; the `type` filter lists them in this order.
     *
     * @throws InvalidArgumentException for a morph name registered twice
     */
    public function subject(ChangeLogSubject ...$subjects): self
    {
        foreach ($subjects as $subject) {
            if (array_any($this->subjects, static fn (ChangeLogSubject $known): bool => $known->type === $subject->type)) {
                throw new InvalidArgumentException("change-log subject `{$subject->type}` is registered twice");
            }
            $this->subjects[] = $subject;
        }

        return $this;
    }

    /** The causer store; without it every causer is "someone". */
    public function causers(ChangeLogCausers $causers): self
    {
        $this->causers = $causers;

        return $this;
    }

    /**
     * Read only the entries of log `$name` (the `log_name` column); call it again for more
     * logs. With two or more, the list has a `log` filter whose options are the titles, in
     * this order. The limit is part of the query on every surface, so an entry of another log
     * (or of none) is the same `404` as an unknown one. Without it every log is read.
     *
     * @throws InvalidArgumentException when `$name` is not an own-event name (D250 item 6)
     */
    public function log(string $name, string $title): self
    {
        if (! ChangeLog::ownName($name)) {
            throw new InvalidArgumentException("change log: the log name `{$name}` is not lower-case letters, digits and `_`, starting with a letter, at most 64 characters (D250)");
        }
        $this->logs = self::declare($this->logs, $name, Check::title($title, 'change-log log title'));

        return $this;
    }

    /**
     * The title of the application's own event `$name` (such as `published`), shown in the
     * list, on the entry page and in the history, and an option of the `event` filter. An
     * event that is not declared shows its stored name. `created`, `updated` and `deleted`
     * keep their own texts.
     *
     * @throws InvalidArgumentException when `$name` is not an own-event name (D250 item 1)
     */
    public function event(string $name, string $title): self
    {
        if (! ChangeLog::ownName($name)) {
            throw new InvalidArgumentException("change log: the event name `{$name}` is not lower-case letters, digits and `_`, starting with a letter, at most 64 characters (D250)");
        }
        if (ChangeEvent::tryFrom($name) === null) {
            $this->events = self::declare($this->events, $name, Check::title($title, 'change-log event title'));
        }

        return $this;
    }

    /**
     * The entries `$actor` reaches by columns of the activity table itself, such as a tenant
     * column the application added to it. It narrows every surface on top of the subjects'
     * own reach, entries of unregistered types included. Without it nothing is narrowed.
     *
     * @param  Closure(mixed): Reach  $reach
     */
    public function reach(Closure $reach): self
    {
        $this->reach = $reach;

        return $this;
    }

    /** Whether `$actor` reads the log. */
    public function allows(mixed $actor): bool
    {
        return ($this->ability)($actor) === true;
    }

    /** The list table for `$actor` (D249 item 8). */
    public function listTable(mixed $actor, string $locale = 'en'): Table
    {
        $title = static fn (string $name): string => self::text("ui.changes.column.{$name}", $locale);
        $table = Table::make(self::TABLE_ID)
            ->title(self::text('ui.changes.title', $locale))
            ->endpoint(self::ENDPOINT)
            ->column(
                Column::text('at', TextFormat::Datetime)->sortable()->title($title('at')),
                Column::badge('event')->title($title('event')),
                Column::text('subject')->title($title('subject')),
                Column::text('causer')->title($title('causer')),
                Column::badge('origin')->title($title('origin')),
                Column::text('fields')->title($title('fields')),
            )
            ->sort('-at', 'at')
            ->perPage($this->perPage);
        $select = static fn (string $name): Filter => Filter::select($name)
            ->title(self::text("ui.changes.filter.{$name}", $locale))
            ->strategy(FilterStrategy::Exact);
        $readable = $this->readable($actor);
        if ($readable !== []) {
            $types = $select('type');
            foreach ($readable as $subject) {
                $types->option($subject->type, $subject->title);
            }
            $table->filter($types);
        }
        if (count($this->logs) > 1) {
            $logs = $select('log');
            foreach ($this->logs as [$name, $logTitle]) {
                $logs->option($name, $logTitle);
            }
            $table->filter($logs);
        }
        $events = $select('event');
        foreach (ChangeEvent::cases() as $event) {
            $events->option($event->value, self::text("ui.changes.event.{$event->value}", $locale));
        }
        foreach ($this->events as [$name, $eventTitle]) {
            $events->option($name, $eventTitle);
        }
        $origins = $select('origin');
        foreach (self::ORIGINS as $origin) {
            $origins->option($origin, self::text("ui.changes.origin.{$origin}", $locale));
        }

        return $table->filter($events, $origins, Filter::text('subject')
            ->title(self::text('ui.changes.filter.subject', $locale))
            ->strategy(FilterStrategy::Exact));
    }

    /**
     * `GET {url}` (and the data endpoint): the list page for a visit, its rows for a plain-JSON
     * data call (D249 item 8); a bare `403` without the log's ability, a `422` (D41) for a
     * `select` filter value outside the actor's options on a data call.
     */
    public function index(Request $request, mixed $actor, string $locale = 'en'): Response
    {
        if (! $this->allows($actor)) {
            return Answers::refusal(403);
        }
        $table = $this->listTable($actor, $locale);
        try {
            $query = Tables::query($request, $table);
        } catch (InvalidTableQuery $error) {
            return ExactHeaderBag::cacheControl($error->render(), 'no-store');
        }
        $data = $table->visibleData($this->rows($actor, $query, $locale));
        $response = Client::of($request) === Client::Json
            ? new JsonResponse($data)
            : Pages::render(Page::table($table, $data)->queryErrors($query), $request)->toResponse($request);

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }

    /**
     * `GET {url}/{id}`: the entry page (D249 item 9); a bare `403` without the log's ability,
     * the same bare `404` for an id that is unknown, malformed or hidden.
     */
    public function show(Request $request, mixed $actor, string $id, string $locale = 'en'): Response
    {
        if (! $this->allows($actor)) {
            return Answers::refusal(403);
        }
        if (preg_match('/^[1-9][0-9]{0,15}$/', $id) !== 1) {
            return Answers::refusal(404);
        }
        $key = (int) $id;
        $seen = $this->view($actor, $this->entries($this->base($actor)->where("{$this->table}.id", $key)), $locale)[0] ?? null;
        if ($seen === null) {
            return Answers::refusal(404);
        }
        $fields = FieldsBlock::make('entry')->title(self::text('ui.changes.entry', $locale));
        foreach (['at', 'event', 'subject', 'causer', 'origin'] as $name) {
            $fields->item(DetailItem::make($name, self::text("ui.changes.column.{$name}", $locale), $seen['cells'][$name]));
        }
        $blocks = [$fields];
        // The block's `event` has only the three names of D249: an application's own event
        // sends its changes as an update, and no block when it stores none.
        if ($seen['entry']['named'] === null || $seen['items'] !== []) {
            $blocks[] = ChangesBlock::make('changes', $seen['entry']['event'])
                ->title(self::text('ui.changes.title', $locale))
                ->item(...$seen['items']);
        }
        $detail = Detail::make('change-log.show', $seen['title'], "/_xk/change-log/{$key}", $key)->block(...$blocks);

        return ExactHeaderBag::cacheControl(Pages::render(Page::detail($detail), $request)->toResponse($request), 'no-store');
    }

    /**
     * The history of one record for its page's `activity` block (D249 item 11): a loader for
     * `ActivityPaging::block()` and `ActivityPaging::answer()`, the entries of subject `$type`
     * with key `$key` that `$actor` may see now, newest first (keyset: the entry id). Null when
     * `$actor` does not read the log: leave the block out.
     *
     * @return (Closure(?string, int): list<array{string, ActivityEntry}>)|null
     */
    public function history(mixed $actor, string $type, int|string $key, string $locale = 'en'): ?Closure
    {
        if (! $this->allows($actor)) {
            return null;
        }

        return function (?string $after, int $limit) use ($actor, $type, $key, $locale): array {
            $log = $this->table;
            $query = $this->base($actor)->where("{$log}.subject_type", $type);
            $this->keyIn($query, "{$log}.subject_id", [(string) $key]);
            if ($after !== null && preg_match('/^[1-9][0-9]{0,15}$/', $after) === 1) {
                $query->where("{$log}.id", '<', (int) $after);
            }
            $entries = $this->entries($query->orderByDesc("{$log}.id")->limit(max(1, $limit)));
            $loaded = [];
            foreach ($this->view($actor, $entries, $locale) as $seen) {
                $event = $this->eventText($seen['entry'], $locale);
                $labels = array_map(static fn (ChangeItem $item): string => $item->label, $seen['items']);
                $line = $labels === [] ? $event : $event.': '.implode(', ', $labels);
                $loaded[] = [(string) $seen['entry']['id'], ActivityEntry::make($seen['entry']['at'], $line)->actor($seen['actor'])];
            }

            return $loaded;
        };
    }

    /** `{url}?filter[subject]=<type>:<key>`: the full history link of a record page. */
    public function historyHref(string $type, int|string $key): string
    {
        return $this->url.'?filter%5Bsubject%5D='.rawurlencode($type).'%3A'.rawurlencode((string) $key);
    }

    private static function text(string $key, string $locale): string
    {
        $uk = $locale === 'uk' || str_starts_with($locale, 'uk-');

        return self::TEXTS[$key][$uk ? 1 : 0] ?? $key;
    }

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function seesUnregistered(mixed $actor): bool
    {
        return $this->unregistered !== null && ($this->unregistered)($actor) === true;
    }

    /** @return list<ChangeLogSubject> */
    private function readable(mixed $actor): array
    {
        return array_values(array_filter($this->subjects, static fn (ChangeLogSubject $subject): bool => $subject->allows($actor)));
    }

    /** The entries `$actor` may see (D249 item 7), as a query on the activity table. */
    private function base(mixed $actor): Builder
    {
        $query = $this->db()->table($this->table);
        $log = $this->table;
        $unregistered = $this->seesUnregistered($actor);
        $query->where(function (Builder $shown) use ($actor, $log, $unregistered): void {
            $any = false;
            foreach ($this->readable($actor) as $subject) {
                $any = true;
                $reach = $subject->reachOf($actor);
                $names = array_map(
                    static fn (ChangeLogField $field): string => $field->name,
                    array_values(array_filter($subject->fields(), static fn (ChangeLogField $field): bool => $field->seenBy($actor))),
                );
                $shown->orWhere(function (Builder $entry) use ($subject, $reach, $names, $log): void {
                    $entry->where("{$log}.subject_type", $subject->type)
                        ->where(function (Builder $record) use ($subject, $reach): void {
                            $record->whereExists($this->record($subject, $reach))
                                ->orWhere(function (Builder $gone) use ($subject, $reach): void {
                                    $gone->whereNotExists($this->record($subject, null));
                                    $this->goneShown($gone, $subject, $reach);
                                });
                        })
                        ->where(function (Builder $fields) use ($names, $log): void {
                            $fields->whereIn("{$log}.event", [ChangeEvent::Created->value, ChangeEvent::Deleted->value])
                                ->orWhere(function (Builder $note) use ($log): void {
                                    $note->where("{$log}.event", '!=', ChangeEvent::Updated->value);
                                    $this->storesNothing($note, "{$log}.attribute_changes->old");
                                    $this->storesNothing($note, "{$log}.attribute_changes->attributes");
                                    $note->whereJsonDoesntContainKey("{$log}.properties->xitekit->secretChanged");
                                });
                            foreach ($names as $name) {
                                $fields->orWhereJsonContainsKey("{$log}.attribute_changes->old->{$name}")
                                    ->orWhereJsonContainsKey("{$log}.attribute_changes->attributes->{$name}")
                                    ->orWhereJsonContains("{$log}.properties->xitekit->secretChanged", $name);
                            }
                        });
                });
                if ($unregistered) {
                    $shown->orWhere(function (Builder $entry) use ($subject, $reach, $log): void {
                        $entry->where("{$log}.subject_type", $subject->type)
                            ->whereNotExists($this->record($subject, null))
                            ->whereNot(function (Builder $shown) use ($subject, $reach): void {
                                $this->goneShown($shown, $subject, $reach);
                            });
                    });
                }
            }
            if ($unregistered) {
                $any = true;
                $types = array_map(static fn (ChangeLogSubject $subject): string => $subject->type, $this->subjects);
                if ($types === []) {
                    $shown->orWhereRaw('1 = 1');
                } else {
                    $shown->orWhereNotIn("{$log}.subject_type", $types);
                }
            }
            if (! $any) {
                $shown->whereRaw('1 = 0');
            }
        });
        if ($this->logs !== []) {
            $query->whereIn(new BinaryCast("{$log}.log_name"), array_map(static fn (array $log): string => $log[0], $this->logs));
        }
        if ($this->reach !== null) {
            self::reached($query, ($this->reach)($actor), $log);
        }

        return $query;
    }

    /** The record of an entry's subject that exists now (not soft-deleted), within `$reach` when given. */
    private function record(ChangeLogSubject $subject, ?Reach $reach): Closure
    {
        return function (Builder $record) use ($subject, $reach): void {
            $table = $subject->table;
            $record->selectRaw('1')->from($table)
                ->where(new TextCast("{$table}.{$subject->keyColumn()}"), '=', new TextCast("{$this->table}.subject_id"));
            $trashed = $subject->trashedColumn();
            if ($trashed !== null) {
                $record->whereNull("{$table}.{$trashed}");
            }
            if ($reach !== null) {
                self::reached($record, $reach, $table);
            }
        };
    }

    /** Rows of `$table` within `$reach`: no condition for the bypass, none at all for no pair or a null value. */
    private static function reached(Builder $query, Reach $reach, string $table): void
    {
        if ($reach->all) {
            return;
        }
        if ($reach->where === [] || in_array(null, $reach->where, true)) {
            $query->whereRaw('1 = 0');

            return;
        }
        foreach ($reach->where as $column => $value) {
            $query->where("{$table}.{$column}", '=', $value);
        }
    }

    /** The condition that an entry of a record that is gone shows: the bypass, or a matching scope snapshot. */
    private function goneShown(Builder $query, ChangeLogSubject $subject, Reach $reach): void
    {
        if ($reach->all) {
            $query->whereRaw('1 = 1');

            return;
        }
        $snapshot = $subject->snapshotColumns();
        // As `reached()`: a reach with a null value reaches nothing, gone records included.
        if ($snapshot === [] || in_array(null, $reach->where, true) || array_any($snapshot, static fn (string $column): bool => ! array_key_exists($column, $reach->where))) {
            $query->whereRaw('1 = 0');

            return;
        }
        foreach ($snapshot as $column) {
            $value = $reach->where[$column] ?? null;
            if ($value === null) {
                continue;
            }
            $path = "{$this->table}.properties->xitekit->scope->{$column}";
            // The key test first: a missing member makes JSON containment NULL on PostgreSQL and
            // MySQL, and `NOT` of NULL would hide the entry from the unregistered branch.
            $query->whereJsonContainsKey($path)->where(function (Builder $held) use ($path, $value): void {
                foreach (self::forms($value) as $form) {
                    $held->orWhereJsonContains($path, $form);
                }
            });
        }
    }

    /**
     * The JSON forms one value is stored under: a number also as its text, a canonical integer
     * text also as the number, so the stored type does not decide (D249 item 7.3).
     *
     * @return list<string|int|bool>
     */
    private static function forms(string|int|bool $value): array
    {
        return match (true) {
            is_int($value) => [$value, (string) $value],
            is_string($value) && preg_match('/^-?(0|[1-9][0-9]{0,17})$/', $value) === 1 => [$value, (int) $value],
            default => [$value],
        };
    }

    /**
     * `$column` (as text) is one of `$ids`.
     *
     * @param  list<string>  $ids
     */
    private function keyIn(Builder $query, string $column, array $ids): void
    {
        $query->whereIn(new TextCast($column), $ids);
    }

    /**
     * @return list<array{id: int, type: string, key: string, event: ChangeEvent, named: ?string, causer: array{string, string}|null, old: array<string, mixed>, new: array<string, mixed>, origin: string, secretChanged: list<string>, scope: array<string, mixed>|null, at: string}>
     */
    private function entries(Builder $query): array
    {
        $log = $this->table;
        $rows = $query->select(array_map(static fn (string $column): string => "{$log}.{$column}", [
            'id', 'subject_type', 'subject_id', 'event', 'causer_type', 'causer_id', 'attribute_changes', 'properties', 'created_at',
        ]))->get();
        $entries = [];
        foreach ($rows as $row) {
            $changes = self::object($row->attribute_changes);
            $properties = self::object($row->properties);
            $xitekit = self::object($properties['xitekit'] ?? null);
            $origin = $xitekit['origin'] ?? null;
            $secretChanged = is_array($xitekit['secretChanged'] ?? null) ? array_values(array_filter($xitekit['secretChanged'], is_string(...))) : [];
            $causerType = $row->causer_type;
            $causerId = $row->causer_id;
            $stored = is_string($row->event) ? $row->event : '';
            $event = ChangeEvent::tryFrom($stored);
            $entries[] = [
                'id' => is_numeric($row->id) ? (int) $row->id : 0,
                'type' => is_string($row->subject_type) ? $row->subject_type : '',
                'key' => self::keyText($row->subject_id),
                'event' => $event ?? ChangeEvent::Updated,
                'named' => $event === null && $stored !== '' ? $stored : null,
                'causer' => is_string($causerType) && $causerId !== null ? [$causerType, self::keyText($causerId)] : null,
                'old' => self::object($changes['old'] ?? null),
                'new' => self::object($changes['attributes'] ?? null),
                'origin' => is_string($origin) && in_array($origin, self::ORIGINS, true) ? $origin : 'system',
                'secretChanged' => $secretChanged,
                'scope' => ($xitekit['scope'] ?? null) instanceof stdClass ? self::object($xitekit['scope']) : null,
                'at' => self::instant($row->created_at),
            ];
        }

        return $entries;
    }

    /**
     * A JSON object member (or a JSON document holding one) as name => value; anything else is empty.
     *
     * @return array<string, mixed>
     */
    private static function object(mixed $value): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException) {
                return [];
            }
        }
        if (! $value instanceof stdClass) {
            return [];
        }
        $object = [];
        foreach (get_object_vars($value) as $name => $member) {
            $object[(string) $name] = $member;
        }

        return $object;
    }

    private static function keyText(mixed $key): string
    {
        return match (true) {
            is_int($key) => (string) $key,
            is_float($key) => CanonicalJson::number($key),
            is_scalar($key) => (string) $key,
            default => '',
        };
    }

    private static function instant(mixed $at): string
    {
        try {
            $instant = $at instanceof DateTimeInterface
                ? Date::instance($at)
                : Date::parse(is_string($at) ? $at : '', Config::string('app.timezone', 'UTC'));

            return $instant->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return '1970-01-01T00:00:00Z';
        }
    }

    /** D249 item 7.3: values compare as their text, so `10` and `"10"` agree; null never. */
    private static function same(mixed $held, mixed $wanted): bool
    {
        $text = static fn (mixed $value): ?string => match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => CanonicalJson::number($value),
            default => null,
        };

        return $text($held) !== null && $text($held) === $text($wanted);
    }

    /** @param  array<string, mixed>|null  $scope */
    private static function goneShownRow(ChangeLogSubject $subject, Reach $reach, ?array $scope): bool
    {
        if ($reach->all) {
            return true;
        }
        $snapshot = $subject->snapshotColumns();
        if ($scope === null || $snapshot === [] || in_array(null, $reach->where, true)) {
            return false;
        }

        return array_all($snapshot, static fn (string $column): bool => array_key_exists($column, $reach->where)
            && array_key_exists($column, $scope) && self::same($scope[$column], $reach->where[$column]));
    }

    /**
     * How `$actor` sees `$entries` (all of them visible by the SQL filter).
     *
     * @param  list<array{id: int, type: string, key: string, event: ChangeEvent, named: ?string, causer: array{string, string}|null, old: array<string, mixed>, new: array<string, mixed>, origin: string, secretChanged: list<string>, scope: array<string, mixed>|null, at: string}>  $entries
     * @return list<array{entry: array{id: int, type: string, key: string, event: ChangeEvent, named: ?string, causer: array{string, string}|null, old: array<string, mixed>, new: array<string, mixed>, origin: string, secretChanged: list<string>, scope: array<string, mixed>|null, at: string}, cells: array<string, Cell>, items: list<ChangeItem>, title: string, actor: string}>
     */
    private function view(mixed $actor, array $entries, string $locale): array
    {
        /** @var array<string, array{array<string, true>, array<string, true>}> $records */
        $records = [];
        foreach ($this->readable($actor) as $subject) {
            $ids = array_values(array_unique(array_map(
                static fn (array $entry): string => $entry['key'],
                array_filter($entries, static fn (array $entry): bool => $entry['type'] === $subject->type),
            )));
            if ($ids === []) {
                continue;
            }
            $key = "{$subject->table}.{$subject->keyColumn()}";
            $all = $this->db()->table($subject->table);
            $this->keyIn($all, $key, $ids);
            $trashed = $subject->trashedColumn();
            if ($trashed !== null) {
                $all->whereNull("{$subject->table}.{$trashed}");
            }
            $reached = clone $all;
            self::reached($reached, $subject->reachOf($actor), $subject->table);
            $read = static fn (Builder $query): array => array_fill_keys(
                array_map(self::keyText(...), $query->pluck($key)->all()),
                true,
            );
            $records[$subject->type] = [$read($all), $read($reached)];
        }
        $names = $this->causerNames($actor, $entries);
        $unregistered = $this->seesUnregistered($actor);
        $seen = [];
        foreach ($entries as $entry) {
            $subject = array_find($this->readable($actor), static fn (ChangeLogSubject $subject): bool => $subject->type === $entry['type']);
            $registered = false;
            if ($subject !== null) {
                [$existing, $reached] = $records[$subject->type];
                $registered = isset($existing[$entry['key']])
                    ? isset($reached[$entry['key']])
                    : self::goneShownRow($subject, $subject->reachOf($actor), $entry['scope']);
            }
            $item = static function (string $name, string $label, bool $masked) use ($entry): ChangeItem {
                if ($masked) {
                    return ChangeItem::masked($name, $label);
                }
                try {
                    return ChangeItem::shown(
                        $name,
                        $label,
                        ChangeLog::text($entry['old'][$name] ?? null),
                        ChangeLog::text($entry['new'][$name] ?? null),
                    );
                } catch (JsonException) {
                    return ChangeItem::masked($name, $label);
                }
            };
            // The SQL filter decides; should the row check disagree (a stored scope of another
            // JSON type, a case-insensitive collation), only an actor with the unregistered
            // ability sees the entry, masked.
            if (! $registered && ! $unregistered) {
                continue;
            }
            $items = [];
            if ($subject !== null && $registered) {
                foreach ($subject->fields() as $field) {
                    if (! $field->seenBy($actor) || ! (array_key_exists($field->name, $entry['old'])
                        || array_key_exists($field->name, $entry['new']) || in_array($field->name, $entry['secretChanged'], true))) {
                        continue;
                    }
                    $items[] = $item($field->name, $field->label, $subject->masks($field) || $field->maskedFor($actor, $entry['secretChanged']));
                }
                $title = $subject->title;
            } else {
                $stored = array_values(array_unique([...array_keys($entry['old']), ...array_keys($entry['new']), ...$entry['secretChanged']]));
                sort($stored, SORT_STRING);
                foreach ($stored as $name) {
                    if (Validate::name($name)) {
                        $items[] = $item($name, $name, true);
                    }
                }
                $title = $entry['type'];
            }
            $items = array_slice($items, 0, ChangeLog::MAX_ITEMS);
            $causerName = $entry['causer'] === null ? null : ($names[$entry['causer'][0]."\0".$entry['causer'][1]] ?? null);
            $actorName = $causerName ?? self::text($entry['causer'] === null ? 'ui.changes.causer.system' : 'ui.changes.causer.someone', $locale);
            $causer = $causerName === null ? Cell::null()->text($actorName) : Cell::of($causerName);
            $subjectText = "{$title} #{$entry['key']}";
            $seen[] = [
                'entry' => $entry,
                'cells' => [
                    'at' => Cell::of($entry['at'])->format(TextFormat::Datetime),
                    'event' => Cell::of($entry['named'] ?? $entry['event']->value)->text($this->eventText($entry, $locale)),
                    'subject' => Cell::of("{$entry['type']}:{$entry['key']}")->text($subjectText),
                    'causer' => $causer,
                    'origin' => Cell::of($entry['origin'])->text(self::text("ui.changes.origin.{$entry['origin']}", $locale)),
                    'fields' => Cell::of(array_map(static fn (ChangeItem $item): string => $item->label, $items)),
                ],
                'items' => $items,
                'title' => $subjectText,
                'actor' => $actorName,
            ];
        }

        return $seen;
    }

    /**
     * The names of the causers `$actor` may see, by `"type\0id"`.
     *
     * @param  list<array{causer: array{string, string}|null}>  $entries
     * @return array<string, string>
     */
    private function causerNames(mixed $actor, array $entries): array
    {
        $causers = $this->causers;
        if ($causers === null) {
            return [];
        }
        $ids = [];
        foreach ($entries as $entry) {
            if ($entry['causer'] !== null && $entry['causer'][0] === $causers->type) {
                $ids[$entry['causer'][1]] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $key = "{$causers->table}.{$causers->keyColumn()}";
        $query = $this->db()->table($causers->table);
        $this->keyIn($query, $key, array_map(strval(...), array_keys($ids)));
        self::reached($query, $causers->reachOf($actor), $causers->table);
        $names = [];
        foreach ($query->select([$key, "{$causers->table}.{$causers->label}"])->get() as $row) {
            $values = array_values(get_object_vars($row));
            if (is_string($values[1] ?? null)) {
                $names[$causers->type."\0".self::keyText($values[0])] = $values[1];
            }
        }

        return $names;
    }

    /** The rows of one page of the list for `$actor`. */
    private function rows(mixed $actor, TableQuery $query, string $locale): TableData
    {
        $log = $this->table;
        $base = $this->base($actor);
        $readable = array_map(static fn (ChangeLogSubject $subject): string => $subject->type, $this->readable($actor));
        foreach ($query->filters as $name => $input) {
            $value = $input->value;
            if (! is_string($value)) {
                continue;
            }
            match ($name) {
                'type' => $base->where("{$log}.subject_type", $value),
                'event' => $base->where("{$log}.event", $value),
                'log' => $base->where(new BinaryCast("{$log}.log_name"), $value),
                'origin' => $this->originIs($base, $value),
                'subject' => $this->subjectIs($base, $value, $readable),
                default => null,
            };
        }
        $total = (clone $base)->count();
        $descending = isset($query->sort[0]) ? $query->sort[0]->descending : true;
        $direction = $descending ? 'desc' : 'asc';
        $page = $base->orderBy("{$log}.created_at", $direction)->orderBy("{$log}.id", $direction)
            ->limit($query->perPage)->offset($query->offset());
        $rows = [];
        foreach ($this->view($actor, $this->entries($page), $locale) as $seen) {
            $row = Row::of($seen['entry']['id']);
            foreach ($seen['cells'] as $name => $cell) {
                $row->cell($name, $cell);
            }
            $rows[] = $row;
        }

        return TableData::of($rows, $query->meta($total));
    }

    /** `properties.xitekit.origin` reads as `$origin` (unknown or missing: `system`). */
    private function originIs(Builder $query, string $origin): void
    {
        $path = "{$this->table}.properties->xitekit->origin";
        if ($origin !== 'system') {
            $query->where($path, $origin);

            return;
        }
        $query->where(static function (Builder $system) use ($path): void {
            $system->whereNull($path)->orWhereNotIn($path, array_values(array_diff(self::ORIGINS, ['system'])));
        });
    }

    /**
     * `filter[subject]=<type>:<key>` of a type the actor reads; anything else matches nothing,
     * without a hint (D249 item 8).
     *
     * @param  list<string>  $readable
     */
    private function subjectIs(Builder $query, string $value, array $readable): void
    {
        $parts = explode(':', $value, 2);
        if (count($parts) !== 2 || $parts[1] === '' || ! in_array($parts[0], $readable, true)) {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where("{$this->table}.subject_type", $parts[0]);
        $this->keyIn($query, "{$this->table}.subject_id", [$parts[1]]);
    }

    /**
     * A side that is missing, `{}` or `[]` stores nothing (D250 item 2).
     */
    private function storesNothing(Builder $query, string $path): void
    {
        $query->where(function (Builder $empty) use ($path): void {
            $empty->whereJsonDoesntContainKey($path)
                ->orWhere($path, '{}')
                ->orWhere($path, '[]');
        });
    }

    /**
     * The text of an entry's event: the dictionary's for the three of D249, else the declared
     * title or the stored name.
     *
     * @param  array{event: ChangeEvent, named: ?string}  $entry
     */
    private function eventText(array $entry, string $locale): string
    {
        if ($entry['named'] === null) {
            return self::text("ui.changes.event.{$entry['event']->value}", $locale);
        }
        foreach ($this->events as [$name, $title]) {
            if ($name === $entry['named']) {
                return $title;
            }
        }

        return $entry['named'];
    }

    /**
     * @param  list<array{string, string}>  $list
     * @return list<array{string, string}>
     */
    private static function declare(array $list, string $name, string $title): array
    {
        foreach ($list as $index => [$held]) {
            if ($held === $name) {
                $list[$index] = [$name, $title];

                return $list;
            }
        }
        $list[] = [$name, $title];

        return $list;
    }
}
