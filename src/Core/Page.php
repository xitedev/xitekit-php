<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use JsonSerializable;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\PageChrome;
use Xite\Xitekit\Core\Layout\Robots;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableQuery;

/**
 * Props of the `Xitekit` Inertia page (`page.schema.json`, D16, D18): `schema` (a form, table,
 * dashboard or detail page), `data` on table pages only (the first page of rows), `xk` (the
 * shared props, when the page carries them) and `errors` (the error bag, one message per
 * dotted key, D23). No other prop belongs to a xitekit page.
 *
 * An adapter with an Inertia middleware sends `schema` and `data` from here and lets the
 * middleware share `xk` and `errors`; the page's layout kind ({@see LayoutKind()}), chrome and
 * head then go out as dotted page props. With {@see shared()} the page carries the whole `xk`.
 * Every rule is checked when the props are built: a page that breaks one throws
 * {@see InvalidPayload} instead of being sent.
 */
final class Page implements JsonSerializable
{
    public const string COMPONENT = 'Xitekit';

    public const string ERROR_COMPONENT = 'XitekitError';

    private ?SharedProps $xk = null;

    /** @var array<string, string>|null */
    private ?array $errors = null;

    private ?PageChrome $chrome = null;

    private ?Head $head = null;

    private function __construct(
        private readonly Form|Table|Dashboard|Detail $schema,
        private readonly ?TableData $data = null,
    ) {}

    public static function form(Form $form): self
    {
        return new self(clone $form);
    }

    public static function table(Table $table, TableData $data): self
    {
        return new self(clone $table, $data);
    }

    public static function dashboard(Dashboard $dashboard): self
    {
        return new self(clone $dashboard);
    }

    /** A detail page (D54): one record, read-only. */
    public static function detail(Detail $detail): self
    {
        return new self(clone $detail);
    }

    /** The shared props `xk`, carried by the page, with the layout it requires applied. */
    public function shared(SharedProps $shared): self
    {
        $copy = clone $this;
        $copy->xk = clone $shared;
        $kind = $this->layoutKind();
        if ($kind !== null) {
            $copy->xk->forKind($kind);
        }

        return $copy;
    }

    /**
     * This page's document head (D125): the fields it sets replace the shared ones, field by
     * field. `robots: index` on an `auth.*` or `profile.*` page fails.
     */
    public function head(Head $head): self
    {
        $copy = clone $this;
        $copy->head = clone $head;

        return $copy;
    }

    /** Breadcrumbs and back link of this page (`xk.page`). */
    public function chrome(PageChrome $chrome): self
    {
        $copy = clone $this;
        $copy->chrome = clone $chrome;

        return $copy;
    }

    /**
     * The error bag, one message per dotted key (D23). On a form page the keys of inputs that
     * are not sent to this actor are dropped when sent (§6a.6).
     *
     * @param  array<string, string>  $errors
     */
    public function errors(array $errors): self
    {
        $copy = clone $this;
        $copy->errors = $errors;

        return $copy;
    }

    /** The invalid filter values `$query` dropped (D48), added to the error bag. */
    public function queryErrors(TableQuery $query): self
    {
        $errors = $query->pageErrors();
        if ($errors === null) {
            return $this;
        }
        $copy = clone $this;
        $copy->errors = array_replace($this->errors ?? [], $errors);

        return $copy;
    }

    /**
     * The page's builder, as the handler declared it (D248 `describe-page`).
     *
     * @internal
     */
    public function builder(): Form|Table|Dashboard|Detail
    {
        return $this->schema;
    }

    public function component(): string
    {
        return self::COMPONENT;
    }

    /**
     * The layout the page must render in, over the shared one: `auth` for an `auth.*` preset
     * (D18), `app` for a `profile.*` preset, null otherwise.
     */
    public function layoutKind(): ?LayoutKind
    {
        if (! $this->schema instanceof Form) {
            return null;
        }

        return match (true) {
            $this->schema->isAuthPreset() => LayoutKind::Auth,
            $this->schema->isProfilePreset() => LayoutKind::App,
            default => null,
        };
    }

    public function chromeValue(): ?PageChrome
    {
        return $this->chrome === null ? null : clone $this->chrome;
    }

    public function headValue(): ?Head
    {
        return $this->head === null ? null : clone $this->head;
    }

    public function hasData(): bool
    {
        return $this->data !== null;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== null;
    }

    public function carriesShared(): bool
    {
        return $this->xk !== null;
    }

    /**
     * The props: `schema`, `data` (table pages), `xk` (when carried) and `errors` (when set).
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     * @throws Access\UnresolvedPermission
     */
    public function toProps(): array
    {
        $this->check();
        $props = ['schema' => $this->schema->toArray()];
        if ($this->schema instanceof Table && $this->data !== null) {
            $props['data'] = $this->schema->visibleData($this->data)->toArray();
        }
        if ($this->xk !== null) {
            $xk = clone $this->xk;
            if ($this->chrome !== null) {
                $xk->page($this->chrome);
            }
            if ($this->head !== null) {
                $shared = $xk->sharedHead();
                $xk->head($shared === null ? $this->head : $this->head->over($shared));
            }
            $props['xk'] = $xk->toArray();
        }
        $errors = $this->sentErrors();
        if ($errors !== null) {
            $props['errors'] = (object) $errors;
        }
        // Each part checked itself; the rules across `schema` and `xk` (preset labels from
        // `xk.i18n`, D112) need the shared props on the page.
        if ($this->xk !== null) {
            $problems = Lint::problems('page', (object) ['props' => CanonicalJson::decode(CanonicalJson::encode($props))]);
            if ($problems !== []) {
                throw new InvalidPayload("page: {$problems[0]}");
            }
        }

        return $props;
    }

    /**
     * The props of a partial reload (Inertia `only`): `data` (table pages) when named, and
     * `errors` (`{}` without errors) whatever is named (D33). `schema` and `xk` are never
     * reloaded partially.
     *
     * @param  list<string>  $only
     * @return array{data?: array<string, mixed>, errors: object}
     *
     * @throws InvalidPayload
     * @throws Access\UnresolvedPermission
     */
    public function partial(array $only): array
    {
        $this->check();
        foreach ($only as $name) {
            if ($name !== 'data' && $name !== 'errors') {
                throw new InvalidPayload("page: a partial reload carries only `data` and `errors`, not `{$name}`");
            }
        }
        if ($only === []) {
            throw new InvalidPayload('page: a partial reload names `data` and/or `errors`');
        }
        $partial = [];
        if (in_array('data', $only, true)) {
            if ($this->schema instanceof Table && $this->data !== null) {
                $partial['data'] = $this->schema->visibleData($this->data)->toArray();
            } elseif (! in_array('errors', $only, true)) {
                throw new InvalidPayload('page: only a table page has `data` to reload');
            }
        }
        $partial['errors'] = (object) ($this->sentErrors() ?? []);

        return $partial;
    }

    /**
     * The error bag as sent, null when none was set.
     *
     * @return array<string, string>|null
     *
     * @throws Access\UnresolvedPermission
     */
    public function sentErrors(): ?array
    {
        if ($this->errors === null) {
            return null;
        }
        if (! $this->schema instanceof Form) {
            return $this->errors;
        }
        $form = $this->schema;

        return array_filter(
            $this->errors,
            static fn (string $key): bool => $form->sendsInput(explode('.', $key, 2)[0]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toProps();
    }

    private function check(): void
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload("page: {$problem}");
        }
    }

    private function problem(): ?string
    {
        $isTable = $this->schema instanceof Table;
        if ($isTable && $this->data === null) {
            return 'a table page needs `data`';
        }
        if (! $isTable && $this->data !== null) {
            return 'only table pages carry `data`';
        }
        $kind = $this->layoutKind();
        if ($kind !== null && $kind !== LayoutKind::Guest
            && ($this->head?->robotsValue() === Robots::Index || $this->xk?->sharedHead()?->robotsValue() === Robots::Index)) {
            return "head.robots `index` on an `{$kind->value}` page; only public guest pages are indexed (D125)";
        }
        foreach ($this->errors ?? [] as $key => $message) {
            $key = (string) $key;
            if (! Validate::errorKey($key)) {
                return "error bag key `{$key}` is not a dotted path";
            }
            if ($message === '' || ! Text::isUtf8($message)) {
                return "error bag key `{$key}` has no message";
            }
        }

        return null;
    }
}
