<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Notifications\NotificationSettings;
use Xite\Xitekit\Core\Notifications\Toast;
use Xite\Xitekit\Core\Palette\PaletteSettings;
use Xite\Xitekit\Core\Validate;

/**
 * `xk`, the props every page shares (`shared-props.schema.json`). A page without a layout is
 * shown as `guest` (`auth` for an `auth.*` preset), never `app` inferred from `user` or `menu`
 * (D65): set {@see Layout::of()} with {@see LayoutKind::App} where the app shell is needed.
 *
 * When sent, the signed-in-only parts are dropped unless a user is signed in on an `app` page:
 * `userMenu` (D86), `palette` (D79), `session` (D244) and `layout.brand.version` (D89); `notifications` (its
 * private channel) goes only to a signed-in actor. `head.robots: index`
 * needs a `guest` layout (D125).
 */
final class SharedProps
{
    public const int MAX_I18N_VALUE = 500;

    private ?Menu $menu = null;

    private ?UserMenu $userMenu = null;

    private ?Layout $layout = null;

    private ?PageChrome $page = null;

    /** @var list<Toast>|null */
    private ?array $notify = null;

    private ?NotificationSettings $notifications = null;

    /** @var array<string, string> */
    private array $i18n = [];

    /** @var list<array{code: string, label: string}>|null */
    private ?array $locales = null;

    private bool $sendsUser = false;

    private ?SharedUser $user = null;

    private ?PaletteSettings $palette = null;

    private ?DatetimeSettings $datetime = null;

    private ?Head $head = null;

    private ?SessionSettings $session = null;

    private function __construct(private readonly string $locale) {}

    /** Shared props for `$locale`, without layout, user or dictionary overrides. */
    public static function make(string $locale): self
    {
        if (! Validate::locale($locale)) {
            throw new InvalidArgumentException("`{$locale}` is not a locale");
        }

        return new self($locale);
    }

    /** A guest: `guest` layout and `user: null`. */
    public static function guest(string $locale): self
    {
        return self::make($locale)->layout(Layout::of(LayoutKind::Guest))->user(null);
    }

    /** A signed-in actor: `app` layout, menu and user. */
    public static function signedIn(string $locale, SharedUser $user, Menu $menu): self
    {
        return self::make($locale)->layout(Layout::of(LayoutKind::App))->user($user)->menu($menu);
    }

    public function layout(Layout $layout): self
    {
        $this->layout = clone $layout;

        return $this;
    }

    /**
     * The layout kind a page requires (`auth` for `auth.*` presets, `app` for `profile.*`):
     * only the kind of the shared layout changes, and for `auth` the keys it forbids are
     * dropped. Without a shared layout the page gets `{kind}`.
     */
    public function forKind(LayoutKind $kind): self
    {
        $this->layout = $this->layout === null ? Layout::of($kind) : $this->layout->withKind($kind);

        return $this;
    }

    /** The main menu; authorize it first ({@see Menu::authorize()}). */
    public function menu(Menu $menu): self
    {
        $this->menu = clone $menu;

        return $this;
    }

    /** The user dropdown entries (D86); authorize them first. */
    public function userMenu(UserMenu $menu): self
    {
        $this->userMenu = clone $menu;

        return $this;
    }

    /** Breadcrumbs, back link and tabs of this page (D85). */
    public function page(PageChrome $page): self
    {
        $this->page = clone $page;

        return $this;
    }

    public function toast(Toast ...$toasts): self
    {
        foreach ($toasts as $toast) {
            $this->notify[] = clone $toast;
        }

        return $this;
    }

    public function notifications(NotificationSettings $settings): self
    {
        $this->notifications = clone $settings;

        return $this;
    }

    /** A dictionary override, such as `ui.pagination.page_of`. */
    public function translation(string $key, string $text): self
    {
        $problem = self::i18nProblem([$key => $text]);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        $this->i18n[$key] = $text;

        return $this;
    }

    /**
     * The locales the switcher offers.
     *
     * @param  array<string, string>  $labels  code => label
     */
    public function locales(array $labels): self
    {
        $locales = [];
        foreach ($labels as $code => $label) {
            $code = (string) $code;
            if (! Validate::locale($code)) {
                throw new InvalidArgumentException("`{$code}` is not a locale with a label");
            }
            $locales[] = ['code' => $code, 'label' => Check::plainText($label, 'locale label')];
        }
        $this->locales = $locales;

        return $this;
    }

    /** The signed-in actor, or null for a guest. */
    public function user(?SharedUser $user): self
    {
        $this->sendsUser = true;
        $this->user = $user === null ? null : clone $user;

        return $this;
    }

    /** The command palette server search (D79); sent only to a signed-in actor on an app page. */
    public function palette(PaletteSettings $palette): self
    {
        $this->palette = $palette;

        return $this;
    }

    public function datetime(DatetimeSettings $datetime): self
    {
        $this->datetime = clone $datetime;

        return $this;
    }

    /**
     * The idle-session warning (D244); sent only to a signed-in actor on an app page. `null`
     * (the adapter's answer for a window outside 15 minutes to 24 hours) sends none.
     */
    public function idleSession(?SessionSettings $session): self
    {
        $this->session = $session;

        return $this;
    }

    /** The document head (D125): the app's here, the page's laid over it with {@see Head::over()}. */
    public function head(Head $head): self
    {
        $this->head = clone $head;

        return $this;
    }

    /** The kind of the shared layout, if one is set. */
    public function layoutKind(): ?LayoutKind
    {
        return $this->layout?->kind;
    }

    /** The shared document head, if set. */
    public function sharedHead(): ?Head
    {
        return $this->head === null ? null : clone $this->head;
    }

    /** Why these props may not be sent, if they may not. */
    public function problem(): ?string
    {
        if ($this->head?->robotsValue() === Robots::Index && $this->layout?->kind !== LayoutKind::Guest) {
            return 'head.robots `index` needs a `guest` layout; only public guest pages are indexed (D125)';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload("shared props: {$problem}");
        }
        $signedInApp = $this->user !== null && $this->layout?->kind === LayoutKind::App;
        $layout = $this->layout === null ? null : ($signedInApp ? $this->layout : $this->layout->withoutBrandVersion());
        $wire = array_filter([
            'menu' => $this->menu?->toArray(),
            'userMenu' => $signedInApp ? $this->userMenu?->toArray() : null,
            'layout' => $layout?->toArray(),
            'page' => $this->page === null ? null : (object) $this->page->toArray(),
            'notify' => $this->notify === null ? null : array_map(static fn (Toast $toast): array => $toast->toArray(), $this->notify),
            'notifications' => $this->notifications === null || $this->user === null ? null : (object) $this->notifications->toArray(),
        ], static fn (mixed $value): bool => $value !== null);
        $wire['i18n'] = (object) $this->i18n;
        $wire['locale'] = $this->locale;
        if ($this->locales !== null) {
            $wire['locales'] = $this->locales;
        }
        if ($this->sendsUser) {
            $wire['user'] = $this->user?->toArray();
        }
        if ($signedInApp && $this->palette !== null) {
            $wire['palette'] = $this->palette->toArray();
        }
        if ($this->datetime !== null) {
            $wire['datetime'] = (object) $this->datetime->toArray();
        }
        if ($signedInApp && $this->session !== null) {
            $wire['session'] = $this->session->toArray();
        }
        if ($this->head !== null) {
            $wire['head'] = (object) $this->head->toArray();
        }
        $problems = Lint::problems('shared-props', CanonicalJson::decode(CanonicalJson::encode($wire)));
        if ($problems !== []) {
            throw new InvalidPayload("shared props: {$problems[0]}");
        }

        return $wire;
    }

    /**
     * What is wrong with an `xk.i18n` dictionary, if anything: a key outside the `ui`, `table`,
     * `form` and `auth` namespaces, or a value that is not 1 to 500 characters without `<`/`>`.
     *
     * @param  array<array-key, mixed>  $dictionary
     */
    public static function i18nProblem(array $dictionary): ?string
    {
        foreach ($dictionary as $key => $text) {
            $key = (string) $key;
            if (preg_match('/^(ui|table|form|auth)(\.[a-z][a-z0-9_]*)+$/D', $key) !== 1) {
                return "i18n key `{$key}` is not a dotted key in the ui, table, form or auth namespace";
            }
            if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) < 1 || mb_strlen($text) > self::MAX_I18N_VALUE || strpbrk($text, '<>') !== false) {
                return "i18n value of `{$key}` must be 1 to 500 characters without `<` or `>`";
            }
        }

        return null;
    }
}
