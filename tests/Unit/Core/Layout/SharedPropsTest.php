<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\ClientAction;
use Xite\Xitekit\Core\ErrorPage\ErrorProps;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Layout\DateStyle;
use Xite\Xitekit\Core\Layout\DatetimeSettings;
use Xite\Xitekit\Core\Layout\DocumentTitle;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\HourCycle;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\Menu;
use Xite\Xitekit\Core\Layout\MenuDivider;
use Xite\Xitekit\Core\Layout\MenuGroup;
use Xite\Xitekit\Core\Layout\MenuItem;
use Xite\Xitekit\Core\Layout\MenuMethod;
use Xite\Xitekit\Core\Layout\PageChrome;
use Xite\Xitekit\Core\Layout\PageTab;
use Xite\Xitekit\Core\Layout\Robots;
use Xite\Xitekit\Core\Layout\SessionSettings;
use Xite\Xitekit\Core\Layout\SessionStatus;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Layout\SharedUser;
use Xite\Xitekit\Core\Layout\TopbarItem;
use Xite\Xitekit\Core\Layout\UserMenu;
use Xite\Xitekit\Core\Layout\UserMenuItem;
use Xite\Xitekit\Core\Notifications\Notification;
use Xite\Xitekit\Core\Notifications\NotificationSettings;
use Xite\Xitekit\Core\Notifications\NotificationsPage;
use Xite\Xitekit\Core\Notifications\Toast;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Palette\PaletteModule;
use Xite\Xitekit\Core\Palette\PaletteRequest;
use Xite\Xitekit\Core\Palette\PaletteResponse;
use Xite\Xitekit\Core\Palette\PaletteResult;
use Xite\Xitekit\Core\Palette\PaletteSettings;
use Xite\Xitekit\Core\Target;
use Xite\Xitekit\Tests\Support\Spec;

/** An array payload as the client reads it, checked against the schema. */
function spWire(array $payload, string $schema, ?string $def = null): mixed
{
    $wire = CanonicalJson::decode(CanonicalJson::encode($payload));
    expect(Spec::errors($schema, $def, $wire))->toBe([]);

    return $wire;
}

function spMember(): SharedUser
{
    return SharedUser::make(3, 'Member User');
}

function spProfileTabs(): PageChrome
{
    return PageChrome::make()->breadcrumbs(Breadcrumb::of('Profile'))->back(null)->tab(
        PageTab::make('profile', 'Profile', '/profile')->icon('i-lucide-user')->active(true),
        PageTab::make('password', 'Password', '/profile/password')->icon('i-lucide-key-round'),
        PageTab::make('two-factor', 'Two-factor', '/profile/two-factor')->icon('i-lucide-shield-check'),
    );
}

function spUserMenu(): UserMenu
{
    return UserMenu::make()
        ->item(
            UserMenuItem::make('profile', 'Profile', '/profile')->icon('i-lucide-user'),
            UserMenuItem::make('api-keys', 'API keys', '/profile/api-keys')->icon('i-lucide-key')->badge(Badge::of('2')),
        )
        ->divider(MenuDivider::make('d1'))
        ->item(UserMenuItem::make('help', 'Help', '/help'));
}

function spKyiv(): DatetimeSettings
{
    return DatetimeSettings::make()->timeZone('Europe/Kyiv')->hourCycle(HourCycle::H23);
}

function spHead(array $input): Head
{
    $head = Head::make();
    foreach ((array) $input as $key => $value) {
        match ($key) {
            'title' => $head->title($value),
            'appName' => $head->appName($value),
            'titleTemplate' => $head->titleTemplate($value),
            'description' => $head->description($value),
            'robots' => $head->robots(Robots::from($value)),
            'themeColor' => is_string($value) ? $head->themeColor($value) : $head->themeColor($value->light, $value->dark),
        };
    }

    return $head;
}

describe('shared props', function (): void {
    it('rebuilds the shared-props fixtures', function (string $file, Closure $build): void {
        expect(spWire($build()->toArray(), 'shared-props'))->toEqual(Spec::json("fixtures/shared-props/valid/{$file}.json"));
    })->with([
        'guest' => ['guest', fn (): SharedProps => SharedProps::make('uk')->user(null)],
        'user without layout' => ['user-without-layout', fn (): SharedProps => SharedProps::make('uk')->user(SharedUser::make(1, 'Admin User')->email('admin@example.com'))],
        'app palette' => ['app-palette', fn (): SharedProps => SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(spMember())->palette(PaletteSettings::search())],
        'app session' => ['app-session', fn (): SharedProps => SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(spMember())->palette(PaletteSettings::search())
            ->idleSession(SessionSettings::make(1800, 120))],
        'app tabs' => ['app-tabs-user-menu-datetime', fn (): SharedProps => SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(spMember())
            ->palette(PaletteSettings::search())->page(spProfileTabs())->userMenu(spUserMenu())->datetime(spKyiv())],
        'app datetime locale' => ['app-datetime-locale', fn (): SharedProps => SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(spMember())
            ->datetime(DatetimeSettings::make()->timeZone('Europe/Kyiv')->hourCycle(HourCycle::H23)->dateStyle(DateStyle::Numeric)->locale('uk'))],
        'auth page' => ['auth-page', fn (): SharedProps => SharedProps::guest('en')->layout(Layout::of(LayoutKind::Guest)->showLocaleSwitcher(true))->forKind(LayoutKind::Auth)
            ->translation('auth.login.title', 'Sign in')->locales(['en' => 'English', 'uk' => 'Українська'])],
        'full' => ['full', fn (): SharedProps => SharedProps::signedIn('en', SharedUser::make(1, 'Admin User')->email('admin@example.com'), Menu::make()->entry(
            MenuItem::make('dashboard', 'Dashboard', '/admin')->icon('i-heroicons-home')->active(true),
            MenuGroup::make('catalog', 'Catalog')->icon('i-heroicons-tag')->collapsed(false)->entry(
                MenuItem::make('catalog.items', 'Items', '/admin/items')->active(false)->badge(Badge::of('3', 'primary'))->external(false)->method(MenuMethod::Get)->target(null),
                MenuDivider::make('catalog.divider'),
                MenuItem::make('catalog.docs', 'Docs', 'https://example.com/docs')->external(true)->target(Target::Blank),
            ),
        ))
            ->layout(Layout::of(LayoutKind::App)->showLocaleSwitcher(true)->showNotifications(true)->showThemeToggle(true)->collapsibleSidebar(false)
                ->brand('Example Admin', '/admin', '/brand/logo.svg')
                ->topbarItem(
                    TopbarItem::link('inbox', 'i-heroicons-inbox', '/admin/inbox')->badge(Badge::of('2')),
                    TopbarItem::clientEvent('palette', 'i-heroicons-command-line', 'palette.open'),
                ))
            ->translation('ui.cancel', 'Cancel')->translation('ui.save', 'Save')
            ->locales(['en' => 'English', 'uk' => 'Українська'])
            ->notifications(NotificationSettings::make()->pollMs(30000))
            ->toast(Toast::make('t-1', ToastType::Success, 'Saved.')->timeout(4000))
            ->page(PageChrome::make()->breadcrumbs(Breadcrumb::of('Items'))->back(null))],
    ]);

    it('rebuilds the head fixtures', function (string $file): void {
        $fixture = Spec::json("fixtures/shared-props/valid/{$file}.json");
        $props = SharedProps::make('en')->layout(Layout::of(LayoutKind::from($fixture->layout->kind)))->user(null)->head(spHead((array) $fixture->head));

        expect(spWire($props->toArray(), 'shared-props'))->toEqual($fixture);
    })->with(['head-app', 'head-app-first', 'head-app-name-only', 'head-auth', 'head-empty', 'head-guest-indexed', 'head-guest-noindex', 'head-title-only-template']);

    it('sends the user menu, palette and brand version only to a signed-in actor on an app page', function (): void {
        $layout = Layout::of(LayoutKind::App)->brand('Acme')->brandVersion('1.4.0');
        $signedIn = SharedProps::make('en')->layout($layout)->user(spMember())->userMenu(spUserMenu())->palette(PaletteSettings::search());
        $guest = (clone $signedIn)->user(null);
        $onGuestLayout = (clone $signedIn)->forKind(LayoutKind::Guest);

        expect($signedIn->toArray())->toHaveKeys(['userMenu', 'palette'])
            ->and($signedIn->toArray()['layout']['brand'])->toBe(['title' => 'Acme', 'version' => '1.4.0'])
            ->and($guest->toArray())->not->toHaveKeys(['userMenu', 'palette'])
            ->and($guest->toArray()['layout']['brand'])->toBe(['title' => 'Acme'])
            ->and($onGuestLayout->toArray())->not->toHaveKeys(['userMenu', 'palette'])
            ->and($onGuestLayout->toArray()['layout']['brand'])->toBe(['title' => 'Acme']);
    });

    it('sends xk.session only to a signed-in actor on an app page (D244)', function (): void {
        $signedIn = SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(spMember())->idleSession(SessionSettings::make(900));

        expect($signedIn->toArray()['session'])->toBe(['idleSeconds' => 900])
            ->and((clone $signedIn)->user(null)->toArray())->not->toHaveKey('session')
            ->and((clone $signedIn)->forKind(LayoutKind::Auth)->toArray())->not->toHaveKey('session')
            ->and((clone $signedIn)->forKind(LayoutKind::Guest)->toArray())->not->toHaveKey('session')
            ->and((clone $signedIn)->idleSession(null)->toArray())->not->toHaveKey('session')
            ->and(SessionSettings::admits(900, 30))->toBeTrue()
            ->and(SessionSettings::admits(86400, 600))->toBeTrue()
            ->and(SessionSettings::admits(899))->toBeFalse()
            ->and(SessionSettings::admits(1800, 601))->toBeFalse()
            ->and(json_encode(new SessionStatus(90000)))->toBe('{"remaining":86400}')
            ->and(json_encode(new SessionStatus(-5)))->toBe('{"remaining":0}');
    });

    it('keeps signed-in parts off auth pages and notifications off guests', function (): void {
        $settings = NotificationSettings::make()->channel('private-xk.user.3');
        $auth = SharedProps::make('en')->layout(Layout::of(LayoutKind::App)->brand('Acme')->brandVersion('1.4.0'))->user(spMember())
            ->userMenu(spUserMenu())->palette(PaletteSettings::search())->notifications($settings)->forKind(LayoutKind::Auth);
        $guest = SharedProps::guest('en')->notifications($settings);

        expect($auth->toArray())->not->toHaveKeys(['userMenu', 'palette'])
            ->and($auth->toArray()['layout']['brand'])->toBe(['title' => 'Acme'])
            ->and($auth->toArray()['notifications'])->toEqual((object) ['channel' => 'private-xk.user.3'])
            ->and($guest->toArray())->not->toHaveKey('notifications')
            ->and($guest->toArray())->toHaveKey('user')
            ->and($guest->toArray()['user'])->toBeNull()
            ->and(SharedProps::make('en')->toArray()['i18n'])->toEqual(new stdClass);
    });

    it('copies the parts it takes', function (): void {
        $head = Head::make()->title('Users');
        $menu = Menu::make()->entry(MenuItem::make('orders', 'Orders', '/admin/orders'));
        $props = SharedProps::signedIn('en', spMember(), $menu)->head($head);
        $head->title('Changed');
        $menu->entry(MenuItem::make('billing', 'Billing', '/admin/billing'));

        expect($props->toArray()['head'])->toEqual((object) ['title' => 'Users'])
            ->and($props->toArray()['menu'])->toHaveCount(1);
    });

    it('drops the keys an auth layout forbids when a page needs it', function (): void {
        $layout = Layout::of(LayoutKind::App)->showNotifications(true)->showThemeToggle(true)->collapsibleSidebar(true)
            ->topbarItem(TopbarItem::link('inbox', 'i-heroicons-inbox', '/admin/inbox'));

        expect(SharedProps::make('en')->layout($layout)->forKind(LayoutKind::Auth)->toArray()['layout'])->toBe(['kind' => 'auth', 'showThemeToggle' => true])
            ->and(SharedProps::make('en')->forKind(LayoutKind::App)->toArray()['layout'])->toBe(['kind' => 'app']);
    });

    it('indexes only guest pages (D125)', function (?LayoutKind $kind): void {
        $props = SharedProps::make('en')->head(Head::make()->robots(Robots::Index));
        if ($kind !== null) {
            $props->layout(Layout::of($kind));
        }

        expect($props->problem())->toContain('guest')
            ->and(fn () => $props->toArray())->toThrow(InvalidPayload::class);
    })->with([LayoutKind::App, LayoutKind::Auth, null]);

    it('refuses dictionary keys and values the i18n schema refuses', function (string $key, string $text): void {
        expect(SharedProps::i18nProblem([$key => $text]))->not->toBeNull()
            ->and(fn () => SharedProps::make('en')->translation($key, $text))->toThrow(InvalidArgumentException::class);
    })->with([
        'namespace' => ['app.save', 'Save'],
        'bare namespace' => ['ui', 'Save'],
        'upper case' => ['ui.Save', 'Save'],
        'markup' => ['ui.save', '<b>Save</b>'],
        'empty' => ['ui.save', ''],
        'too long' => ['ui.save', str_repeat('x', 501)],
    ]);

    it('refuses bad locales, users and settings', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'locale' => [fn () => SharedProps::make('EN')],
        'switcher locale' => [fn () => SharedProps::make('en')->locales(['english' => 'English'])],
        'user key' => [fn () => SharedUser::make('a/b', 'User')],
        'user email' => [fn () => SharedUser::make(1, 'User')->email('not an email')],
        'avatar' => [fn () => SharedUser::make(1, 'User')->avatar('javascript:alert(1)')],
        'zone' => [fn () => DatetimeSettings::make()->timeZone('Kyiv')],
        'zone of four parts' => [fn () => DatetimeSettings::make()->timeZone('A/B/C/D')],
        'long zone' => [fn () => DatetimeSettings::make()->timeZone('A/'.str_repeat('b', 63))],
        'datetime locale underscore' => [fn () => DatetimeSettings::make()->locale('en_US')],
        'datetime locale region lower' => [fn () => DatetimeSettings::make()->locale('en-gb')],
    ]);

    it('rebuilds the datetime fixtures', function (): void {
        expect(spWire(spKyiv()->dateStyle(DateStyle::Medium)->toArray(), 'shared-props', 'datetimeSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/datetimeSettings/valid/kyiv-24h.json'))
            ->and(spWire(DatetimeSettings::make()->timeZone('America/Argentina/Buenos_Aires')->hourCycle(HourCycle::H12)->toArray(), 'shared-props', 'datetimeSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/datetimeSettings/valid/three-part-zone.json'))
            ->and(spWire(DatetimeSettings::make()->timeZone('UTC')->toArray(), 'shared-props', 'datetimeSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/datetimeSettings/valid/utc.json'))
            ->and(spWire(DatetimeSettings::make()->timeZone('Europe/Kyiv')->hourCycle(HourCycle::H23)->dateStyle(DateStyle::Numeric)->locale('uk')->toArray(), 'shared-props', 'datetimeSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/datetimeSettings/valid/uk-numeric.json'))
            ->and(spWire(DatetimeSettings::make()->dateStyle(DateStyle::Numeric)->locale('en-GB')->toArray(), 'shared-props', 'datetimeSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/datetimeSettings/valid/en-gb-numeric.json'));
    });
});

describe('document head', function (): void {
    it('computes the document title like the renderer', function (object $vector): void {
        $input = $vector->input;
        $title = DocumentTitle::of(
            spHead((array) $input->head),
            $input->breadcrumb ?? null,
            $input->payloadTitle ?? null,
            $input->dictionaryTitle ?? null,
            $input->brandTitle ?? null,
            $input->defaultTitle ?? '',
        );

        expect($title)->toBe($vector->expected);
    })->with(fn (): array => array_map(fn (object $vector): array => [$vector], Spec::json('fixtures/head/title/case.json')->vectors));

    it('lays a page head over the app head', function (): void {
        $app = Head::make()->appName('Acme')->titleTemplate('{title} | {app}')->themeColor('#7c3aed');
        $page = Head::make()->title('Users')->themeColor('#000000', '#ffffff');

        expect($page->over($app)->toArray())->toBe(['title' => 'Users', 'appName' => 'Acme', 'titleTemplate' => '{title} | {app}', 'themeColor' => ['light' => '#000000', 'dark' => '#ffffff']])
            ->and($page->toArray())->not->toHaveKey('appName');
    });

    it('refuses head texts the schema refuses', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'empty title' => [fn () => Head::make()->title('')],
        'long title' => [fn () => Head::make()->title(str_repeat('x', 201))],
        'bidi title' => [fn () => Head::make()->title("Users\u{202E}")],
        'line separator' => [fn () => Head::make()->appName("Acme\u{2028}")],
        'control description' => [fn () => Head::make()->description("a\tb")],
        'long description' => [fn () => Head::make()->description(str_repeat('x', 301))],
        'color' => [fn () => Head::make()->themeColor('purple')],
        'dark color' => [fn () => Head::make()->themeColor('#7c3aed', '#fff')],
        'no title' => [fn () => Head::make()->titleTemplate('{app}')],
        'two titles' => [fn () => Head::make()->titleTemplate('{title} {title}')],
        'two apps' => [fn () => Head::make()->titleTemplate('{app} {title} {app}')],
        'other brace' => [fn () => Head::make()->titleTemplate('{title} {page}')],
        'long template' => [fn () => Head::make()->titleTemplate('{title}'.str_repeat('x', 94))],
    ]);

    it('names the default title of presets and dashboards', function (): void {
        expect(DocumentTitle::titleKey('form', 'auth.login', false))->toBe('auth.login.title')
            ->and(DocumentTitle::titleKey('form', 'profile.password', false))->toBe('auth.profile.password')
            ->and(DocumentTitle::titleKey('dashboard', null, false))->toBe('ui.dashboard.title')
            ->and(DocumentTitle::titleKey('dashboard', null, true))->toBeNull()
            ->and(DocumentTitle::dictionaryTitle('auth.login.title', 'uk'))->toBe('Вхід')
            ->and(DocumentTitle::dictionaryTitle('auth.login.title', 'en-GB'))->toBe('Sign in')
            ->and(DocumentTitle::dictionaryTitle('auth.login.title', 'de'))->toBeNull();
    });
});

describe('palette', function (): void {
    it('rebuilds the palette fixtures', function (): void {
        $modules = PaletteResponse::empty()->module(
            PaletteModule::make('orders', 'Orders')->icon('i-lucide-shopping-cart')->result(
                PaletteResult::link('orders.1041', 'Order A-1041', '/admin/orders/1041')->subtitle('Alpha Widget'),
                PaletteResult::link('orders.1042', 'Order A-1042', '/admin/orders/1042')->subtitle('Alpha Gadget'),
            )->cursor('c2lkPTEwNDI'),
            PaletteModule::make('pages', 'Pages')->result(
                PaletteResult::link('reports', 'Alpha report', '/admin/reports/alpha'),
                PaletteResult::make('export', 'Export alpha', ClientAction::emit('export.open')),
            )->cursor(null),
            PaletteModule::make('customers', 'Customers'),
        );

        expect(spWire($modules->toArray(), 'shared-props', 'paletteResponse'))->toEqual(Spec::json('fixtures/shared-props/defs/paletteResponse/valid/modules.json'))
            ->and(spWire(PaletteResponse::empty()->toArray(), 'shared-props', 'paletteResponse'))->toEqual(Spec::json('fixtures/shared-props/defs/paletteResponse/valid/empty.json'))
            ->and(spWire(PaletteResult::link('items.12', 'Alpha Widget', '/admin/items/12')->icon('i-heroicons-tag')->subtitle('Items')->toArray(), 'shared-props', 'paletteResult'))
            ->toEqual(Spec::json('fixtures/shared-props/defs/paletteResult/valid/url.json'))
            ->and(spWire(PaletteSettings::search(3)->toArray(), 'shared-props', 'paletteSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/paletteSettings/valid/search.json'))
            ->and(spWire(PaletteSettings::off()->toArray(), 'shared-props', 'paletteSettings'))->toEqual(Spec::json('fixtures/shared-props/defs/paletteSettings/valid/off.json'));
    });

    it('reads palette requests', function (): void {
        $next = PaletteRequest::parse('q=%20alpha%20&module=orders&cursor=c2lkPTEwNDI&q=beta&extra=1', 3);

        expect(PaletteRequest::parse('q=alpha&module='))->toBeNull()
            ->and(PaletteRequest::parse('q=alpha')?->isNextPage())->toBeFalse()
            ->and($next?->q)->toBe('alpha')
            ->and($next?->module)->toBe('orders')
            ->and($next?->cursor)->toBe('c2lkPTEwNDI')
            ->and($next?->isNextPage())->toBeTrue()
            ->and(PaletteRequest::parse('q='.str_repeat('x', 200))?->q)->toHaveLength(200)
            ->and(PaletteRequest::parse('q=a', 1)?->q)->toBe('a')
            ->and(PaletteRequest::parse('?q=alpha')?->q)->toBe('alpha')
            ->and(PaletteSettings::search()->effectiveMinLength())->toBe(2);
    });

    it('refuses palette requests it cannot use', function (string $query, int $minLength): void {
        expect(PaletteRequest::parse($query, $minLength))->toBeNull();
    })->with([
        'no term' => ['module=orders&cursor=abc', 2],
        'blank term' => ['q=%20%20', 2],
        'short term' => ['q=ab', 3],
        'long term' => ['q='.str_repeat('x', 201), 2],
        'control' => ['q=al%07pha', 2],
        'module alone' => ['q=alpha&module=orders', 2],
        'cursor alone' => ['q=alpha&cursor=abc', 2],
        'bad module' => ['q=alpha&module=Or%20ders&cursor=abc', 2],
        'bad cursor' => ['q=alpha&module=orders&cursor=a%2Fb', 2],
        'long cursor' => ['q=alpha&module=orders&cursor='.str_repeat('a', 513), 2],
    ]);

    it('refuses palette answers the spec refuses', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'min length' => [fn () => PaletteSettings::search(11)],
        'duplicate module' => [fn () => PaletteResponse::empty()->module(PaletteModule::make('a', 'A'), PaletteModule::make('a', 'B'))],
        'too many modules' => [fn () => PaletteResponse::empty()->module(...array_map(fn (int $n): PaletteModule => PaletteModule::make("m{$n}", 'M'), range(1, 21)))],
        'duplicate result' => [fn () => PaletteModule::make('a', 'A')->result(PaletteResult::link('r', 'R', '/r'), PaletteResult::link('r', 'S', '/s'))],
        'too many results' => [fn () => PaletteModule::make('a', 'A')->result(...array_map(fn (int $n): PaletteResult => PaletteResult::link("r{$n}", 'R', '/r'), range(1, 51)))],
        'cursor' => [fn () => PaletteModule::make('a', 'A')->cursor('a b')],
        'foreign url' => [fn () => PaletteResult::link('r', 'R', 'https://example.com/r')],
        'script url' => [fn () => PaletteResult::link('r', 'R', 'javascript:alert(1)')],
        'event' => [fn () => ClientAction::emit('Open')],
    ]);
});

describe('notifications', function (): void {
    function spInboxPage(): NotificationsPage
    {
        return NotificationsPage::make(1)->hasMore(false)->item(
            Notification::make('9f1c', 'Export ready', '2026-12-04T11:58:00Z')->message('Your export finished.')->linkTo('/admin/exports/3'),
        );
    }

    it('rebuilds the notifications fixtures', function (): void {
        $menu = Menu::make()->entry(
            MenuItem::make('inbox', 'Inbox', '/admin/inbox'),
            MenuGroup::make('sales', 'Sales')->entry(MenuItem::make('orders', 'Orders', '/admin/orders')),
            MenuItem::make('billing', 'Billing', '/admin/billing')->visibleIf(false),
        );
        $badges = spInboxPage()
            ->menuBadge('orders', Badge::of('12', 'primary'))->menuBadge('sales', Badge::of('3'))->menuBadge('inbox', null)
            ->menuBadge('billing', Badge::of('9'))->menuBadge('unknown', Badge::of('1'))
            ->forMenu($menu);

        expect(spWire(spInboxPage()->toArray(), 'notifications'))->toEqual(Spec::json('fixtures/notifications/valid/page.json'))
            ->and(spWire($badges->toArray(), 'notifications'))->toEqual(Spec::json('fixtures/notifications/valid/page-menu-badges.json'))
            ->and(spWire(spInboxPage()->menuBadge('billing', Badge::of('9'))->forMenu($menu)->toArray(), 'notifications'))->toEqual(Spec::json('fixtures/notifications/valid/page-menu-badges-empty.json'))
            ->and(spWire(NotificationSettings::make()->channel('private-xk.user.1')->pollMs(30000)->toArray(), 'notifications', 'settings'))->toEqual(Spec::json('fixtures/notifications/defs/settings/valid/poll.json'))
            ->and(spWire(Toast::make('t-1', ToastType::Success, 'Saved.')->timeout(4000)->toArray(), 'notifications', 'toast'))->toEqual(Spec::json('fixtures/notifications/defs/toast/valid/success.json'))
            ->and(spWire(Toast::make('t-2', ToastType::Error, 'Failed.')->description('Try again later.')->sticky()->toArray(), 'notifications', 'toast'))->toEqual(Spec::json('fixtures/notifications/defs/toast/valid/sticky.json'))
            ->and(trim(CanonicalJson::encode(NotificationSettings::changedEvent())))->toBe('{}');
    });

    it('sends menu badges only after limiting them to the actor menu (D75)', function (): void {
        $page = spInboxPage()->menuBadge('orders', Badge::of('1'));

        expect(fn () => $page->toArray())->toThrow(InvalidPayload::class)
            ->and($page->forMenu(Menu::make())->toArray()['menuBadges'])->toEqual(new stdClass)
            ->and(fn () => $page->menuBadge('orders', null)->toArray())->toThrow(InvalidPayload::class);
    });

    it('drops badges under a hidden parent and caps them', function (): void {
        $menu = Menu::make()->entry(
            MenuItem::make('hidden', 'Hidden', '/admin/hidden')->visibleIf(false)->child(MenuItem::make('child', 'Child', '/admin/hidden/child')),
        );
        $many = NotificationsPage::make(0);
        foreach (range(1, 201) as $n) {
            $many->menuBadge("m{$n}", null);
        }
        $shown = Menu::make()->entry(...array_map(fn (int $n): MenuItem => MenuItem::make("m{$n}", 'M', "/m{$n}"), range(1, 201)));

        expect((array) spInboxPage()->menuBadge('child', Badge::of('1'))->forMenu($menu)->toArray()['menuBadges'])->toBe([])
            ->and(fn () => $many->forMenu($shown)->toArray())->toThrow(InvalidPayload::class)
            ->and(Notification::make('n', 'Title', '2026-12-04T11:58:00Z')->linkTo(null)->toArray())->toHaveKey('url', null);
    });

    it('drops badges of entries behind an unresolved gate', function (): void {
        $menu = Menu::make()->entry(MenuItem::make('orders', 'Orders', '/admin/orders')->can('orders.view'));

        expect((array) spInboxPage()->menuBadge('orders', Badge::of('1'))->forMenu($menu)->toArray()['menuBadges'])->toBe([]);
    });

    it('reads the page of the inbox (D156)', function (string $query, ?int $page): void {
        expect(NotificationsPage::pageOf($query))->toBe($page);
    })->with([
        ['', 1], ['page=2', 2], ['page=%32', 2], ['other=1&page=7', 7], ['page=99999999999999999999', NotificationsPage::MAX_PAGE], ['page=4294967296', NotificationsPage::MAX_PAGE], ['page=4294967295', 4294967295],
        ['page=0', null], ['page=02', null], ['page=-1', null], ['page=two', null], ['page=', null], ['page=1&page=2', null], ['page=+1', null],
    ]);

    it('refuses notifications the spec refuses', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'encrypted channel' => [fn () => NotificationSettings::make()->channel('private-encrypted-xk.user.1')],
        'run channel' => [fn () => NotificationSettings::make()->channel('private-xk.run.1')],
        'public channel' => [fn () => NotificationSettings::make()->channel('xk.user.1')],
        'upper case channel' => [fn () => NotificationSettings::make()->channel('private-User')],
        'fast poll' => [fn () => NotificationSettings::make()->pollMs(999)],
        'toast id' => [fn () => Toast::make(str_repeat('t', 65), ToastType::Info, 'Hi')],
        'empty toast id' => [fn () => Toast::make('', ToastType::Info, 'Hi')],
        'toast timeout' => [fn () => Toast::make('t', ToastType::Info, 'Hi')->timeout(-1)],
        'notification url' => [fn () => Notification::make('n', 'Title', '2026-12-04T11:58:00Z')->linkTo('//example.com')],
        'notification instant' => [fn () => Notification::make('n', 'Title', '2026-12-04 11:58')],
        'unread count' => [fn () => NotificationsPage::make(-1)],
        'badge id' => [fn () => NotificationsPage::make(0)->menuBadge('Bad id', null)],
    ]);
});

describe('error page', function (): void {
    it('rebuilds the error props fixtures', function (string $file, Closure $build): void {
        $fixture = Spec::json("fixtures/page/defs/errorProps/valid/{$file}.json");
        unset($fixture->errors);

        expect(spWire($build()->toArray(), 'page', 'errorProps'))->toEqual($fixture);
    })->with([
        'maintenance' => ['maintenance', fn () => ErrorProps::make(503, 'Down for maintenance.')->retryAfter(86400)],
        'not found' => ['not-found', fn () => ErrorProps::make(404, 'This page does not exist.')],
        'reference' => ['reference-max', fn () => ErrorProps::make(500, 'Something went wrong.')->reference('R'.str_repeat('a', 63))],
        'server error' => ['server-error-reference', fn () => ErrorProps::make(500, 'Something went wrong on our side.')->reference('req-01HZX8K2M4:7f3a')],
        'session' => ['session-expired', fn () => ErrorProps::make(419, 'Your session has expired. Please sign in again.')],
        'throttled' => ['throttled', fn () => ErrorProps::make(429, 'Too many requests. Try again in a minute.')->retryAfter(60)],
        'shared' => ['with-shared-props', fn () => ErrorProps::make(404, 'Not found.')->shared(SharedProps::guest('en')->layout(Layout::of(LayoutKind::Auth)->showLocaleSwitcher(true)))],
    ]);

    it('takes retryAfter only on 429 and 503, from 1 to 86400', function (): void {
        expect(ErrorProps::generic(429)->retryAfter(1)->toArray())->toBe(['status' => 429, 'message' => 'Too Many Attempts.', 'retryAfter' => 1])
            ->and(ErrorProps::generic(503)->retryAfter(86400)->toArray()['retryAfter'])->toBe(86400);
    });

    it('gives generic texts that say nothing about the failure', function (): void {
        expect(ErrorProps::generic(500)->toArray())->toBe(['status' => 500, 'message' => 'Server Error'])
            ->and(ErrorProps::genericMessage(503))->toBe('Service Unavailable')
            ->and(ErrorProps::genericMessage(502))->toBe('Server Error')
            ->and(ErrorProps::genericMessage(419))->toBe('Page Expired')
            ->and(ErrorProps::genericMessage(418))->toBe('Error');
    });

    it('refuses error props the schema refuses', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'status 399' => [fn () => ErrorProps::make(399, 'x')],
        'status 600' => [fn () => ErrorProps::make(600, 'x')],
        'empty message' => [fn () => ErrorProps::make(404, '')],
        'retry on 404' => [fn () => ErrorProps::make(404, 'x')->retryAfter(5)],
        'retry zero' => [fn () => ErrorProps::make(429, 'x')->retryAfter(0)],
        'retry too long' => [fn () => ErrorProps::make(503, 'x')->retryAfter(86401)],
        'reference path' => [fn () => ErrorProps::make(500, 'x')->reference('/var/www/app.php')],
        'reference trace' => [fn () => ErrorProps::make(500, 'x')->reference('at line 12')],
        'reference long' => [fn () => ErrorProps::make(500, 'x')->reference(str_repeat('a', 65))],
        'reference empty' => [fn () => ErrorProps::make(500, 'x')->reference('')],
    ]);
});
