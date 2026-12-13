<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\Cookies;
use Xite\Xitekit\Testing\Cases\Csp;
use Xite\Xitekit\Testing\Cases\SetCookie;
use Xite\Xitekit\Tests\Support\Spec;

/** @return array<string, array{object}> the vectors of `fixtures/<id>/case.json`, by note */
function vcVectors(string $id): array
{
    $case = Spec::json("fixtures/{$id}/case.json");
    expect(count($case->vectors))->toBeGreaterThan(10);
    $out = [];
    foreach ($case->vectors as $index => $vector) {
        $out[sprintf('%02d %s', $index, $vector->note)] = [$vector];
    }

    return $out;
}

function vcNow(object $input): int
{
    return new DateTimeImmutable($input->now)->getTimestamp();
}

it('follows the strict CSP vectors (D133)', function (object $vector): void {
    $problems = Csp::strictProblems($vector->input);
    expect($problems === [])->toBe($vector->expected === true, implode('; ', $problems));
})->with(fn (): array => vcVectors('csp/strict'));

it('follows the strict cookie vectors (D135)', function (object $vector): void {
    $problems = Cookies::strictProblems($vector->input->setCookie, vcNow($vector->input), $vector->input->deviceCookie ?? null);
    expect($problems === [])->toBe($vector->expected === true, implode('; ', $problems));
})->with(fn (): array => vcVectors('cookies/strict'));

it('follows the twin cookie name vectors (D174)', function (object $vector): void {
    expect(Cookies::twinNames($vector->input->setCookie, vcNow($vector->input)))->toBe($vector->expected);
})->with(fn (): array => vcVectors('cookies/twin-names'));

it('follows the remember-device vectors (D138)', function (object $vector): void {
    $input = $vector->input;
    $problems = Cookies::rememberDeviceProblems(
        $input->setCookie,
        vcNow($input),
        $input->device->cookie,
        $input->device->maxDays,
        $input->device->issued === true,
    );
    expect($problems === [])->toBe($vector->expected === true, implode('; ', $problems));
})->with(fn (): array => vcVectors('cookies/remember-device'));

it('reads a placeholder clear as a clear', function (): void {
    $now = vcNow((object) ['now' => '2026-12-06T12:00:00Z']);
    foreach ([
        '__Host-xk_device=deleted; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0',
        '__Host-xk_device=deleted; Path=/; Expires=Thu, 01 Jan 1970 00:00:00 GMT',
        '__Host-xk_device=; Path=/',
    ] as $line) {
        expect(SetCookie::parse($line)->clears($now))->toBeTrue($line);
    }
    expect(SetCookie::parse('__Host-xk_device=q7Zr2mVb8Kx4Lp9Wd3Ns6Ty1; Path=/; Max-Age=86400')->clears($now))->toBeFalse();
});

it('reads a loosely dated clear as cleared in twin names (D174)', function (): void {
    $now = vcNow((object) ['now' => '2026-12-04T12:00:00Z']);
    foreach (['Thu, 01-Jan-1970 00:00:00 GMT', 'Mon, 01 Jan 1970 00:00:00 GMT', '01-Jan-1970 00:00:00 GMT'] as $date) {
        $line = "laravel_session=x; Path=/; Expires={$date}";
        expect(SetCookie::parse($line)->expiries())->toBe([null], $date)
            ->and(Cookies::twinNames([$line], $now))->toBe(['laravel_session; cleared'], $date);
    }
});

it('reads strict dates with the weekday checked', function (): void {
    $cookie = SetCookie::parse('a=b; Expires=Fri, 04 Dec 2026 14:00:00 GMT; Expires=Sat, 04 Dec 2026 14:00:00 GMT; Expires=4 Dec 2026 14:00 GMT; Expires=Fri, 04 Dec 2026 14:00:00 UTC; Expires=Fri, 31 Feb 2026 14:00:00 GMT');
    expect($cookie->expiries())->toBe([1796392800, null, 1796392800, null, null]);
});

it('saturates huge Max-Age values and refuses non-integers', function (): void {
    expect(SetCookie::parse('a=b; Max-Age=99999999999999999999; Max-Age=-99999999999999999999; Max-Age=1e3; Max-Age=; Max-Age=-0; max-age=7')->maxAges())
        ->toBe([PHP_INT_MAX, PHP_INT_MIN, null, null, 0, 7]);
});
