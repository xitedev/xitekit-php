<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\LayoutSlot;
use Xite\Xitekit\Core\Layout\Menu;
use Xite\Xitekit\Core\Layout\MenuDivider;
use Xite\Xitekit\Core\Layout\MenuGroup;
use Xite\Xitekit\Core\Layout\MenuItem;
use Xite\Xitekit\Core\Layout\MenuMethod;
use Xite\Xitekit\Core\Layout\PageChrome;
use Xite\Xitekit\Core\Layout\PageTab;
use Xite\Xitekit\Core\Layout\TopbarItem;
use Xite\Xitekit\Core\Layout\UserMenu;
use Xite\Xitekit\Core\Layout\UserMenuItem;
use Xite\Xitekit\Core\Target;
use Xite\Xitekit\Tests\Support\Spec;

/** A value as the client reads it, checked against the schema. */
function lyWire(JsonSerializable $value, string $schema, ?string $def = null): mixed
{
    $wire = CanonicalJson::decode(CanonicalJson::encode($value));
    expect(Spec::errors($schema, $def, $wire))->toBe([]);

    return $wire;
}

/** @return list<string> */
function lyIds(array $entries): array
{
    return array_map(fn (object $entry): string => $entry->id, $entries);
}

function lyAppLayout(): Layout
{
    return Layout::of(LayoutKind::App)->showLocaleSwitcher(true)->showNotifications(true)->showThemeToggle(true)->collapsibleSidebar(false)
        ->brand('Example Admin', '/admin', '/brand/logo.svg')
        ->topbarItem(
            TopbarItem::link('inbox', 'i-heroicons-inbox', '/admin/inbox')->badge(Badge::of('2')),
            TopbarItem::clientEvent('palette', 'i-heroicons-command-line', 'palette.open'),
        );
}

function lyTabs(): PageChrome
{
    return PageChrome::make()->tab(
        PageTab::make('profile', 'Profile', '/profile')->icon('i-lucide-user'),
        PageTab::make('password', 'Password', '/profile/password')->icon('i-lucide-key-round'),
        PageTab::make('two-factor', 'Two-factor', '/profile/two-factor')->icon('i-lucide-shield-check'),
    );
}

describe('menus', function (): void {
    it('rebuilds the menu fixtures', function (string $file, Closure $build): void {
        expect(lyWire($build(), 'menu'))->toEqual(Spec::json("fixtures/menu/valid/{$file}.json"));
    })->with([
        'empty' => ['empty', fn () => Menu::make()],
        'tree' => ['tree', fn () => Menu::make()->entry(
            MenuItem::make('dashboard', 'Dashboard', '/admin')->icon('i-heroicons-home')->active(true),
            MenuGroup::make('catalog', 'Catalog')->icon('i-heroicons-tag')->collapsed(false)->entry(
                MenuItem::make('catalog.items', 'Items', '/admin/items')->badge(Badge::of('3', 'primary'))->external(false)->method(MenuMethod::Get)->target(null)->active(false),
                MenuDivider::make('catalog.divider'),
                MenuItem::make('catalog.docs', 'Docs', 'https://example.com/docs')->external()->target(Target::Blank),
            ),
        )],
        'external' => ['external-href-with-flag', fn () => Menu::make()->entry(MenuItem::make('docs', 'Docs', 'https://docs.example.com')->external())],
        'external local' => ['external-local-href', fn () => Menu::make()->entry(MenuItem::make('help', 'Help', '/help')->external())],
    ]);

    it('refuses what the schema refuses', function (Closure $build, string $message): void {
        expect($build)->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'javascript href' => [fn () => MenuItem::make('a', 'A', 'javascript:alert(1)'), 'safe href'],
        'id' => [fn () => MenuItem::make('A B', 'A', '/a'), 'identifier'],
        'divider id' => [fn () => MenuDivider::make(''), 'identifier'],
        'icon' => [fn () => MenuGroup::make('g', 'G')->icon('Home icon'), 'icon'],
    ]);

    it('refuses an off-site link without the external flag and a posted external link', function (Closure $item, string $message): void {
        expect(fn () => Menu::make()->entry($item())->toArray())->toThrow(InvalidPayload::class, $message);
    })->with([
        'https without flag' => [fn () => MenuItem::make('docs', 'Docs', 'https://docs.example.com'), 'external'],
        'external false' => [fn () => MenuItem::make('docs', 'Docs', 'https://docs.example.com')->external(false), 'external'],
        'hash placeholder' => [fn () => MenuItem::make('more', 'More', '#'), 'same-origin'],
        'external post' => [fn () => MenuItem::make('docs', 'Docs', 'https://docs.example.com')->external()->method(MenuMethod::Post), '`get`'],
    ]);

    it('leaves out hidden entries and groups without a visible item', function (): void {
        $menu = Menu::make()->entry(
            MenuItem::make('home', 'Home', '/admin'),
            MenuGroup::make('admin', 'Admin')->entry(MenuItem::make('users', 'Users', '/admin/users')->can('users.view'), MenuDivider::make('d1')),
            MenuGroup::make('catalog', 'Catalog')->entry(MenuItem::make('items', 'Items', '/admin/items'), MenuItem::make('costs', 'Costs', '/admin/costs')->can('items.cost')),
            MenuItem::make('reports', 'Reports', '/admin/reports')->can('reports.view')->child(MenuItem::make('sales', 'Sales', '/admin/reports/sales')),
            MenuItem::make('debug', 'Debug', '/admin/debug')->visibleIf(false),
        );
        expect(fn () => $menu->toArray())->toThrow(UnresolvedPermission::class);
        $guest = lyWire($menu->authorize([]), 'menu');
        expect(lyIds($guest))->toBe(['home', 'catalog'])->and(lyIds($guest[1]->children))->toBe(['items']);
        $full = lyWire($menu->authorize(['users.view', 'items.cost', 'reports.view']), 'menu');
        expect(lyIds($full))->toBe(['home', 'admin', 'catalog', 'reports'])
            ->and(lyIds($full[1]->children))->toBe(['users', 'd1'])
            ->and(lyIds(lyWire($menu->authorize([]), 'menu')))->toBe(['home', 'catalog']);
    });

    it('activates the exact item and its parents', function (): void {
        $menu = Menu::make()->entry(
            MenuItem::make('home', 'Home', '/admin'),
            MenuGroup::make('catalog', 'Catalog')->entry(MenuItem::make('items', 'Items', '/admin/items')),
        )->activate('/admin/items');
        $wire = lyWire($menu, 'menu');
        expect($wire[0]->active)->toBeFalse()->and($wire[1]->active)->toBeTrue()->and($wire[1]->children[0]->active)->toBeTrue();
    });

    it('activates the narrowest visible section', function (string $path, array $active): void {
        $menu = Menu::make()->entry(
            MenuItem::make('home', 'Home', '/admin'),
            MenuGroup::make('catalog', 'Catalog')->entry(
                MenuItem::make('items', 'Items', '/admin/items'),
                MenuItem::make('secret', 'Secret', '/admin/items/secret')->visibleIf(false),
            ),
            MenuItem::make('itemsets', 'Item sets', '/admin/itemsets?tab=all'),
        )->activatePrefix($path);
        $on = [];
        $walk = function (array $entries) use (&$walk, &$on): void {
            foreach ($entries as $entry) {
                if (($entry->active ?? false) === true) {
                    $on[] = $entry->id;
                }
                $walk($entry->children ?? []);
            }
        };
        $walk(lyWire($menu, 'menu'));
        expect($on)->toBe($active);
    })->with([
        'edit page' => ['/admin/items/12/edit', ['catalog', 'items']],
        'hidden child section' => ['/admin/items/secret', ['catalog', 'items']],
        'not a section prefix' => ['/admin/itemsets/3', ['itemsets']],
        'query' => ['/admin/items?page=2', ['catalog', 'items']],
        'root' => ['/admin', ['home']],
        'outside' => ['/profile', []],
    ]);

    it('copies entries on intake', function (): void {
        $item = MenuItem::make('users', 'Users', '/admin/users')->can('users.view');
        $a = Menu::make()->entry($item)->authorize(['users.view']);
        $b = Menu::make()->entry($item);
        $group = Menu::make()->entry(MenuGroup::make('g', 'G')->entry($item));
        $child = Menu::make()->entry(MenuItem::make('p', 'P', '/p')->child($item));
        Menu::make()->entry(MenuGroup::make('g', 'G')->entry($item), MenuItem::make('p', 'P', '/p')->child($item))->authorize(['users.view']);
        expect(fn () => $b->toArray())->toThrow(UnresolvedPermission::class)->and($a->toArray())->toHaveCount(1)
            ->and(fn () => $group->toArray())->toThrow(UnresolvedPermission::class)
            ->and(fn () => $child->toArray())->toThrow(UnresolvedPermission::class);
    });

    it('marks around gates without throwing', function (): void {
        $menu = Menu::make()->entry(
            MenuItem::make('items', 'Items', '/admin/items')->active(true),
            MenuItem::make('users', 'Users', '/admin/users')->can('users.view')->child(MenuItem::make('roles', 'Roles', '/admin/users/roles')),
            MenuItem::make('hidden', 'Hidden', '/admin/users/roles')->visibleIf(false),
        );
        $menu->activate('/admin/users/roles');
        $wire = lyWire($menu->authorize(['users.view']), 'menu');
        expect($wire[0]->active)->toBeFalse()->and($wire[1]->active)->toBeTrue()->and($wire[1]->children[0]->active)->toBeTrue()
            ->and(count($wire))->toBe(2);
    });
});

describe('user menus', function (): void {
    it('rebuilds the user menu fixtures', function (): void {
        expect(lyWire(UserMenu::make(), 'menu', 'userMenu'))->toEqual([])
            ->and(lyWire(UserMenu::make()
                ->item(UserMenuItem::make('profile', 'Profile', '/profile')->icon('i-lucide-user'), UserMenuItem::make('api-keys', 'API keys', '/profile/api-keys')->icon('i-lucide-key')->badge(Badge::of('2')))
                ->divider(MenuDivider::make('d1'))
                ->item(UserMenuItem::make('help', 'Help', '/help')), 'menu', 'userMenu'))
            ->toEqual(Spec::json('fixtures/menu/defs/userMenu/valid/entries.json'));
    });

    it('refuses duplicates, two active links, more than 20 and off-site links', function (): void {
        expect(fn () => UserMenu::make()->item(UserMenuItem::make('a', 'A', '/a'), UserMenuItem::make('a', 'B', '/b'))->toArray())->toThrow(InvalidPayload::class, 'duplicate')
            ->and(fn () => UserMenu::make()->item(UserMenuItem::make('a', 'A', '/a')->active(true), UserMenuItem::make('b', 'B', '/b')->active(true))->toArray())->toThrow(InvalidPayload::class, 'active')
            ->and(fn () => UserMenu::make()->item(...array_map(fn (int $i): UserMenuItem => UserMenuItem::make("i{$i}", 'I', "/i/{$i}"), range(1, 21)))->toArray())->toThrow(InvalidPayload::class, 'D86')
            ->and(fn () => UserMenuItem::make('a', 'A', 'https://example.test/a'))->toThrow(InvalidArgumentException::class, 'same-origin');
    });

    it('copies entries on intake', function (): void {
        $item = UserMenuItem::make('a', 'A', '/a')->can('x');
        UserMenu::make()->item($item)->authorize(['x']);
        $divider = MenuDivider::make('d')->can('x');
        UserMenu::make()->divider($divider)->authorize(['x']);
        expect(fn () => UserMenu::make()->item($item)->toArray())->toThrow(UnresolvedPermission::class)
            ->and(fn () => UserMenu::make()->divider($divider)->toArray())->toThrow(UnresolvedPermission::class);
    });

    it('leaves out gated entries before counting', function (): void {
        $menu = UserMenu::make()->item(UserMenuItem::make('a', 'A', '/a')->can('x'), UserMenuItem::make('a', 'A2', '/a2'));
        expect(fn () => $menu->toArray())->toThrow(UnresolvedPermission::class)
            ->and(lyWire($menu->authorize([]), 'menu', 'userMenu'))->toHaveCount(1)
            ->and(fn () => $menu->authorize(['x'])->toArray())->toThrow(InvalidPayload::class, 'duplicate');
    });
});

describe('layouts', function (): void {
    it('rebuilds the layout fixtures', function (string $file, Closure $build): void {
        expect(lyWire($build(), 'layout'))->toEqual(Spec::json("fixtures/layout/valid/{$file}.json"));
    })->with([
        'app' => ['app', fn () => lyAppLayout()],
        'app with version' => ['app-brand-version', fn () => lyAppLayout()->brandVersion('0.2.0+81a1f5a')],
        'auth' => ['auth', fn () => lyAppLayout()->brandVersion('0.2.0+81a1f5a')->brand('Example Admin', '/', '/brand/logo.svg')->forAuth()],
        'guest' => ['guest', fn () => Layout::of(LayoutKind::Guest)],
    ]);

    it('keeps app-only keys off other kinds', function (): void {
        expect(fn () => Layout::of(LayoutKind::Auth)->showNotifications(true)->toArray())->toThrow(InvalidPayload::class, 'forAuth')
            ->and(fn () => Layout::of(LayoutKind::Auth)->topbarItem(TopbarItem::link('a', 'i-a', '/a'))->toArray())->toThrow(InvalidPayload::class, 'topbar')
            ->and(fn () => Layout::of(LayoutKind::Guest)->brand('B')->brandVersion('1.0')->toArray())->toThrow(InvalidPayload::class, 'D89')
            ->and(lyWire(lyAppLayout()->brandVersion('1.0')->withKind(LayoutKind::Guest), 'layout')->brand)->not->toHaveProperty('version')
            ->and(lyWire(lyAppLayout()->withKind(LayoutKind::Guest), 'layout')->topbar)->toHaveCount(2)
            ->and(fn () => Layout::of(LayoutKind::App)->brandVersion('1'))->toThrow(InvalidArgumentException::class, 'brand')
            ->and(fn () => Layout::of(LayoutKind::App)->brand('B')->brandVersion('-1'))->toThrow(InvalidArgumentException::class, 'D89')
            ->and(fn () => TopbarItem::clientEvent('a', 'i-a', 'Palette'))->toThrow(InvalidArgumentException::class, 'event')
            ->and(fn () => TopbarItem::link('a', 'i-a', '//evil.test'))->toThrow(InvalidArgumentException::class, 'same-origin')
            ->and(fn () => Layout::of(LayoutKind::App)->brand('B', 'https://example.test'))->toThrow(InvalidArgumentException::class, 'same-origin')
            ->and(fn () => Layout::of(LayoutKind::App)->brand('B')->brandVersion(str_repeat('1', 33)))->toThrow(InvalidArgumentException::class, 'D89')
            ->and(fn () => Layout::of(LayoutKind::App)->brand('B')->brandVersion('<b>'))->toThrow(InvalidArgumentException::class, 'D89')
            ->and(Layout::of(LayoutKind::App)->topbarItem()->toArray())->not->toHaveKey('topbar')
            ->and(array_map(fn (LayoutSlot $slot): string => $slot->value, LayoutSlot::cases()))->toBe(Spec::json('schema/layout.schema.json')->{'$defs'}->slot->enum);
    });

    it('copies topbar items', function (): void {
        $item = TopbarItem::link('inbox', 'i-heroicons-inbox', '/inbox');
        $layout = Layout::of(LayoutKind::App)->topbarItem($item);
        $guest = $layout->withKind(LayoutKind::Guest);
        $item->title('Changed');
        expect($layout->toArray()['topbar'][0])->not->toHaveKey('title')->and($guest->toArray()['topbar'][0])->not->toHaveKey('title');
    });
});

describe('page chrome', function (): void {
    it('rebuilds the page chrome fixtures', function (string $file, Closure $build): void {
        expect(lyWire($build(), 'layout', 'page'))->toEqual(Spec::json("fixtures/layout/defs/page/valid/{$file}.json"));
    })->with([
        'crumbs' => ['crumbs', fn () => PageChrome::make()->breadcrumbs(Breadcrumb::of('Items', '/admin/items'), Breadcrumb::of('Alpha Widget'))->back('/admin/items')],
        'no back' => ['no-back', fn () => PageChrome::make()],
        'tabs' => ['tabs-without-active', fn () => lyTabs()],
        'active tab' => ['tabs', fn () => PageChrome::make()->breadcrumbs(Breadcrumb::of('Profile'))->tab(
            PageTab::make('profile', 'Profile', '/profile')->icon('i-lucide-user')->active(true),
            PageTab::make('password', 'Password', '/profile/password')->icon('i-lucide-key-round'),
            PageTab::make('two-factor', 'Two-factor', '/profile/two-factor')->icon('i-lucide-shield-check'),
        )],
    ]);

    it('copies tabs on intake', function (): void {
        $tab = PageTab::make('b', 'B', '/b')->can('x');
        PageChrome::make()->tab(PageTab::make('a', 'A', '/a'), $tab)->authorize(['x']);
        expect(fn () => PageChrome::make()->tab(PageTab::make('a', 'A', '/a'), $tab)->toArray())->toThrow(UnresolvedPermission::class);
    });

    it('leaves out a tab bar of fewer than two visible tabs', function (): void {
        $chrome = PageChrome::make()->tab(PageTab::make('a', 'A', '/a'), PageTab::make('b', 'B', '/b')->can('x'));
        expect(fn () => $chrome->toArray())->toThrow(UnresolvedPermission::class)
            ->and(lyWire($chrome->authorize([]), 'layout', 'page'))->not->toHaveProperty('tabs')
            ->and(lyWire($chrome->authorize(['x']), 'layout', 'page')->tabs)->toHaveCount(2);
    });

    it('refuses duplicate, doubly active, too many and off-site tabs', function (): void {
        expect(fn () => PageChrome::make()->tab(PageTab::make('a', 'A', '/a'), PageTab::make('a', 'B', '/b'))->toArray())->toThrow(InvalidPayload::class, 'duplicate')
            ->and(fn () => PageChrome::make()->tab(PageTab::make('a', 'A', '/a')->active(true), PageTab::make('b', 'B', '/b')->active(true))->toArray())->toThrow(InvalidPayload::class, 'active')
            ->and(fn () => PageChrome::make()->tab(...array_map(fn (int $i): PageTab => PageTab::make("t{$i}", 'T', "/t/{$i}"), range(1, 13)))->toArray())->toThrow(InvalidPayload::class, 'D85')
            ->and(fn () => PageTab::make('a', 'A', 'https://example.test'))->toThrow(InvalidArgumentException::class, 'same-origin')
            ->and(fn () => PageChrome::make()->back('javascript:x'))->toThrow(InvalidArgumentException::class, 'same-origin');
    });
});
