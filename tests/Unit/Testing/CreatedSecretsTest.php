<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\Answer;
use Xite\Xitekit\Testing\Cases\CreatedSecrets;

function secretAnswer(string $secret, array $headers = []): Answer
{
    return new Answer(200, $headers, (string) json_encode(['status' => 'created', 'model' => ['key' => 3, 'label' => 'Key'], 'secret' => ['label' => 'API key', 'value' => $secret]]));
}

it('passes distinct created secrets (D160)', function (): void {
    expect(CreatedSecrets::problems('created-key-value-one', secretAnswer('created-key-value-one'), ['created-key-value-two'], ['Deploy key']))->toBe([]);
});

it('fails a repeated, derived, short or misplaced created secret (D160)', function (): void {
    expect(CreatedSecrets::problems('created-key-value-one', secretAnswer('created-key-value-one'), ['CREATED-KEY-VALUE-ONE'], []))->toBe(['equals an earlier created secret'])
        ->and(CreatedSecrets::problems('prefix-created-key-one', secretAnswer('x'), ['created-key-one'], []))->toBe(['and an earlier created secret hold one another'])
        ->and(CreatedSecrets::problems('DeployKey-created-one', secretAnswer('x'), [], ['Deploy Key']))->toBe(['holds a submitted value'])
        ->and(CreatedSecrets::problems('short', secretAnswer('short'), [], []))->toBe(['is shorter than 16 characters'])
        ->and(CreatedSecrets::problems('created-key-value-one', secretAnswer('created-key-value-one', [['X-Key', 'created-key-value-one']]), [], []))->toBe(['is in the header `X-Key` of its own answer'])
        ->and(CreatedSecrets::problems(12345678901234567, secretAnswer('x'), [], []))->toBe(['is not a string'])
        ->and(CreatedSecrets::problems('created-key-value-one', new Answer(200, [], '{}'), [], []))->toBe(['comes without /model/key'])
        // The created key is looked for inside only from four characters: `3` is in most secrets.
        ->and(CreatedSecrets::alike('ab3cdefghijklmnop', '3', [], []))->toBe([])
        ->and(CreatedSecrets::alike('ab1234cdefghijklm', '1234', [], []))->toBe(['holds the created key']);
});

it('takes the submitted values of a body and multipart fields (D160)', function (): void {
    $step = json_decode('{"body": {"values": {"name": " Deploy key ", "n": 7, "blank": " ", "list": ["a", null]}}, "multipart": {"fields": {"note": "Field text"}}}');
    expect(CreatedSecrets::submitted($step))->toBe(['Deploy key', '7', 'a', 'Field text']);
});
