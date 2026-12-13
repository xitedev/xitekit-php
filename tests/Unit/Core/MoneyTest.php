<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Money\Currency;
use Xite\Xitekit\Core\Money\InvalidMoney;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Money\MoneyError;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Tests\Support\Spec;

/** @return list<stdClass> */
function moneyVectors(string $op): array
{
    $case = Spec::json("fixtures/money/{$op}/case.json");
    expect($case->vectors)->not->toBeEmpty();
    if (isset($case->data->iso4217)) {
        expect($case->data->iso4217)->toBe(Currency::ISO_4217_EDITION);
    }

    return $case->vectors;
}

/** The money of a vector input, at the scale its amount is written with. */
function vectorMoney(stdClass $wire): Money
{
    $fraction = strlen(explode('.', $wire->amount.'.')[1]);

    return Money::canonicalize($wire->amount, $wire->currency, max($fraction, Currency::of($wire->currency)->minorUnit()));
}

it('canonicalizes amounts as the vectors say', function (): void {
    foreach (moneyVectors('canonicalize') as $vector) {
        $label = json_encode($vector) ?: '';
        try {
            $money = Money::canonicalize($vector->input->amount, $vector->input->currency, $vector->input->precision ?? null);
            expect(isset($vector->error))->toBeFalse($label)
                ->and($money->jsonSerialize())->toBe((array) $vector->expected, $label);
        } catch (InvalidMoney $e) {
            expect($e->error->value)->toBe($vector->error ?? 'no error', $label);
        }
    }
});

it('converts and divides as the vectors say', function (): void {
    foreach (moneyVectors('convert') as $vector) {
        $money = Money::fromWire($vector->input->money)->convert($vector->input->rate, $vector->input->to);
        expect($money->jsonSerialize())->toBe((array) $vector->expected, json_encode($vector) ?: '');
    }
    foreach (moneyVectors('divide') as $vector) {
        $money = Money::fromWire($vector->input->money)->dividedBy($vector->input->by);
        expect($money->jsonSerialize())->toBe((array) $vector->expected, json_encode($vector) ?: '');
    }
});

it('formats as the vectors say', function (): void {
    $case = Spec::json('fixtures/money/format/case.json');
    $digits = static fn (string $text): string => (string) preg_replace('/\D/', '', $text);
    $dataDiffers = [];
    foreach (moneyVectors('format') as $vector) {
        $formatted = vectorMoney($vector->input->money)->format($vector->input->locale, $vector->input->scale ?? null);
        if ($formatted === $vector->expected->formatted) {
            continue;
        }
        // Separators and affixes come from CLDR; the digits and the sign never do.
        expect(INTL_ICU_VERSION)->not->toBe($case->data->icu, "{$vector->expected->formatted} != {$formatted}")
            ->and($digits($formatted))->toBe($digits($vector->expected->formatted))
            ->and(str_contains($formatted, '-'))->toBe(str_contains($vector->expected->formatted, '-'));
        $dataDiffers[] = "{$vector->expected->formatted} != {$formatted}";
    }
    if ($dataDiffers !== []) {
        fwrite(STDERR, sprintf("money/format: ICU %s, vectors recorded on %s; data-dependent: %s\n", INTL_ICU_VERSION, $case->data->icu, implode('; ', $dataDiffers)));
    }
});

it('formats exact digits into the locale layout', function (string $amount, string $code, string $locale, ?int $scale, string $expected): void {
    expect(Money::canonicalize($amount, $code, 4)->format($locale, $scale))->toBe($expected);
})->with([
    'carry' => ['999.995', 'USD', 'en', null, '$1,000.00'],
    'negative' => ['-1234.5', 'USD', 'en', null, '-$1,234.50'],
    'negative to zero' => ['-0.001', 'USD', 'en', null, '-$0.00'],
    'scale' => ['0.5', 'USD', 'en', 0, '$1'],
    'eastern arabic digits' => ['1234.5', 'EUR', 'ar-EG', null, "\u{200F}١٬٢٣٤٫٥٠\u{00A0}€"],
]);

it('formats amounts longer than a float holds', function (): void {
    expect(Money::of('123456789012345678901234567890123.45', 'USD')->format('en'))
        ->toBe('$123,456,789,012,345,678,901,234,567,890,123.45');
});

it('refuses a bad display scale or locale', function (): void {
    expect(fn () => Money::of('1', 'USD')->format('en', -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::of('1', 'USD')->format(str_repeat('x', 200)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::of(str_repeat('9', 39), 'USD'))->toThrow(InvalidMoney::class);
});

it('takes the minor unit and never rounds silently', function (string $amount, string $code, string|MoneyError $expected): void {
    try {
        expect(Money::of($amount, $code)->amountString())->toBe($expected);
    } catch (InvalidMoney $e) {
        expect($e->error)->toBe($expected);
    }
})->with([
    ['12.5', 'USD', '12.50'],
    ['12.5', 'HUF', '12.50'],
    ['1.5', 'IQD', '1.500'],
    ['1200.0', 'JPY', '1200'],
    ['1', 'CLF', '1.0000'],
    ['-0.00', 'USD', '0.00'],
    ['12.505', 'USD', MoneyError::ScaleExceedsPrecision],
    ['0.5', 'JPY', MoneyError::ScaleExceedsPrecision],
    ['1e3', 'USD', MoneyError::InvalidAmount],
]);

it('rounds half to even and checks precision', function (): void {
    expect(Money::round('0.125', 'UAH')->amountString())->toBe('0.12')
        ->and(Money::round('0.135', 'UAH')->amountString())->toBe('0.14')
        ->and(Money::withPrecision(12, 'JPY', 0)->amountString())->toBe('12')
        ->and(Money::parse('1.12345678', 'USD')->amountString())->toBe('1.12345678');
    foreach ([[0, false], [1, false], [2, true], [8, true], [9, false]] as [$precision, $ok]) {
        try {
            Money::withPrecision(12, Currency::of('USD'), $precision);
            expect($ok)->toBeTrue();
        } catch (InvalidMoney $e) {
            expect($ok)->toBeFalse()->and($e->error)->toBe(MoneyError::InvalidPrecision);
        }
    }
    expect(fn () => Money::parse('1.123456789', 'USD'))->toThrow(InvalidMoney::class)
        ->and(fn () => Money::of('1', 'USD')->dividedBy(0))->toThrow(InvalidArgumentException::class);
});

it('refuses codes without a minor unit', function (string $code): void {
    expect(fn () => Currency::of($code))->toThrow(InvalidMoney::class);
})->with(['XXX', 'XAU', 'XDR', 'XTS', 'XAG', 'ABC', 'usd', 'US', 'USDT', '']);

it('keeps the ISO 4217 table sorted and complete', function (): void {
    $codes = array_keys(Currency::MINOR_UNITS);
    $sorted = $codes;
    sort($sorted, SORT_STRING);
    expect($codes)->toBe($sorted)->and($codes)->toHaveCount(165);
});

it('rejects non-canonical wire amounts', function (string $amount): void {
    expect(fn () => Money::parse($amount, 'UAH'))->toThrow(InvalidMoney::class);
})->with(['+1.00', '01.00', '1e3', '1,00', '-0.00', '1.', '.5', '', '-', '1 000', '12.5', str_repeat('1', 41)]);

it('reads wire money and phone values like the schemas', function (string $schema, Closure $read): void {
    foreach (['valid' => true, 'invalid' => false] as $dir => $valid) {
        foreach (Spec::files("fixtures/{$schema}/{$dir}") as $file) {
            try {
                $read(Spec::json($file));
                $accepted = true;
            } catch (InvalidArgumentException) {
                $accepted = false;
            }
            expect($accepted)->toBe($valid, $file);
        }
    }
})->with([
    'money' => ['money', Money::fromWire(...)],
    'phone' => ['phone', Phone::fromWire(...)],
]);

it('serializes wire money', function (): void {
    expect(json_encode(Money::parse('-12.500', 'UAH')))->toBe('{"amount":"-12.500","currency":"UAH"}')
        ->and(json_encode(Phone::nonGeographic('+80012345678')))->toBe('{"number":"+80012345678","country":null}')
        ->and(fn () => (new Phone('+80012345678', 'US'))->jsonSerialize())->toThrow(InvalidArgumentException::class);
});
