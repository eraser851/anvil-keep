<?php

namespace Tests\Unit\Money;

use App\Money\AmountEntry;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Currency;
use App\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    public function test_amounts_are_exact_and_stored_as_whole_cents(): void
    {
        $sum = Money::of('0.10')->plus(Money::of('0.20'));

        $this->assertSame('0.30', $sum->toPlainString());
        $this->assertSame(30, $sum->minor());
        $this->assertSame('-1284.57', Money::ofMinor(-128457)->toPlainString());
        $this->assertSame('3046.32', Money::sum([Money::of('2500'), Money::of('546.32')])->toPlainString());
    }

    public function test_an_amount_with_more_digits_than_the_currency_is_refused_not_rounded(): void
    {
        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('more than 2 digits after the decimal point');

        Money::of('12.345');
    }

    public function test_trailing_zeros_are_not_extra_digits(): void
    {
        $this->assertSame('12.30', Money::of('12.300')->toPlainString());
    }

    public function test_formats_as_the_mockups_show(): void
    {
        $this->assertSame('$1,234.56', Money::of('1234.56')->format());
        $this->assertSame("\u{2212}\$1,284.57", Money::of('-1284.57')->format());
        $this->assertSame('+$3,184.22', Money::of('3184.22')->formatSigned());
        $this->assertSame("\u{2212}\$86.43", Money::of('-86.43')->formatSigned());
        $this->assertSame('$0.00', Money::zero()->formatSigned());
        $this->assertSame('$500.00', Money::of('-500')->formatUnsigned());
        $this->assertSame('$11,953.20', Money::of('11953.2')->format());
    }

    public function test_the_currency_decides_the_digits(): void
    {
        config(['keep.currency' => 'JPY']);

        $this->assertSame(0, Currency::current()->digits);
        $this->assertSame('1500', Money::ofMinor(1500)->toPlainString());
        $this->assertSame('¥1,500', Money::of('1500')->format());

        config(['keep.currency' => 'USD']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function writtenAmounts(): array
    {
        return [
            'plain' => ['12.50', '12.50'],
            'minus' => ['-12.50', '-12.50'],
            'plus sign' => ['+45.00', '45.00'],
            'true minus' => ["\u{2212}112.07", '-112.07'],
            'thousands' => ['-1,234.56', '-1234.56'],
            'dollar sign' => ['$3,184.22', '3184.22'],
            'dollar and minus' => ['-$12.00', '-12.00'],
            'minus after the symbol' => ['$-12.00', '-12.00'],
            'parentheses' => ['($86.43)', '-86.43'],
            'trailing minus' => ['48.10-', '-48.10'],
            'CR' => ['12.00 CR', '12.00'],
            'DR' => ['15.49 DR', '-15.49'],
            'no leading zero' => ['-.99', '-0.99'],
            'one decimal' => ['12.5', '12.50'],
            'decimal comma' => ['-12,50', '-12.50'],
            'decimal comma with points' => ['1.234,56', '1234.56'],
            'currency code' => ['USD 20.00', '20.00'],
            'spaces' => [' 1 234.56 ', '1234.56'],
        ];
    }

    #[DataProvider('writtenAmounts')]
    public function test_reads_amounts_the_way_banks_write_them(string $text, string $expected): void
    {
        $this->assertSame($expected, AmountParser::parse($text)->toPlainString());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function notAmounts(): array
    {
        return [
            'empty' => ['', 'There is no amount.'],
            'words' => ['abc', '"abc" is not an amount.'],
            'two points' => ['1.2.3', '"1.2.3" is not an amount.'],
            'bad groups' => ['12,34,5', '"12,34,5" is not an amount.'],
            'two signs' => ['-12.00 CR', 'more than one sign'],
            'too many digits' => ['1.234', 'more than 2 digits'],
        ];
    }

    #[DataProvider('notAmounts')]
    public function test_refuses_what_is_not_an_amount_with_the_reason(string $text, string $reason): void
    {
        try {
            AmountParser::parse($text);
            $this->fail("\"{$text}\" was read as an amount.");
        } catch (AmountException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function test_a_stated_decimal_comma_reads_thousands_with_points(): void
    {
        $this->assertSame('1234.00', AmountParser::parse('1.234', ',')->toPlainString());
        $this->assertSame('4.50', AmountParser::parse('4,50', ',')->toPlainString());
    }

    public function test_amount_entry_is_a_direction_and_a_positive_amount(): void
    {
        // KM14: Money out or Money in, and a typed minus also means money out.
        $this->assertSame('-24.00', AmountEntry::read('out', '24')->toPlainString());
        $this->assertSame('45.00', AmountEntry::read('in', '45.00')->toPlainString());
        $this->assertSame('-45.00', AmountEntry::read('in', '-45.00')->toPlainString());
        $this->assertSame('-120.00', AmountEntry::read('out', '$120.00')->toPlainString());
    }

    public function test_amount_entry_refuses_zero_and_nothing(): void
    {
        foreach ([['out', '0'], ['in', ''], ['sideways', '5']] as [$direction, $text]) {
            try {
                AmountEntry::read($direction, $text);
                $this->fail("{$direction} {$text} was accepted.");
            } catch (AmountException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_an_opening_balance_owed_is_a_minus_balance(): void
    {
        // "I owed this much" saves typing a minus for a card or a loan (KM2).
        $this->assertSame('-912.40', AmountEntry::balance('912.40', owed: true)->toPlainString());
        $this->assertSame('2500.00', AmountEntry::balance('2,500.00', owed: false)->toPlainString());
        $this->assertSame('0.00', AmountEntry::balance('', owed: false)->toPlainString());
    }
}
