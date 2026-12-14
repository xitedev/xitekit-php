<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

function mediaCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes the media case', function (?string $control): void {
    expect(ResourceCases::problems(new CaseApp($control), mediaCase('media-access')))->toBe([]);
})->with([
    'as served' => [null],
    'a range answered with the whole file' => ['range-ignored'],
    'a range past the end answered 416' => ['range-past-end-416'],
]);

it('catches a media fault', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), mediaCase('media-access'))))->toContain($problem);
})->with([
    'media outside the scope' => ['unscoped', 'manager: media-other-team: status 200, expected 404'],
    'an svg served inline' => ['media-inline', 'admin: media-svg: header Content-Disposition null'],
    'media without the ability' => ['media-no-see', 'readonly: media-png: status 200, expected 404'],
    'an unknown id answered by the error page' => ['media-json-refusal', 'media-unknown: a media 404 answers'],
    'a range served before the access check' => ['range-skips-access', 'manager: range-other-team: status 206, expected 404'],
    'a range with the wrong total' => ['range-wrong-total', 'admin: range-png: Content-Range "bytes 0-7/71"'],
    'a range with the wrong part' => ['range-wrong-part', 'admin: range-png: a 206 to a range is not the asked part'],
    'a whole file with Content-Range' => ['range-whole-with-content-range', 'admin: range-multi-png: header Content-Range'],
    'a refused range telling the size' => ['range-tells-size', 'manager: range-other-team: header Content-Range "bytes */70"'],
    'an If-Range honoured' => ['range-if-range-honoured', 'admin: range-if-range-png: status 206, expected 200'],
    'an ETag on a served file' => ['media-etag', 'admin: range-if-range-png: header ETag'],
    'a range past the end before the access check' => ['range-past-end-before-access', 'manager: range-past-other-team: status 416, expected 404'],
    'a 416 without the size' => ['range-past-end-no-size', 'admin: range-past-png: Content-Range null on a 416'],
    'a 416 with a body' => ['range-past-end-with-body', 'admin: range-past-png: a 416 to a range past the end or reversed has a body'],
    'a cacheable 416' => ['range-past-end-cacheable', 'admin: range-past-png: Cache-Control'],
    'a 416 with the wrong size' => ['range-past-end-wrong-size', 'admin: range-past-png: Content-Range "bytes */71" on a 416'],
    'a 416 granting CORS' => ['range-past-end-cors', 'admin: range-past-png: Access-Control-Allow-Origin on a 416'],
    'a range past the end answered as a part' => ['range-past-end-part', 'admin: range-past-png: status 206, expected one of [200,416]'],
    'a tail range not ended at the last byte' => ['range-tail-unclamped', 'admin: range-tail-png: Content-Range "bytes 60-1000/70"'],
    'a multi-range answered with its first part' => ['range-multi-first-part', 'admin: range-multi-png: status 206, expected 200'],
    'a suffix range answered with the first bytes' => ['range-suffix-as-head', 'admin: range-suffix-png: a 206 to a range is not the asked part'],
    'shaped ranges served before the access check' => ['range-skips-access', 'manager: range-suffix-other-team: status 206, expected 404'],
    'a reversed range answered 416 before the access check' => ['range-past-end-before-access', 'manager: range-reversed-other-team: status 416, expected 404'],
    'HEAD served before the access check' => ['head-skips-access', 'manager: head-other-team: status 200, expected 404'],
    'a request without a session served' => ['anonymous-served', 'admin: anonymous-png: status 200, expected 404'],
    'an out-of-scope 404 unlike an unknown one' => ['refusal-differs', 'out of reach must answer like unknown'],
]);

it('lists each row\'s own media at the checked endpoint (D165)', function (): void {
    expect(ResourceCases::problems(new CaseApp, mediaCase('media-cells')))->toBe([]);
});

it('catches a media column without both abilities (D165 item 2)', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), mediaCase('media-cells'))))->toContain($problem);
})->with([
    'without media.see' => ['blocks-unfiltered', 'viewer: page /items: leak: the body leaks `photo.png`'],
    'without the column see' => ['no-see', 'readonly: page /items: leak: the body leaks `photo.png`'],
]);

it('breaks a media case whose range expectations do not fit its step', function (Closure $edit): void {
    $dir = editedCase('media-access', fn (string $dir) => editJson("{$dir}/expected.admin.protocol.json", function (stdClass $expected) use ($edit): void {
        $edit($expected->steps);
    }));
    expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
})->with([
    'a range without statusIn' => [function (array $steps): void {
        $steps[0]->file->range = (object) ['start' => 0, 'end' => 7];
    }],
    'a range other than the header asks' => [function (array $steps): void {
        $steps[10]->file->range->end = 6;
    }],
    'a past-the-end range allowing 206' => [function (array $steps): void {
        $steps[13]->statusIn = [200, 206];
    }],
    'a served range allowing 416' => [function (array $steps): void {
        $steps[10]->statusIn = [200, 416];
    }],
    'a file key the runner does not know' => [function (array $steps): void {
        $steps[0]->file->size = 70;
    }],
]);

it('passes the signed media case (D134)', function (): void {
    expect(ResourceCases::problems(new CaseApp, mediaCase('signed-media')))->toBe([]);
});

it('catches a signed media fault', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), mediaCase('signed-media'))))->toContain($problem);
})->with([
    'the signature never checked' => ['signed-unchecked', 'manager: signed-values: status 200, expected 404'],
    'an altered form served' => ['signed-unchecked', '(altered form 1)'],
    'a lifetime past 15 minutes' => ['signed-long-life', 'manager: signed-expired: status 200, expected 404'],
    'no Referrer-Policy' => ['signed-referrer', 'manager: signed-png: header Referrer-Policy "same-origin", expected "no-referrer"'],
    'a refusal answered by the error page' => ['signed-json-refusal', 'a refused signed media URL answers "text/html; charset=utf-8"'],
    'a range served unverified' => ['signed-range-skips-checks', 'manager: range-truncate: status 206, expected 404'],
    'a range past the end answered before verifying' => ['signed-range-past-end-before-verify', 'manager: range-past-truncate: status 416, expected 404'],
    'a suffix range served before verifying' => ['signed-shaped-before-verify', 'manager: range-suffix-truncate: status 206, expected 404'],
    'signed URLs in a cacheable answer' => ['signed-cacheable', 'manager: open: header Cache-Control "no-store, private", expected "no-store"'],
    'the field on its own see alone' => ['media-see-alone', 'manager: open-stripped: body'],
    'a URL served after moving teams' => ['unscoped', 'manager: signed-moved: status 200, expected 404'],
    'a URL served after losing the media see' => ['media-no-see', 'manager: range-stripped: status 206, expected 404'],
]);

it('breaks a signed media case with an unusable tamper', function (mixed $mode, string $url): void {
    $dir = editedCase('signed-media', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request) use ($mode, $url): void {
        $request->steps[21]->tamper = $mode;
        $request->steps[21]->url = $url;
    }));
    expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
})->with([
    'an unknown mode' => ['shuffle', '{{png}}'],
    'a url that is no one placeholder' => ['values', '/media/{{png}}'],
]);

it('passes the signed media redirect case (D143)', function (): void {
    expect(ResourceCases::problems(new CaseApp, mediaCase('signed-media-redirect')))->toBe([]);
});

it('catches a signed media redirect fault', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), mediaCase('signed-media-redirect'))))->toContain($problem);
})->with([
    'a temporary URL outliving the signed one' => ['redirect-long-life', 'manager: signed-late: Location expires'],
    'another file' => ['redirect-other-file', 'manager: signed-png: Location path "/item_media/2/photo.png"'],
    'no signed disposition' => ['redirect-no-disposition', 'manager: signed-svg: Location response-content-disposition []'],
    'the storage handed the grant' => ['redirect-grant-to-storage', 'manager: signed-png: status 404, expected 302'],
    'a cacheable redirect' => ['redirect-cacheable', 'manager: signed-png: header Cache-Control "no-store, private", expected "no-store"'],
    'the grant forwarded in the Location' => ['redirect-forwards-grant', 'of the request\'s query'],
    'a refusal redirected' => ['redirect-refusals', 'manager: signed-moved: status 302, expected 404'],
    'a range streamed by the app' => ['signed-range-served-locally', 'manager: range-png: status 206, expected 302'],
    'the signature never checked' => ['signed-unchecked', 'manager: range-truncate: status 302, expected 404'],
]);

it('passes the signed media cells and blocks cases (D210, D211)', function (string $name): void {
    expect(ResourceCases::problems(new CaseApp, mediaCase($name)))->toBe([]);
})->with(['signed-media-cells', 'signed-media-blocks']);

it('catches a signed media cells or blocks fault', function (string $name, string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), mediaCase($name))))->toContain($problem);
})->with([
    'rows answer cacheable' => ['signed-media-cells', 'rows-stored', 'manager: list: header Cache-Control "private, max-age=600", expected "no-store"'],
    'unsigned cells' => ['signed-media-cells', 'cells-unsigned', 'manager: signed-png: status 404, expected 200'],
    'unsigned blocks' => ['signed-media-blocks', 'blocks-unsigned', 'manager: signed-png: status 404, expected 200'],
    'blocks without media.see' => ['signed-media-blocks', 'blocks-unfiltered', 'viewer: page: body'],
    'cells without media.see' => ['signed-media-cells', 'blocks-unfiltered', 'viewer: page /items: leak: the body leaks `photo.png`'],
    'cells without the column see' => ['signed-media-cells', 'no-see', 'readonly: page /items: leak: the body leaks `photo.png`'],
    'cells of another team' => ['signed-media-cells', 'unscoped', 'manager: page /items: leak: the body leaks `gamma.png`'],
    'detail page cacheable' => ['signed-media-blocks', 'signed-cacheable', 'manager: page: header Cache-Control "private, max-age=600", expected "no-store"'],
    'blocks without both abilities' => ['signed-media-blocks', 'blocks-unfiltered', 'readonly: page: body'],
    'a page of another team' => ['signed-media-blocks', 'unscoped', 'manager: page-outside: status 200, expected 404'],
]);
