<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Validate;

/**
 * One widget of a dashboard (`$defs/widget`) or of a detail page's widget block: a stat, a
 * table, a chart (D78), a list or a progress bar (D119), embedded in the page or loaded lazily
 * from a URL under `/_xk/`. A widget gated with `can()` / `visibleIf()` is left out for an
 * actor who may not see it.
 */
abstract class Widget
{
    use Gated;

    /** Shortest live refresh (D110), in milliseconds. */
    public const int MIN_REFRESH_MS = 15_000;

    /** Longest live refresh (D110), in milliseconds. */
    public const int MAX_REFRESH_MS = 3_600_000;

    private ?int $span = null;

    protected function __construct(public readonly string $id)
    {
        Check::identifier($id, 'widget id');
    }

    /** A number or money stat in the page. */
    public static function stat(string $id, string $label, Money|BigDecimal|int|string $value): StatWidget
    {
        return new StatWidget($id, $label, StatContent::number($value), null);
    }

    /** A stat in the page with any value (D55). */
    public static function statContent(string $id, string $label, StatContent $content): StatWidget
    {
        return new StatWidget($id, $label, $content, null);
    }

    /** A stat loaded with `GET {url}` (D56); `$type` is the `valueType` of the answer. */
    public static function lazyStat(string $id, string $label, string $url, ?StatValueType $type = null): StatWidget
    {
        return new StatWidget($id, $label, null, self::checkUrl($url), $type);
    }

    /** A table with its first page in the page. */
    public static function table(string $id, Table $table, TableData $data): TableWidget
    {
        return new TableWidget($id, $table, $data, null);
    }

    /** A table loaded with `GET {url}` (answer `TableWidgetResponse`). */
    public static function lazyTable(string $id, string $url): TableWidget
    {
        return new TableWidget($id, null, null, self::checkUrl($url));
    }

    /** @param  iterable<ListItem>  $items */
    public static function list(string $id, string $title, iterable $items): ListWidget
    {
        $list = [];
        foreach ($items as $item) {
            $list[] = $item;
        }

        return new ListWidget($id, $title, $list, null);
    }

    /** A list loaded with `GET {url}` (answer `ListWidgetResponse`). */
    public static function lazyList(string $id, string $title, string $url): ListWidget
    {
        return new ListWidget($id, $title, null, self::checkUrl($url));
    }

    public static function progress(string $id, string $label, BigDecimal|int|string $value, BigDecimal|int|string $max): ProgressWidget
    {
        return new ProgressWidget($id, $label, ProgressReading::of($value, $max), null);
    }

    /** A progress bar loaded with `GET {url}` (answer `ProgressReading`). */
    public static function lazyProgress(string $id, string $label, string $url): ProgressWidget
    {
        return new ProgressWidget($id, $label, null, self::checkUrl($url));
    }

    public static function chart(string $id, string $title, ChartKind $kind, ChartData $data): ChartWidget
    {
        return new ChartWidget($id, $title, $kind, $data, null);
    }

    /** A chart loaded with `GET {url}` (answer `ChartWidgetResponse`). */
    public static function lazyChart(string $id, string $title, ChartKind $kind, string $url): ChartWidget
    {
        return new ChartWidget($id, $title, $kind, null, self::checkUrl($url));
    }

    /**
     * `$defs/widgetUrl`: a plain path under `/_xk/` (no `.` or `..` segment, no `%`, `\`, query
     * or fragment) whose next segment starts with `a-z` or `0-9`.
     */
    public static function isUrl(string $url): bool
    {
        return Validate::endpoint($url) && preg_match('#^/_xk/[a-z0-9]#', $url) === 1;
    }

    /** Columns of the page grid, 1 to 12 and at most the grid's `cols` (D62). */
    public function span(int $span): static
    {
        $this->span = Check::between($span, 1, 12, "widget `{$this->id}` span");

        return $this;
    }

    /**
     * Resolve the `can()` gates of this widget and of what it holds for one actor.
     *
     * @internal use `Dashboard::authorize()`
     */
    public function authorize(Permissions $permissions): void
    {
        $this->gate()->authorize($permissions);
    }

    /**
     * The widget as this actor gets it.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the widget breaks a rule
     */
    public function toWire(): array
    {
        return ['type' => $this->type(), 'id' => $this->id, ...self::compact(['span' => $this->span]), ...$this->body()];
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    abstract protected function type(): string;

    /**
     * The members after `type` and `id`, without absent ones.
     *
     * @return array<string, mixed>
     */
    abstract protected function body(): array;

    /**
     * @param  array<string, mixed>  $members
     * @return array<string, mixed>
     */
    protected static function compact(array $members): array
    {
        return array_filter($members, static fn (mixed $value): bool => $value !== null);
    }

    protected static function checkUrl(string $url): string
    {
        return self::isUrl($url) ? $url : throw new InvalidArgumentException("widget url `{$url}` must be a path under /_xk/ of plain segments (no `.` or `..`, `%`, `\\`, query or fragment)");
    }

    /** Exactly one source: the content in the page or a well-formed lazy URL. */
    protected static function oneSource(mixed $embedded, ?string $url): void
    {
        if (($embedded === null) === ($url === null)) {
            throw new InvalidArgumentException('a widget has its content in the page or a url, not both or neither');
        }
        if ($url !== null) {
            self::checkUrl($url);
        }
    }

    protected static function refresh(int $ms): int
    {
        return Check::between($ms, self::MIN_REFRESH_MS, self::MAX_REFRESH_MS, 'refreshMs');
    }
}
