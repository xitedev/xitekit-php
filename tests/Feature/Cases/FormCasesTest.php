<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\Jar;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Requests;
use Xite\Xitekit\Testing\Cases\ResourceCase;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function formCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes the form case', function (string $name): void {
    expect(ResourceCases::problems(new CaseApp, formCase($name)))->toBe([]);
})->with(['form-readonly', 'hidden-not-saved', 'fill-ignores-masked', 'form-nested-scope', 'validate-scope', 'resolve-scope', 'options-scope', 'generate-scope', 'owner-form-calls', 'created-secret', 'child-depth', 'child-handle', 'upload-token']);

it('catches a form fault', function (string $control, string $name, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), formCase($name))))->toContain($problem);
})->with([
    'a save of a readonly field' => ['no-update', 'form-readonly', 'manager: effects: items row 1: status'],
    'a field without its see gate' => ['no-see', 'form-readonly', 'manager: open: leak'],
    'a save without CSRF' => ['no-csrf', 'form-readonly', 'save-no-csrf: status 200, expected 419'],
    'a masked field overwritten' => ['unmasked', 'fill-ignores-masked', 'manager: effects: items row 1: phone'],
    'a hidden field saved' => ['saves-hidden', 'hidden-not-saved', 'manager: effects: items row 1: discount_note'],
    'keys that are no field written' => ['writes-sent-keys', 'fill-ignores-masked', 'manager: effects: items row 1: team_id'],
    'a save that ignores the lock' => ['ignores-lock', 'fill-ignores-masked', 'manager: stale: status 200, expected 409'],
    'readonly repeater children written' => ['no-update', 'form-nested-scope', 'editor: effects: orders row 1: lines'],
    'a readonly group child written' => ['no-update', 'form-nested-scope', 'manager: effects: orders row 1: address_note'],
    'a nested form outside the scope' => ['unscoped', 'form-nested-scope', 'admin: open-other-team: status 200, expected 404'],
    'hidden children sent' => ['no-see', 'form-nested-scope', 'manager: open: leak: the body leaks `GATE-7731`'],
    'a validation outside the scope' => ['unscoped', 'validate-scope', 'manager: other-team: status 200, expected 404'],
    'a validation of a masked field' => ['unmasked', 'validate-scope', 'manager: phone: status 422, expected 200'],
    'a validation checking the ability first' => ['ability-first', 'validate-scope', 'readonly: other-team: status 403, expected 404'],
    'a validation of a readonly field' => ['no-update', 'validate-scope', 'manager: status-invalid: status 422, expected 200'],
    'a validation without a key and the ability' => ['ability-on-record', 'validate-scope', 'readonly: no-key: status 200, expected 403'],
    'a validation 422 with a message' => ['with-message', 'validate-scope', 'admin: status-invalid: body'],
    'a resolve outside the scope' => ['unscoped', 'resolve-scope', 'manager: other-team: status 200, expected 404'],
    'a resolve of a change the actor cannot write' => ['resolves-anything', 'resolve-scope', 'manager: status-published: body'],
    'a resolve ignoring the visibility' => ['no-visibility', 'resolve-scope', 'admin: status-draft: body'],
    'a resolve checking the ability first' => ['ability-first', 'resolve-scope', 'readonly: other-team: status 403, expected 404'],
    'options outside the scope' => ['unscoped', 'options-scope', 'manager: related: leak: the body leaks `Gamma Tool`'],
    'options ignoring the search' => ['options-search-ignored', 'options-scope', 'manager: search-hit: body'],
    'options searching a hidden column' => ['options-search-any-column', 'options-scope', 'manager: search-hidden: body'],
    'options ignoring their dependencies' => ['options-dependency-ignored', 'options-scope', 'admin: dep-hit: body'],
    'options trusting sent dependency values' => ['options-dependency-sent', 'options-scope', 'manager: dep-readonly: body'],
    'options using an unseen dependency' => ['options-dependency-unseen', 'options-scope', 'manager: dep-hidden: body'],
    'options offering the record itself' => ['options-keep-self', 'options-scope', 'manager: key-self: body'],
    'options checking the ability before the key' => ['ability-first', 'options-scope', 'viewer: key-unknown: status 403, expected 404'],
    'options of a hidden field' => ['no-see', 'options-scope', 'manager: internal: status 200, expected 404'],
    'a generator from a name the actor cannot write' => ['no-update', 'generate-scope', 'manager: gen-code: body'],
    'a generator of a hidden field' => ['no-see', 'generate-scope', 'manager: gen-note: status 200, expected 404'],
    'a generator outside the scope' => ['unscoped', 'generate-scope', 'manager: gen-blank-out-of-scope: status 200, expected 404'],
    'a generator slugging a missing input' => ['generator-blank-slug', 'generate-scope', 'admin: gen-code-blank: status 200, expected 422'],
    'a unique suffix counting past the scope' => ['generator-unique-unscoped', 'generate-scope', 'manager: gen-code: body'],
    'a unique suffix counting the record itself' => ['generator-unique-self', 'generate-scope', 'admin: gen-code-self: body'],
    'an owner checked on the load only' => ['owner-load-only', 'owner-form-calls', 'manager: options-other: status 200, expected 404'],
    'an owner named by a non-canonical id' => ['owner-any-form', 'owner-form-calls', 'manager: save-leading-zero: status 200, expected 404'],
    'an owner out of reach told apart' => ['tells-owners', 'owner-form-calls', 'manager: save-unknown: answers unlike load-other (the body)'],
    'an owner taken from the values' => ['owner-from-values', 'owner-form-calls', 'manager: effects: invitations row 2: team_id 20, expected 10'],
    'an owner form checking the ability first' => ['ability-first', 'owner-form-calls', 'readonly: load-other: status 403, expected 404'],
    'an owner form any actor may create with' => ['no-see', 'owner-form-calls', 'readonly: effects: invitations has an unseeded row 1'],
    'a cacheable created secret' => ['secret-cacheable', 'created-secret', 'admin: save: header Cache-Control "no-store, private", expected "no-store"'],
    'a created secret sent back on a load' => ['secret-on-load', 'created-secret', 'admin: open-again: leak: the header `x-last-key` leaks'],
    'a secret to an actor who may not create' => ['secret-to-readonly', 'created-secret', 'readonly: save: status 200, expected 403'],
    'a created secret sent back on a keyed load' => ['secret-on-keyed-load', 'created-secret', 'admin: open-keyed: leak: the header `x-last-key` leaks'],
    'a created secret in a 422 message' => ['secret-in-422', 'created-secret', 'admin: save-blank: leak: the body leaks'],
    'a reused created secret' => ['secret-reused', 'created-secret', 'admin: save: created secret equals an earlier created secret'],
    'a created secret made from the name' => ['secret-from-name', 'created-secret', 'admin: save: created secret holds a submitted value'],
    'a created secret derived from the body' => ['secret-from-body', 'created-secret', 'admin: save-replayed: created secret equals an earlier created secret'],
    'an Inertia submit creating a secret' => ['inertia-saves-secret', 'created-secret', 'admin: save-inertia: status 303, expected 400'],
    'child refs for an actor who cannot write the field' => ['child-ref-for-all', 'child-handle', 'creator: open: body {"$v":1,"kind":"form","id":"items.edit"'],
    'a handle read before the child ability' => ['child-handle-first', 'child-handle', 'editor: child-load-forged: status 404, expected 403'],
    'child calls that skip the parent re-check' => ['child-calls-skip-parent', 'child-handle', 'admin: child-options-demoted: status 200, expected 404'],
    'child calls that skip the parent record' => ['child-calls-skip-scope', 'child-handle', 'admin: child-options-moved: status 200, expected 404'],
    'a sibling form taking the handle' => ['sibling-takes-handle', 'child-handle', 'sibling-handle: status 200, expected 404'],
    'one handle for both refs' => ['child-shared-handle', 'child-handle', 'admin: child-edit-load: status 404, expected 200'],
    'a child edit save taking a create handle' => ['child-edit-save-as-create', 'child-handle', 'admin: child-save-create-put: status 200, expected 422'],
    'a child edit ref without its ability' => ['child-edit-ref-without-ability', 'child-handle', 'admin: peer-open: body {"$v":1,"kind":"form","id":"items.edit"'],
    'a child edit without its ability' => ['child-edit-without-ability', 'child-handle', 'admin: child-edit-load-revoked: status 200, expected 404'],
    'child options built from the parent' => ['child-options-from-parent', 'child-handle', 'admin: child-options: body'],
    'a child edit outside its scope' => ['child-edit-unscoped', 'child-handle', 'admin: child-edit-load-pointed: status 200, expected 404'],
    'a child call that ignores its key' => ['child-call-key-ignored', 'child-handle', 'manager: child-resolve-edit-outside: status 200, expected 404'],
    'a child generate that ignores its key' => ['child-generate-key-ignored', 'child-handle', 'manager: child-generate-edit-outside: status 200, expected 404'],
    'child refs past depth 3' => ['no-depth-limit', 'child-depth', 'admin: depth-3: body'],
    'a created secret on the detail page' => ['secret-on-detail', 'created-secret', 'admin: detail: leak: the body leaks'],
    'an owner form outside the scope' => ['unscoped', 'owner-form-calls', 'manager: load-other: status 200, expected 404'],
    'an upload refused for its ability before its field' => ['upload-ability-first', 'upload-token', 'readonly: upload-unknown-field: status 403, expected 404'],
    'a save that never consumes its tokens' => ['skips-consume', 'upload-token', 'admin: save-reused: status 200, expected 422'],
    'uploads without the pending cap' => ['uploads-uncapped', 'upload-token', 'admin: upload-g4: status 201, expected 422'],
    'kept ids of any media' => ['kept-any-media', 'upload-token', 'admin: save-gallery-foreign-id: status 200, expected 422'],
    'uploads without the size cap' => ['uploads-unsized', 'upload-token', 'admin: upload-too-large: status 201, expected 422'],
    'kept ids of another field' => ['kept-any-field', 'upload-token', 'admin: save-gallery-foreign-field: status 200, expected 422'],
    'an upload to a hidden field' => ['no-see', 'upload-token', 'admin: upload-hidden: status 201, expected 404'],
]);

it('requires a required field the save writes even when the body leaves it out', function (): void {
    $case = ResourceCase::load(formCase('hidden-not-saved'));
    $app = new CaseApp;
    $app->start($case);
    $jar = new Jar;
    foreach ($app->signIn($case, $case->actor('manager')) as $answer) {
        $jar->take($answer->header('Set-Cookie'));
    }
    $answer = Requests::send((object) ['method' => 'PUT', 'url' => '/_xk/form/items.edit/1',
        'body' => (object) ['values' => (object) ['status' => 'published'], 'updatedAt' => '2026-12-01T09:00:00Z']], $jar, null, $app->origin());
    expect($answer->status)->toBe(422)
        ->and(json_decode($answer->body, true)['errors'])->toBe(['discount_note' => ['Discount note is required.']]);
});

it('requires a required field of an owner form save left out of the body', function (): void {
    $case = ResourceCase::load(formCase('owner-form-calls'));
    $app = new CaseApp;
    $app->start($case);
    $jar = new Jar;
    foreach ($app->signIn($case, $case->actor('manager')) as $answer) {
        $jar->take($answer->header('Set-Cookie'));
    }
    $answer = Requests::send((object) ['method' => 'POST', 'url' => '/_xk/form/admin.invitations.form/10', 'body' => (object) ['values' => new stdClass]], $jar, null, $app->origin());
    expect($answer->status)->toBe(422)
        ->and(json_decode($answer->body, true)['errors'])->toBe(['email' => ['Email is required.']])
        ->and($app->tableRows('invitations', ['id']))->toBe([]);
});

it('takes back a key in a child field only when it is one of the options (D73 item 8)', function (?string $control, int $team, int $status): void {
    $case = ResourceCase::load(formCase('child-handle'));
    $app = new CaseApp($control);
    $app->start($case);
    $jar = new Jar;
    foreach ($app->signIn($case, $case->actor('manager')) as $answer) {
        $jar->take($answer->header('Set-Cookie'));
    }
    $answer = Requests::send((object) ['method' => 'PUT', 'url' => '/_xk/form/items.edit/1', 'headers' => (object) ['Accept' => 'application/json', 'X-Xitekit' => '1'],
        'body' => (object) ['values' => (object) ['name' => 'Alpha Widget', 'team_id' => $team], 'updatedAt' => '2026-12-01T09:00:00Z']], $jar, null, $app->origin());
    if ($status === 500 && DB::connection(CaseApp::CONNECTION)->getDriverName() === 'mysql') {
        // MySQL ignores an inline `REFERENCES`: the trusted key is written.
        expect($answer->status)->toBe(200)->and($app->tableRows('items', ['id', 'team_id'])[0]->team_id)->toBe(999);

        return;
    }
    expect($answer->status)->toBe($status);
    if ($status === 422) {
        expect(json_decode($answer->body, true)['errors'])->toBe(['team_id' => ['Team is invalid.']])
            ->and($app->tableRows('items', ['id', 'team_id'])[0]->team_id)->toBe(10);
    }
})->with([
    'an option' => [null, 20, 200],
    'no option' => [null, 999, 422],
    // Without the check only the database's foreign key stops it (none on MySQL).
    'any key trusted' => ['trusts-child-key', 999, 500],
]);

it('sends multipart on POST steps only', function (): void {
    expect(fn () => Requests::send((object) ['method' => 'PUT', 'url' => '/x', 'multipart' => (object) ['parts' => [(object) ['name' => 'file', 'filename' => 'a.png', 'kind' => 'png']]]], new Jar, null, 'http://localhost'))
        ->toThrow(MalformedCase::class);
});
