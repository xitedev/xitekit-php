<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\Answer;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\Steps;

it('checks exact, absent, patterned and strict CSP headers', function (): void {
    $answer = new Answer(200, [['Cache-Control', 'no-store'], ['Vary', 'X-Inertia'], ['Vary', 'Cookie'], ['Referrer-Policy', 'no-ſtore']], '');
    $expected = (object) [
        'id' => 's',
        'headers' => (object) ['Vary' => 'X-Inertia, Cookie', 'Access-Control-Allow-Origin' => null],
        'headersLike' => (object) ['Cache-Control' => '^no-store$', 'Referrer-Policy' => '.*'],
    ];
    expect(Steps::headerProblems('s', $expected, $answer))->toBe(['s: header Referrer-Policy "no-ſtore", expected to match .*']);
    $expected = (object) ['id' => 's', 'headers' => (object) ['Vary' => null], 'headersLike' => (object) ['X-Missing' => '.*'], 'csp' => 'strict'];
    expect(Steps::headerProblems('s', $expected, $answer))->toHaveCount(3);
    expect(fn () => Steps::headerProblems('s', (object) ['csp' => 'loose'], $answer))->toThrow(MalformedCase::class);
});

it('keeps bodies of bare answers to nothing or a message', function (): void {
    expect(Steps::bareBodyProblem('s', 303, ''))->toBeNull()
        ->and(Steps::bareBodyProblem('s', 303, '<html>'))->toBe('s: a 303 answers <html>')
        ->and(Steps::bareBodyProblem('s', 404, '{"message":"Not Found"}'))->toBeNull()
        ->and(Steps::bareBodyProblem('s', 404, '{"message":"Not Found","trace":[]}'))->not->toBeNull()
        ->and(Steps::bareBodyProblem('s', 429, ''))->not->toBeNull()
        ->and(Steps::sameOriginPath('http://localhost', 'http://localhost/x?y'))->toBe('/x?y')
        ->and(Steps::sameOriginPath('http://localhost', 'http://localhost.evil.test/x'))->toBe('http://localhost.evil.test/x');
});
