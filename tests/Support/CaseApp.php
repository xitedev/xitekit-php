<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use stdClass;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormPreset;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Layout\SharedUser;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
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
        Cache::flush();
        AdapterApp::install();
        Pages::shareUsing(static function (Request $request): SharedProps {
            $user = $request->user();

            return $user instanceof User
                ? SharedProps::make('en')->user(SharedUser::make((int) $user->getKey(), (string) $user->getAttribute('name')))
                : SharedProps::guest('en');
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
}
