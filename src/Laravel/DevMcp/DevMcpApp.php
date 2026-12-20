<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What the development MCP server (D248) asks of the application: its pages and its users.
 * Bind an implementation in the container (`$this->app->bind(DevMcpApp::class, …)`); the
 * server is off unless `XITEKIT_DEV_MCP=true` and `APP_ENV` is `local` or `testing`.
 */
interface DevMcpApp
{
    /**
     * The application's pages: GET routes that render a Xitekit page.
     *
     * @return list<DevPage>
     */
    public function pages(): array;

    /**
     * The user the agent names with `as`, or `null` when no user has that key. Look the key up
     * exactly as the application's user provider does; never create a user here.
     */
    public function actAs(string $key): ?Authenticatable;
}
