<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

/** A place in the app shell the renderer lets an app fill (`layout.schema.json#/$defs/slot`). */
enum LayoutSlot: string
{
    case Brand = 'brand';
    case Sidebar = 'sidebar';
    case HeaderLeft = 'headerLeft';
    case Topbar = 'topbar';
    case Breadcrumbs = 'breadcrumbs';
    case Actions = 'actions';
    case Footer = 'footer';
}
