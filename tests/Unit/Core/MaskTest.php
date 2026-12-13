<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\MaskKind;
use Xite\Xitekit\Tests\Support\Spec;

it('applies masks as the D113 vectors say', function (): void {
    $case = Spec::json('fixtures/mask/apply/case.json');
    expect(count($case->vectors))->toBeGreaterThan(30);
    foreach ($case->vectors as $vector) {
        $mask = Mask::fromWire($vector->input->mask);
        $masked = $mask->apply($vector->input->value);
        expect($masked)->toBe($vector->expected, json_encode($vector, JSON_UNESCAPED_UNICODE) ?: '');
        if ($masked !== null) {
            expect($mask->fits($masked))->toBeTrue();
        }
    }
});

it('keeps nothing when a mask breaks its rule', function (): void {
    expect((new Mask(MaskKind::Phone, 9))->apply('+380501234567'))->toBe(Mask::PHONE_MASK)
        ->and((new Mask(MaskKind::Partial, 5))->apply('ABCDEFGHIJKLMNOP'))->toBe(Mask::FULL_MASK)
        ->and((new Mask(MaskKind::Partial, 5))->fits(Mask::FULL_MASK))->toBeFalse()
        ->and(fn () => (new Mask(MaskKind::Full, 1))->jsonSerialize())->toThrow(InvalidArgumentException::class);
});

it('knows the texts it can produce', function (): void {
    expect(Mask::partial(4)->fits('•••• 90AB'))->toBeTrue()
        ->and(Mask::partial(4)->fits('•••• 90A'))->toBeFalse()
        ->and(Mask::partial(4)->fits('•••• 90-B'))->toBeFalse()
        ->and(Mask::phone(4)->fits('•••• •• 4567'))->toBeTrue()
        ->and(Mask::phone(4)->fits('•••• •• 45a7'))->toBeFalse()
        ->and(Mask::phone(0)->fits(Mask::PHONE_MASK))->toBeTrue()
        ->and(Mask::full()->fits('••••'))->toBeFalse()
        ->and(Mask::full()->jsonSerialize())->toBe(['kind' => 'full'])
        ->and(Mask::partial(2)->jsonSerialize())->toBe(['kind' => 'partial', 'keep' => 2]);
});
