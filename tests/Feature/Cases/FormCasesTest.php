<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\Jar;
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
})->with(['form-readonly', 'hidden-not-saved', 'fill-ignores-masked', 'form-nested-scope', 'validate-scope', 'resolve-scope', 'options-scope', 'generate-scope']);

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
