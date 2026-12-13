<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\FieldType;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\InputType;
use Xite\Xitekit\Core\Form\OptionsResponse;
use Xite\Xitekit\Core\Form\ResolveResponse;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\Form\SubmitMethod;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Core\Form\UploadResponse;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\BuilderScope;
use Xite\Xitekit\Laravel\Forms;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The owner-scoped modal forms of a case dashboard's keyless commands (D95, D100, D147): the
 * endpoint `{base}/{owner}` names the owner, which every call reaches through the actor's owner
 * scope (`404`) before the command's ability (`403`), and a save stores the owner from the path.
 *
 * Controls: `owner-load-only` checks the owner on the load only, `owner-any-form` reads `010` as
 * owner 10, `tells-owners` answers an owner out of reach with its own 404 message,
 * `owner-from-values` stores the owner a save sends, `ability-first` checks the ability before
 * the owner, `no-see` lets every actor create.
 */
final readonly class CaseOwnerForms
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    /** The case dashboard's commands for `$actor`: every button, gated by its `see`. */
    public function commands(): array
    {
        return array_map(self::command(...), $this->buttons());
    }

    /** The page command of an owner-scoped modal `button` (D100), gated by its `see`. */
    public static function command(stdClass $button): Command
    {
        $wire = $button->button;
        $ref = FormRef::to((string) $wire->modal->form)->endpoint((string) $wire->modal->endpoint);
        if (($wire->modal->keyless ?? false) === true) {
            $ref->keyless();
        }
        $command = Command::globalModal((string) $wire->key, (string) $wire->title, $ref);
        if (is_string($button->see ?? null)) {
            $command->can($button->see);
        }

        return $command;
    }

    public function register(): void
    {
        foreach ($this->buttons() as $button) {
            $base = self::base($button);
            $call = fn (string $method, string $path, string $handler) => Route::middleware(['web', 'auth'])->{$method}(
                $base.'/{owner}'.$path,
                fn (Request $request, string $owner, ?string $name = null): Response => $this->{$handler}($request, $button, $name),
            );
            $call('get', '', 'load');
            $call('get', '/options/{name}', 'options');
            $call('post', '/resolve', 'resolve');
            $call('post', '/validate', 'validate');
            $call('post', '/generate/{name}', 'generate');
            $call('post', '/upload/{name}', 'upload');
            $call('post', '', 'save');
        }
    }

    /** @return list<stdClass> */
    private function buttons(): array
    {
        $buttons = $this->case->input->dashboard->buttons ?? [];

        return array_values(array_filter(is_array($buttons) ? $buttons : [], static fn (mixed $button): bool => $button instanceof stdClass && isset($button->owner)));
    }

    private static function base(stdClass $button): string
    {
        $endpoint = (string) $button->form->endpoint;

        return substr($endpoint, 0, (int) strrpos($endpoint, '/'));
    }

    private function actor(Request $request): CaseActor
    {
        return $this->app->actorOf($request) ?? abort(403);
    }

    /**
     * The owner of the call, then the command's ability; the reached owner's key. The order is
     * the point: an actor without the ability gets the `404` of an owner out of reach too.
     */
    private function owner(Request $request, stdClass $button, bool $load = false): Key
    {
        $actor = $this->actor($request);
        $may = is_string($button->see ?? null) && in_array($button->see, $actor->abilities, true);
        if ($this->control === 'no-see') {
            $may = true;
        }
        if ($this->control === 'ability-first' && ! $may) {
            abort(403);
        }
        if ($this->control === 'owner-load-only' && ! $load) {
            $request->headers->get('X-Xitekit') === '1' || abort(400);
            $may || abort(403);

            return Key::fromUrl((string) $request->route('owner')) ?? abort(404);
        }
        if ($this->control === 'tells-owners') {
            try {
                $reached = Forms::owner($request, 'owner', $this->owners($button, $actor));
            } catch (NotFoundHttpException $unknown) {
                $declared = in_array(Key::fromUrl((string) $request->route('owner'))?->value, $button->owner->ids, true);

                throw $declared ? new HttpResponseException(new JsonResponse(['message' => 'Not your team.'], 404)) : $unknown;
            }
        } else {
            $param = (string) $request->route('owner');
            if ($this->control === 'owner-any-form' && preg_match('/^0+[1-9][0-9]*$/D', $param) === 1) {
                $request->route()?->setParameter('owner', ltrim($param, '0'));
            }
            $reached = Forms::owner($request, 'owner', $this->owners($button, $actor));
        }
        $may || abort(403);

        return $reached->key;
    }

    /** @return Scope<stdClass> the declared owners the actor reaches: its own, or any with the scope's bypass */
    private function owners(stdClass $button, CaseActor $actor): Scope
    {
        $declared = $button->owner;
        $bypass = $this->case->input->scope->bypass ?? null;

        return BuilderScope::over(function () use ($declared, $actor, $bypass): Builder {
            $rows = DB::connection(CaseApp::CONNECTION)->table('teams')->whereIn('id', $declared->ids);
            if ($this->control !== 'unscoped' && ! in_array($bypass, $actor->abilities, true)) {
                $rows->where('id', $actor->attribute((string) $declared->actor));
            }

            return $rows;
        });
    }

    /** The button's form, its endpoint naming `$owner`. */
    private function form(stdClass $button, Key $owner): Form
    {
        $wire = $button->form;
        $form = Form::make((string) $wire->id, self::base($button).'/'.$owner->value)->title((string) $wire->title)->modal();
        foreach ($wire->fields as $field) {
            $built = match ($field->type) {
                'text' => Field::text((string) $field->name),
                'async_select' => Field::asyncSelect((string) $field->name, (string) $field->source->options),
                'file' => Field::file((string) $field->name, $field->accept ?? []),
                default => throw new LogicException("the workbench builds no `{$field->type}` owner-form fields"),
            };
            $built->label((string) $field->label);
            foreach (['required', 'multiple', 'nullable', 'searchable', 'tree'] as $flag) {
                if (is_bool($field->{$flag} ?? null)) {
                    $built->{$flag}($field->{$flag});
                }
            }
            if (is_int($field->limit ?? null)) {
                $built->limit($field->limit);
            }
            if (is_int($field->minInputLength ?? null)) {
                $built->minInputLength($field->minInputLength);
            }
            if (is_string($field->inputType ?? null)) {
                $built->inputType(InputType::from($field->inputType));
            }
            if (is_string($field->autocomplete ?? null)) {
                $built->autocomplete($field->autocomplete);
            }
            if (is_string($field->generator ?? null)) {
                $built->generator($field->generator);
            }
            if (is_int($field->maxLength ?? null)) {
                $built->maxLength($field->maxLength);
            }
            if (is_int($field->maxSize ?? null)) {
                $built->maxSize($field->maxSize);
            }
            // A create form starts empty: `values: {}`, as the case's form.
            $form->fieldWithoutValue($built);
        }
        $form->can('save', true)->submit((string) $wire->submit->label, SubmitMethod::from((string) $wire->submit->method));

        return $form;
    }

    /** `GET {base}/{owner}`: the form for the reached owner. */
    private function load(Request $request, stdClass $button): Response
    {
        $owner = $this->owner($request, $button, true);
        Forms::load($request, BuilderScope::over(static fn () => DB::connection(CaseApp::CONNECTION)->table('invitations')->whereRaw('0 = 1')));

        return Forms::answer($this->form($button, $owner)->authorize($this->actor($request)->abilities));
    }

    /** `GET {base}/{owner}/options/{name}`: an `async_select` of the form; no role rows here. */
    private function options(Request $request, stdClass $button, ?string $name): Response
    {
        $owner = $this->owner($request, $button);
        Forms::createOptions($request);
        $this->form($button, $owner)->optionsField((string) $name) ?? abort(404);

        return new JsonResponse(OptionsResponse::last([]));
    }

    /** `POST {base}/{owner}/resolve`: no field of this form depends on another. */
    private function resolve(Request $request, stdClass $button): Response
    {
        $this->owner($request, $button);
        Forms::resolveCreate($request);

        return new JsonResponse(ResolveResponse::empty());
    }

    /** `POST {base}/{owner}/validate`: the field's rules, after the owner and the ability. */
    private function validate(Request $request, stdClass $button): Response
    {
        $form = $this->form($button, $this->owner($request, $button));
        $live = Forms::validateCreate($request);
        $field = $live->target($form);
        if ($field === null) {
            return Forms::validateAnswer($live->field, new ValidationError);
        }

        return Forms::validateAnswer($field->name, CaseForms::ruleErrors($field, $live->valuesForRules($form, [])));
    }

    /** `POST {base}/{owner}/generate/{name}`: a slug of the email. */
    private function generate(Request $request, stdClass $button, ?string $name): Response
    {
        $form = $this->form($button, $this->owner($request, $button));
        $generation = Forms::generateCreate($request);
        $field = $generation->target($form, (string) $name) ?? abort(404);
        try {
            $email = $generation->input($form, $generation->valuesForGenerator($form), 'email');
        } catch (ValidationError $errors) {
            return Forms::generateInvalid('email', $errors);
        }

        return Forms::generateAnswer($field, CaseForms::slug($email));
    }

    /**
     * `POST {base}/{owner}/upload/{name}`: one `file` part for a `file` field of the form, its
     * type and size within the field's; answered `201` with a fresh token (the token store
     * binding it to the session, form and field comes with the upload task).
     */
    private function upload(Request $request, stdClass $button, ?string $name): Response
    {
        $form = $this->form($button, $this->owner($request, $button));
        $field = $form->uploadField((string) $name) ?? abort(404);
        $file = $request->file('file');
        $accept = $field->get('accept');
        $mime = $file instanceof UploadedFile ? (string) $file->getClientMimeType() : '';
        $bytes = $file instanceof UploadedFile ? (string) file_get_contents($file->getPathname()) : '';
        $png = str_starts_with($bytes, "\x89PNG\r\n\x1a\n");
        if (! $file instanceof UploadedFile || ! Upload::isMime($mime) || ! in_array($mime, is_array($accept) ? $accept : [], true)
            || ($mime === 'image/png' && ! $png) || strlen($bytes) > (int) $field->get('maxSize')) {
            return new JsonResponse(['errors' => [$field->name => [trans('form.validation.upload_invalid')]]], 422);
        }
        $answer = UploadResponse::of('xkup_'.bin2hex(random_bytes(16)))->size(strlen($bytes))->mime($mime);
        $fileName = Upload::fileName((string) $file->getClientOriginalName());
        if ($fileName !== null) {
            $answer->name($fileName);
        }

        $response = new JsonResponse($answer, 201);
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /**
     * `POST {base}/{owner}`: the rules of the written fields (`422`), then one row in
     * `owner.store` with the owner from the path, answered `{status: "created"}`.
     */
    private function save(Request $request, stdClass $button): Response
    {
        $owner = $this->owner($request, $button);
        $form = $this->form($button, $owner);
        $save = Forms::save($request);
        $values = $save->valuesForRules($form, []);
        $written = $save->valuesToWrite($form, []);
        $errors = new ValidationError;
        $row = [];
        $column = (string) $button->owner->store->column;
        // Every written field, sent or not: a required one left out is still required.
        foreach ($form->fields() as $built) {
            if (! $built->isWritten() || $built->type === FieldType::File || $built->name === $column) {
                continue;
            }
            foreach (CaseForms::ruleErrors($built, $values)->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $errors->error($key, $message);
                }
            }
            $value = $written[$built->name] ?? null;
            if (is_scalar($value) || $value === null) {
                $row[$built->name] = $value;
            } else {
                $errors->error($built->name, "{$built->labelText()} is invalid.");
            }
        }
        if (! $errors->isEmpty()) {
            throw ValidationException::withMessages($errors->errors());
        }
        $sent = $save->values[$column] ?? null;
        $row[$column] = $this->control === 'owner-from-values' && is_int($sent) ? $sent : $owner->value;
        DB::connection(CaseApp::CONNECTION)->table((string) $button->owner->store->table)->insert($row);

        return Forms::saveAnswer($request, SaveResponse::created());
    }
}
