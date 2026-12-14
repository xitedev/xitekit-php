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
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\FieldsBlock;
use Xite\Xitekit\Core\Form\ConflictResponse;
use Xite\Xitekit\Core\Form\CreatedSecret;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\FieldType;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormModel;
use Xite\Xitekit\Core\Form\GenerateRequest;
use Xite\Xitekit\Core\Form\LoadRequest;
use Xite\Xitekit\Core\Form\OptionsRequest;
use Xite\Xitekit\Core\Form\ResolveDependent;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Core\Form\UploadResponse;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\FormRefMode;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\BuilderScope;
use Xite\Xitekit\Laravel\ChildRef;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Forms;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\ModelOptions;
use Xite\Xitekit\Laravel\OptionsDependency;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\ParentCheck;
use Xite\Xitekit\Laravel\ParentContext;
use Xite\Xitekit\Laravel\ParentHandles;
use Xite\Xitekit\Laravel\Protocol;
use Xite\Xitekit\Laravel\Records;
use Xite\Xitekit\Laravel\SignedMedia;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Laravel\Uploads;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The modal form cases of the workbench (subject `form` with `input.form.endpoint` and no
 * page `url`): the case's form on xitekit's `Form`, built and authorized per actor, its record
 * reached through the case scope and read, validated, resolved and saved through `Forms`, as in
 * an application. A group child lives in column `<group>_<child>`, a repeater in its column as
 * JSON text, a phone in its column as its E.164 number.
 *
 * Controls (`$control`): `unscoped` reaches every row, `no-see` drops every `see` gate,
 * `no-update` drops every `update` (nothing readonly), `unmasked` sends sensitive fields in
 * clear, `saves-hidden` writes fields `visibleWhen` hides, `writes-sent-keys` writes sent keys
 * that are no field, `no-csrf` exempts the save from the CSRF check, `ignores-lock` skips the `updatedAt` compare, `ability-first` checks the
 * save ability before the key, `ability-on-record` checks it only with a key, `with-message`
 * answers a live validation `422` with a top-level `message`, `resolves-anything` resolves any
 * change from the values as sent, `no-visibility` resolves every dependent as shown,
 * `options-search-ignored` ignores the term, `options-search-any-column` also searches
 * `internal_code`, `options-dependency-ignored` drops `source.filter`, `options-dependency-sent`
 * narrows by the dependency values as sent, `options-dependency-unseen` checks them against a
 * form without `see` gates, `options-keep-self` offers the record itself,
 * `generator-blank-slug` slugs a missing input as blank, `generator-unique-unscoped` and
 * `generator-unique-self` count taken values past the scope or with the record itself.
 *
 * Child forms (D73, D131, D166, D179, D201–D205, D223, D224): `child-ref-for-all` offers the
 * child refs to every actor, `child-handle-first` reads the handle before the child's ability,
 * `child-calls-skip-parent` / `child-calls-skip-scope` let the child's other calls skip the
 * parent re-check / the parent record, `sibling-takes-handle` lets a sibling form take a
 * handle, `child-shared-handle` gives the edit ref the create ref's handle,
 * `child-edit-save-as-create` reads the edit save as a create, `child-edit-ref-without-ability`
 * / `child-edit-without-ability` skip the child's edit ability on the ref / the handle,
 * `child-options-from-parent` builds the child's options from the parent record,
 * `child-edit-unscoped` drops the child scope, `child-call-key-ignored` /
 * `child-generate-key-ignored` ignore a sent key, `no-depth-limit` offers refs at any depth,
 * `trusts-child-key` saves any key in a child field (D73 item 8).
 *
 * Signed media (D134, D164 item 4): the `media.field` gallery lists the record's media with
 * signed URLs for an actor holding its `see` and `media.see`; `signed-cacheable` drops the
 * `no-store`, `media-see-alone` sends the field on its own `see`.
 */
final readonly class CaseForms
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $endpoint = (string) $this->spec()->endpoint;
        if (isset($this->spec()->secret)) {
            Route::middleware(['web', 'auth'])->get($endpoint, fn (Request $request): Response => $this->secretLoad($request));
            Route::middleware(['web', 'auth'])->post($endpoint, fn (Request $request): Response => $this->secretCreate($request));
            $detail = $this->case->input->detail ?? null;
            if ($detail instanceof stdClass) {
                Route::middleware(['web', 'auth'])->get((string) $detail->url, fn (Request $request, string $key): Response => $this->detail($request, $detail, $key));
            }

            return;
        }
        Route::middleware(['web', 'auth'])->get($endpoint, fn (Request $request): Response => $this->load($request));
        $save = Route::middleware(['web', 'auth'])->put($endpoint.'/{key}', fn (Request $request): Response => $this->save($request));
        if ($this->control === 'no-csrf') {
            $save->withoutMiddleware(EnforcedCsrf::class);
        }
        Route::middleware(['web', 'auth'])->post($endpoint.'/validate', fn (Request $request): Response => $this->validate($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/resolve', fn (Request $request): Response => $this->resolve($request));
        Route::middleware(['web', 'auth'])->get($endpoint.'/options/{name}', fn (Request $request, string $name): Response => $this->options($request, $name));
        Route::middleware(['web', 'auth'])->post($endpoint.'/upload/{name}', fn (Request $request, string $name): Response => $this->upload($request, $name, null));
        $twin = $this->spec()->twin ?? null;
        if (is_string($twin)) {
            // D154: the twin form takes the same fields under its own id, so its tokens never
            // attach on the case form.
            Route::middleware(['web', 'auth'])->post($twin.'/upload/{name}', fn (Request $request, string $name): Response => $this->upload($request, $name, $twin));
        }
        Route::middleware(['web', 'auth'])->post($endpoint.'/generate/{name}', fn (Request $request, string $name): Response => $this->generate($request, $name));
        foreach ($this->spec()->fields as $field) {
            $child = $field->child ?? null;
            if ($child instanceof stdClass) {
                $this->registerChild($child, $endpoint);
            }
        }
    }

    /** The routes of a child form (D73, D166): a form that nests itself serves them as the parent but the save. */
    private function registerChild(stdClass $child, string $parentEndpoint): void
    {
        $at = (string) $child->endpoint;
        Route::middleware(['web', 'auth'])->post($at, fn (Request $request): Response => $this->childSave($request, $child));
        if ($at === $parentEndpoint) {
            return;
        }
        Route::middleware(['web', 'auth'])->get($at, fn (Request $request): Response => $this->childLoad($request, $child));
        Route::middleware(['web', 'auth'])->put($at.'/{key}', fn (Request $request, string $key): Response => $this->childSaveEdit($request, $child, $key));
        Route::middleware(['web', 'auth'])->get($at.'/options/{name}', fn (Request $request, string $name): Response => $this->childCall($request, $child, 'options', $name));
        foreach (['resolve', 'validate'] as $call) {
            Route::middleware(['web', 'auth'])->post($at.'/'.$call, fn (Request $request): Response => $this->childCall($request, $child, $call, ''));
        }
        foreach (['generate', 'upload'] as $call) {
            Route::middleware(['web', 'auth'])->post($at.'/'.$call.'/{name}', fn (Request $request, string $name): Response => $this->childCall($request, $child, $call, $name));
        }
        if (is_string($child->sibling ?? null)) {
            Route::middleware(['web', 'auth'])->get($child->sibling, fn (Request $request): Response => $this->siblingLoad($request, $child, (string) $child->sibling));
        }
    }

    private function spec(): stdClass
    {
        $form = $this->case->input->form ?? null;

        return $form instanceof stdClass ? $form : throw new LogicException('a form case without input.form');
    }

    private function actor(Request $request): CaseActor
    {
        return $this->app->actorOf($request) ?? abort(403);
    }

    private static function holds(CaseActor $actor, mixed $ability): bool
    {
        return is_string($ability) && in_array($ability, $actor->abilities, true);
    }

    private function maySave(CaseActor $actor): bool
    {
        $save = $this->spec()->save ?? null;

        return $save === null || self::holds($actor, $save);
    }

    /** @return Scope<stdClass> */
    private function scope(CaseActor $actor): Scope
    {
        return BuilderScope::over(fn () => $this->rows($actor), (string) $this->case->input->resource->key);
    }

    /** The resource's rows in the actor's scope (all rows under `unscoped`). */
    private function rows(CaseActor $actor, bool $scoped = true): Builder
    {
        $input = $this->case->input;
        $scope = ! $scoped || $this->control === 'unscoped' ? null : ($input->scope ?? null);

        return $this->app->scopedTable((string) $input->resource->table, $scope, $actor);
    }

    /**
     * The case form for `$actor`; with `$values`, each `visibleWhen` field hidden unless the
     * values meet its rule.
     *
     * @param  array<string, mixed>|null  $values
     */
    private function form(CaseActor $actor, ?array $values = null, ?string $id = null, ?string $endpoint = null): Form
    {
        $spec = $this->spec();
        $form = Form::make($id ?? (string) $spec->id, $endpoint ?? (string) $spec->endpoint);
        if (is_string($spec->title ?? null)) {
            $form->title($spec->title);
        }
        if (($spec->mode ?? null) === 'modal') {
            $form->modal();
        }
        foreach ($spec->fields as $field) {
            // D164 item 4: the signed media field needs the field's own `see` and `media.see`.
            if ($this->signedField() === $field->name && $this->control !== 'media-see-alone' && ! self::holds($actor, $this->case->input->media->see ?? null)) {
                continue;
            }
            $built = match ($field->type) {
                'text' => Field::text((string) $field->name),
                'textarea' => Field::textarea((string) $field->name),
                'phone' => Field::phone((string) $field->name),
                'async_select' => Field::asyncSelect((string) $field->name, (string) $field->name),
                'select' => Field::select((string) $field->name, array_map(
                    static fn (stdClass $option): SelectOption => SelectOption::of($option->value, (string) $option->label),
                    $field->options,
                )),
                'group', 'repeater' => $this->nested($field, $actor),
                'file' => self::file($field, $this->control),
                'media_gallery' => Field::mediaGallery((string) $field->name),
                default => throw new LogicException("the workbench builds no `{$field->type}` fields yet"),
            };
            $this->common($built, $field, $actor);
            if (($field->generator->kind ?? null) === 'slug') {
                $built->generator('slug');
            }
            if (is_array($field->dependsOn ?? null)) {
                $built->dependsOn(array_map(strval(...), $field->dependsOn));
            }
            $child = $field->child ?? null;
            $writes = ! is_string($field->update ?? null) || self::holds($actor, $field->update);
            // D131: the refs only for an actor who may write the field and open the child.
            if ($child instanceof stdClass && ($this->control === 'child-ref-for-all' || $writes && self::holds($actor, $child->ability ?? null))) {
                $ref = FormRef::to((string) $child->form)->mode(FormRefMode::Modal);
                // D166 item 2, D202: the edit ref with the child's edit ability too.
                if (($child->edit ?? false) === true && ($this->control === 'child-edit-ref-without-ability' || ! is_string($child->editAbility ?? null) || self::holds($actor, $child->editAbility))) {
                    $built->edit(clone $ref);
                }
                $built->create($ref);
            }
            $sensitive = $field->sensitive ?? null;
            if ($sensitive instanceof stdClass) {
                if ($this->control !== 'unmasked' && ! self::holds($actor, $sensitive->unmask ?? null)) {
                    $built->masked(Mask::fromWire($sensitive->mask));
                    if (self::holds($actor, $sensitive->reveal ?? null)) {
                        $built->revealable();
                    }
                }
                $built->sensitive();
            }
            $rule = self::visibleWhen($field);
            if ($values !== null && $rule !== null && ! in_array($values[$rule[0]] ?? null, $rule[1], true)) {
                $built->visible(false);
            }
            $form->field($built);
        }

        return $form->authorize($actor->abilities);
    }

    /** A case `file` field: its accepted types, size cap (none with `uploads-unsized`) and list keys. */
    private static function file(stdClass $field, ?string $control): Field
    {
        $built = Field::file((string) $field->name, array_map(strval(...), $field->accept ?? []));
        if (is_int($field->maxSize ?? null) && $control !== 'uploads-unsized') {
            $built->maxSize($field->maxSize);
        }
        if (($field->multiple ?? false) === true) {
            $built->multiple();
        }
        if (is_int($field->maxFiles ?? null)) {
            $built->maxFiles($field->maxFiles);
        }

        return $built;
    }

    /**
     * `POST {endpoint}/upload/{name}` (D69, D128, D154): the form built for the actor, so an
     * unknown or hidden field is `404` before the save ability's `403`; the field's `maxPending`
     * caps its pending uploads. On the twin endpoint the form takes the twin's id.
     */
    private function upload(Request $request, string $name, ?string $twin): Response
    {
        $actor = $this->actor($request);
        $maySave = $this->maySave($actor);
        if ($this->control === 'upload-ability-first' && ! $maySave) {
            abort(403);
        }
        $form = $this->form($actor);
        if ($twin !== null) {
            $form = $this->form($actor, null, substr($twin, (int) strrpos($twin, '/') + 1), $twin);
        }
        $uploads = Uploads::make();
        $most = array_find($this->spec()->fields, static fn (stdClass $field): bool => $field->name === $name)->maxPending ?? null;
        if (is_int($most) && $this->control !== 'uploads-uncapped') {
            $uploads->maxPending($most);
        }

        return $uploads->receive($request, $form, $name, $maySave);
    }

    /**
     * D154: each list upload field's stored media of the record (`stored`), as its `existing`:
     * a kept `{id}` must be one of them.
     */
    private function withStoredMedia(Form $form, int $id): void
    {
        foreach ($this->spec()->fields as $spec) {
            $stored = $spec->stored ?? null;
            $field = $form->fieldNamed((string) $spec->name);
            if (! $stored instanceof stdClass || $field === null) {
                continue;
            }
            $rows = DB::connection(CaseApp::CONNECTION)->table((string) $stored->table);
            if ($this->control !== 'kept-any-media') {
                $rows->where((string) $stored->foreignKey, $id);
                if ($this->control !== 'kept-any-field') {
                    $rows->where('field', (string) $spec->name);
                }
            }
            $field->existing(array_map(static fn (stdClass $row): Media => Media::of((int) $row->id, '/media/'.$row->id), $rows->orderBy('id')->get()->all()));
        }
    }

    /** Label, `required`, the `see` gate and `readonlyUnless(update)` of a field or a group child. */
    private function common(Field $built, stdClass $field, CaseActor $actor, bool $readonly = true): void
    {
        if (is_string($field->label ?? null)) {
            $built->label($field->label);
        }
        if (($field->required ?? false) === true) {
            $built->required();
        }
        if (is_string($field->see ?? null) && $this->control !== 'no-see') {
            $built->can($field->see);
        }
        if ($readonly && is_string($field->update ?? null) && $this->control !== 'no-update') {
            $built->readonlyUnless(self::holds($actor, $field->update));
        }
    }

    /**
     * A case group or repeater (D121, D122, D142): a child with `see` is gated, a group child
     * the actor may not update is readonly; a repeater goes readonly whole unless the actor
     * sees and updates every child, so a save never drops values the actor cannot see or change.
     */
    private function nested(stdClass $field, CaseActor $actor): Field
    {
        $repeater = $field->type === 'repeater';
        $children = [];
        $editsAll = true;
        foreach ($field->fields as $child) {
            $built = match ($child->type) {
                'text' => Field::text((string) $child->name),
                'textarea' => Field::textarea((string) $child->name),
                default => throw new LogicException("the workbench builds no `{$child->type}` children yet"),
            };
            $this->common($built, $child, $actor, ! $repeater);
            $editsAll = $editsAll && (! isset($child->see) || self::holds($actor, $child->see))
                && (! isset($child->update) || self::holds($actor, $child->update));
            $children[] = $built;
        }
        if (! $repeater) {
            return Field::group((string) $field->name, $children);
        }
        $built = Field::repeater((string) $field->name, $children);
        if (is_int($field->max ?? null)) {
            $built->maxRows($field->max);
        }
        if (! $editsAll && $this->control !== 'no-update') {
            $built->readonlyUnless(false);
        }

        return $built;
    }

    /** @return array{string, list<mixed>}|null */
    private static function visibleWhen(stdClass $field): ?array
    {
        $rule = $field->visibleWhen ?? null;

        return $rule instanceof stdClass ? [(string) $rule->field, array_values($rule->in)] : null;
    }

    /**
     * The values of a reached row by field: a group from its `<group>_<child>` columns, a
     * repeater decoded from JSON, a phone as `{number}`.
     *
     * @return array<string, mixed>
     */
    private function stored(stdClass $row): array
    {
        $stored = [];
        foreach ($this->spec()->fields as $field) {
            $name = (string) $field->name;
            if ($field->type === 'group') {
                $group = new stdClass;
                foreach ($field->fields as $child) {
                    $group->{$child->name} = $row->{"{$name}_{$child->name}"} ?? null;
                }
                $stored[$name] = $group;

                continue;
            }
            if (! property_exists($row, $name)) {
                continue;
            }
            $value = $row->{$name};
            $stored[$name] = match (true) {
                $value === null => null,
                $field->type === 'repeater' => json_decode((string) $value),
                $field->type === 'phone' => (object) ['number' => (string) $value],
                $field->type === 'async_select' => (int) $value,
                default => (string) $value,
            };
        }

        return $stored;
    }

    /** A phone number of the case dataset as a phone value (NANP or Ukrainian); null otherwise. */
    private static function phoneValue(string $number): ?stdClass
    {
        $country = match (true) {
            preg_match('/^\+1\d{10}$/D', $number) === 1 => 'US',
            preg_match('/^\+380\d{9}$/D', $number) === 1 => 'UA',
            default => null,
        };

        return $country === null ? null : (object) ['country' => $country, 'number' => $number];
    }

    private function label(stdClass $row): string
    {
        return (string) $row->{(string) $this->case->input->resource->label};
    }

    private function lock(stdClass $row): string
    {
        return (string) $row->{(string) $this->case->input->resource->updatedAt};
    }

    /** `GET {endpoint}?key=&fill[..]` (D59): the record's values (masked ones as their mask), or the fill values the form takes. */
    private function load(Request $request): Response
    {
        $actor = $this->actor($request);
        // This form is nobody's child: a handle sent to it never resolves (D73 item 7); a form
        // that nests itself (D166 item 4) loads as its own child.
        if ($request->headers->has(Protocol::PARENT_HEADER)) {
            $nested = $this->nestedChild();

            return $nested !== null ? $this->childLoad($request, $nested) : throw ParentHandles::refuseLoad();
        }
        [$load, $reached] = Forms::load($request, $this->scope($actor));
        $shape = $this->form($actor);
        $values = [];
        foreach ($shape->fields() as $field) {
            if ($field->isVisible()) {
                $values[$field->name] = null;
            }
        }
        $model = null;
        if ($reached instanceof Reached) {
            $row = $reached->record;
            assert($row instanceof stdClass);
            $model = FormModel::of((int) $reached->key->value)->label($this->label($row))->updatedAt($this->lock($row));
            $stored = $this->stored($row);
            // Every stored value goes in: `Form` leaves out what the actor is not sent.
            foreach ($shape->fields() as $field) {
                $value = $stored[$field->name] ?? null;
                if ($value instanceof stdClass && is_string($value->number ?? null)) {
                    $value = self::phoneValue($value->number) ?? $value;
                }
                $mask = $field->mask();
                $values[$field->name] = $field->isMasked() && $mask !== null ? $mask->apply($value) : $value;
            }
        } else {
            foreach ($load->fillFor($shape) as $name => $fill) {
                if (! is_string($fill)) {
                    continue;
                }
                $phone = $shape->fieldNamed($name)?->type === FieldType::Phone;
                $value = $phone ? self::phoneValue($fill) : $fill;
                if ($value !== null) {
                    $values[$name] = $value;
                }
            }
        }
        // D69 item 7: stored media are listed in a gallery's `existing`, never as its value.
        foreach ($shape->fields() as $field) {
            if ($field->type === FieldType::MediaGallery) {
                unset($values[$field->name]);
            }
        }
        $form = $this->form($actor, $values)->can('save', $this->maySave($actor));
        if ($model !== null) {
            $form->model($model);
        }
        foreach ($values as $name => $value) {
            $form->value($name, $value);
        }
        $nested = $this->nestedChild();
        foreach ($this->spec()->fields as $spec) {
            $child = $spec->child ?? null;
            $value = $values[$spec->name] ?? null;
            if ($child instanceof stdClass && is_int($value)) {
                $label = DB::connection(CaseApp::CONNECTION)->table((string) $child->table)->where('id', $value)->value((string) $child->label);
                $form->fieldNamed((string) $spec->name)?->selected(is_string($label) ? [SelectOption::of($value, $label)] : []);
            }
            // A child created before its parent exists has nowhere to go: no ref on a create
            // load, but for a form that nests itself.
            $field = $form->fieldNamed((string) $spec->name);
            if ($child instanceof stdClass && $model === null && $nested === null && $field !== null) {
                $form = $form->withFieldReplaced($field->without('create')->without('edit'));
            }
        }

        $form = ParentHandles::issue($request, $form);
        $signed = $model !== null && $this->withSignedMedia($request, $form, (int) $model->key->value);
        if ($this->control === 'child-shared-handle') {
            foreach ($form->fields() as $field) {
                $refs = $field->formRefs();
                if (isset($refs['create'], $refs['edit'])) {
                    $field->edit((clone $refs['edit'])->parent((string) ($refs['create']->toArray()['parent'] ?? '')));
                }
            }
        }

        return $signed && $this->control !== 'signed-cacheable' ? SignedMedia::answer(Forms::answer($form)) : Forms::answer($form);
    }

    /** The name of the field that lists signed media URLs (`input.media.field` of a signed case). */
    private function signedField(): ?string
    {
        $media = $this->case->input->media ?? null;

        return $media instanceof stdClass && isset($media->signed) && is_string($media->field ?? null) ? $media->field : null;
    }

    /**
     * D134: the record's media in the `existing` of the signed field, when the actor was sent
     * that field, each with a URL signed for this actor and login session. Whether any URL went
     * out: that answer is `no-store`.
     */
    private function withSignedMedia(Request $request, Form $form, int $key): bool
    {
        $name = $this->signedField();
        $field = $name !== null ? $form->fieldNamed($name) : null;
        if ($field === null || ! $field->isVisible()) {
            return false;
        }
        $media = $this->case->input->media;
        $signer = CaseMedia::signer($media);
        $rows = DB::connection(CaseApp::CONNECTION)->table((string) $media->table)
            ->where((string) $media->foreignKey, $key)->orderBy('id')->get()->all();
        $field->existing(array_map(
            static fn (stdClass $row): Media => Media::of((int) $row->id, $signer->url($request, '/media/'.$row->id), null, (string) $row->name, (string) $row->mime),
            $rows,
        ));

        return $rows !== [];
    }

    /** D166 item 4: the child of a form that nests itself (its endpoint is the form's own). */
    private function nestedChild(): ?stdClass
    {
        foreach ($this->spec()->fields as $field) {
            $child = $field->child ?? null;
            if ($child instanceof stdClass && ($child->nested ?? false) === true && $child->endpoint === $this->spec()->endpoint) {
                return $child;
            }
        }

        return null;
    }

    /** This form's calls but the load take no handle: the bare `404` (D73 item 7). */
    private function refuseHandle(Request $request): void
    {
        if ($request->headers->has(Protocol::PARENT_HEADER)) {
            throw ParentHandles::refuseLoad();
        }
    }

    /**
     * `PUT {endpoint}/{key}` (D66, D67, D142): the record through the scope (`404`), the save
     * ability (`403`), the lock (`409`), the rules of every field the save writes over the
     * values as saved (`422`), then only those fields, in a write that re-checks scope and lock.
     */
    private function save(Request $request): Response
    {
        $actor = $this->actor($request);
        if ($request->headers->has(Protocol::PARENT_HEADER)) {
            throw ParentHandles::refuseSave((string) $this->spec()->id);
        }
        $scope = $this->scope($actor);
        $reached = Records::reachParam($request, 'key', $scope);
        if (! $this->maySave($actor)) {
            abort(403);
        }
        $row = $reached->record;
        assert($row instanceof stdClass);
        $id = (int) $reached->key->value;
        $save = Forms::save($request);
        $lock = $this->lock($row);
        if ($this->control !== 'ignores-lock' && $save->conflicts(FormModel::of($id)->updatedAt($lock))) {
            return Forms::conflict($request, ConflictResponse::make()->updatedAt($lock));
        }
        $stored = $this->stored($row);
        $shape = $this->form($actor);
        $built = $this->control === 'saves-hidden'
            ? $shape
            : $this->form($actor, [...$stored, ...$save->valuesToWrite($shape, $stored)]);
        $this->withStoredMedia($built, $id);
        $values = $save->valuesForRules($built, $stored);
        $errors = new ValidationError;
        foreach ($built->fields() as $field) {
            if ($field->isWritten() && ! $field->isUpload()) {
                $errors->merge(self::shapeError($field, $save->values) ?? self::ruleErrors($field, $values));
            }
        }
        // Every token of every upload field is resolved, one `422` with the other errors: an
        // unusable token gets the same message whatever the cause (D128).
        $uploads = Uploads::make();
        $files = [];
        foreach ($built->fields() as $field) {
            if (! $field->isUpload()) {
                continue;
            }
            try {
                array_push($files, ...($uploads->sent($request, $built, $field->name, $save->values) ?? []));
            } catch (ValidationError $refused) {
                $errors->merge($refused);
            }
        }
        $columns = [];
        foreach ($save->valuesToWrite($built, $stored) as $name => $value) {
            $field = $built->fieldNamed($name);
            assert($field !== null);
            if ($field->isUpload()) {
                // Upload fields are no columns: their media change through the tokens above.
                continue;
            }
            $child = array_find($this->spec()->fields, static fn (stdClass $spec): bool => $spec->name === $name)->child ?? null;
            if ($child instanceof stdClass && ($value === null || is_int($value))) {
                // D73 item 8: a key is never trusted because a child form returned it: it must be
                // one of the field's options.
                $known = $value === null || $this->control === 'trusts-child-key'
                    || DB::connection(CaseApp::CONNECTION)->table((string) $child->table)->where('id', $value)->exists();
                $known ? $columns[$name] = $value : $errors->error($name, "{$field->labelText()} is invalid.");

                continue;
            }
            foreach (self::columns($field, $value, $errors) as $column => $text) {
                $columns[$column] = $text;
            }
        }
        if ($this->control === 'writes-sent-keys') {
            foreach ($save->values as $name => $value) {
                if ($built->fieldNamed($name) === null && (is_scalar($value) || $value === null)) {
                    $columns[$name] = $value;
                }
            }
        }
        if (! $errors->isEmpty()) {
            throw ValidationException::withMessages($errors->errors());
        }
        $now = now('UTC')->format('Y-m-d\TH:i:s\Z');
        $resource = $this->case->input->resource;
        $lockColumn = (string) $resource->updatedAt;
        $columns[$lockColumn] = $now;
        // Still in scope and at the lock compared above when it is written; only then are the
        // tokens taken, once, in the same transaction: a conflict or a token another save took
        // first rolls the write back and consumes nothing. The case's media rows stay as seeded
        // (its effects pin them); an application moves each upload into its media storage here.
        $written = DB::connection(CaseApp::CONNECTION)->transaction(function () use ($actor, $resource, $id, $lockColumn, $lock, $columns, $uploads, $request, $files): bool {
            $row = fn () => $this->app->scopedTable((string) $resource->table, $this->control === 'unscoped' ? null : ($this->case->input->scope ?? null), $actor)
                ->where((string) $resource->key, $id)->where($lockColumn, $lock);

            // MySQL counts changed rows, not matched ones: 0 is a conflict only off the lock.
            $written = $row()->update($columns) === 1 || $row()->exists();
            if ($written && $this->control !== 'skips-consume') {
                $uploads->consume($request, $files);
            }

            return $written;
        });
        $current = DB::connection(CaseApp::CONNECTION)->table((string) $resource->table)->where((string) $resource->key, $id)->first();
        if (! $written) {
            return Forms::conflict($request, ConflictResponse::make()->updatedAt($current instanceof stdClass ? $this->lock($current) : $lock));
        }

        return Forms::saveAnswer($request, SaveResponse::updated()->model(
            FormModel::of($id)->label($current instanceof stdClass ? $this->label($current) : $this->label($row))->updatedAt($now),
        ));
    }

    /**
     * The columns `$value` of `$field` writes; a value of a shape no column takes adds an error.
     *
     * @return array<string, string|null>
     */
    private static function columns(Field $field, mixed $value, ValidationError $errors): array
    {
        $invalid = static function (string $key, Field $field) use ($errors): array {
            if (! array_key_exists($key, $errors->errors())) {
                $errors->error($key, "{$field->labelText()} is invalid.");
            }

            return [];
        };
        if ($field->type === FieldType::Group) {
            $sent = $value instanceof stdClass ? get_object_vars($value) : [];
            $columns = [];
            foreach ($field->children() as $child) {
                if (! $child->isWritten() || ! array_key_exists($child->name, $sent)) {
                    continue;
                }
                $text = $sent[$child->name];
                if ($text === null || is_string($text)) {
                    $columns["{$field->name}_{$child->name}"] = $text;
                } else {
                    $invalid("{$field->name}.{$child->name}", $child);
                }
            }

            return $columns;
        }
        if ($field->type === FieldType::Repeater) {
            return is_array($value) && array_is_list($value)
                ? [$field->name => json_encode(self::sorted($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
                : $invalid($field->name, $field);
        }
        if ($value === null) {
            return [$field->name => null];
        }
        if ($field->type === FieldType::Phone) {
            $number = $value instanceof stdClass ? ($value->number ?? null) : null;
            $phone = is_string($number) ? self::phoneValue($number) : null;

            return $phone === null ? $invalid($field->name, $field) : [$field->name => $phone->number];
        }

        return is_string($value) ? [$field->name => $value] : $invalid($field->name, $field);
    }

    /** `$value` with the members of every object sorted by name, as the case dataset stores JSON. */
    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $members = array_map(self::sorted(...), get_object_vars($value));
            ksort($members, SORT_STRING);

            return (object) $members;
        }

        return is_array($value) ? array_map(self::sorted(...), $value) : $value;
    }

    /**
     * The rules of `$field` over the values as saved: `required`, a select's options, an E.164
     * phone of 8 to 15 digits, and the children of a group or repeater.
     *
     * @param  array<string, mixed>  $values
     */
    public static function ruleErrors(Field $field, array $values): ValidationError
    {
        $label = $field->labelText();
        $value = $values[$field->name] ?? null;
        if ($field->isNested()) {
            return self::nestedErrors($field, $value);
        }
        $errors = new ValidationError;
        if ($value === null || is_string($value) && trim($value) === '') {
            return $field->flag('required') ? $errors->error($field->name, "{$label} is required.") : $errors;
        }
        $valid = match ($field->type) {
            FieldType::Select => array_any($field->optionList(), static fn (SelectOption $option): bool => $option->value === $value),
            FieldType::Phone => $value instanceof stdClass && is_string($value->number ?? null) && preg_match('/^\+\d{8,15}$/D', $value->number) === 1,
            default => true,
        };

        return $valid ? $errors : $errors->error($field->name, "{$label} is invalid.");
    }

    /**
     * The rules of a group or repeater as saved: each written child under its dotted path
     * (`address.city`, `lines.0.sku`); a repeater that is no list of objects or has more than
     * its rows under the field's own name.
     */
    private static function nestedErrors(Field $field, mixed $value): ValidationError
    {
        $errors = new ValidationError;
        $invalid = "{$field->labelText()} is invalid.";
        $rows = [];
        if ($field->type === FieldType::Group) {
            if ($value instanceof stdClass) {
                $rows[$field->name] = get_object_vars($value);
            } elseif ($value !== null) {
                return $errors->error($field->name, $invalid);
            }
        } else {
            if (! is_array($value) || ! array_is_list($value) || count($value) > $field->rowBounds()[1]) {
                return $errors->error($field->name, $invalid);
            }
            foreach ($value as $index => $row) {
                if (! $row instanceof stdClass) {
                    return $errors->error($field->name, $invalid);
                }
                $rows["{$field->name}.{$index}"] = get_object_vars($row);
            }
        }
        foreach ($rows as $key => $object) {
            foreach ($field->children() as $child) {
                if (! $child->isWritten()) {
                    continue;
                }
                $sent = $object[$child->name] ?? null;
                $label = $child->labelText();
                if (($sent === null || is_string($sent) && trim($sent) === '') && $child->flag('required')) {
                    $errors->error("{$key}.{$child->name}", "{$label} is required.");
                } elseif ($sent !== null && ! is_string($sent)) {
                    $errors->error("{$key}.{$child->name}", "{$label} is invalid.");
                }
            }
        }

        return $errors;
    }

    /**
     * A group or repeater as sent in a shape it cannot take: a group that is neither an object
     * nor null, a repeater that is no list.
     *
     * @param  array<string, mixed>  $sent
     */
    private static function shapeError(Field $field, array $sent): ?ValidationError
    {
        if (! array_key_exists($field->name, $sent) || ! $field->isNested()) {
            return null;
        }
        $value = $sent[$field->name];
        $fits = $field->type === FieldType::Group
            ? $value === null || $value instanceof stdClass
            : is_array($value) && array_is_list($value);

        return $fits ? null : ValidationError::of($field->name, "{$field->labelText()} is invalid.");
    }

    /**
     * `POST {endpoint}/validate` (D70, D102): a sent key through the scope (`404`) before the
     * save ability (`403`), with a key or without; a field the save would not write answers
     * `{errors: {}}`, whatever was sent.
     */
    private function validate(Request $request): Response
    {
        $actor = $this->actor($request);
        $this->refuseHandle($request);
        $maySave = $this->maySave($actor);
        if ($this->control === 'ability-first' && ! $maySave) {
            abort(403);
        }
        [$live, $reached] = Forms::validate($request, $this->scope($actor));
        if (! $maySave && ($this->control !== 'ability-on-record' || $reached !== null)) {
            abort(403);
        }
        $form = $this->form($actor);
        $field = $live->target($form);
        if ($field === null) {
            return Forms::validateAnswer($live->field, new ValidationError);
        }
        $stored = $reached instanceof Reached && $reached->record instanceof stdClass ? $this->stored($reached->record) : [];
        $errors = self::shapeError($field, $live->values) ?? self::ruleErrors($field, $live->valuesForRules($form, $stored));
        if ($this->control === 'with-message' && ! $errors->isEmpty()) {
            throw ValidationException::withMessages($errors->errors());
        }

        return Forms::validateAnswer($field->name, $errors);
    }

    /**
     * `POST {endpoint}/resolve` (D94, D103): the key and ability order of live validation; then
     * nothing for a change the actor cannot write; else every dependent of the change, each
     * cleared to `null`, a `visibleWhen` one with the visibility the saved values give it.
     */
    private function resolve(Request $request): Response
    {
        $actor = $this->actor($request);
        $this->refuseHandle($request);
        $maySave = $this->maySave($actor);
        if ($this->control === 'ability-first' && ! $maySave) {
            abort(403);
        }
        [$resolve, $reached] = Forms::resolve($request, $this->scope($actor));
        if (! $maySave) {
            abort(403);
        }
        $form = $this->form($actor);
        $stored = $reached instanceof Reached && $reached->record instanceof stdClass ? $this->stored($reached->record) : [];
        $changed = $resolve->changed;
        $anything = $this->control === 'resolves-anything';
        if (! $anything && $resolve->changedField($form) === null) {
            return response()->json($resolve->answer($form, []));
        }
        $values = $anything ? $resolve->values : $resolve->valuesForRules($form, $stored);
        $dependents = [];
        foreach ($this->spec()->fields as $dependent) {
            $inputs = array_map(strval(...), is_array($dependent->dependsOn ?? null) ? $dependent->dependsOn : []);
            $rule = self::visibleWhen($dependent);
            if ($rule !== null && ! in_array($rule[0], $inputs, true)) {
                $inputs[] = $rule[0];
            }
            if ($dependent->name === $changed || ! in_array($changed, $inputs, true)) {
                continue;
            }
            $moved = ResolveDependent::of((string) $dependent->name)->patch(null);
            if ($rule !== null) {
                $moved->displayIf($rule[0], $this->control === 'no-visibility' || in_array($values[$rule[0]] ?? null, $rule[1], true));
            }
            $dependents[] = $moved;
        }
        $field = $form->fieldNamed($changed);
        if ($anything && $field !== null) {
            $form = $form->withFieldReplaced($field->without('readonly')->without('masked')->without('mask'));
        }

        return response()->json($resolve->answer($form, $dependents));
    }

    /**
     * `GET {endpoint}/options/{name}` (D42, D94, D101, D149, D150): a sent key through the scope
     * (`404`), the save ability (`403`), the field the actor is sent (`404`), then options from
     * rows in the actor's scope, narrowed by the field's own dependency values only.
     */
    private function options(Request $request, string $name): Response
    {
        $actor = $this->actor($request);
        $this->refuseHandle($request);
        $maySave = $this->maySave($actor);
        if ($this->control === 'ability-first' && ! $maySave) {
            abort(403);
        }
        [$query, $reached] = Forms::options($request, $this->scope($actor));
        if (! $maySave) {
            abort(403);
        }
        $form = $this->form($actor);
        $field = $form->optionsField($name) ?? abort(404);
        $source = array_find($this->spec()->fields, static fn (stdClass $spec): bool => $spec->name === $field->name)->source ?? null;
        if (! $source instanceof stdClass) {
            abort(404);
        }
        $stored = $reached instanceof Reached && $reached->record instanceof stdClass ? $this->stored($reached->record) : null;
        $checked = $query->forField($this->control === 'options-dependency-unseen' ? $this->unseenForm($actor) : $form, $field, $stored);
        if ($this->control === 'options-dependency-sent') {
            // A broken server: the values as sent, passed off as the field's own.
            $checked = (function (): OptionsRequest {
                $copy = clone $this;
                $copy->checked = true;

                return $copy;
            })->call($query);
        }
        $label = (string) $source->label;
        $term = trim($checked->search ?? '');
        $unchecked = $this->control === 'options-engine-unchecked' && ($source->engine ?? false) === true && $term !== '';
        $options = ModelOptions::scoped(fn () => $this->rows($actor, ! $unchecked))
            ->value((string) $this->case->input->resource->key)->label($label)->order((string) $this->case->input->resource->key);
        if (($source->engine ?? false) === true) {
            // D152: the engine proposes keys for the label only, inside the actor's scope
            // attributes; the source keeps those whose current row is in the scope, labelled
            // from the row. No or a blank term is the SQL list.
            if ($term !== '') {
                $options->engineHits($this->app->engine()->query($actor, $term, ModelOptions::MAX_ENGINE_HITS, $this->control === 'options-engine-any-field' ? null : $label));
            }
        } elseif ($this->control !== 'options-search-ignored') {
            $options->search($this->control === 'options-search-any-column' ? [$label, 'internal_code'] : [$label]);
        }
        if ($this->control !== 'options-dependency-ignored') {
            foreach (get_object_vars($source->filter ?? new stdClass) as $dependency => $column) {
                $options->dependsOn((string) $dependency, static function (Builder $rows, OptionsDependency $dependency) use ($column): ?Builder {
                    $value = $dependency->value();

                    return $value === null ? null : $rows->where((string) $column, $value);
                });
            }
        }
        if (($source->excludeSelf ?? false) === true && $this->control !== 'options-keep-self' && $reached instanceof Reached) {
            $options->exclude([$reached->key->value]);
        }

        return Forms::optionsAnswer($options, $checked);
    }

    /** The case form for `$actor` with no `see` gate (the `options-dependency-unseen` control). */
    private function unseenForm(CaseActor $actor): Form
    {
        $forms = new self($this->app, $this->case, 'no-see');

        return $forms->form($actor);
    }

    /**
     * `POST {endpoint}/generate/{name}` (D81, D146): the key through the scope (`404`), the save
     * ability (`403`), only a field the save would write (`404`); the slug comes from the values
     * the save would use, and a unique one suffixes past values of rows in the actor's scope.
     */
    private function generate(Request $request, string $name): Response
    {
        $actor = $this->actor($request);
        $this->refuseHandle($request);
        [$generation, $reached] = Forms::generate($request, $this->scope($actor));
        if (! $this->maySave($actor)) {
            abort(403);
        }
        $form = $this->form($actor);
        $field = $generation->target($form, $name) ?? abort(404);
        $name = (string) $field->name;
        $stored = $reached instanceof Reached && $reached->record instanceof stdClass ? $this->stored($reached->record) : [];
        $values = $generation->valuesForGenerator($form, $stored);
        $generator = array_find($this->spec()->fields, static fn (stdClass $spec): bool => $spec->name === $name)->generator ?? null;
        if (! $generator instanceof stdClass) {
            abort(404);
        }
        $from = (string) $generator->from;
        try {
            $source = $generation->input($form, $values, $from);
        } catch (ValidationError $errors) {
            if ($this->control !== 'generator-blank-slug') {
                return Forms::generateInvalid($from, $errors);
            }
            $source = '';
        }
        $value = self::slug($source);
        if (($generator->unique ?? false) === true) {
            $taken = $this->rows($actor, $this->control !== 'generator-unique-unscoped')->whereNotNull($name);
            if ($reached instanceof Reached && $this->control !== 'generator-unique-self') {
                $taken->where((string) $this->case->input->resource->key, '!=', $reached->key->value);
            }
            $value = GenerateRequest::uniqueValue($value, $taken->pluck($name)->filter(static fn (mixed $taken): bool => is_string($taken))->all());
        }

        return Forms::generateAnswer($field, $value);
    }

    /**
     * `GET {endpoint}` of a form that creates a secret (D160, D213): the save ability (`403`),
     * then the blank create form, also for a keyed load. A load never carries a secret.
     */
    private function secretLoad(Request $request): Response
    {
        $actor = $this->actor($request);
        Forms::loadCreate($request);
        $this->maySave($actor) || abort(403);
        $form = $this->form($actor)->can('save', true);
        foreach ($this->spec()->fields as $field) {
            $form->value((string) $field->name, null);
        }
        $answer = Forms::answer($form);
        $keyed = str_contains('&'.Tables::raw($request), '&key=');
        if ($this->control === 'secret-on-load' || ($this->control === 'secret-on-keyed-load' && $keyed)) {
            $answer->headers->set('X-Last-Key', (string) $this->lastPlainKey());
        }

        return $answer;
    }

    /**
     * `POST {endpoint}` of a form that creates a secret (D74, D160, D197): a client that is not
     * plain JSON (`400`), the save ability (`403`), the required fields (`422`), then a row
     * holding only a hash of a fresh key, which goes to the actor once, in this answer.
     */
    private function secretCreate(Request $request): Response
    {
        $actor = $this->actor($request);
        $save = $this->control === 'inertia-saves-secret' && Client::of($request) === Client::Inertia ? Forms::save($request) : Forms::secretSave($request);
        $this->maySave($actor) || $this->control === 'secret-to-readonly' || abort(403);
        $resource = $this->case->input->resource;
        $row = [];
        foreach ($this->spec()->fields as $field) {
            $value = $save->values[$field->name] ?? null;
            $value = is_string($value) ? trim($value) : '';
            if ($value === '' && ($field->required ?? false) === true) {
                $last = $this->control === 'secret-in-422' ? ' (last key '.$this->lastPlainKey().')' : '';
                throw ValidationException::withMessages([(string) $field->name => ["{$field->label} is required{$last}."]]);
            }
            $row[(string) $field->name] = $value;
        }
        $label = (string) ($row[(string) $resource->label] ?? '');
        $key = match ($this->control) {
            'secret-reused' => 'workbench-reused-api-key-value',
            'secret-from-name' => str_replace(' ', '', $label).'-'.bin2hex(random_bytes(8)),
            'secret-from-body' => hash('sha256', "workbench-key:{$label}"),
            default => bin2hex(random_bytes(20)),
        };
        $row['secret_hash'] = in_array($this->control, ['secret-on-load', 'secret-on-keyed-load', 'secret-in-422', 'secret-on-detail'], true) ? $key : 'sha256:'.hash('sha256', $key);
        $row[(string) $resource->updatedAt] = '2026-12-04T12:00:00Z';
        $id = DB::connection(CaseApp::CONNECTION)->table((string) $resource->table)->insertGetId($row);
        $answer = SaveResponse::created()->model(FormModel::of((int) $id)->label($label))
            ->secret(CreatedSecret::of((string) $this->spec()->secret->label, $key));
        if ($this->control === 'secret-cacheable') {
            return new JsonResponse($answer->toArray());
        }
        if ($this->control === 'inertia-saves-secret' && $request->headers->get('X-Inertia') === 'true') {
            return redirect('/api-keys', 303);
        }

        return Forms::saveAnswer($request, $answer);
    }

    /** The key of the latest row, which the `secret-on-*` controls store in plain text. */
    private function lastPlainKey(): ?string
    {
        $resource = $this->case->input->resource;
        $stored = DB::connection(CaseApp::CONNECTION)->table((string) $resource->table)->orderByDesc((string) $resource->key)->value('secret_hash');

        return is_string($stored) && ! str_starts_with($stored, 'sha256:') ? $stored : null;
    }

    /**
     * `GET {detail.url}` (D200): the detail page of a row, its `fields` blocks built from the
     * stored row, never a secret; an unknown key is a bare `404`.
     */
    private function detail(Request $request, stdClass $spec, string $key): Response
    {
        $actor = $this->actor($request);
        $resource = $this->case->input->resource;
        $id = Key::fromUrl($key) ?? throw new HttpResponseException(new JsonResponse(['message' => 'Not Found'], 404));
        $row = DB::connection(CaseApp::CONNECTION)->table((string) $resource->table)->where((string) $resource->key, $id->value)->first();
        // A bare 404, also to a visit: the page tells nothing of a key it has no row for.
        $row instanceof stdClass || throw new HttpResponseException(new JsonResponse(['message' => 'Not Found'], 404));
        $detail = Detail::make((string) $spec->id, (string) $row->{(string) $spec->title}, str_replace('{key}', (string) $id->value, (string) $spec->endpoint), $id->value);
        $columns = [];
        foreach ($this->case->input->table->columns ?? [] as $column) {
            $columns[(string) $column->name] = $column;
        }
        foreach ($spec->blocks as $block) {
            $built = FieldsBlock::make((string) $block->id)->title((string) $block->title);
            foreach ($block->fields as $name) {
                $column = $columns[$name] ?? null;
                $cell = Cell::of($row->{$name});
                if (($column->format ?? null) !== null) {
                    $cell->format(TextFormat::from((string) $column->format));
                }
                $built->item(DetailItem::make((string) $name, (string) ($column->title ?? $name), $cell));
            }
            $detail->block($built);
        }
        if ($this->control === 'secret-on-detail') {
            $detail->description((string) $row->secret_hash);
        }

        return Pages::render(Page::detail($detail->authorize($actor->abilities)))->toResponse($request);
    }

    /**
     * D73 item 5, D131: the child form's ability (`403`) before the handle is read, then the
     * handle: sealed for this actor and login session, naming this child form, a `create`
     * handle on a call without key, an `edit` handle (D202: while the actor holds the child's
     * edit ability) on a call with one, and, re-checked on every call (D153), the parent form's
     * save ability, its field that offers this child and that the actor may still see and
     * write, and the parent record in the actor's scope.
     */
    private function childCheck(Request $request, stdClass $child, bool $call, bool $put = false): ParentCheck
    {
        $actor = $this->actor($request);
        $mayOpen = self::holds($actor, $child->ability ?? null);
        if (! $mayOpen && $this->control !== 'child-handle-first') {
            abort(403);
        }
        $reach = function (ParentContext $parent) use ($actor, $child, $call): bool {
            if ($call && $this->control === 'child-calls-skip-parent') {
                return true;
            }
            $spec = $this->spec();
            $offers = $this->maySave($actor) && array_any($spec->fields, static fn (stdClass $field): bool => $field->name === $parent->field
                && ($field->child->form ?? null) === $child->form
                && (! is_string($field->update ?? null) || self::holds($actor, $field->update))
                && (! is_string($field->see ?? null) || self::holds($actor, $field->see)));
            if ($parent->parentForm !== $spec->id || ! $offers) {
                return false;
            }
            if ($parent->ref === ChildRef::Edit && $this->control !== 'child-edit-without-ability'
                && is_string($child->editAbility ?? null) && ! self::holds($actor, $child->editAbility)) {
                return false;
            }
            if ($parent->parentKey === null) {
                return ($child->nested ?? false) === true;
            }
            if ($call && $this->control === 'child-calls-skip-scope') {
                return true;
            }

            return $this->scope($actor)->reach($parent->parentKey) !== null;
        };
        if ($call) {
            $check = ParentHandles::resolveCall($request, (string) $child->form, $reach);
        } else {
            // D201: the edit save `PUT {endpoint}/{key}` carries its key in the path.
            $hasKey = ($put && $this->control !== 'child-edit-save-as-create') || LoadRequest::sentKey(Tables::raw($request));
            $check = ParentHandles::resolve($request, (string) $child->form, $hasKey, $reach);
        }
        // Only the `child-handle-first` control gets here without the ability.
        if (! $mayOpen && $check->context !== null) {
            abort(403);
        }

        return $check;
    }

    /** The child table's rows in the actor's child scope (`child.scope`, D205); all rows without one. */
    private function childRows(stdClass $child, CaseActor $actor): Builder
    {
        $scope = $this->control === 'child-edit-unscoped' ? null : ($child->scope ?? null);

        return $this->app->scopedTable((string) $child->table, $scope, $actor);
    }

    /**
     * The child form: for a nested child the case form itself; else a team form with a
     * required name and the declared options, generated and upload fields (D166 item 1), each
     * value blank or the child record's.
     */
    private function childForm(stdClass $child, CaseActor $actor, ?string $stored = null): Form
    {
        if (($child->nested ?? false) === true) {
            $form = $this->form($actor)->can('save', true);
            foreach ($this->spec()->fields as $field) {
                $form->value((string) $field->name, null);
            }

            return $form;
        }
        $label = (string) $child->label;
        $form = Form::make((string) $child->form, (string) $child->endpoint)->title('Team')->modal()
            ->field(Field::text($label)->label('Name')->required())
            ->value($label, $stored)
            ->can('save', true);
        if (is_string($child->options ?? null)) {
            $form->field(Field::asyncSelect($child->options, $child->options)->label(ucfirst($child->options)));
        }
        if (is_string($child->generate ?? null)) {
            $form->field(Field::text($child->generate)->label(ucfirst($child->generate))->generator($child->generate))->value($child->generate, null);
        }
        if (is_string($child->upload ?? null)) {
            $form->field(Field::file($child->upload, ['image/png'])->label(ucfirst($child->upload)));
        }

        return $form;
    }

    /**
     * `GET {child.endpoint}`: the child form for a resolved handle, anything else the bare
     * `404`. An edit handle loads by `key` the child record the parent record points at, in the
     * child scope.
     */
    private function childLoad(Request $request, stdClass $child): Response
    {
        $check = $this->childCheck($request, $child, false);
        $opened = $check->context ?? throw ParentHandles::refuseLoad();
        $actor = $this->actor($request);
        $stored = null;
        if ($opened->ref === ChildRef::Edit) {
            $key = LoadRequest::parse(Tables::raw($request))->key?->value;
            if (! is_int($key) || $opened->parentKey === null) {
                throw ParentHandles::refuseLoad();
            }
            $resource = $this->case->input->resource;
            $pointed = DB::connection(CaseApp::CONNECTION)->table((string) $resource->table)
                ->where((string) $resource->key, $opened->parentKey->value)->value($opened->field);
            if ($pointed === null || (int) $pointed !== $key) {
                throw ParentHandles::refuseLoad();
            }
            $name = $this->childRows($child, $actor)->where('id', $key)->value((string) $child->label);
            $stored = is_string($name) ? [$key, $name] : throw ParentHandles::refuseLoad();
        }
        $form = $this->childForm($child, $actor, $stored[1] ?? null);
        if ($stored !== null) {
            $form->model(FormModel::of($stored[0])->label($stored[1]));
        }
        if ($this->control === 'no-depth-limit') {
            $opened = new ParentContext($opened->parentForm, $opened->field, $opened->ref, $opened->childForm, $opened->parentKey, 1);
        }

        return Forms::answer(ParentHandles::issue($request, $form, $opened));
    }

    /**
     * D166 item 1: the child's options, resolve, validate, generate and upload calls: the
     * child's ability (`403`), a live handle (the bare `404`), a sent key only with an edit
     * handle and in the child scope (D223, D224), then the child form's own answer. The child
     * declares no parent scoping (D73 item 6), so the handle changes nothing in the answers
     * (D204).
     */
    private function childCall(Request $request, stdClass $child, string $call, string $name): Response
    {
        $check = $this->childCheck($request, $child, true);
        if ($check->isAbsent()) {
            throw ParentHandles::refuseLoad();
        }
        $opened = $check->context ?? throw ParentHandles::refuseLoad();
        $actor = $this->actor($request);
        $ignored = $call === 'generate' ? $this->control === 'child-generate-key-ignored' : $this->control === 'child-call-key-ignored';
        $body = null;
        if (in_array($call, ['resolve', 'validate', 'generate'], true)) {
            $body = json_decode($request->getContent());
            if (! $body instanceof stdClass) {
                throw ParentHandles::refuseLoad();
            }
            if (! $ignored) {
                if (! $opened->allowsKey(property_exists($body, 'key'))) {
                    throw ParentHandles::refuseLoad();
                }
                if (property_exists($body, 'key') && (! is_int($body->key) || $body->key < 1 || ! $this->childRows($child, $actor)->where('id', $body->key)->exists())) {
                    throw ParentHandles::refuseLoad();
                }
            }
        }
        $declared = static fn (string $key): bool => ($child->{$key} ?? null) === $name;

        return match (true) {
            $call === 'options' && $declared('options') => new JsonResponse(['items' => $this->control === 'child-options-from-parent' && $opened->parentKey !== null
                ? [['value' => $opened->parentKey->value, 'label' => 'Parent item']] : [], 'hasMore' => false]),
            $call === 'resolve' => new JsonResponse(['fields' => [], 'values' => new stdClass]),
            $call === 'validate' => new JsonResponse(['errors' => new stdClass]),
            $call === 'generate' && $declared('generate') => Forms::generateAnswer(
                Field::text($name)->generator($name),
                self::slug(is_string($body->values->{$child->label} ?? null) ? $body->values->{$child->label} : ''),
            ),
            $call === 'upload' && $declared('upload') => $this->childUpload($request, $this->childForm($child, $actor), $name),
            default => throw ParentHandles::refuseLoad(),
        };
    }

    /** One `file` part for a `file` field of the child form, its type within the field's; `201` with a fresh token. */
    private function childUpload(Request $request, Form $form, string $name): Response
    {
        $field = $form->uploadField($name) ?? throw ParentHandles::refuseLoad();
        $file = $request->file('file');
        $accept = $field->get('accept');
        $mime = $file instanceof UploadedFile ? (string) $file->getClientMimeType() : '';
        $bytes = $file instanceof UploadedFile ? (string) file_get_contents($file->getPathname()) : '';
        if (! $file instanceof UploadedFile || ! Upload::isMime($mime) || ! in_array($mime, is_array($accept) ? $accept : [], true)
            || ($mime === 'image/png' && ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n"))) {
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
     * D166 item 3: another child form of the same parent works standalone (the child's
     * ability, `403`) and refuses any handle with the bare `404`: a handle names one child form.
     */
    private function siblingLoad(Request $request, stdClass $child, string $endpoint): Response
    {
        $actor = $this->actor($request);
        self::holds($actor, $child->ability ?? null) || abort(403);
        if ($request->headers->has(Protocol::PARENT_HEADER) && $this->control !== 'sibling-takes-handle') {
            throw ParentHandles::refuseLoad();
        }
        $id = substr($endpoint, (int) strrpos($endpoint, '/') + 1);
        $form = Form::make($id, $endpoint)->title('Region')->modal()
            ->field(Field::text('name')->label('Name')->required())->value('name', null)->can('save', true);

        return Forms::answer($form);
    }

    /**
     * `POST {child.endpoint}`: creates the child record for a resolved handle and answers it,
     * so the parent field can take it (D73 item 8); an unusable handle is the save's `422` and
     * writes nothing.
     */
    private function childSave(Request $request, stdClass $child): Response
    {
        $check = $this->childCheck($request, $child, false);
        if ($check->isAbsent()) {
            throw ParentHandles::refuseLoad();
        }
        if ($check->context === null) {
            throw ParentHandles::refuseSave((string) $child->form);
        }
        $label = (string) $child->label;
        $name = self::childName(Forms::save($request)->values[$label] ?? null, $label);
        $id = DB::connection(CaseApp::CONNECTION)->table((string) $child->table)->insertGetId([$label => $name]);

        return Forms::saveAnswer($request, ParentHandles::saved(SaveResponse::created()->model(FormModel::of((int) $id)->label($name))));
    }

    /**
     * `PUT {child.endpoint}/{key}`: the child's edit save (D201–D203). Only a live `edit`
     * handle resolves, re-checked with the child's edit ability; any other gets the save's
     * `422`. The key is the child scope's to decide (D205): outside it the bare `404`.
     */
    private function childSaveEdit(Request $request, stdClass $child, string $key): Response
    {
        $check = $this->childCheck($request, $child, false, true);
        if ($check->isAbsent()) {
            throw ParentHandles::refuseLoad();
        }
        if ($check->context === null) {
            throw ParentHandles::refuseSave((string) $child->form);
        }
        $actor = $this->actor($request);
        $id = Key::fromUrl($key)?->value;
        if (! is_int($id) || ! $this->childRows($child, $actor)->where('id', $id)->exists()) {
            throw ParentHandles::refuseLoad();
        }
        $label = (string) $child->label;
        $name = self::childName(Forms::save($request)->values[$label] ?? null, $label);
        // Written through the scope too, so a row that left it in between is not written.
        if ($this->childRows($child, $actor)->where('id', $id)->update([$label => $name]) === 0) {
            throw ParentHandles::refuseLoad();
        }

        return Forms::saveAnswer($request, ParentHandles::saved(SaveResponse::updated()->model(FormModel::of($id)->label($name))));
    }

    private static function childName(mixed $sent, string $label): string
    {
        $name = is_string($sent) ? trim($sent) : '';
        if ($name === '' || mb_strlen($name) > 255) {
            throw ValidationException::withMessages([$label => ['Name is required.']]);
        }

        return $name;
    }

    /** `$text` as a slug: lowercase ASCII letters and digits, every other run one `-`. */
    public static function slug(string $text): string
    {
        return implode('-', preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
