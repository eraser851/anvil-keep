<?php

namespace Tests\Unit\Money;

use App\Money\AmountException;
use App\Money\Price;
use App\Money\Quantity;
use Tests\TestCase;

/**
 * Prices (Keep 0.5, plan decisions Y4 and Y5): exact, up to 12 places, stored
 * as text with exactly 12; a value from a price is rounded once, half up, to
 * the cent.
 */
class PriceTest extends TestCase
{
    public function test_a_price_has_up_to_12_places_and_one_spelling(): void
    {
        $this->assertSame('28.620000000000', Price::of('28.62')->toPlainString());
        $this->assertSame('0.000001234000', Price::of('0.000001234')->toPlainString());
        $this->assertSame('2712.987654321000', Price::of('2712.987654321')->toPlainString());
        $this->assertTrue(Price::of('28.62')->equals(Price::of('28.620')));
        $this->assertSame('28.62', Price::of('28.620000000000')->plain());
        $this->assertSame('0.000001234', Price::of('0.000001234')->plain());
        $this->assertSame('5.00', Price::of('5')->plain());
    }

    public function test_more_than_12_places_is_refused(): void
    {
        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('more than 12 decimal places');

        Price::of('0.0000000000001');
    }

    public function test_a_price_below_zero_or_not_a_number_is_refused(): void
    {
        foreach (['-1', '1e3', '12,50', ''] as $text) {
            try {
                Price::of($text);
                $this->fail("{$text} was taken as a price.");
            } catch (AmountException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_value_is_worked_exactly_and_rounded_once(): void
    {
        // The plan's example (section B): 2.5 x $123.456789 = $308.6419725, so $308.64.
        $this->assertSame(30864, Price::of('123.456789')->valueOf(Quantity::of('2.5', 6))->minor());
        // The fund at average cost on October 31, 2026: 165.198708 x 14.83 = 2,449.8968..., so $2,449.90.
        $this->assertSame(244990, Price::of('14.83')->valueOf(Quantity::of('165.198708', 6))->minor());
        // Ether at 18 places: 0.652469135780246912 x 2,712.987654321 = 1,770.1407..., so $1,770.14.
        $this->assertSame(177014, Price::of('2712.987654321')->valueOf(Quantity::of('0.652469135780246912', 18))->minor());
        // A half cent rounds up.
        $this->assertSame(1, Price::of('0.005')->valueOf(Quantity::of('1', 0))->minor());
    }
}
