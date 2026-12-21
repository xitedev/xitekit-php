<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Laravel\ChangeLog\Origins;
use Xite\Xitekit\Laravel\Columns\ColumnsCommand;
use Xite\Xitekit\Laravel\DevMcp\Console\DevServerCommand;
use Xite\Xitekit\Laravel\Events\PasswordChanged;
use Xite\Xitekit\Laravel\Http\Middleware\ChangeLogOrigin;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\HandleXitekitRequests;
use Xite\Xitekit\Laravel\Http\Middleware\IdleTimeout;
use Xite\Xitekit\Laravel\Http\Middleware\IgnoreErrorBag;
use Xite\Xitekit\Laravel\Http\Middleware\NoStore;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Http\Middleware\Passive;
use Xite\Xitekit\Laravel\Http\Middleware\RefuseMcpTokens;
use Xite\Xitekit\Laravel\Http\Middleware\RequireXitekitHeader;
use Xite\Xitekit\Laravel\Http\Middleware\RobotsTag;
use Xite\Xitekit\Laravel\Http\Middleware\RunChannels;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\Http\Middleware\SessionBeforeCsrf;
use Xite\Xitekit\Laravel\Mcp\Console\CreateClientCommand;
use Xite\Xitekit\Laravel\Mcp\Console\DisableClientCommand;
use Xite\Xitekit\Laravel\Mcp\Console\PruneCommand;
use Xite\Xitekit\Laravel\Mcp\McpConsent;
use Xite\Xitekit\Laravel\Mcp\McpServer;
use Xite\Xitekit\Laravel\Social\SocialAuth;

final class XitekitServiceProvider extends ServiceProvider
{
    /**
     * Password inputs of the spec presets as posted inside `values`: never trimmed (the global
     * `TrimStrings` runs before {@see FormValues} moves them up and spares only top-level names).
     */
    public const array PASSWORD_VALUES = [
        'values.password',
        'values.password_confirmation',
        'values.current_password',
        'values.currentPassword',
        'values.currentPassword_confirmation',
    ];

    /** The fields of a channel authorization (D137), never trimmed. */
    public const array CHANNEL_AUTH_FIELDS = ['channel_name', 'socket_id'];

    /**
     * Leaves the password inputs of `$forms` untrimmed whatever their names
     * ({@see Form::passwordInputs()}), inside `values` and at the top level. Call it with every
     * form that has a password input not named like a preset's; they are not flashed back
     * either. Password inputs inside groups and repeaters are trimmed: give them a top-level
     * input or trim nothing there.
     */
    public static function keepUntrimmed(Form ...$forms): void
    {
        $names = [];
        foreach ($forms as $form) {
            foreach ($form->passwordInputs() as $name) {
                $names[] = "values.{$name}";
                $names[] = $name;
            }
        }
        TrimStrings::except($names);
        self::foundationHandler(app(ExceptionHandler::class))?->dontFlash($names);
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/xitekit.php', 'xitekit');
        $this->app->singleton(SecurityHeadersPolicy::class, static function (): SecurityHeadersPolicy {
            $config = config('xitekit.security_headers', []);
            if (! is_array($config)) {
                throw new \InvalidArgumentException('xitekit.security_headers must be an array');
            }
            /** @var array<string, mixed> $config */

            return SecurityHeadersPolicy::fromConfig($config);
        });
    }

    public function boot(): void
    {
        // A broken setting fails at start-up, not on the first request.
        SessionBeforeCsrf::guests(Protocol::prefix());
        SessionBeforeCsrf::guards();
        IdleTimeout::settings();
        McpServer::endpoint();
        // The MCP endpoint reads its raw JSON body: nothing upstream rewrites its inputs.
        TrimStrings::skipWhen(static fn (Request $request): bool => McpServer::isEndpoint($request->getPathInfo()));
        ConvertEmptyStringsToNull::skipWhen(static fn (Request $request): bool => McpServer::isEndpoint($request->getPathInfo()));
        $this->app->make(SecurityHeadersPolicy::class);
        Origins::listen();
        $this->callAfterResolving(ExceptionHandler::class, static function (mixed $handler): void {
            $handler = is_object($handler) ? self::foundationHandler($handler) : null;
            if ($handler !== null) {
                $handler->renderable(PageFormAnswers::invalid(...));
                $handler->renderable(PageFormAnswers::throttled(...));
                $handler->respondUsing(ErrorPages::respond(...));
                // A save body keeps every input under `values`: never flash it back.
                $handler->dontFlash(['values', ...self::PASSWORD_VALUES, 'currentPassword', 'currentPassword_confirmation']);
            }
        });
        if (! $this->app->runningInConsole() && config('xitekit.check_install', true) !== false) {
            $this->app->booted(function (): void {
                $problems = self::kernelProblems($this->app->make(KernelContract::class));
                if (self::foundationHandler($this->app->make(ExceptionHandler::class)) === null) {
                    $problems[] = 'the exception handler is not Laravel\'s, so page-form answers are not registered';
                }
                if ($problems !== []) {
                    throw new \LogicException('xitekit: '.implode('; ', $problems).' (see XitekitServiceProvider::middleware)');
                }
            });
        }
        // D132, D73, D128, D241: a login session never inherits the runs, parent handles, uploads or
        // MCP consent requests of an earlier one on the same cookie.
        Event::listen([Login::class, Logout::class, CurrentDeviceLogout::class], function (): void {
            if ($this->app->bound('session.store')) {
                $session = $this->app->make('session.store');
                Runs::forgetAll($session);
                ParentHandles::endLogin($session);
                Uploads::endLogin($session);
                McpConsent::endLogin($session);
            }
        });
        // D76 item 5, D172: a password change or reset and "log out other sessions" end the
        // actor's remembered devices.
        Event::listen([PasswordChanged::class, PasswordReset::class, OtherDeviceLogout::class], function (PasswordChanged|PasswordReset|OtherDeviceLogout $event): void {
            if ($this->app->bound(TwoFactor::class)) {
                $this->app->make(TwoFactor::class)->forgetDevices($event->user);
            }
        });
        // D215 item 7: a password reset removes the actor's provider links.
        Event::listen([PasswordChanged::class, PasswordReset::class], function (PasswordChanged|PasswordReset $event): void {
            if (($event instanceof PasswordReset || $event->byReset) && $this->app->bound(SocialAuth::class)) {
                try {
                    $this->app->make(SocialAuth::class)->forgetLinks($event->user);
                } catch (\Throwable) {
                    // The reset is done; a store failure must not turn it into an error page.
                    Log::error('xitekit: the provider links of a reset account were not removed');
                }
            }
        });
        // D243 item 8: a password change or reset ends every MCP token and OAuth grant of the
        // actor (turning two-factor off revokes inside `TwoFactor`, before the change). Last of
        // the package's listeners, so its failure skips none of their clean-ups; retried once,
        // then it fails the request: access must not survive.
        Event::listen([PasswordChanged::class, PasswordReset::class], function (PasswordChanged|PasswordReset $event): void {
            if ($this->app->bound(McpServer::class)) {
                $this->app->make(McpServer::class)->revokeAllOrFail($event->user);
            }
        });
        Blade::directive('xitekitHead', static fn (): string => '<?php echo \\'.DocumentHead::class.'::html(is_array($page ?? null) ? $page : []); ?>');
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/xitekit.php' => config_path('xitekit.php'),
            ], 'xitekit-config');
            $this->commands([PruneCommand::class, CreateClientCommand::class, DisableClientCommand::class, DevServerCommand::class, ColumnsCommand::class]);
            $this->publishesMigrations([
                __DIR__.'/../../database/migrations' => database_path('migrations'),
            ], 'xitekit-migrations');
        }
    }

    /**
     * The adapter's middleware, from `bootstrap/app.php`:
     * `->withMiddleware(fn (Middleware $middleware) => XitekitServiceProvider::middleware($middleware))`.
     * Global and first: {@see SecurityHeaders} (so every answer carries them, the refusals of
     * Laravel's own global middleware included), {@see RequireXitekitHeader} (before
     * routing) and {@see RefuseMcpTokens} (an MCP token reaches no other guard). Web: {@see SessionBeforeCsrf} in place of `PreventRequestForgery`,
     * {@see IgnoreErrorBag} first and {@see HandleXitekitRequests} last. The provider refuses to serve requests without them unless
     * `xitekit.check_install` is `false`.
     */
    public static function middleware(Middleware $middleware): void
    {
        // Page forms answer every redirect and refusal behind them: before auth and throttling.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, FormValues::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, PageForm::class);
        // Outside PageForm, so the JSON answer it makes of a redirect is `no-store` too.
        $middleware->prependToPriorityList(PageForm::class, NoStore::class);
        // Inside the Inertia middleware, so PageForm checks a redirect before Inertia rewrites it.
        $middleware->prependToPriorityList(FormValues::class, HandleXitekitRequests::class);
        // Right after the session: an ended session is answered before auth, throttles and page
        // forms see the request.
        $middleware->appendToPriorityList(StartSession::class, IdleTimeout::class);
        $middleware->trimStrings(except: [...self::PASSWORD_VALUES, ...self::CHANNEL_AUTH_FIELDS]);
        $middleware->prepend([SecurityHeaders::class, RobotsTag::class, RequireXitekitHeader::class, RefuseMcpTokens::class]);
        $middleware->web(
            append: [HandleXitekitRequests::class, IdleTimeout::class],
            prepend: [IgnoreErrorBag::class],
            replace: [PreventRequestForgery::class => SessionBeforeCsrf::class],
        );
        $middleware->alias(['xitekit.passive' => Passive::class, 'xitekit.run-channels' => RunChannels::class, 'xitekit.change-log-origin' => ChangeLogOrigin::class]);
    }

    private static function foundationHandler(object $handler): ?Handler
    {
        return $handler instanceof Handler ? $handler : null;
    }

    /** @return list<string> */
    private static function kernelProblems(object $kernel): array
    {
        return $kernel instanceof Kernel ? self::installProblems($kernel) : ['the HTTP kernel is not Laravel\'s'];
    }

    /**
     * What is missing from `$kernel` for the adapter's guarantees.
     *
     * @return list<string>
     */
    public static function installProblems(Kernel $kernel): array
    {
        $problems = [];
        $global = array_values($kernel->getGlobalMiddleware());
        if (($global[0] ?? null) !== SecurityHeaders::class) {
            $problems[] = 'SecurityHeaders is not the first global middleware';
        }
        if (($global[1] ?? null) !== RobotsTag::class) {
            $problems[] = 'RobotsTag is not the second global middleware';
        }
        if (! in_array(RequireXitekitHeader::class, $global, true)) {
            $problems[] = 'RequireXitekitHeader is not global middleware';
        }
        if (! in_array(RefuseMcpTokens::class, $global, true)) {
            $problems[] = 'RefuseMcpTokens is not global middleware';
        }
        $web = $kernel->getMiddlewareGroups()['web'] ?? [];
        if (! in_array(SessionBeforeCsrf::class, $web, true)) {
            $problems[] = 'the web group has no SessionBeforeCsrf';
        }
        if (! in_array(HandleXitekitRequests::class, $web, true)) {
            $problems[] = 'the web group has no HandleXitekitRequests';
        }
        if (! in_array(IdleTimeout::class, $web, true)) {
            $problems[] = 'the web group has no IdleTimeout';
        }
        if (in_array(PreventRequestForgery::class, $web, true)) {
            $problems[] = 'the web group still has PreventRequestForgery';
        }

        return $problems;
    }
}
