<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function dashboardCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes the dashboard case', function (string $name): void {
    expect(ResourceCases::problems(new CaseApp, dashboardCase($name)))->toBe([]);
})->with(['dashboard-widgets', 'widget-reorder']);

it('catches a dashboard fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), dashboardCase($name))))->toContain($problem);
})->with([
    'an embedded figure without its see' => ['no-see', 'dashboard-widgets', 'manager: page: leak: the body leaks `Revenue (USD)`'],
    'a table widget without its see' => ['no-see', 'dashboard-widgets', 'readonly: widget: status 200, expected 403'],
    'a chart answered after the see was lost' => ['no-see', 'dashboard-widgets', 'admin: chart-blind: status 200, expected 403'],
    'table widget rows outside the scope' => ['unscoped', 'dashboard-widgets', 'manager: widget: leak: the body leaks `Gamma Tool`'],
    'figures kept after the scope moved' => ['unscoped', 'dashboard-widgets', 'admin: stat-moved: body {"value":4}, expected {"value":2}'],
    'figures over a hidden column' => ['widgets-ignore-columns', 'dashboard-widgets', 'readonly: coded: status 200, expected 403'],
    'figures over a masked column' => ['widgets-ignore-columns', 'dashboard-widgets', 'readonly: currency: status 200, expected 403'],
    'figures cached privately' => ['figures-cached-privately', 'dashboard-widgets', 'admin: stat: header Cache-Control "private, max-age=59", expected "no-store"'],
    'a widget reorder without the see' => ['no-see', 'widget-reorder', 'outsider: order-own: status 204, expected 403'],
    'a widget reorder outside the scope' => ['unscoped', 'widget-reorder', 'manager: order-forged: status 204, expected 404'],
    'widget rows moved outside the scope' => ['reorders-unscoped', 'widget-reorder', 'manager: effects: items row 4: position 3, expected 4'],
    'reorder offered on a table that cannot reorder' => ['reorder-always-on', 'dashboard-widgets', 'admin: page: body'],
    'a widget reorder refused before its keys' => ['ability-first', 'widget-reorder', 'readonly: order-forged: status 403, expected 404'],
]);
