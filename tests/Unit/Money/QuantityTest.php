<?php

namespace Tests\Unit\Money;

use App\Money\AmountException;
use App\Money\Money;
use App\Money\Quantity;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Exact quantities of securities and coins (Keep 0.5, plan decision Y4):
 * plain decimal text at the security's scale, up to 18 places, worked with
 * brick/math and never rounded silently.
 */
class QuantityTest extends TestCase
{
    public function test_a_quantity_is_exact_at_its_scale_and_stored_as_plain_text(): void
    {
        $this->assertSame('5.000000', Quantity::of('5', 6)->toPlainString());
        $this->assertSame('0.05000000', Quantity::of('0.05', 8)->toPlainString());
        $this->assertSame('0.651234567890123456', Quantity::of('0.651234567890123456', 18)->toPlainString());
        $this->assertSame('12', Quantity::of(12, 0)->toPlainString());
        $this->assertSame('0.30000000', Quantity::of('0.1', 8)->plus(Quantity::of('0.2', 8))->toPlainString());
        // 0.12345678 sent less a fee of 0.000012 is 0.12344478 to the last place.
        $this->assertSame('0.12344478', Quantity::of('0.12345678', 8)->minus(Quantity::of('0.000012', 8))->toPlainString());
    }

    public function test_an_18_place_quantity_round_trips_through_its_text(): void
    {
        $q = Quantity::of('123456789.000000000000000123', 18);

        $this->assertTrue(Quantity::of($q->toPlainString(), 18)->equals($q));
        $this->assertSame('123456789.000000000000000123', (string) $q);
        $this->assertSame('"123456789.000000000000000123"', json_encode($q));
    }

    public function test_more_places_than_the_scale_are_refused_not_rounded(): void
    {
        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('has more than 6 decimal places');

        Quantity::of('1.0000001', 6);
    }

    public function test_zeros_at_the_end_are_not_extra_places(): void
    {
        $this->assertSame('1.500000', Quantity::of('1.50000000000', 6)->toPlainString());
    }

    /** @return array<string, array{0: string}> */
    public static function notQuantities(): array
    {
        return ['floating-point notation' => ['1e-8'], 'a comma' => ['1,000'], 'a plus sign' => ['+5'], 'empty' => [''], 'a word' => ['five'], 'two points' => ['1.2.3']];
    }

    #[DataProvider('notQuantities')]
    public function test_only_plain_decimal_text_is_a_quantity(string $text): void
    {
        $this->expectException(AmountException::class);

        Quantity::of($text, 8);
    }

    public function test_the_scale_is_0_to_18(): void
    {
        $this->assertSame(18, Quantity::zero(18)->scale());

        $this->expectException(InvalidArgumentException::class);
        Quantity::zero(19);
    }

    public function test_quantities_of_different_scales_are_not_mixed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Quantity::of('1', 6)->plus(Quantity::of('1', 8));
    }

    public function test_comparisons_and_sums(): void
    {
        $a = Quantity::of('10', 6);
        $b = Quantity::of('9.999999', 6);

        $this->assertSame(1, $a->compareTo($b));
        $this->assertSame($b, $a->min($b));
        $this->assertSame('19.999999', Quantity::sum([$a, $b], 6)->toPlainString());
        $this->assertTrue(Quantity::zero(6)->isZero());
        $this->assertTrue($a->negated()->isNegative());
        $this->assertSame('10.000000', $a->negated()->abs()->toPlainString());
    }

    public function test_a_share_of_money_is_rounded_once_half_up(): void
    {
        // The plan's worked examples (section D): 1,503.27 x 4 / 10 = 601.308, so $601.31.
        $this->assertSame(60131, Quantity::of('4', 6)->shareOf(Money::ofMinor(150327), Quantity::of('10', 6))->minor());
        // 5,400.01 x 20 / 30 = 3,600.0067, so $3,600.01.
        $this->assertSame(360001, Quantity::of('20', 6)->shareOf(Money::ofMinor(540001), Quantity::of('30', 6))->minor());
        // A half rounds up: 3,627.89 x 0.02 / 0.04 = 1,813.945, so $1,813.95.
        $this->assertSame(181395, Quantity::of('0.02', 8)->shareOf(Money::ofMinor(362789), Quantity::of('0.04', 8))->minor());
        // And away from zero below it.
        $this->assertSame(-181395, Quantity::of('0.02', 8)->shareOf(Money::ofMinor(-362789), Quantity::of('0.04', 8))->minor());
    }

    public function test_a_split_is_exact_and_lists_what_a_reverse_split_drops(): void
    {
        [$after, $dropped] = Quantity::of('0.197673', 6)->split(4, 1);
        $this->assertSame('0.790692', $after->toPlainString());
        $this->assertTrue($dropped->isZero());

        [$after, $dropped] = Quantity::of('125', 6)->split(1, 10);
        $this->assertSame('12.500000', $after->toPlainString());
        $this->assertTrue($dropped->isZero());

        // 1 for 10 on 0.000015: 0.0000015, so 0.000001 kept and 0.0000005 dropped.
        [$after, $dropped] = Quantity::of('0.000015', 6)->split(1, 10);
        $this->assertSame('0.000001', $after->toPlainString());
        $this->assertSame('0.0000005', (string) $dropped->toScale(7));

        // 1 for 3 on 1 share: a third of a share, which no decimal holds, is dropped exactly.
        [$after, $dropped] = Quantity::of('1', 6)->split(1, 3);
        $this->assertSame('0.333333', $after->toPlainString());
        $this->assertSame('1/3000000', (string) $dropped);
    }

    public function test_what_a_split_drops_is_written_exactly_as_a_decimal_or_a_fraction(): void
    {
        // Decision (iiii): a plain decimal when it has one, else a fraction in lowest terms, never rounded.
        $this->assertSame('0.0000005', Quantity::fractionText(Quantity::of('0.000015', 6)->split(1, 10)[1]));
        $this->assertSame('1/3,000,000', Quantity::fractionText(Quantity::of('1', 6)->split(1, 3)[1]));
        $this->assertSame('0.000000000000000000125', Quantity::fractionText(Quantity::of('0.000000000000000001', 18)->split(1, 8)[1]));
        $this->assertSame('3/3,500,000,000,000,000,000', Quantity::fractionText(Quantity::of('0.000000000000000001', 18)->split(6, 7)[1]));
        $this->assertSame('0', Quantity::fractionText(Quantity::of('5', 6)->split(4, 1)[1]));
    }

    public function test_a_split_ratio_must_be_above_zero(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Quantity::of('10', 6)->split(0, 1);
    }
}
