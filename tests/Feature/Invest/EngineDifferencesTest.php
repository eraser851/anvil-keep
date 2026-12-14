<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Invest\DisplayOrder;
use App\Invest\PriceFiles\PositionsChecks;
use App\Invest\PriceFiles\PriceFile;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Money\AmountException;
use App\Money\Price;
use App\Money\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, step 13: what steps 7 to 12 did that SQLite allows and MySQL or
 * MariaDB would not, or would do otherwise, fixed and held here. The suite
 * runs this on all three engines in CI (the test legs); on SQLite it proves
 * the behaviour, on MySQL and MariaDB also the columns.
 *
 * - Text longer than its column: SQLite keeps it, MySQL and MariaDB (strict)
 *   refuse it. A quantity (50 characters) or price (40) with too many digits
 *   before the point is now refused with the reason, under its field, before
 *   anything is written; the longest that is taken fits, split too.
 * - Text ordered by the database follows its collation (SQLite by the bytes,
 *   MySQL and MariaDB without regard to case or accents, punctuation before
 *   letters): securities and investment accounts are now ordered in PHP
 *   (App\Invest\DisplayOrder), the same on every engine.
 * - A setting's value is a TEXT column (64 KB on MySQL and MariaDB): a
 *   positions file's check longer than that is kept without its line numbers,
 *   or not kept.
 */
class EngineDifferencesTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
    }

    public function test_the_largest_quantity_and_price_taken_fit_their_columns_on_every_engine(): void
    {
        $quantity = Quantity::of('-999999999999999.999999999999999999', 18);
        $this->assertSame(35, strlen($quantity->toPlainString()));
        [$split] = Quantity::of('999999999999999.999999999999999999', 18)->split(999999999, 1);
        $this->assertLessThanOrEqual(50, strlen($split->toPlainString()));
        $price = Price::of('999999999999999.999999999999');
        $this->assertSame(28, strlen($price->toPlainString()));

        foreach (['1000000000000000', '-1000000000000000.5', '99999999999999999999'] as $text) {
            try {
                Quantity::of($text, 6);
                $this->fail("{$text} was taken as a quantity.");
            } catch (AmountException $e) {
                $this->assertSame(Quantity::TOO_LARGE, $e->getCode());
                $this->assertSame("\"{$text}\" is too large. Keep takes quantities under 1,000,000,000,000,000.", $e->getMessage());
            }
        }
        $this->expectExceptionMessage('"1000000000000000" is too large. Keep takes prices under 1,000,000,000,000,000.');
        Price::of('1000000000000000');
    }

    public function test_the_longest_values_are_stored_and_read_back_exactly(): void
    {
        $account = $this->account('Harborview Brokerage', AccountKind::Brokerage, '0', '2025-10-31');
        $security = app(Securities::class)->add('ETH', 'Ether', SecurityType::Crypto, 18);
        $longest = Quantity::of('-999999999999999.999999999999999999', 18)->toPlainString();
        [$split] = Quantity::of('999999999999999.999999999999999999', 18)->split(999999999, 1);
        $price = Price::of('999999999999999.999999999999')->toPlainString();
        $at = '2026-10-24 12:00:00';

        // Each quantity and price column, at its longest. MySQL and MariaDB refuse a value longer than its column.
        $id = DB::table('investment_activities')->insertGetId([
            'account_id' => $account->id, 'security_id' => $security->id, 'kind' => 'trade', 'date' => '2026-10-01', 'quantity' => $longest, 'price' => $price,
            'other_security_id' => $security->id, 'other_quantity' => $longest, 'fee_quantity' => $longest, 'basis_unknown' => false, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('lot_picks')->insert(['sale_activity_id' => $id, 'origin_activity_id' => $id, 'quantity' => $longest, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('lots')->insert(['account_id' => $account->id, 'security_id' => $security->id, 'origin_activity_id' => $id, 'acquired_on' => '2026-10-01', 'quantity_original' => $split->toPlainString(), 'quantity_open' => $split->toPlainString(), 'basis_unknown' => true]);
        DB::table('sale_pieces')->insert(['sale_activity_id' => $id, 'origin_activity_id' => $id, 'quantity' => $split->toPlainString(), 'proceeds_minor' => 0, 'acquired_on' => '2026-10-01', 'sold_on' => '2026-10-01', 'term' => 'short']);
        DB::table('security_prices')->insert(['security_id' => $security->id, 'date' => '2026-10-01', 'price' => $price, 'source' => 'by_hand', 'created_at' => $at, 'updated_at' => $at]);

        $row = DB::table('investment_activities')->where('id', $id)->first();
        $this->assertSame([$longest, $price, $longest, $longest], [(string) $row->quantity, (string) $row->price, (string) $row->other_quantity, (string) $row->fee_quantity]);
        $this->assertSame($longest, (string) DB::table('lot_picks')->value('quantity'));
        $this->assertSame([$split->toPlainString(), $split->toPlainString()], array_values((array) DB::table('lots')->first(['quantity_original', 'quantity_open'])));
        $this->assertSame($split->toPlainString(), (string) DB::table('sale_pieces')->value('quantity'));
        $this->assertSame($price, (string) DB::table('security_prices')->value('price'));
    }

    public function test_a_quantity_or_price_too_large_is_refused_under_its_field_and_nothing_is_written(): void
    {
        $this->starter('Income › Dividends');
        $account = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $security = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);

        $this->from(route('plan.investments.activity.form', 'buy'))->post(route('plan.investments.activity.store', 'buy'), [
            'account' => $account->id, 'date' => '2026-10-13', 'security' => $security->id, 'quantity' => '1,000,000,000,000,000', 'total' => '100.00', 'fee' => '0', 'action' => 'save',
        ])->assertSessionHasErrors(['quantity' => '"1000000000000000" is too large. Keep takes quantities under 1,000,000,000,000,000.']);

        $this->from(route('plan.investments.activity.form', 'buy'))->post(route('plan.investments.activity.store', 'buy'), [
            'account' => $account->id, 'date' => '2026-10-13', 'security' => $security->id, 'quantity' => '2', 'price' => '1000000000000000', 'total' => '', 'fee' => '0', 'action' => 'save',
        ])->assertSessionHasErrors(['price']);
        $this->assertStringContainsString('is too large. Keep takes prices under 1,000,000,000,000,000.', session('errors')->first('price'));

        $this->from(route('plan.investments.prices'))->post(route('plan.investments.prices.store'), ['security' => $security->id, 'date' => '2026-10-01', 'price' => '1000000000000000'])
            ->assertSessionHasErrors(['price']);
        $this->assertStringContainsString('is too large.', session('errors')->first('price'));

        // A price file's or positions file's price (a value over a tiny quantity can be one) is skipped with the reason.
        [$price, $problem] = PriceFile::price('1000000000000000', '.');
        $this->assertNull($price);
        $this->assertSame('"1000000000000000" is too large. Keep takes prices under 1,000,000,000,000,000.', $problem);

        $this->assertSame(0, DB::table('investment_activities')->count());
        $this->assertSame(0, DB::table('security_prices')->count());
    }

    public function test_securities_and_investment_accounts_are_listed_in_the_same_order_on_every_engine(): void
    {
        $securities = app(Securities::class);
        // By the bytes: digits, then capitals, with "." before digits and "_" after capitals; MySQL's collation would put "_" first.
        foreach (['BRKA', 'BRK_B', 'BRK.B', 'A1', 'AA'] as $symbol) {
            $securities->add($symbol, 'Made-up '.$symbol, SecurityType::Stock);
        }
        // Without regard to case; SQLite's own order would put "Zeta" before "eTrade", MySQL's "eTrade" first.
        foreach (['Zeta Brokerage', 'eTrade Brokerage', 'Alpha Brokerage'] as $name) {
            $this->account($name, AccountKind::Brokerage, '0', '2025-10-31');
        }

        $wanted = ['A1', 'AA', 'BRK.B', 'BRKA', 'BRK_B'];
        $this->assertSame($wanted, $securities->choosable()->pluck('symbol')->all());
        $this->assertSame($wanted, DisplayOrder::securities(DB::table('securities')->get(['id', 'symbol']))->pluck('symbol')->all());

        $page = $this->get(route('plan.investments.securities'))->assertOk()->getContent();
        $positions = array_map(static fn (string $s): int => (int) strpos($page, '>'.$s.'<'), $wanted);
        $this->assertSame($positions, array_values(array_filter($positions)), 'Every symbol is on the page.');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The Securities page lists them in that order.');

        $form = $this->get(route('plan.investments.activity.form', 'buy'))->assertOk()->getContent();
        $a = strpos($form, 'Alpha Brokerage');
        $e = strpos($form, 'eTrade Brokerage');
        $z = strpos($form, 'Zeta Brokerage');
        $this->assertTrue($a !== false && $e !== false && $z !== false && $a < $e && $e < $z, 'The form lists the accounts Alpha, eTrade, Zeta.');
    }

    public function test_a_positions_check_too_long_for_a_text_column_is_kept_without_its_lines_or_not_at_all(): void
    {
        $few = [['security_id' => 1, 'quantity' => '165.512300', 'lines' => [3]]];
        $this->assertSame('{"file_name":"positions.csv","date":"2026-10-31","rows":[{"security_id":1,"quantity":"165.512300","lines":[3]}]}', PositionsChecks::encode('positions.csv', '2026-10-31', $few));

        // One holding on 20,000 lines (a file of lots, say): its line numbers alone pass 64 KB.
        $long = [['security_id' => 1, 'quantity' => '20000', 'lines' => range(2, 20001)]];
        $kept = PositionsChecks::encode('lots.csv', '2026-10-31', $long);
        $this->assertNotNull($kept);
        $this->assertLessThanOrEqual(PositionsChecks::MAX_BYTES, strlen($kept));
        $this->assertSame([['lines' => [], 'security_id' => 1, 'quantity' => '20000']], json_decode($kept, true)['rows']);

        // Too many holdings to keep at all.
        $many = array_map(static fn (int $i): array => ['security_id' => $i, 'quantity' => '1.000000', 'lines' => [$i]], range(1, 2000));
        $this->assertNull(PositionsChecks::encode('huge.csv', '2026-10-31', $many));
    }
}
