<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Auth\TwoFactorResponse;

it('matches the RFC 6238 appendix B vectors', function (int $time, string $one, string $two, string $five): void {
    $sha1 = TotpSecret::fromBytes('12345678901234567890');
    $sha256 = TotpSecret::fromBytes('12345678901234567890123456789012');
    $sha512 = TotpSecret::fromBytes('1234567890123456789012345678901234567890123456789012345678901234');
    $step = Totp::stepAt($time);
    $eight = Totp::make()->eightDigits();
    expect($eight->code($sha1, $step))->toBe($one)
        ->and($eight->algorithm('sha256')->code($sha256, $step))->toBe($two)
        ->and($eight->algorithm('sha512')->code($sha512, $step))->toBe($five)
        ->and(Totp::make()->code($sha1, $step))->toBe(substr($one, 2));
})->with([
    [59, '94287082', '46119246', '90693936'],
    [1_111_111_109, '07081804', '68084774', '25091201'],
    [1_111_111_111, '14050471', '67062674', '99943326'],
    [1_234_567_890, '89005924', '91819424', '93441116'],
    [2_000_000_000, '69279037', '90698825', '38618901'],
    [20_000_000_000, '65353130', '77737706', '47863826'],
]);

it('accepts the steps t-1, t and t+1 only, digits only', function (): void {
    $secret = TotpSecret::fromBytes('12345678901234567890');
    $totp = Totp::make();
    $now = 1_111_111_111;
    $step = Totp::stepAt($now);
    foreach ([-1 => true, 0 => true, 1 => true, -2 => false, 2 => false] as $offset => $accepted) {
        $code = $totp->code($secret, $step + $offset);
        expect($totp->verify($secret, $code, $now))->toBe($accepted ? $step + $offset : null);
    }
    $code = $totp->code($secret, $step);
    expect($totp->verify($secret, substr($code, 0, 3).' '.substr($code, 3), $now))->toBe($step)
        ->and($totp->verify($secret, $code.'0', $now))->toBeNull()
        ->and($totp->verify($secret, 'abcdef', $now))->toBeNull()
        ->and($totp->verify($secret, '', $now))->toBeNull()
        ->and($totp->verify($secret, '１２３４５６', $now))->toBeNull();
});

it('round-trips base32 secrets of 160 bits and builds a setup the spec accepts', function (): void {
    $secret = TotpSecret::generate();
    $text = $secret->base32();
    expect(strlen($text))->toBe(32)
        ->and(TotpSecret::fromBase32($text)?->base32())->toBe($text)
        ->and(TotpSecret::fromBytes("Hello!\xde\xad\xbe\xef")->base32())->toBe('JBSWY3DPEHPK3PXP')
        ->and(TotpSecret::fromBase32('JBSWY3DPEHPK3PXP'))->toBeNull()
        ->and(TotpSecret::fromBase32(strtolower($text)))->toBeNull()
        ->and(print_r($secret, true))->not->toContain($text)
        ->and(fn () => serialize($secret))->toThrow(LogicException::class);
    $uri = Totp::make()->otpauthUri($secret, 'Example App', 'user@example.test');
    expect($uri)->toStartWith('otpauth://totp/Example%20App:user%40example.test?secret=')
        ->and(TwoFactorResponse::setupProblem($text, $uri))->toBeNull()
        ->and(TwoFactorResponse::setupProblem($text, Totp::make()->otpauthUri($secret, 'A/B?c#d', 'x y&secret=Z')))->toBeNull();
});
