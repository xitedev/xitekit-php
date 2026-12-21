<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use LogicException;
use stdClass;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormPreset;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Layout\SharedUser;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\TwoFactor;
use Xite\Xitekit\Testing\Cases\Answer;
use Xite\Xitekit\Testing\Cases\AuthBackend;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\Jar;
use Xite\Xitekit\Testing\Cases\Requests;
use Xite\Xitekit\Testing\Cases\ResourceCase;
use Xite\Xitekit\Testing\Cases\SentMail;

/**
 * The workbench application of the conformance cases: it builds each case's pages and
 * endpoints from the adapter's own pieces. `$control` names a deliberate fault, so a test can
 * show the case catches it.
 */
final class CaseApp implements AuthBackend
{
    public const string CONNECTION = 'xkcase';

    private ?ResourceCase $case = null;

    private ?CaseEngine $engine = null;

    /** @var array<string, CaseActor> D153: the profile each changed actor (by id) now has */
    private array $access = [];

    /** @var list<array<string, mixed>> the audit log of the running actor, oldest first */
    private array $audit = [];

    /** @var list<SentMail> what the mail fake of an auth case recorded (D158) */
    public array $mails = [];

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

    /**
     * SQLite in memory, or the database of `XK_TEST_DATABASE_URL` (`pgsql://…`, `mysql://…`) for
     * the database matrix; its tables are dropped before every case.
     *
     * @return array<string, mixed>
     */
    public static function connection(): array
    {
        $url = getenv('XK_TEST_DATABASE_URL');
        if (! is_string($url) || $url === '') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }
        // Every case drops all tables: only a database named for it.
        if (preg_match('~/(xk_[a-z0-9_]*|[a-z0-9_]*test[a-z0-9_]*)$~', (string) parse_url($url, PHP_URL_PATH)) !== 1) {
            throw new \InvalidArgumentException('XK_TEST_DATABASE_URL must name a database starting with xk_ or containing test: every case drops its tables');
        }
        $driver = match (strtolower((string) parse_url($url, PHP_URL_SCHEME))) {
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'mysql' => 'mysql',
            default => throw new \InvalidArgumentException('XK_TEST_DATABASE_URL must be a pgsql:// or mysql:// URL'),
        };

        return ['driver' => $driver, 'url' => $url, 'prefix' => '', 'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
            'strict' => true];
    }

    /**
     * The case seed (written for SQLite) for `$driver`. MySQL cannot key a `TEXT` column and
     * numbers new rows only with `AUTO_INCREMENT`; `lines` is a reserved word there. PostgreSQL
     * numbers them through an identity column, moved past the seeded ids.
     */
    private static function portableSeed(string $seed, string $driver): string
    {
        return match ($driver) {
            'mysql' => str_replace(
                ['TEXT PRIMARY KEY', 'INTEGER PRIMARY KEY', '  lines TEXT', ', lines,', 'attribute_changes TEXT', 'properties TEXT'],
                ['VARCHAR(191) PRIMARY KEY', 'INTEGER PRIMARY KEY AUTO_INCREMENT', '  `lines` TEXT', ', `lines`,', 'attribute_changes JSON', 'properties JSON'],
                $seed,
            ),
            'pgsql' => str_replace(
                ['INTEGER PRIMARY KEY', 'attribute_changes TEXT', 'properties TEXT'],
                ['INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY', 'attribute_changes JSONB', 'properties JSONB'],
                $seed,
            ).<<<'SQL'

                DO $$
                DECLARE r record;
                BEGIN
                  FOR r IN SELECT table_name, column_name FROM information_schema.columns
                           WHERE is_identity = 'YES' AND table_schema = current_schema() LOOP
                    EXECUTE format(
                      'SELECT setval(pg_get_serial_sequence(%L, %L), COALESCE((SELECT max(%I) FROM %I), 0) + 1, false)',
                      r.table_name, r.column_name, r.column_name, r.table_name);
                  END LOOP;
                END $$;
                SQL,
            default => $seed,
        };
    }

    public function start(ResourceCase $case): void
    {
        $this->passwords = [];
        config([
            'database.default' => self::CONNECTION,
            'database.connections.'.self::CONNECTION => self::connection(),
            'session.driver' => 'array',
            // Symfony writes `Max-Age` from the real clock, Laravel the expiry from the case
            // clock: under a case clock in the past every cookie would go out already expired.
            'session.expire_on_close' => true,
            'auth.providers.users.model' => User::class,
            // Tests swap the environment to `local` for CSRF; Inertia DevTools must not record then.
            'inertia.devtools.enabled' => false,
        ]);
        DB::purge(self::CONNECTION);
        if (DB::connection(self::CONNECTION)->getDriverName() !== 'sqlite') {
            DB::connection(self::CONNECTION)->getSchemaBuilder()->dropAllTables();
        }
        $seed = $case->seed();
        if ($seed !== null) {
            $seed = self::portableSeed($seed, DB::connection(self::CONNECTION)->getDriverName());
            // pdo_mysql reports only the first statement's error of a batch: one statement each.
            $statements = DB::connection(self::CONNECTION)->getDriverName() === 'mysql'
                ? array_filter(array_map(trim(...), preg_split('/;\s*\n/', $seed) ?: []), static fn (string $sql): bool => preg_replace('/^--.*$/m', '', $sql) !== '' && trim((string) preg_replace('/^--.*$/m', '', $sql)) !== '')
                : [$seed];
            foreach ($statements as $statement) {
                DB::connection(self::CONNECTION)->unprepared($statement);
            }
        }
        $this->case = $case;
        // The index is built from the seed, before any step writes.
        $engine = ($case->input->table->search->driver ?? null) === 'engine'
            || array_any($case->input->form->fields ?? [], static fn (stdClass $field): bool => ($field->source->engine ?? false) === true);
        $this->engine = $engine ? new CaseEngine($case, $this->control) : null;
        $this->audit = [];
        $this->access = [];
        $this->mails = [];
        CasePhone::$sent = [];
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

            return $user instanceof User || $user instanceof CaseAccount
                ? SharedProps::make('en')->layout(Layout::of(LayoutKind::App))->user(SharedUser::make((int) $user->getKey(), (string) $user->getAttribute('name')))
                : SharedProps::guest('en')->translation('auth.field.email', 'Email')
                    ->translation('auth.field.password', 'Password')->translation('auth.field.remember', 'Remember me')
                    ->translation('auth.field.name', 'Name')->translation('auth.field.code', 'Code')
                    ->translation('auth.field.recovery_code', 'Recovery code')->translation('auth.field.phone', 'Phone number')->translation('auth.field.remember_device', 'Remember this device')
                    ->head(Head::make()->appName('Example App'));
        });
        Route::middleware('web')->post('/_case/sign-in', static function (Request $request) {
            $id = $request->input('id');
            $user = Auth::loginUsingId(is_int($id) || is_string($id) ? $id : 0);
            $request->session()->regenerate();
            // An actor's session passed its second factor, as after the challenge.
            if ($user !== false && Container::getInstance()->bound(TwoFactor::class)) {
                $twoFactor = Container::getInstance()->make(TwoFactor::class);
                assert($twoFactor instanceof TwoFactor);
                $twoFactor->bindSession($request, $user);
            }

            return response()->noContent();
        });
        $subject = $case->case->subject ?? null;
        if ($subject === 'form') {
            if (($case->input->form->id ?? null) === 'profile.password') {
                $this->form($case->input);
            } else {
                (new CaseForms($this, $case, $this->control))->register();
            }
            if (isset($case->input->table)) {
                (new CaseTables($this, $case, $this->control))->register();
            }
        }
        if ($subject === 'dashboard') {
            (new CaseDashboard($this, $case, $this->control))->register();
        }
        if ($subject === 'notifications') {
            (new CaseNotifications($this, $case, $this->control))->register();
        }
        if ($subject === 'palette') {
            (new CasePalette($this, $case, $this->control))->register();
        }
        if ($subject === 'detail') {
            (new CaseDetail($this, $case, $this->control))->register();
        }
        if ($subject === 'changeLog') {
            (new CaseChangeLog($this, $case, $this->control))->register();
        }
        // The media endpoint of every case with `input.media` (D130), whatever lists its files.
        if (isset($case->input->media)) {
            (new CaseMedia($this, $case, $this->control))->register();
        }
        if ($subject === 'table') {
            (new CaseTables($this, $case, $this->control))->register();
            if (isset($case->input->form)) {
                (new CaseForms($this, $case, $this->control))->register();
            }
        }
        if ($subject === 'auth') {
            (new CaseAuth($this, $case, $this->control))->register();
        }
        if (isset($case->input->signOut)) {
            $this->signOut($case->input->signOut);
        }
    }

    public function provision(ResourceCase $case, CaseActor $actor): void
    {
        CaseAuth::provision($case, $actor, $this->control);
    }

    public function sentCodes(): array
    {
        $codes = [];
        foreach (CasePhone::$sent as $message) {
            if ($message->code !== null) {
                $codes[] = [$message->number, $message->purpose->value];
            }
        }

        return $codes;
    }

    public function sentMail(): array
    {
        return $this->mails;
    }

    /** @param list<string> $columns */
    public function tableRows(string $table, array $columns): array
    {
        $rows = [];
        foreach (DB::connection(self::CONNECTION)->table($table)->select($columns)->orderBy('id')->get() as $row) {
            $rows[] = (object) (array) $row;
        }

        return $rows;
    }

    public function auditEntries(): array
    {
        return array_map(static fn (array $entry): stdClass => (object) $entry, $this->audit);
    }

    /** @param array<string, mixed> $entry */
    public function audit(array $entry): void
    {
        $this->audit[] = $entry;
    }

    /** @var array<string, string> the passwords `account` steps set, by actor id */
    private array $passwords = [];

    public function changeAccount(ResourceCase $case, CaseActor $actor, stdClass $change): void
    {
        $id = (string) $actor->id;
        CaseAuth::changeAccount($actor, $change, $this->passwords[$id] ?? (string) $actor->password);
        if ($change->change === 'password') {
            $this->passwords[$id] = (string) $change->password;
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
            // A seeded user store (a change-log case's causers): every actor signs in from it.
            $columns = $schema->getColumnListing('users');
            foreach ($case->actors as $actor) {
                if (DB::connection(self::CONNECTION)->table('users')->where('id', $actor->id)->exists()) {
                    continue;
                }
                $row = ['id' => $actor->id, 'name' => $actor->name, 'email' => $actor->email];
                foreach ($columns as $column) {
                    if (! array_key_exists($column, $row) && $actor->attribute($column) !== null) {
                        $row[$column] = $actor->attribute($column);
                    }
                }
                DB::connection(self::CONNECTION)->table('users')->insert($row);
            }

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
    public function actorOf(Request $request): ?CaseActor
    {
        $id = $request->user()?->getAuthIdentifier();

        $actor = array_find($this->case->actors ?? [], static fn (CaseActor $actor): bool => $id !== null && (string) $actor->id === (string) $id);
        $profile = $actor === null ? null : ($this->access[(string) $actor->id] ?? null);

        return $actor === null || $profile === null ? $actor : new CaseActor(
            $actor->nameInCase, $actor->id, $actor->email, $actor->name, $actor->password,
            $profile->roles, $profile->abilities, $profile->attributes, $actor->raw,
        );
    }

    /** The case's search engine (an `engine` table search). */
    public function engine(): CaseEngine
    {
        return $this->engine ?? throw new LogicException('the case table has no engine search');
    }

    /** D153: the workbench reads access per request, so a change writes this store only. */
    public function changeAccess(ResourceCase $case, CaseActor $actor, CaseActor $profile): void
    {
        $this->access[(string) $actor->id] = $profile;
    }

    /** The rows of `$input->resource` in the actor's scope (`scope.where` unless it holds `scope.bypass`). */
    public function scoped(stdClass $input, CaseActor $actor): Builder
    {
        return $this->scopedTable((string) $input->resource->table, $input->scope ?? null, $actor);
    }

    /** The rows of `$table` inside `$scope` (a case-input scope) for `$actor`; all rows without one. */
    public function scopedTable(string $table, mixed $scope, CaseActor $actor): Builder
    {
        $rows = DB::connection(self::CONNECTION)->table($table);
        if ($scope instanceof stdClass && $this->control !== 'unscoped' && ! in_array($scope->bypass ?? null, $actor->abilities, true)) {
            foreach ($scope->where as $where) {
                $rows->where((string) $where->column, $actor->attribute((string) $where->actor));
            }
        }

        return $rows;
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
