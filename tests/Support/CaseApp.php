<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\ChartWidgetResponse;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Dashboard\StatContent;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormPreset;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Layout\SharedUser;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Selection;
use Xite\Xitekit\Core\Table\SelectionRequest;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\Answer;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\Jar;
use Xite\Xitekit\Testing\Cases\Requests;
use Xite\Xitekit\Testing\Cases\ResourceBackend;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The workbench application of the conformance cases: it builds each case's pages and
 * endpoints from the adapter's own pieces. `$control` names a deliberate fault, so a test can
 * show the case catches it.
 */
final class CaseApp implements ResourceBackend
{
    public const string CONNECTION = 'xkcase';

    private ?ResourceCase $case = null;

    public function __construct(private readonly ?string $control = null) {}

    public function validate(string $schema, mixed $document): ?string
    {
        [$file, $def] = array_pad(explode('#', $schema, 2), 2, null);
        $def = $def === null ? null : (str_starts_with($def, '/$defs/') ? substr($def, 7) : $def);
        $errors = Spec::errors(basename($file, '.schema.json'), $def, $document);

        return $errors === [] ? null : implode('; ', $errors);
    }

    public function origin(): string
    {
        return 'http://localhost';
    }

    public function start(ResourceCase $case): void
    {
        config([
            'database.default' => self::CONNECTION,
            'database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'session.driver' => 'array',
            // Symfony writes `Max-Age` from the real clock, Laravel the expiry from the case
            // clock: under a case clock in the past every cookie would go out already expired.
            'session.expire_on_close' => true,
            'auth.providers.users.model' => User::class,
        ]);
        DB::purge(self::CONNECTION);
        $seed = $case->seed();
        if ($seed !== null) {
            DB::connection(self::CONNECTION)->unprepared($seed);
        }
        $this->case = $case;
        $this->users($case);
        Cache::flush();
        // No login session of an earlier actor stays reachable.
        $sessions = Container::getInstance()->make('session');
        assert($sessions instanceof SessionManager);
        $sessions->forgetDrivers();
        Container::getInstance()->forgetInstance('session.store');
        AdapterApp::install();
        if ($this->control === 'no-security-headers') {
            $kernel = Container::getInstance()->make(KernelContract::class);
            assert($kernel instanceof HttpKernel);
            $kernel->setGlobalMiddleware(array_values(array_filter($kernel->getGlobalMiddleware(), static fn (mixed $middleware): bool => $middleware !== SecurityHeaders::class)));
        }
        Pages::shareUsing(static function (Request $request): SharedProps {
            $user = $request->user();

            return $user instanceof User
                ? SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(SharedUser::make((int) $user->getKey(), (string) $user->getAttribute('name')))
                : SharedProps::guest('en')->translation('auth.field.email', 'Email')
                    ->translation('auth.field.password', 'Password')->translation('auth.field.remember', 'Remember me');
        });
        Route::middleware('web')->post('/_case/sign-in', static function (Request $request) {
            $id = $request->input('id');
            Auth::loginUsingId(is_int($id) || is_string($id) ? $id : 0);
            $request->session()->regenerate();

            return response()->noContent();
        });
        $subject = $case->case->subject ?? null;
        if ($subject === 'form') {
            $this->form($case->input);
        }
        if ($subject === 'dashboard') {
            $this->dashboard($case->input);
        }
        if ($subject === 'table') {
            $this->table($case->input);
        }
        if (isset($case->input->signOut)) {
            $this->signOut($case->input->signOut);
        }
    }

    /** @return list<Answer> */
    public function signIn(ResourceCase $case, CaseActor $actor): array
    {
        $step = (object) ['method' => 'POST', 'url' => '/_case/sign-in', 'body' => (object) ['id' => $actor->id],
            'headers' => (object) ['Accept' => 'application/json']];

        return [Requests::send($step, new Jar, null, $this->origin())];
    }

    /** `profile.password` with the case's labels and `required`, as the reference demo builds it. */
    private static function passwordForm(stdClass $form): Form
    {
        $fields = [];
        foreach ($form->fields as $field) {
            $fields[$field->name] = $field;
        }
        $input = static fn (string $name, string $autocomplete): Field => Field::password($name)
            ->autocomplete($autocomplete)
            ->label((string) $fields[$name]->label)
            ->required(($fields[$name]->required ?? false) === true);

        return Form::preset(FormPreset::ProfilePassword, (string) $form->id, (string) $form->endpoint)
            ->title((string) $form->title)
            ->field($input('current_password', 'current-password')->currentPassword())
            ->field($input('password', 'new-password')->confirmation())
            ->value('password_confirmation', '');
    }

    private function form(stdClass $input): void
    {
        $form = $input->form;
        if (($form->id ?? null) !== 'profile.password') {
            return;
        }
        $url = (string) $form->url;
        $throttle = $form->throttle ?? null;
        $middleware = ['web', 'auth', FormValues::class, PageForm::at($url, is_string($throttle->key ?? null) ? $throttle->key : PageForm::THROTTLE_FIELD)];
        if ($throttle instanceof stdClass && $this->control !== 'no-throttle') {
            RateLimiter::for('xk-case-form', static fn (Request $request): Limit => Limit::perSecond((int) $throttle->maxAttempts, (int) $throttle->decaySeconds)
                ->by((string) $request->user()?->getAuthIdentifier()));
            $middleware[] = 'throttle:xk-case-form';
        }
        $control = $this->control;
        $page = static fn () => Pages::render(Page::form(self::passwordForm($form)));
        Route::middleware(['web', 'auth'])->get($url, $page);
        Route::middleware($middleware)->post((string) $form->endpoint, static function (Request $request) use ($control) {
            $echo = $control === 'echoes-input' ? ' (you sent '.$request->string('current_password').')' : '';
            $request->validate([
                'current_password' => ['required', 'string'],
                'password' => ['required', 'string', 'confirmed'],
            ], [
                'current_password.required' => 'Current password is required.',
                'password.required' => 'New password is required.'.$echo,
            ]);

            return back();
        });
    }

    /** A `users` table with the case's actors when the seed has none. */
    private function users(ResourceCase $case): void
    {
        $schema = DB::connection(self::CONNECTION)->getSchemaBuilder();
        if ($schema->hasTable('users')) {
            return;
        }
        $schema->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        foreach ($case->actors as $actor) {
            DB::connection(self::CONNECTION)->table('users')->insert(['id' => $actor->id, 'name' => $actor->name, 'email' => $actor->email]);
        }
    }

    /** The case actor signed in on `$request`, if any. */
    private function actorOf(Request $request): ?CaseActor
    {
        $id = $request->user()?->getAuthIdentifier();

        return array_find($this->case->actors ?? [], static fn (CaseActor $actor): bool => $id !== null && (string) $actor->id === (string) $id);
    }

    /**
     * The case dashboard: its page, and the lazy stat and chart widgets counting the `items`
     * rows in the actor's scope (`scope.where` unless the actor holds `scope.bypass`).
     */
    private function dashboard(stdClass $input): void
    {
        $board = $input->dashboard;
        foreach ($board->widgets as $widget) {
            if (! in_array($widget->type ?? null, ['stat', 'chart'], true) || ! is_string($widget->url ?? null)
                || ($widget->type === 'stat' && ($widget->value->fn ?? null) !== 'count')) {
                throw new LogicException('the workbench builds lazy count stats and grouped charts only (other dashboards come in PHP-8)');
            }
        }
        $idle = $input->idleSession ?? null;
        if ($idle instanceof stdClass && $this->control !== 'no-idle') {
            $passive = [];
            foreach ($board->widgets as $widget) {
                $passive[] = (string) $widget->url;
            }
            config(['xitekit.idle' => ['minutes' => (int) $idle->minutes, 'login' => (string) $idle->login,
                'passive_paths' => $this->control === 'widgets-extend' ? [] : $passive]]);
        }
        $page = function (Request $request) use ($board) {
            $dashboard = Dashboard::make((string) $board->id)->title((string) $board->title)->grid((int) $board->grid->cols);
            foreach ($board->widgets as $widget) {
                $built = match ($widget->type) {
                    'stat' => Widget::lazyStat((string) $widget->id, (string) $widget->label, (string) $widget->url),
                    'chart' => Widget::lazyChart((string) $widget->id, (string) $widget->title, ChartKind::from((string) $widget->chart), (string) $widget->url),
                    default => throw new LogicException("the workbench builds no `{$widget->type}` widget yet"),
                };
                $built->span((int) $widget->span)->refreshMs((int) $widget->refreshMs);
                if (is_string($widget->see ?? null)) {
                    $built->can($widget->see);
                }
                $dashboard->widget($built);
            }

            return Pages::render(Page::dashboard($dashboard->authorize($this->actorOf($request)->abilities ?? [])));
        };
        Route::middleware(['web', 'auth'])->get((string) $board->url, $page);
        if ($this->control === 'distinct-404') {
            Route::middleware(['web', 'auth'])->get((string) $board->widgets[0]->url.'-gone', static fn () => new JsonResponse(['message' => 'Widget gone.'], 404));
        }
        if ($this->control === 'fixed-request-id') {
            $gone = static fn () => (new JsonResponse(['message' => 'Not Found'], 404))->header('X-Request-Id', 'case-fixed-request');
            Route::middleware(['web', 'auth'])->get((string) $board->widgets[0]->url.'-gone', $gone);
            Route::middleware(['web', 'auth'])->get('/_xk/dashboard/other/nothing', $gone);
        }
        foreach ($board->widgets as $widget) {
            Route::middleware(['web', 'auth'])->get((string) $widget->url, function (Request $request) use ($widget, $input) {
                $actor = $this->actorOf($request);
                if ($actor === null || (is_string($widget->see ?? null) && ! in_array($widget->see, $actor->abilities, true))) {
                    abort(403);
                }
                $rows = $this->scoped($input, $actor);
                $answer = $widget->type === 'stat'
                    ? self::statFigure($rows, $widget->value)
                    : self::chartFigure($rows, $widget);

                // `widgets-extend`: an app that writes its own widget answer and lists no passive path.
                $response = $this->control === 'widgets-extend'
                    ? ExactHeaderBag::cacheControl(new JsonResponse($answer->toArray()), 'no-store')
                    : Answers::widget($request, $answer);

                return $response;
            });
        }
    }

    private static function statFigure(Builder $rows, stdClass $value): StatContent
    {
        foreach ($value->where ?? [] as $where) {
            $rows->whereIn((string) $where->column, $where->in);
        }

        return StatContent::number($rows->count());
    }

    private static function chartFigure(Builder $rows, stdClass $widget): ChartWidgetResponse
    {
        $column = (string) $widget->groupBy->column;
        $counts = $rows->groupBy($column)->select($column.' as label')->selectRaw('count(*) as figure')->pluck('figure', 'label');
        $labels = array_map(strval(...), $widget->groupBy->values);
        $values = array_map(static fn (string $label): int => (int) ($counts[$label] ?? 0), $labels);

        return ChartWidgetResponse::of(ChartKind::from((string) $widget->chart),
            ChartData::categories($labels)->values((string) $widget->series->key, (string) $widget->series->label, $values));
    }

    /** The rows of `$input->resource` in the actor's scope (`scope.where` unless it holds `scope.bypass`). */
    private function scoped(stdClass $input, CaseActor $actor): Builder
    {
        $rows = DB::connection(self::CONNECTION)->table((string) $input->resource->table);
        $scope = $input->scope ?? null;
        if ($scope instanceof stdClass && $this->control !== 'unscoped' && ! in_array($scope->bypass ?? null, $actor->abilities, true)) {
            foreach ($scope->where as $where) {
                $rows->where((string) $where->column, $actor->attribute((string) $where->actor));
            }
        }

        return $rows;
    }

    /**
     * The case table page (its text and badge columns only: no actions, commands or sort, which
     * come with PHP-6) and its selection endpoint. Enough for cases that check the page's
     * headers and `page.schema.json`, not a conforming table.
     */
    private function table(stdClass $input): void
    {
        $spec = $input->table;
        Route::middleware(['web', 'auth'])->get((string) $spec->url, function (Request $request) use ($input, $spec) {
            $actor = $this->actorOf($request) ?? abort(403);
            $table = Table::make((string) $spec->id)->title((string) $spec->title)->endpoint((string) $spec->endpoint)->perPage((int) $spec->perPage);
            $names = [];
            foreach ($spec->columns as $column) {
                $built = match ($column->type) {
                    'text' => Column::text((string) $column->name),
                    'badge' => Column::badge((string) $column->name),
                    default => null,
                };
                if ($built === null) {
                    continue;
                }
                $names[] = (string) $column->name;
                $table->column($built->title((string) $column->title));
            }
            if (($spec->selectable ?? false) === true) {
                $table->selectable();
            }
            $table->authorize($actor->abilities);
            $records = $this->scoped($input, $actor)->orderBy((string) $input->resource->key)->limit((int) $spec->perPage)->get();
            $rows = [];
            foreach ($records as $record) {
                $row = Row::of((int) $record->{$input->resource->key});
                foreach ($names as $name) {
                    $value = $record->{$name};
                    $row->cell($name, Cell::of(is_int($value) || is_string($value) ? $value : null));
                }
                $rows[] = $row;
            }
            $total = $this->scoped($input, $actor)->count();

            return Pages::render(Page::table($table, $table->visibleData(TableData::of($rows, TableMeta::paginate(1, (int) $spec->perPage, $total)))));
        });
        Route::middleware(['web', 'auth'])->post((string) $spec->endpoint.'/selection', function (Request $request) use ($input) {
            $actor = $this->actorOf($request) ?? abort(403);
            try {
                $selection = SelectionRequest::fromJson(json_decode($request->getContent()));
            } catch (InvalidArgumentException) {
                abort(400);
            }
            if ($selection->op !== 'all') {
                abort(400);
            }

            $answer = new JsonResponse(new Selection($this->scoped($input, $actor)->count(), false));
            if ($this->control === 'grants-cors') {
                $answer->headers->set('Access-Control-Allow-Origin', (string) $request->headers->get('Origin', '*'));
            }

            return $answer;
        });
    }

    /** The sign-out endpoint: ends the login session and sends the browser to the sign-in page. */
    private function signOut(stdClass $signOut): void
    {
        $redirect = (string) $signOut->redirect;
        $control = $this->control;
        Route::middleware(['web'])->post((string) $signOut->endpoint, static function (Request $request) use ($redirect, $control) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // `keeps-history`: an app that writes its own sign-out redirect and forgets the history.
            return $control === 'keeps-history'
                ? redirect($redirect, 303)->header('Clear-Site-Data', '"cache"')
                : Answers::signedOut($redirect);
        });
        Route::middleware(['web', 'guest'])->get($redirect, static fn () => Pages::render(Page::form(AuthForms::login())))->name('login');
        Route::getRoutes()->refreshNameLookups();
    }
}
