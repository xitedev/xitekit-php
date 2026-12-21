<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogCausers;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogField;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogReader;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogSubject;
use Xite\Xitekit\Laravel\ChangeLog\Reach;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The D249 change-log case (`input.changeLog`): the case's registry on `ChangeLogReader`,
 * answered through `index()` and `show()` for the signed-in actor, as in an application.
 *
 * Controls: `unscoped` (every subject and causer reaches every row), `unmasked` (no field is
 * sensitive).
 */
final readonly class CaseChangeLog
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $spec = $this->case->input->changeLog ?? throw new LogicException('a changeLog case without input.changeLog');
        assert($spec instanceof stdClass);
        $url = (string) $spec->url;
        Route::middleware('web')->get($url, fn (Request $request): Response => $this->reader($spec)->index($request, $this->actor($request)));
        Route::middleware('web')->get($url.'/{id}', fn (Request $request, string $id): Response => $this->reader($spec)->show($request, $this->actor($request), $id));
    }

    private function actor(Request $request): ?CaseActor
    {
        return $this->app->actorOf($request);
    }

    private function reader(stdClass $spec): ChangeLogReader
    {
        $log = ChangeLogReader::make(self::holds((string) $spec->ability))
            ->table((string) $spec->table)
            ->url((string) $spec->url)
            ->perPage(is_int($spec->perPage ?? null) ? $spec->perPage : ChangeLogReader::DEFAULT_PER_PAGE);
        if (is_string($spec->unregistered ?? null)) {
            $log->unregistered(self::holds($spec->unregistered));
        }
        $causers = $spec->causers;
        $log->causers(ChangeLogCausers::make((string) $causers->type, (string) $causers->table, (string) $causers->label)
            ->reach($this->reach($causers->scope ?? null)));
        foreach ($spec->subjects as $declared) {
            $subject = ChangeLogSubject::make(
                (string) $declared->type,
                (string) $declared->title,
                (string) $declared->table,
                is_string($declared->ability ?? null) ? self::holds($declared->ability) : static fn (?CaseActor $actor): bool => $actor !== null,
            )->reach($this->reach($declared->scope ?? null));
            if (is_array($declared->scopeSnapshot ?? null)) {
                $subject->snapshot(...array_map(strval(...), $declared->scopeSnapshot));
            }
            foreach ($declared->fields as $field) {
                $item = ChangeLogField::make((string) $field->name, (string) $field->label);
                if (is_string($field->see ?? null)) {
                    $item->see(self::holds($field->see));
                }
                if ($this->control !== 'unmasked' && ($field->sensitive ?? null) instanceof stdClass) {
                    if (is_string($field->sensitive->unmask ?? null)) {
                        $item->sensitive(self::holds($field->sensitive->unmask));
                    } else {
                        $item->alwaysMasked();
                    }
                }
                if (($field->secret ?? false) === true) {
                    $item->secret();
                }
                $subject->field($item);
            }
            $log->subject($subject);
        }

        return $log;
    }

    /** @return Closure(?CaseActor): bool */
    private static function holds(string $ability): Closure
    {
        return static fn (?CaseActor $actor): bool => $actor !== null && in_array($ability, $actor->abilities, true);
    }

    /**
     * The actor's reach of a case scope: every row with the bypass (or without a scope), else
     * the `where` pairs.
     *
     * @return Closure(?CaseActor): Reach
     */
    private function reach(mixed $scope): Closure
    {
        $control = $this->control;

        return static function (?CaseActor $actor) use ($scope, $control): Reach {
            if ($actor === null) {
                return Reach::none();
            }
            if (! $scope instanceof stdClass || $control === 'unscoped' || in_array($scope->bypass ?? null, $actor->abilities, true)) {
                return Reach::all();
            }
            $where = [];
            foreach ($scope->where as $condition) {
                $value = $actor->attribute((string) $condition->actor);
                $where[(string) $condition->column] = is_scalar($value) ? $value : null;
            }

            return Reach::where($where);
        };
    }
}
