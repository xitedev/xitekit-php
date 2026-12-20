<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Middleware\TrustProxies;
use Xite\Xitekit\Core\DevMcp\Describe;
use Xite\Xitekit\Core\Spec;

/**
 * `doctor` (D248 item 7): fixed text per code, with only the route, the element and setting
 * names put in; never a setting's value, an exception or SQL.
 *
 * @phpstan-import-type Element from Describe
 *
 * @phpstan-type Finding array{code: string, severity: string, route?: string, element?: string, message: string, fix: string, actor?: mixed}
 */
final class Doctor
{
    private const int MAX_FINDINGS = 1000;

    private const int MAX_PAGES = 100;

    /** @var list<Finding> */
    private array $findings = [];

    private function __construct(private readonly mixed $actor) {}

    /**
     * The report for `$route` (a listed template) or every listed page; the `page.*` codes and
     * the declarations only with `$user`, for pages whose template has no parameters.
     *
     * @return list<Finding>
     *
     * @throws ToolRefusal
     */
    public static function report(DevServer $server, ?DevMcpApp $app, ?string $route, ?string $user, mixed $actor): array
    {
        $doctor = new self($actor);
        $doctor->renderer();
        $doctor->session();
        $doctor->proxies();
        $pages = $server->pages();
        if ($route !== null && ! array_any($pages, static fn (DevPage $page): bool => $page->route === $route)) {
            throw new ToolRefusal('No listed page has this route.');
        }
        if ($user !== null) {
            $run = array_values(array_filter($pages, static fn (DevPage $page): bool => ($route === null || $page->route === $route) && ! str_contains($page->route, '{')));
            if (count($run) > self::MAX_PAGES) {
                throw new ToolRefusal('More than '.self::MAX_PAGES.' pages to run: name a `route`.');
            }
            foreach ($run as $page) {
                // The same route lock as describe-page: never run a route another tool refuses.
                if (! $server->routeAllowed($page->route) || ! $server->dispatched($page->route)) {
                    throw new ToolRefusal('A GET of the listed route '.mb_substr($page->route, 0, 2048, 'UTF-8').' reaches another route: order the routes so the listed template answers.');
                }
            }
            foreach ($run as $page) {
                $doctor->page($app, $page, $user);
            }
        }

        return array_slice($doctor->findings, 0, self::MAX_FINDINGS);
    }

    private function add(string $code, string $severity, string $message, string $fix, ?string $route = null, ?string $element = null): void
    {
        $finding = ['code' => $code, 'severity' => $severity];
        if ($route !== null) {
            $finding['route'] = mb_substr($route, 0, 2048, 'UTF-8');
        }
        if ($element !== null) {
            $finding['element'] = mb_substr($element, 0, 500, 'UTF-8');
        }
        $finding = [...$finding, 'message' => $message, 'fix' => $fix];
        if ($this->actor !== null) {
            $finding['actor'] = $this->actor;
        }
        $this->findings[] = $finding;
    }

    private function renderer(): void
    {
        $renderer = Renderer::installed();
        if ($renderer === null) {
            $this->add('renderer.missing', 'warning', 'No renderer package at node_modules/@xitedev/xitekit to compare the spec version with.', 'Install @xitedev/xitekit beside the application, or ignore this outside a full-stack checkout.');
        } elseif ($renderer->spec !== Spec::VERSION) {
            $this->add('spec.version-mismatch', 'error', 'The renderer is built for another spec version than this backend ('.Spec::VERSION.').', 'Install the @xitedev/xitekit version that the compatibility table of the README lists for this backend.');
        }
    }

    private function session(): void
    {
        $sameSite = config('session.same_site');
        if (config('session.encrypt') !== true || config('session.secure') !== true || config('session.http_only') !== true
            || ! in_array(is_string($sameSite) ? strtolower($sameSite) : null, ['lax', 'strict'], true)) {
            $this->add('config.session-cookie', 'warning', 'The session is not encrypted, or its cookie is not Secure, HttpOnly and SameSite Lax or Strict (SESSION_ENCRYPT, SESSION_SECURE_COOKIE, SESSION_HTTP_ONLY, SESSION_SAME_SITE).', 'Set SESSION_ENCRYPT=true and SESSION_SECURE_COOKIE=true in production, keep HttpOnly, and use SameSite lax or strict.');
        }
    }

    /** Forwarded headers trusted from any address: `trustProxies(at: '*')` or a middleware's `$proxies`. */
    private function proxies(): void
    {
        $any = static fn (mixed $proxies): bool => $proxies === '*' || $proxies === '**' || (is_array($proxies) && array_any($proxies, static fn (mixed $proxy): bool => in_array($proxy, ['*', '**', '0.0.0.0/0', '::/0'], true)));
        // A subclass that overrides proxies() is not read.
        $trusted = (new \ReflectionProperty(TrustProxies::class, 'alwaysTrustProxies'))->getValue();
        $kernel = Container::getInstance()->make(Kernel::class);
        // An application may bind another kernel; testbench types it as its own.
        $global = $kernel instanceof HttpKernel ? $kernel->getGlobalMiddleware() : []; // @phpstan-ignore instanceof.alwaysTrue
        foreach ($global as $middleware) {
            if (is_a($middleware, TrustProxies::class, true) && $middleware !== TrustProxies::class) {
                $default = (new \ReflectionClass($middleware))->getProperty('proxies')->getDefaultValue();
                // As TrustProxies::proxies(): the static list wins when it is set.
                if ($any($trusted ?: $default)) {
                    $trusted = '*';
                }
            }
        }
        if ($any($trusted)) {
            $this->add('config.trusted-proxies', 'warning', 'Forwarded headers are trusted from any address (trusted proxies).', 'Trust only the addresses of your load balancers or reverse proxies (trustProxies(at: [...]) in bootstrap/app.php).');
        }
    }

    private function page(?DevMcpApp $app, DevPage $page, string $user): void
    {
        try {
            $ran = PageRun::run($app, $page->route, $user);
        } catch (ToolRefusal $refusal) {
            // A refusal stops the page checks: the agent must not read the rest as clean.
            if ($refusal->getMessage() === PageRun::TOO_LARGE) {
                return;
            }
            throw $refusal;
        }
        if ($ran->status >= 500) {
            $this->add('page.failed', 'error', "The page's handler failed for this user.", "Open the page as this user with the application's log open, and fix the error it reports.", $page->route);

            return;
        }
        if ($ran->status !== 200) {
            return;
        }
        if ($ran->ruleBroken) {
            $this->add('page.rule', 'error', 'The page answered for this user breaks a rule of check:schema.', 'Run the page through the builders (they check these rules), or fix the payload the endpoint builds by hand.', $page->route);
        } elseif ($ran->schema === null && $page->kind !== PageKind::Custom) {
            $this->add('page.invalid', 'error', 'The page answered for this user does not read as a Xitekit page.', 'Render the page with Pages::render(), or list it with PageKind::Custom.', $page->route);
        }
        if (! $ran->cspStrict) {
            $this->add('config.csp', 'warning', 'The page is served without a strict Content-Security-Policy (D133).', "Keep the package's SecurityHeaders middleware in the global stack with its default policy.", $page->route);
        }
        foreach ($ran->elements as $element) {
            if ($element['ability'] !== null) {
                continue;
            }
            match ($element['kind']) {
                'command' => $this->add('command.no-ability', 'warning', 'A command on this page checks no ability.', 'Gate the command with ->can(...), or check the ability in its handler and say so in a comment.', $page->route, $element['path']),
                'export' => $this->add('export.open-to-viewers', 'warning', 'The export is open to every viewer of the table.', 'Gate the export with ->can(...) unless every viewer of the table may download every row.', $page->route, $element['path']),
                default => null,
            };
        }
    }
}
