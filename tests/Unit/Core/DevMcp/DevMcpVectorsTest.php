<?php

declare(strict_types=1);

use Xite\Xitekit\Core\DevMcp\DevSchema;
use Xite\Xitekit\Core\DevMcp\Docs;
use Xite\Xitekit\Tests\Support\Spec;

// D248: the spec's `devSchema`, `devDocsPage` and `devDocsSearch` vectors.

it('redacts every devSchema vector as the spec does', function (): void {
    $redact = new DevSchema(Spec::json('fixtures/dev-mcp/defs/redaction/valid/keys.json'));
    $vectors = Spec::json('fixtures/dev-schema/redact/case.json')->vectors;
    expect($vectors)->not->toBeEmpty();
    foreach ($vectors as $i => $vector) {
        $actual = json_encode($redact->redact($vector->input->payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $expected = json_encode($vector->expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        expect($actual)->toBe($expected, "vector {$i}: ".($vector->note ?? ''));
    }
});

it('splits every devDocsPage vector as the spec does', function (): void {
    $vectors = json_decode(Spec::read('fixtures/dev-docs/page/case.json'), true)['vectors'];
    expect($vectors)->not->toBeEmpty();
    foreach ($vectors as $i => $vector) {
        $input = $vector['input'];
        expect(Docs::page($input['page'], $input['markdown'], $input['fallbackTitle']))
            ->toEqual($vector['expected'], "vector {$i}: ".($vector['note'] ?? ''));
    }
});

it('ranks every devDocsSearch vector as the spec does', function (): void {
    $vectors = json_decode(Spec::read('fixtures/dev-docs/search/case.json'), true)['vectors'];
    expect($vectors)->not->toBeEmpty();
    foreach ($vectors as $i => $vector) {
        $input = $vector['input'];
        expect(Docs::search($input['indexes'], $input['query'], $input['area'] ?? null))
            ->toEqual($vector['expected'], "vector {$i}: ".($vector['note'] ?? ''));
    }
});

it('reads a page, a section with the sections under it, or the outline above the limit', function (): void {
    $page = Docs::page('backend/guide', "# Guide\n\nIntro.\n\n## One\n\nA.\n\n### Deep\n\nB.\n\n## Two\n\nC.\n", 'guide');
    expect(Docs::read($page)['markdown'])->toBe("# Guide\n\nIntro.\n\n## One\n\nA.\n\n### Deep\n\nB.\n\n## Two\n\nC.\n")
        ->and(Docs::read($page, 1)['markdown'])->toBe("## One\n\nA.\n\n### Deep\n\nB.\n")
        ->and(Docs::read($page, 9))->toBeNull();
    $long = Docs::page('backend/long', "# Long\n\n".str_repeat('é', Docs::READ_LIMIT)."\n\n## Next\n\nx\n", 'long');
    $answer = Docs::read($long);
    expect($answer)->not->toHaveKey('markdown')
        ->and($answer['outline'])->toBe([['section' => 0, 'heading' => 'Long', 'depth' => 1], ['section' => 1, 'heading' => 'Next', 'depth' => 2]]);
});

it('keeps a member the redaction cannot name as a property', function (): void {
    $redact = new DevSchema(Spec::json('fixtures/dev-mcp/defs/redaction/valid/keys.json'));
    $out = $redact->redact(json_decode('{"kind":"table","":"value","__proto__":{"x":1}}', false));
    expect(json_encode($out))->toBe('{"kind":"table","":"[redacted:string]","__proto__":"[redacted:object]"}');
});
