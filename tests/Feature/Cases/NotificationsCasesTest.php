<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\ResourceCases;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

afterEach(function (): void {
    Pages::forgetResolver();
});

function notificationsCase(): string
{
    return Spec::dir().'/fixtures/access/notifications-scope';
}

it('passes the notifications case', function (): void {
    expect(ResourceCases::problems(new CaseApp, notificationsCase()))->toBe([]);
});

it('catches a notifications fault', function (string $control, string $problem): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp($control), notificationsCase())))->toContain($problem);
})->with([
    'a page naming another channel (D170)' => ['foreign-page-channel', 'admin: page: /props/xk/notifications/channel is "private-xk.notifications.19"'],
    'every actor\'s inbox' => ['every-inbox', 'admin: list: leak: the body leaks `Item assigned`'],
    'badges outside the scope' => ['unscoped', 'manager: list: body'],
    'badges the actor may not see' => ['every-badge', 'manager: list: leak: the body leaks `internal-review`'],
    'read-all of every actor' => ['read-all-everyone', 'admin: effects: notifications row "n3": read_at'],
    'a refused read that stamps' => ['refused-read-stamps', 'admin: effects: notifications row "n3": read_at'],
    'a read that stamps again' => ['restamps', 'admin: effects: notifications row "n2": read_at'],
    'a zero badge' => ['zero-badge', 'manager: list-page-3: body'],
    'a cacheable inbox' => ['cacheable', 'admin: list: header Cache-Control "max-age=60, private", expected "no-store"'],
    'a read telling owners apart' => ['tells-owners', 'admin: read-unknown: answers unlike its twin read-n5: status 404, its twin 403'],
    'a header telling owners apart' => ['header-tells-owners', 'admin: read-unknown: answers unlike its twin read-n5: header x-reason'],
    'any page value' => ['any-page', 'admin: list-page-zero: status 200, expected 400'],
    'pages off by one' => ['page-off-by-one', 'admin: list-page-2: body'],
    'any notifications channel' => ['any-channel', 'admin: channel-manager: status 200, expected 403'],
]);

it('pairs only reads of two ids and needs the inbox effects (D104, D156)', function (): void {
    $sameId = editedCase('notifications-scope', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        foreach ($request->steps as $step) {
            if ($step->id === 'read-unknown') {
                $step->url = '/_xk/notifications/n5/read';
            }
        }
    }));
    $noEffects = editedCase('notifications-scope', fn (string $dir) => editJson("{$dir}/expected.admin.protocol.json", function (stdClass $expected): void {
        unset($expected->effects);
    }));
    expect(fn () => ResourceCases::problems(new CaseApp, $sameId))->toThrow(MalformedCase::class, 'pairs reads of two ids')
        ->and(fn () => ResourceCases::problems(new CaseApp, $noEffects))->toThrow(MalformedCase::class, 'effects.db.notifications (D104)');
});

it('needs refused reads in a pair and groups refused reads with a query (D104, D156)', function (): void {
    $ownPair = editedCase('notifications-scope', function (string $dir): void {
        editJson("{$dir}/request.json", function (stdClass $request): void {
            foreach ($request->steps as $step) {
                if ($step->id === 'read-unknown') {
                    $step->sameAs = 'read-n1';
                }
            }
        });
    });
    expect(implode("\n", ResourceCases::problems(new CaseApp, $ownPair)))->toContain('admin: read-n1: a notifications pair step expects a 404');
    $queried = editedCase('notifications-scope', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        foreach ($request->steps as $step) {
            if ($step->id === 'read-n3') {
                $step->url .= '?x=1';
            }
        }
    }));
    expect(implode("\n", ResourceCases::problems(new CaseApp('header-tells-owners'), $queried)))->toContain('admin: read-unknown: answers unlike read-n3 (header x-reason)');
});
