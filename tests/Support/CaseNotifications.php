<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\Menu;
use Xite\Xitekit\Core\Layout\MenuItem;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Layout\SharedUser;
use Xite\Xitekit\Core\Notifications\Notification;
use Xite\Xitekit\Core\Notifications\NotificationSettings;
use Xite\Xitekit\Core\Notifications\NotificationsPage;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Notifications;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The case inbox (`input.notifications`, D75, D104, D137, D156, D170): the actor's own rows,
 * newest first, `perPage` a page; reads and read-all of own unread rows only; menu badges
 * counted inside the actor's scope for the entries it may see (a zero count is null); the
 * channel authorized only for its own actor; the page names the actor's own channel.
 *
 * Controls: `foreign-page-channel`, `every-inbox`, `unscoped`, `every-badge`,
 * `read-all-everyone`, `refused-read-stamps`, `restamps`, `zero-badge`, `cacheable`,
 * `tells-owners` (a read of another actor's id answers 403), `header-tells-owners`,
 * `any-page`, `page-off-by-one`, `any-channel`.
 */
final readonly class CaseNotifications
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $inbox = $this->spec();
        $control = $this->control;
        $app = $this->app;
        Pages::shareUsing(static function (Request $request) use ($app, $control): SharedProps {
            $actor = $app->actorOf($request);
            if ($actor === null) {
                return SharedProps::guest('en')->translation('auth.field.email', 'Email')
                    ->translation('auth.field.password', 'Password')->translation('auth.field.remember', 'Remember me');
            }
            $key = $control === 'foreign-page-channel' ? '19' : (string) $actor->id;

            return SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(SharedUser::make((int) $actor->id, $actor->name))
                ->notifications(Notifications::settingsFor(NotificationSettings::make(), $key));
        });
        Route::middleware(['web', 'auth'])->get((string) $inbox->page, static fn () => Pages::render(Page::dashboard(Dashboard::make('home')->title('Home'))));
        Route::middleware(['web', 'auth'])->get('/_xk/notifications', fn (Request $request): Response => $this->list($request));
        Route::middleware(['web', 'auth'])->post('/_xk/notifications/read-all', fn (Request $request): Response => $this->readAll($request));
        Route::middleware(['web', 'auth'])->post('/_xk/notifications/{notification}/read', fn (Request $request, string $notification): Response => $this->read($request, $notification));
        $auth = $this->case->input->realtime->auth ?? null;
        if (is_string($auth)) {
            Route::middleware(['web'])->post($auth, fn (Request $request): Response => $this->channel($request));
        }
    }

    private function spec(): stdClass
    {
        return $this->case->input->notifications;
    }

    private function actor(Request $request): CaseActor
    {
        return $this->app->actorOf($request) ?? abort(403);
    }

    /** The actor's own rows (every actor's under `every-inbox`). */
    private function own(CaseActor $actor): Builder
    {
        $rows = DB::connection(CaseApp::CONNECTION)->table((string) $this->spec()->table);

        return $this->control === 'every-inbox' ? $rows : $rows->where((string) $this->spec()->owner, $actor->id);
    }

    private static function now(): string
    {
        return Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /** `GET /_xk/notifications?page=`: the actor's own page, newest first, with badges in scope. */
    private function list(Request $request): Response
    {
        $actor = $this->actor($request);
        $inbox = $this->spec();
        $page = $this->control === 'any-page' ? max(1, (int) $request->query('page', '1')) : Notifications::page($request);
        $size = (int) ($inbox->perPage ?? 20);
        $readAt = (string) $inbox->readAt;
        $total = $this->own($actor)->count();
        $offset = ($page - 1 + ($this->control === 'page-off-by-one' ? 1 : 0)) * $size;
        $rows = $this->own($actor)->orderByDesc((string) $inbox->createdAt)->orderByDesc((string) $inbox->key)->offset($offset)->limit($size)->get();
        $answer = NotificationsPage::make($this->own($actor)->whereNull($readAt)->count())->hasMore($offset + $size < $total);
        foreach ($rows as $row) {
            assert($row instanceof stdClass);
            $item = Notification::make((string) $row->{$inbox->key}, (string) $row->{$inbox->title}, (string) $row->{$inbox->createdAt})
                ->linkTo(is_string($row->{$inbox->url}) ? $row->{$inbox->url} : null)
                ->read($row->{$readAt} !== null);
            $message = $row->{$inbox->message};
            $answer->item(is_string($message) ? $item->message($message) : $item);
        }
        $menu = Menu::make();
        foreach ($inbox->badges ?? [] as $badge) {
            if ($this->control !== 'every-badge' && ! in_array($badge->see, $actor->abilities, true)) {
                continue;
            }
            $rows = $this->app->scoped($this->case->input, $actor);
            foreach ($badge->where as $where) {
                $rows->whereIn((string) $where->column, $where->in);
            }
            $count = $rows->count();
            $answer->menuBadge((string) $badge->id, $count === 0 && $this->control !== 'zero-badge' ? null : Badge::of((string) $count));
            $menu->entry(MenuItem::make((string) $badge->id, (string) $badge->id, '/items'));
        }
        $response = Notifications::answer($answer->forMenu($menu));
        if ($this->control === 'cacheable') {
            $response->headers->set('Cache-Control', 'private, max-age=60');
        }

        return $response;
    }

    /** `POST /_xk/notifications/{id}/read`: an own row (unread ones stamped now), else one `404` for any other id. */
    private function read(Request $request, string $id): Response
    {
        $actor = $this->actor($request);
        $inbox = $this->spec();
        $readAt = (string) $inbox->readAt;
        $rows = fn (): Builder => $this->own($actor)->where((string) $inbox->key, $id);
        if (! $rows()->exists()) {
            if ($this->control === 'refused-read-stamps') {
                DB::connection(CaseApp::CONNECTION)->table((string) $inbox->table)->where((string) $inbox->key, $id)->whereNull($readAt)->update([$readAt => self::now()]);
            }
            $known = DB::connection(CaseApp::CONNECTION)->table((string) $inbox->table)->where((string) $inbox->key, $id)->exists();
            $refusal = Answers::refusal($known && $this->control === 'tells-owners' ? 403 : 404);
            if ($known && $this->control === 'header-tells-owners') {
                $refusal->headers->set('X-Reason', 'owner');
            }

            return $refusal;
        }
        $stamp = $this->control === 'restamps' ? $rows() : $rows()->whereNull($readAt);
        $stamp->update([$readAt => self::now()]);

        return response()->noContent();
    }

    /** `POST /_xk/notifications/read-all`: the actor's own unread rows. */
    private function readAll(Request $request): Response
    {
        $actor = $this->actor($request);
        $inbox = $this->spec();
        $rows = $this->control === 'read-all-everyone' ? DB::connection(CaseApp::CONNECTION)->table((string) $inbox->table) : $this->own($actor);
        $rows->whereNull((string) $inbox->readAt)->update([(string) $inbox->readAt => self::now()]);

        return response()->noContent();
    }

    /**
     * `POST {realtime.auth}` (D82, D137): only the signed-in actor's own notifications channel,
     * a `403` for every other name and for a guest; both answers `no-store`.
     */
    private function channel(Request $request): Response
    {
        $name = $request->json('channel_name');
        $socket = $request->json('socket_id');
        $allowed = is_string($name) && is_string($socket) && ($this->control === 'any-channel'
            ? str_starts_with($name, Notifications::CHANNEL_PREFIX)
            : Notifications::ownsChannel($name, Notifications::keyOf($request)));
        if (! $allowed) {
            return ExactHeaderBag::cacheControl(new JsonResponse(['message' => 'This action is unauthorized.'], 403), 'no-store');
        }
        // A synthetic signature: the case checks who is authorized, not the broadcaster's math.
        $signature = hash_hmac('sha256', $socket.':'.$name, 'case-broadcast-key');

        return ExactHeaderBag::cacheControl(new JsonResponse(['auth' => 'case-key:'.$signature]), 'no-store');
    }
}
