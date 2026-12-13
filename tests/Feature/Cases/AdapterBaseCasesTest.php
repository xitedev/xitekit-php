<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\CaseFailed;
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

function adapterCase(string $name): string
{
    return Spec::dir().'/fixtures/access/'.$name;
}

it('passes access/page-form-errors', function (): void {
    expect(ResourceCases::problems(new CaseApp, adapterCase('page-form-errors')))->toBe([]);
});

it('passes access/rate-limited-submit', function (): void {
    expect(ResourceCases::problems(new CaseApp, adapterCase('rate-limited-submit')))->toBe([]);
});

it('catches a form that echoes a password back', function (): void {
    expect(fn () => ResourceCases::assertPasses(new CaseApp('echoes-input'), adapterCase('page-form-errors')))
        ->toThrow(CaseFailed::class, 'leak');
});

it('catches a form without its submit limit', function (): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp('no-throttle'), adapterCase('rate-limited-submit'))))
        ->toContain('save-json-client: status 422, expected 429');
});

/** A copy of a spec case in a temporary directory, changed by `$edit`. */
function editedCase(string $name, Closure $edit): string
{
    $dir = sys_get_temp_dir().'/xk-case-'.bin2hex(random_bytes(6));
    mkdir($dir);
    foreach (glob(adapterCase($name).'/*') ?: [] as $file) {
        copy($file, $dir.'/'.basename($file));
    }
    $edit($dir);

    return $dir;
}

function editJson(string $path, Closure $edit): void
{
    $value = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    $edit($value);
    file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

it('breaks a case whose step, expected entry, effects or subject it does not check yet', function (): void {
    $stepKey = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request): void {
        $request->steps[0]->tamper = 'values';
    }));
    $effects = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected): void {
        $expected->effects = (object) ['bogus' => []];
    }));
    $subject = editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/case.json", function (stdClass $case): void {
        $case->subject = 'detail';
    }));
    foreach ([$stepKey, $effects, $subject] as $dir) {
        expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
    }
});

it('checks the database and audit effects an expected file lists', function (): void {
    $effects = fn (array $effects) => editedCase('page-form-errors', fn (string $dir) => editJson("{$dir}/expected.member.protocol.json", function (stdClass $expected) use ($effects): void {
        $expected->effects = json_decode((string) json_encode($effects));
    }));
    expect(ResourceCases::problems(new CaseApp, $effects(['db' => ['users' => [['id' => 3, 'name' => 'Member User']]], 'audit' => []])))->toBe([])
        ->and(ResourceCases::problems(new CaseApp, $effects(['db' => ['users' => [['id' => 3, 'name' => 'Nobody']]]])))
        ->toBe(['member: effects: users row 3: name "Member User", expected "Nobody"'])
        ->and(ResourceCases::problems(new CaseApp, $effects(['audit' => [['action' => 'reveal', 'actor' => 3, 'resource' => 'users', 'key' => 3, 'column' => 'email', 'at' => '2026-12-04T12:00:00Z']]])))->toHaveCount(1)->each->toContain('effects: the audit log holds []')
        ->and(ResourceCases::problems(new CaseApp, $effects(['mail' => []])))->toBe(['member: effects.mail: the resource runner records no mail']);
    expect(fn () => ResourceCases::problems(new CaseApp, $effects(['db' => ['users' => [['name' => 'x']]]])))->toThrow(MalformedCase::class);
});

it('sends exactly the step headers, with the forged and cookieless variants', function (): void {
    (new CaseApp)->start(ResourceCase::load(adapterCase('page-form-errors')));
    Route::match(['GET', 'POST', 'OPTIONS'], '/_case/echo', fn (Request $request) => response()->json(array_map(
        fn (array $values) => $values[0] ?? null,
        Arr::except($request->headers->all(), ['host', 'cookie', 'content-length']),
    )));
    $jar = new Jar;
    $jar->take(['a=1; path=/']);
    $send = fn (array $step) => json_decode(Requests::send((object) ['url' => '/_case/echo', ...$step], $jar, null, 'http://localhost')->body, true);
    expect($send(['method' => 'GET', 'headers' => (object) ['X-Inertia' => 'true']]))
        ->toBe(['x-inertia' => 'true', 'x-inertia-version' => '', 'sec-fetch-site' => 'same-origin']);
    expect($send(['method' => 'OPTIONS', 'headers' => (object) ['Origin' => 'null']]))->toBe(['origin' => 'null']);
    expect($send(['method' => 'POST', 'body' => (object) [], 'csrf' => 'wrong', 'headers' => (object) ['Accept' => 'application/json']]))
        ->toMatchArray(['sec-fetch-site' => 'cross-site', 'x-csrf-token' => Requests::WRONG_CSRF_TOKEN, 'content-type' => 'application/json']);
});

it('passes access/idle-session', function (): void {
    expect(ResourceCases::problems(new CaseApp, adapterCase('idle-session')))->toBe([]);
});

it('catches an app without an idle timeout', function (): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp('no-idle'), adapterCase('idle-session'))))
        ->toContain('page-ended: status 200, expected 302');
});

it('catches widget refreshes that keep the session alive', function (): void {
    $report = implode("\n", ResourceCases::problems(new CaseApp('widgets-extend'), adapterCase('idle-session')));
    expect($report)->toContain('page-ended: status 200, expected 302')
        ->and($report)->not->toContain('admin: stat: ');
});

it('catches widget figures outside the actor scope', function (): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp('unscoped'), adapterCase('idle-session'))))
        ->toContain('manager: stat: body');
});

it('compares the 404s of one dashboard path byte for byte', function (): void {
    $dir = editedCase('idle-session', function (string $dir): void {
        $url = '/_xk/dashboard/admin.dashboard/widgets/open-items';
        $steps = [
            (object) ['id' => 'unknown', 'method' => 'GET', 'url' => '/_xk/dashboard/admin.dashboard/widgets/nothing-here', 'headers' => (object) ['Accept' => 'application/json', 'X-Xitekit' => '1']],
            (object) ['id' => 'gone', 'method' => 'GET', 'url' => $url.'-gone', 'headers' => (object) ['Accept' => 'application/json', 'X-Xitekit' => '1']],
        ];
        editJson("{$dir}/request.json", function (stdClass $request) use ($steps): void {
            array_splice($request->steps, 3, 0, $steps);
        });
        foreach (['admin', 'manager'] as $actor) {
            editJson("{$dir}/expected.{$actor}.protocol.json", function (stdClass $expected): void {
                array_splice($expected->steps, 3, 0, [(object) ['id' => 'unknown', 'status' => 404], (object) ['id' => 'gone', 'status' => 404]]);
            });
        }
    });
    expect(ResourceCases::problems(new CaseApp, $dir))->toBe([])
        ->and(implode("\n", ResourceCases::problems(new CaseApp('distinct-404'), $dir)))
        ->toContain('gone: answers unlike unknown');
});

it('catches a request id repeated across compared answers', function (): void {
    // Two 404s in different path groups, the second repeating the id the first sends.
    $dir = editedCase('idle-session', function (string $dir): void {
        $headers = (object) ['Accept' => 'application/json', 'X-Xitekit' => '1'];
        $steps = [
            (object) ['id' => 'gone', 'method' => 'GET', 'url' => '/_xk/dashboard/admin.dashboard/widgets/open-items-gone', 'headers' => $headers],
            (object) ['id' => 'elsewhere', 'method' => 'GET', 'url' => '/_xk/dashboard/other/nothing', 'headers' => $headers],
        ];
        editJson("{$dir}/request.json", function (stdClass $request) use ($steps): void {
            array_splice($request->steps, 3, 0, $steps);
        });
        foreach (['admin', 'manager'] as $actor) {
            editJson("{$dir}/expected.{$actor}.protocol.json", function (stdClass $expected): void {
                array_splice($expected->steps, 3, 0, [(object) ['id' => 'gone', 'status' => 404], (object) ['id' => 'elsewhere', 'status' => 404]]);
            });
        }
    });
    $report = implode("\n", ResourceCases::problems(new CaseApp('fixed-request-id'), $dir));
    expect($report)->toContain('elsewhere: x-request-id repeats the value of gone');
});

it('passes access/security-headers', function (): void {
    expect(ResourceCases::problems(new CaseApp, adapterCase('security-headers')))->toBe([]);
});

it('catches a sign-out that keeps the Inertia history', function (): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp('keeps-history'), adapterCase('security-headers'))))
        ->toContain('login-page: /clearHistory is missing');
});

it('catches an app without the security headers middleware', function (): void {
    $report = implode("\n", ResourceCases::problems(new CaseApp('no-security-headers'), adapterCase('security-headers')));
    expect($report)->toContain('page: header X-Content-Type-Options');
});

it('catches an endpoint that grants a foreign origin', function (): void {
    expect(implode("\n", ResourceCases::problems(new CaseApp('grants-cors'), adapterCase('security-headers'))))
        ->toContain('json-foreign-origin: header Access-Control-Allow-Origin');
});

it('starts each request of an actor with no state of another', function (): void {
    $case = ResourceCase::load(adapterCase('idle-session'));
    $app = new CaseApp;
    $app->start($case);
    $who = (object) ['method' => 'GET', 'url' => '/_case/who', 'headers' => (object) ['Accept' => 'application/json']];
    Route::middleware('web')->get('/_case/who', fn (Request $request) => response()->json(['id' => $request->user()?->getAuthIdentifier()]));
    $admin = new Jar;
    foreach ($app->signIn($case, $case->actor('admin')) as $answer) {
        $admin->take($answer->header('Set-Cookie'));
    }
    $manager = new Jar;
    foreach ($app->signIn($case, $case->actor('manager')) as $answer) {
        $manager->take($answer->header('Set-Cookie'));
    }
    expect(json_decode(Requests::send($who, $admin, null, $app->origin())->body)->id)->toBe(1)
        ->and(json_decode(Requests::send($who, $manager, null, $app->origin())->body)->id)->toBe(2)
        ->and(json_decode(Requests::send($who, new Jar, null, $app->origin())->body)->id)->toBeNull()
        ->and(json_decode(Requests::send($who, $admin, null, $app->origin())->body)->id)->toBe(1)
        ->and($admin->header())->not->toBe($manager->header());
    // A fresh start drops every earlier login session.
    $app->start($case);
    Route::middleware('web')->get('/_case/who', fn (Request $request) => response()->json(['id' => $request->user()?->getAuthIdentifier()]));
    expect(json_decode(Requests::send($who, $admin, null, $app->origin())->body)->id)->toBeNull();
});

it('ends only the signing-out actor session', function (): void {
    $case = ResourceCase::load(adapterCase('security-headers'));
    $app = new CaseApp;
    $app->start($case);
    Route::middleware('web')->get('/_case/who', fn (Request $request) => response()->json(['id' => $request->user()?->getAuthIdentifier()]));
    $jars = [];
    foreach (['admin', 'manager'] as $name) {
        $jars[$name] = new Jar;
        foreach ($app->signIn($case, $case->actor($name)) as $answer) {
            $jars[$name]->take($answer->header('Set-Cookie'));
        }
    }
    $who = (object) ['method' => 'GET', 'url' => '/_case/who', 'headers' => (object) ['Accept' => 'application/json']];
    $out = Requests::send((object) ['method' => 'POST', 'url' => '/logout', 'headers' => (object) ['X-Inertia' => 'true']], $jars['manager'], null, $app->origin());
    expect($out->status)->toBe(303)
        ->and(json_decode(Requests::send($who, $jars['manager'], null, $app->origin())->body)->id)->toBeNull()
        ->and(json_decode(Requests::send($who, $jars['admin'], null, $app->origin())->body)->id)->toBe(1);
});

it('runs `as` steps only as another actor of their own, captured names after them (D151)', function (): void {
    $steps = fn (Closure $edit) => editedCase('action-per-row-policy', fn (string $dir) => editJson("{$dir}/request.json", function (stdClass $request) use ($edit): void {
        $edit($request->steps);
    }));
    $named = static fn (array $steps, string $id): stdClass => array_find($steps, static fn (stdClass $step): bool => $step->id === $id);
    $runningActor = $steps(function (array $steps) use ($named): void {
        $named($steps, 'peer-run')->as = 'manager';
    });
    $withRestart = $steps(function (array $steps) use ($named): void {
        $named($steps, 'peer-run')->restart = true;
    });
    $usedBefore = $steps(function (array $steps) use ($named): void {
        $named($steps, 'run-poll-unknown')->url = '/_xk/table/items/actions/runs/{{peerRun}}';
    });
    $notActor = $steps(function (array $steps) use ($named): void {
        $named($steps, 'peer-run')->as = 7;
    });
    $withAt = $steps(function (array $steps) use ($named): void {
        $named($steps, 'peer-run')->at = 0;
    });
    $secret = editedCase('action-per-row-policy', fn (string $dir) => editJson("{$dir}/expected.manager.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->capture = (object) ['run' => '/secret/label'];
    }));
    foreach ([$runningActor, $withRestart, $usedBefore, $notActor, $withAt, $secret] as $dir) {
        expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class);
    }
    $ownCapture = editedCase('action-per-row-policy', fn (string $dir) => editJson("{$dir}/expected.manager.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->capture = (object) ['peerRun' => '/runId'];
    }));
    expect(fn () => ResourceCases::problems(new CaseApp, $ownCapture))->toThrow(MalformedCase::class);
});

it('captures from a passing step only, and scans later answers for what it captured (D126)', function (): void {
    $failed = editedCase('action-per-row-policy', fn (string $dir) => editJson("{$dir}/expected.manager.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->status = 201;
    }));
    $nothing = editedCase('action-per-row-policy', fn (string $dir) => editJson("{$dir}/expected.manager.protocol.json", function (stdClass $expected): void {
        $expected->steps[4]->capture = (object) ['run' => '/nothing'];
    }));
    expect(ResourceCases::problems(new CaseApp, $failed))->toContain('manager: run: nothing captured from a failed step')
        ->and(ResourceCases::problems(new CaseApp, $nothing))->toContain('manager: run: nothing to capture as run at /nothing')
        ->and(implode("\n", ResourceCases::problems(new CaseApp('polls-name-run'), adapterCase('action-per-row-policy'))))->toContain('manager: run-poll: leak:');
});

it('breaks a case whose access change could not tell its cause (D153)', function (): void {
    $edits = [
        'names an actor the case runs' => function (stdClass $request): void {
            $request->steps[78]->becomes = 'manager';
        },
        'sends `as` steps as' => function (stdClass $request): void {
            $request->steps[78]->becomes = 'rival';
        },
        '`becomes` goes without `as`' => function (stdClass $request): void {
            $request->steps[78]->as = 'peer';
        },
        'no `restart` after a `becomes`' => function (stdClass $request): void {
            $request->steps[86]->restart = true;
        },
        'no actor `nobody`' => function (stdClass $request): void {
            $request->steps[78]->becomes = 'nobody';
        },
    ];
    foreach ($edits as $message => $edit) {
        $dir = editedCase('child-handle', fn (string $dir) => editJson("{$dir}/request.json", $edit));
        expect(fn () => ResourceCases::problems(new CaseApp, $dir))->toThrow(MalformedCase::class, $message);
    }
});
