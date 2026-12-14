<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\History\Action;
use App\Invest\ActivityService;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\Reconciliation;
use App\Models\Security;
use App\Models\Transaction;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, step 8: the activity form for every kind, through the screens
 * (mockups YM9 to YM25, YM44 to YM49), on a small household made in the
 * test: what each kind writes (always through ActivityService), its cash, the
 * preview that saves nothing, a sale that takes more than is held, choosing a
 * sale's lots, the history of each activity, and the question before a change
 * to cash on a finished reconciliation.
 */
class ActivityScreensTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    private Account $brokerage;

    private Account $wallet;

    private Security $qrtz;

    private Security $btc;

    private Security $eth;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
        $this->starter('Income › Dividends');
        $this->brokerage = $this->account('Harborview Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $this->wallet = $this->account('Hardware wallet', AccountKind::CryptoWallet, '0', '2025-10-31');
        $securities = app(Securities::class);
        $this->qrtz = $securities->add('qrtz', 'Quartzline Systems', SecurityType::Stock);
        $this->btc = $securities->add('BTC', 'Bitcoin', SecurityType::Crypto);
        $this->eth = $securities->add('ETH', 'Ether', SecurityType::Crypto, 18);
    }

    /** @param  array<string, mixed>  $fields */
    private function send(string $kind, array $fields, string $action = 'save'): TestResponse
    {
        return $this->from(route('plan.investments.activity.form', $kind))->post(route('plan.investments.activity.store', $kind), $fields + ['action' => $action]);
    }

    private function lastActivity(): object
    {
        return DB::table('investment_activities')->orderByDesc('id')->first();
    }

    /** @return list<array{0: string, 1: int, 2: bool}> payee, amount, trade leg: the activity's cash rows */
    private function cashOf(int $activityId): array
    {
        $own = DB::table('investment_activities')->where('id', $activityId)->value('transaction_id');

        return Transaction::query()->where(fn ($q) => $q->where('investment_activity_id', $activityId)->when($own !== null, fn ($q) => $q->orWhere('id', $own)))
            ->orderBy('id')->get()->map(fn (Transaction $t): array => [$t->payee, $t->amount_minor, $t->isTradeLeg()])->all();
    }

    private function openingPosition(string $quantity = '40', string $basis = '2000.00', string $acquired = '2024-06-03'): int
    {
        $this->send('opening', ['account' => $this->brokerage->id, 'date' => '2025-10-31', 'security' => $this->qrtz->id, 'quantity' => $quantity, 'acquired_on' => $acquired, 'basis' => $basis])
            ->assertRedirect(route('plan.investments.activity', ['account' => $this->brokerage->id]));

        return (int) $this->lastActivity()->id;
    }

    public function test_the_kind_comes_first_then_only_its_fields(): void
    {
        $page = $this->get(route('plan.investments.activity.create'))->assertOk()
            ->assertSee('What happened?')
            ->assertSeeInOrder(['Buy', 'Sell', 'Dividend', 'Reinvested dividend', 'Interest', 'Fee', 'Split', 'Cash in lieu', 'Symbol change', 'Transfer between your accounts', 'Received', 'Trade, coin for coin', 'Opening position']);
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(13, $doc->query('//fieldset[@class="kind-list"]//input[@type="radio"][@name="kind"]')->length);
        $this->assertSame(1, $doc->query('//nav[@aria-label="Plan"]//a[@aria-current="page"][.="Investments"]')->length);
        $this->assertSame(1, $doc->query('//nav[@aria-label="Investments"]//a[@aria-current="page"][.="Activity"]')->length);
        $this->assertSame(1, $doc->query('//footer[@class="advice-foot"]')->length, 'the "not advice" line');

        $this->get(route('plan.investments.activity.create', ['kind' => 'sell']))->assertRedirect(route('plan.investments.activity.form', 'sell'));

        $sell = $this->get(route('plan.investments.activity.form', 'sell'))->assertOk()
            ->assertSee('Quantity sold')->assertSee('Proceeds, before the fee')->assertSee('Taken from the proceeds.')
            ->assertSee('What this makes')->assertDontSee('Ratio, new shares for old');
        $doc = $this->xpath($this->htmlDocument($sell->getContent()));
        $this->assertSame(['Harborview Brokerage', 'Hardware wallet'], array_values(array_filter(array_map(fn ($o) => $o->textContent, iterator_to_array($doc->query('//select[@name="account"]/option'))), fn ($t) => $t !== 'Choose an account')));

        $this->get(route('plan.investments.activity.form', 'split'))->assertOk()->assertSee('Ratio, new shares for old')->assertSee('4 new for 1 old is a 4:1 split; 1 new for 10 old is a reverse split.');
        $this->get(route('plan.investments.activity.form', 'transfer'))->assertOk()->assertSee('Network fee, paid in the coin')->assertSee('Its value when sent. The fee is a small sale at that value.');
        $this->get(route('plan.investments.activity.form', 'nothing'))->assertRedirect(route('plan.investments.activity.create'));
    }

    public function test_a_buy_from_a_price_and_a_sale_by_first_in_first_out(): void
    {
        $this->openingPosition();

        // The total left empty: 5 x $61.40 = $307.00, the fee on top.
        $this->send('buy', ['account' => $this->brokerage->id, 'date' => '2026-10-13', 'security' => $this->qrtz->id, 'quantity' => '5', 'price' => '61.40', 'total' => '', 'fee' => '4.95'])->assertRedirect();
        $buy = $this->lastActivity();
        $this->assertSame(['buy', '5.000000', '61.400000000000', 30700, 495], [$buy->kind, $buy->quantity, $buy->price, (int) $buy->amount_minor, (int) $buy->fee_minor]);
        $this->assertSame([['Buy QRTZ', -31195, true]], $this->cashOf((int) $buy->id));

        $this->send('sell', ['account' => $this->brokerage->id, 'date' => '2026-10-20', 'security' => $this->qrtz->id, 'quantity' => '10', 'total' => '650.00', 'fee' => '4.95'])->assertRedirect();
        $sale = $this->lastActivity();
        $this->assertSame([['Sell QRTZ', 64505, true]], $this->cashOf((int) $sale->id));
        // First in, first out: the 2024 lot, long term.
        $this->assertSame([['2024-06-03', '10.000000', 64505, 50000, 'long']], DB::table('sale_pieces')->where('sale_activity_id', $sale->id)->get()->map(fn ($p) => [substr((string) $p->acquired_on, 0, 10), $p->quantity, (int) $p->proceeds_minor, (int) $p->basis_minor, $p->term])->all());

        $list = $this->get(route('plan.investments.activity', ['account' => $this->brokerage->id]))->assertOk()
            ->assertSeeInOrder(['Opening position', 'Basis $2,000.00', 'Buy', '−$311.95', 'A new lot, basis $311.95', 'Sell', '+$645.05', '1 piece: long +$145.05'], false);
        $this->assertStringContainsString('<span class="qty">10<span class="qf">.000000</span></span>', $list->getContent());
    }

    public function test_the_preview_saves_nothing_and_shows_what_saving_would_make(): void
    {
        $this->openingPosition();
        $before = [DB::table('investment_activities')->count(), Transaction::query()->count(), HistoryEntry::query()->count(), DB::table('lots')->count()];

        $this->send('sell', ['account' => $this->brokerage->id, 'date' => '2026-10-20', 'security' => $this->qrtz->id, 'quantity' => '10', 'total' => '650.00', 'fee' => '4.95'], 'preview')
            ->assertRedirect(route('plan.investments.activity.form', 'sell'))
            ->assertSessionHas('activity_preview');

        $this->assertSame($before, [DB::table('investment_activities')->count(), Transaction::query()->count(), HistoryEntry::query()->count(), DB::table('lots')->count()], 'nothing kept');

        $page = $this->get(route('plan.investments.activity.form', 'sell'))->assertOk()
            ->assertSee('Preview, nothing saved yet')
            ->assertSeeInOrder(['Cash', '+$645.05', 'Sell QRTZ', 'Sale pieces', 'Jun 3, 2024', '$645.05', '$500.00', '+$145.05', 'Long', 'Lots left: QRTZ in Harborview Brokerage', '30<span class="qf">.000000</span>', '$1,500.00'], false)
            ->assertSee('An investment leg is left out of Spending');
        // What was typed is still there.
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame('650.00', $doc->query('//input[@name="total"]')->item(0)->getAttribute('value'));
        $this->assertSame('Held on Oct 20: 40.000000.', trim($doc->query('//p[@id="field-quantity-help"]')->item(0)->textContent));
    }

    public function test_selling_more_than_is_held_is_refused_under_the_quantity(): void
    {
        $this->openingPosition();
        $count = DB::table('investment_activities')->count();

        $this->send('sell', ['account' => $this->brokerage->id, 'date' => '2026-10-24', 'security' => $this->qrtz->id, 'quantity' => '41', 'total' => '2000'])
            ->assertRedirect(route('plan.investments.activity.form', 'sell'))
            ->assertSessionHasErrors(['quantity' => 'Harborview Brokerage holds 40.000000 QRTZ on Oct 24, 2026. A sale can\'t be more than that.']);
        $this->assertSame($count, DB::table('investment_activities')->count());

        // Too many places for the security, and a missing total and price.
        $this->send('sell', ['account' => $this->brokerage->id, 'date' => '2026-10-24', 'security' => $this->qrtz->id, 'quantity' => '1.1234567', 'total' => ''])
            ->assertSessionHasErrors(['quantity', 'total' => 'Enter the proceeds, or the price a share.']);
    }

    public function test_a_sale_by_the_lots_you_choose(): void
    {
        $old = $this->openingPosition('20', '944.60', '2024-06-03');
        $mid = $this->openingPosition('15', '795.60', '2025-03-31');
        $new = $this->openingPosition('20', '1014.80', '2025-04-30');

        // "Choose the lots instead" shows the lots open on the sale's date.
        $fields = ['account' => $this->brokerage->id, 'date' => '2026-04-30', 'security' => $this->qrtz->id, 'quantity' => '20', 'total' => '1175.00', 'fee' => '4.95'];
        $this->send('sell', $fields, 'choose')->assertRedirect(route('plan.investments.activity.form', 'sell'));
        $page = $this->get(route('plan.investments.activity.form', 'sell'))->assertOk()
            ->assertSee('Sell from these lots')->assertSeeInOrder(['Jun 3, 2024', 'Long term on Apr 30', 'Mar 31, 2025', 'Long term on Apr 30', 'Apr 30, 2025', 'Short term on Apr 30']);
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(3, $doc->query('//input[@data-pick-lot]')->length);
        $this->assertSame(1, $doc->query('//p[@id="pick-total"][@role="status"][@aria-live="polite"]')->length);

        // They must add up to the sale.
        $this->send('sell', $fields + ['lots' => 'chosen', 'pick' => [$mid => '8', $new => '10']])
            ->assertSessionHasErrors(['picks' => 'The chosen lots add up to 18.000000. The sale is 20.000000.']);

        $this->send('sell', $fields + ['lots' => 'chosen', 'pick' => [$old => '0', $mid => '8', $new => '12']])->assertRedirect();
        $sale = $this->lastActivity();
        $this->assertSame([[$mid, '8.000000'], [$new, '12.000000']], DB::table('lot_picks')->where('sale_activity_id', $sale->id)->orderBy('id')->get()->map(fn ($p) => [(int) $p->origin_activity_id, $p->quantity])->all());
        // The mockup's figures (YM45): net $1,170.05 shared by quantity, the last piece taking the remainder.
        $this->assertSame([['8.000000', 46802, 42432, 'long'], ['12.000000', 70203, 60888, 'short']], DB::table('sale_pieces')->where('sale_activity_id', $sale->id)->orderBy('id')->get()->map(fn ($p) => [$p->quantity, (int) $p->proceeds_minor, (int) $p->basis_minor, $p->term])->all());
        $this->assertTrue(HistoryEntry::query()->where('action', Action::ACTIVITY_ADDED)->where('subject_id', $sale->id)->exists());

        // Its lots page: back to first in, first out, then chosen again there.
        $this->get(route('plan.investments.activity.lots', $sale->id))->assertOk()
            ->assertSee('Sale of 20.000000 QRTZ on Apr 30, 2026 in Harborview Brokerage · net proceeds $1,170.05')->assertSee('Lots chosen');
        $this->post(route('plan.investments.activity.lots.store', $sale->id), ['action' => 'fifo'])->assertRedirect(route('plan.investments.activity'));
        $this->assertSame(0, DB::table('lot_picks')->where('sale_activity_id', $sale->id)->count());
        $this->assertSame([[$old, '20.000000']], DB::table('sale_pieces')->where('sale_activity_id', $sale->id)->get()->map(fn ($p) => [(int) $p->origin_activity_id, $p->quantity])->all());

        $this->from(route('plan.investments.activity.lots', $sale->id))->post(route('plan.investments.activity.lots.store', $sale->id), ['action' => 'save', 'pick' => [$mid => '8', $new => '11']])
            ->assertSessionHasErrors(['picks' => 'The chosen lots add up to 19.000000. The sale is 20.000000.']);
        $this->post(route('plan.investments.activity.lots.store', $sale->id), ['action' => 'save', 'pick' => [$mid => '8', $new => '12']])->assertRedirect(route('plan.investments.activity'));
        $this->assertSame(2, DB::table('lot_picks')->where('sale_activity_id', $sale->id)->count());
        $chosen = HistoryEntry::query()->where('action', Action::LOTS_CHOSEN)->where('subject_id', $sale->id)->orderBy('id')->get();
        $this->assertCount(2, $chosen, 'taken off, then chosen again');
        $this->assertSame([], $chosen[0]->new_values['picks']);
    }

    public function test_income_fees_and_the_kinds_that_move_no_cash(): void
    {
        $this->openingPosition();
        $fees = $this->starter('Bills › Interest and fees');

        $this->send('dividend', ['account' => $this->brokerage->id, 'date' => '2025-12-15', 'security' => $this->qrtz->id, 'amount' => '19.20'])->assertRedirect();
        $this->assertSame([['Dividend QRTZ', 1920, false]], $this->cashOf((int) $this->lastActivity()->id));

        $this->send('reinvested_dividend', ['account' => $this->brokerage->id, 'date' => '2026-03-16', 'security' => $this->qrtz->id, 'amount' => '19.20', 'quantity' => '0.197673'])->assertRedirect();
        $this->assertCount(2, $this->cashOf((int) $this->lastActivity()->id), 'the dividend in, and its reinvestment out');

        $this->send('interest', ['account' => $this->brokerage->id, 'date' => '2026-09-30', 'amount' => '8.37', 'memo' => 'Interest on the cash'])->assertRedirect();
        $this->assertSame([['Interest on the cash', 837, false]], $this->cashOf((int) $this->lastActivity()->id));

        $this->send('fee', ['account' => $this->brokerage->id, 'date' => '2026-01-30', 'amount' => '75.00', 'category' => $fees->id, 'memo' => 'Account maintenance fee'])->assertRedirect();
        $fee = $this->lastActivity();
        $this->assertSame([['Account maintenance fee', -7500, false]], $this->cashOf((int) $fee->id));
        $this->assertSame($fees->id, Transaction::query()->find($fee->transaction_id)->category_id);

        $this->send('split', ['account' => $this->brokerage->id, 'date' => '2026-06-01', 'security' => $this->qrtz->id, 'ratio_new' => '4', 'ratio_old' => '4'])
            ->assertSessionHasErrors(['ratio_new']);
        $this->send('split', ['account' => $this->brokerage->id, 'date' => '2026-06-01', 'security' => $this->qrtz->id, 'ratio_new' => '0', 'ratio_old' => '1'])
            ->assertSessionHasErrors(['ratio_new' => 'Both numbers must be whole numbers above zero.']);
        $this->send('split', ['account' => $this->brokerage->id, 'date' => '2026-06-01', 'security' => $this->qrtz->id, 'ratio_new' => '4', 'ratio_old' => '1'])->assertRedirect();
        $this->assertSame([], $this->cashOf((int) $this->lastActivity()->id));
        $this->assertSame('160.790692', (string) DB::table('lots')->where('security_id', $this->qrtz->id)->get()->reduce(fn ($c, $l) => bcadd($c, (string) $l->quantity_open, 6), '0'));

        $this->send('cash_in_lieu', ['account' => $this->brokerage->id, 'date' => '2026-07-20', 'security' => $this->qrtz->id, 'quantity' => '0.5', 'amount' => '14.70'])->assertRedirect();
        $this->assertSame([['Cash in lieu QRTZ', 1470, true]], $this->cashOf((int) $this->lastActivity()->id));

        $this->get(route('plan.investments.activity'))->assertOk()
            ->assertSee('Income › Dividends')->assertSee('Bills › Interest and fees: spending')->assertSee('4:1: every open lot × 4')->assertSee('A sale of the fraction: 1 piece');
    }

    public function test_a_symbol_change_renames_the_security_and_older_rows_keep_their_symbol(): void
    {
        $this->openingPosition();
        $this->send('dividend', ['account' => $this->brokerage->id, 'date' => '2026-06-15', 'security' => $this->qrtz->id, 'amount' => '10.00'])->assertRedirect();
        $before = (int) $this->lastActivity()->id;

        $this->send('symbol_change', ['account' => $this->brokerage->id, 'date' => '2026-08-03', 'security' => $this->qrtz->id, 'new_symbol' => 'btc'])
            ->assertSessionHasErrors(['form' => 'BTC is already the symbol of Bitcoin. Two accounts holding the same security share it.']);
        $this->send('symbol_change', ['account' => $this->brokerage->id, 'date' => '2026-08-03', 'security' => $this->qrtz->id, 'new_symbol' => 'qzl', 'new_name' => 'Quartzline Group'])->assertRedirect();
        $change = $this->lastActivity();
        $this->assertSame(['QRTZ', 'Quartzline Systems', 'QZL', 'Quartzline Group'], [$change->old_symbol, $change->old_name, $change->new_symbol, $change->new_name]);
        $this->assertSame(['QZL', 'Quartzline Group'], [$this->qrtz->refresh()->symbol, $this->qrtz->name]);
        $this->assertTrue(HistoryEntry::query()->where('action', Action::SECURITY_RENAMED)->where('subject_id', $this->qrtz->id)->exists());

        // A row written before keeps its payee; one written after, for a later date, says the new symbol,
        // and one written after for an earlier date the symbol in force then.
        $this->assertSame('Dividend QRTZ', $this->cashOf($before)[0][0]);
        $this->send('dividend', ['account' => $this->brokerage->id, 'date' => '2026-09-15', 'security' => $this->qrtz->id, 'amount' => '3.69'])->assertRedirect();
        $this->assertSame('Dividend QZL', $this->cashOf((int) $this->lastActivity()->id)[0][0]);
        $this->send('dividend', ['account' => $this->brokerage->id, 'date' => '2026-07-15', 'security' => $this->qrtz->id, 'amount' => '2.00'])->assertRedirect();
        $this->assertSame('Dividend QRTZ', $this->cashOf((int) $this->lastActivity()->id)[0][0]);

        // The list shows the symbol on each row's date; the security's edit page says where its name comes from.
        $this->get(route('plan.investments.activity'))->assertOk()->assertSeeInOrder(['QRTZ', 'QRTZ', 'QRTZ', 'QRTZ becomes QZL, Quartzline Group: lots untouched', 'QZL'], false);
        $this->get(route('plan.investments.securities.edit', $this->qrtz))->assertOk()->assertSee('A symbol change in its activity gives it this symbol and name.');

        // Removed, the security has its old symbol and name back.
        $this->delete(route('plan.investments.activity.destroy', $change->id))->assertRedirect(route('plan.investments.activity'));
        $this->assertSame(['QRTZ', 'Quartzline Systems'], [$this->qrtz->refresh()->symbol, $this->qrtz->name]);
    }

    public function test_a_transfer_with_a_network_fee_and_received_coins(): void
    {
        $exchange = $this->account('Coin exchange', AccountKind::CryptoExchange, '5000.00', '2025-10-31');
        $this->send('buy', ['account' => $exchange->id, 'date' => '2026-01-10', 'security' => $this->btc->id, 'quantity' => '0.1', 'total' => '4000.00', 'fee' => '0'])->assertRedirect();

        $fields = ['account' => $exchange->id, 'date' => '2026-02-01', 'security' => $this->btc->id, 'to' => $this->wallet->id, 'quantity' => '0.05', 'fee_quantity' => '0.0001'];
        $this->send('transfer', $fields)->assertSessionHasErrors(['fee_value' => 'The network fee needs a dollar value.']);
        $this->send('transfer', ['to' => $exchange->id] + $fields + ['fee_value' => '4.10'])->assertSessionHasErrors(['to']);
        $this->send('transfer', $fields + ['fee_value' => '4.10'])->assertRedirect();

        [$out, $in] = DB::table('investment_activities')->whereIn('kind', ['transfer_out', 'transfer_in'])->orderBy('id')->get()->all();
        $this->assertSame([(int) $in->id, (int) $out->id], [(int) $out->peer_activity_id, (int) $in->peer_activity_id]);
        $this->assertSame(['0.05000000', '0.00010000', 410], [$out->quantity, $out->fee_quantity, (int) $out->fee_minor]);
        $this->assertSame(['0.04990000', $this->wallet->id], [$in->quantity, (int) $in->account_id]);
        $this->assertSame([], $this->cashOf((int) $out->id), 'a transfer moves no cash');
        $this->assertSame(1, DB::table('sale_pieces')->where('sale_activity_id', $out->id)->count(), 'the fee is a small sale');

        // Its edit page is the half that left; removing it removes both halves.
        $this->get(route('plan.investments.activity.edit', $in->id))->assertOk()->assertSee('Transfer between your accounts');
        $this->get(route('plan.investments.activity.delete', $in->id))->assertOk()->assertSee('Its other half');
        $this->delete(route('plan.investments.activity.destroy', $in->id))->assertRedirect();
        $this->assertSame(0, DB::table('investment_activities')->whereIn('kind', ['transfer_out', 'transfer_in'])->count());

        $this->send('received', ['account' => $this->wallet->id, 'date' => '2026-03-01', 'security' => $this->eth->id, 'quantity' => '0.012345678901234567', 'value' => '', 'what' => 'Staking reward'])
            ->assertSessionHasErrors(['value' => 'Received coins need their value when received.']);
        $this->send('received', ['account' => $this->wallet->id, 'date' => '2026-03-01', 'security' => $this->eth->id, 'quantity' => '0.012345678901234567', 'value' => '41.20', 'what' => 'Staking reward'])->assertRedirect();
        $received = $this->lastActivity();
        $this->assertSame(['0.012345678901234567', 4120, 'Staking reward'], [$received->quantity, (int) $received->amount_minor, $received->memo]);
        $this->assertSame([], $this->cashOf((int) $received->id));
    }

    public function test_a_trades_fee_in_dollars_comes_out_of_the_cash(): void
    {
        $exchange = $this->account('Coin exchange', AccountKind::CryptoExchange, '5000.00', '2025-10-31');
        $this->send('buy', ['account' => $exchange->id, 'date' => '2026-01-10', 'security' => $this->eth->id, 'quantity' => '1', 'total' => '2000.00'])->assertRedirect();

        $fields = ['account' => $exchange->id, 'date' => '2026-05-01', 'security' => $this->eth->id, 'quantity' => '0.5', 'got' => $this->btc->id, 'got_quantity' => '0.0123'];
        $this->send('trade', $fields + ['value' => ''])->assertSessionHasErrors(['value' => 'Coin for coin needs a dollar value.']);

        // No fee: no cash, as the fixture's trade.
        $this->send('trade', $fields + ['value' => '1200.00'])->assertRedirect();
        $plain = $this->lastActivity();
        $this->assertSame([], $this->cashOf((int) $plain->id));

        // A fee in dollars: a money-out investment leg, and the sale's proceeds net of it.
        $this->send('trade', ['date' => '2026-05-02', 'quantity' => '0.1', 'got_quantity' => '0.002'] + $fields + ['value' => '250.00', 'fee' => '2.50'])->assertRedirect();
        $withFee = $this->lastActivity();
        $this->assertSame([['Trade fee ETH', -250, true]], $this->cashOf((int) $withFee->id));
        $this->assertSame(24750, (int) DB::table('sale_pieces')->where('sale_activity_id', $withFee->id)->sum('proceeds_minor'));

        // Changing the fee to nothing takes the row away.
        $this->from(route('plan.investments.activity.edit', $withFee->id))->put(route('plan.investments.activity.update', $withFee->id), ['date' => '2026-05-02', 'quantity' => '0.1', 'got_quantity' => '0.002'] + $fields + ['value' => '250.00', 'fee' => '', 'action' => 'save'])->assertRedirect();
        $this->assertSame([], $this->cashOf((int) $withFee->id));
    }

    public function test_an_opening_position_with_its_basis_unknown(): void
    {
        $this->send('opening', ['account' => $this->brokerage->id, 'date' => '2025-10-31', 'security' => $this->qrtz->id, 'quantity' => '50', 'acquired_on' => '2026-01-01', 'basis' => '100'])
            ->assertSessionHasErrors(['acquired_on']);
        $this->send('opening', ['account' => $this->brokerage->id, 'date' => '2025-10-31', 'security' => $this->qrtz->id, 'quantity' => '50', 'acquired_on' => '2019-05-01', 'basis' => '', 'basis_unknown' => '1'])->assertRedirect();
        $opening = $this->lastActivity();
        $this->assertSame([null, 1], [$opening->basis_minor, (int) $opening->basis_unknown]);
        $this->assertSame(1, DB::table('lots')->where('origin_activity_id', $opening->id)->where('basis_unknown', true)->count());
        $this->get(route('plan.investments.activity'))->assertOk()->assertSee('Basis unknown');
    }

    public function test_changing_and_removing_an_activity_keep_their_history(): void
    {
        $this->openingPosition();
        $this->send('buy', ['account' => $this->brokerage->id, 'date' => '2026-10-13', 'security' => $this->qrtz->id, 'quantity' => '5', 'total' => '307.00', 'fee' => '4.95'])->assertRedirect();
        $buy = (int) $this->lastActivity()->id;
        $row = (int) DB::table('investment_activities')->where('id', $buy)->value('transaction_id');

        $edit = $this->get(route('plan.investments.activity.edit', $buy))->assertOk()->assertSee('Change activity')->assertSee('Changes to this activity');
        $doc = $this->xpath($this->htmlDocument($edit->getContent()));
        $this->assertSame('307.00', $doc->query('//input[@name="total"]')->item(0)->getAttribute('value'));

        $this->from(route('plan.investments.activity.edit', $buy))->put(route('plan.investments.activity.update', $buy), ['account' => $this->brokerage->id, 'date' => '2026-10-13', 'security' => $this->qrtz->id, 'quantity' => '6', 'total' => '368.40', 'fee' => '4.95', 'action' => 'save'])
            ->assertRedirect(route('plan.investments.activity', ['account' => $this->brokerage->id]));
        $this->assertSame($row, (int) DB::table('investment_activities')->where('id', $buy)->value('transaction_id'), 'its cash row changed in place');
        $this->assertSame(-37335, Transaction::query()->find($row)->amount_minor);

        $entries = HistoryEntry::query()->where('subject_type', 'investment_activity')->where('subject_id', $buy)->orderBy('id')->get();
        $this->assertSame([Action::ACTIVITY_ADDED, Action::ACTIVITY_EDITED], $entries->pluck('action')->all());
        $this->assertSame(['quantity' => '5.000000', 'amount' => '307.00'], $entries[1]->old_values);
        $this->assertSame(['quantity' => '6.000000', 'amount' => '368.40'], $entries[1]->new_values);
        $this->get(route('plan.investments.activity.edit', $buy))->assertSee('Quantity changed from &quot;5.000000&quot; to &quot;6.000000&quot;.', false);

        $this->get(route('plan.investments.activity.delete', $buy))->assertOk()->assertSee('Remove this activity?')->assertSee('Its cash rows go with it');
        $this->delete(route('plan.investments.activity.destroy', $buy))->assertRedirect(route('plan.investments.activity'));
        $this->assertNull(Transaction::query()->find($row));
        $this->assertTrue(HistoryEntry::query()->where('action', Action::ACTIVITY_REMOVED)->where('subject_id', $buy)->exists());
    }

    public function test_removing_what_a_later_sale_needs_is_refused_before_the_button(): void
    {
        $opening = $this->openingPosition();
        $this->send('sell', ['account' => $this->brokerage->id, 'date' => '2026-10-20', 'security' => $this->qrtz->id, 'quantity' => '10', 'total' => '650.00'])->assertRedirect();

        $page = $this->get(route('plan.investments.activity.delete', $opening))->assertOk()->assertSee('It can\'t be removed as things are', false);
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(0, $doc->query('//button[@type="submit"][contains(., "Remove")]')->length);
        $this->delete(route('plan.investments.activity.destroy', $opening))->assertSessionHasErrors('form');
        $this->assertTrue(DB::table('investment_activities')->where('id', $opening)->exists());
    }

    public function test_a_change_to_cash_on_a_finished_reconciliation_asks_first(): void
    {
        $this->openingPosition();
        $this->send('dividend', ['account' => $this->brokerage->id, 'date' => '2026-09-15', 'security' => $this->qrtz->id, 'amount' => '3.69'])->assertRedirect();
        $dividend = (int) $this->lastActivity()->id;
        $row = Transaction::query()->findOrFail(DB::table('investment_activities')->where('id', $dividend)->value('transaction_id'));

        $reconcile = app(ReconciliationService::class);
        $statement = $reconcile->start($this->brokerage, '2026-09-30', Money::of('10003.69'));
        $reconcile->saveTicks($statement, Transaction::query()->where('account_id', $this->brokerage->id)->pluck('id')->all());
        $reconcile->finish($statement);
        $this->assertTrue($row->refresh()->isReconciled());

        // A memo changes freely: no question.
        $fields = ['account' => $this->brokerage->id, 'date' => '2026-09-15', 'security' => $this->qrtz->id, 'amount' => '3.69', 'memo' => 'Quarterly', 'action' => 'save'];
        $this->from(route('plan.investments.activity.edit', $dividend))->put(route('plan.investments.activity.update', $dividend), $fields)->assertRedirect(route('plan.investments.activity', ['account' => $this->brokerage->id]));
        $this->assertNull($statement->refresh()->changed_at);

        // The amount asks first, and nothing changes until "Change it anyway".
        $this->from(route('plan.investments.activity.edit', $dividend))->put(route('plan.investments.activity.update', $dividend), ['amount' => '3.96'] + $fields)
            ->assertRedirect(route('plan.investments.activity.edit', $dividend))->assertSessionHas('reconciled_ask');
        $this->assertSame(369, $row->refresh()->amount_minor);
        $this->get(route('plan.investments.activity.edit', $dividend))->assertSee('Its cash is reconciled.')->assertSee('Change it anyway')->assertSee('Keep it as reconciled');

        $this->put(route('plan.investments.activity.update', $dividend), ['amount' => '3.96', 'reconciled_ok' => '1'] + $fields)->assertRedirect();
        $this->assertSame(396, $row->refresh()->amount_minor);
        $this->assertNotNull($statement->refresh()->changed_at, 'the statement is marked "Changed since"');

        // Removing asks on its page, and the button carries the answer.
        $this->delete(route('plan.investments.activity.destroy', $dividend))->assertRedirect(route('plan.investments.activity.delete', $dividend));
        $this->assertTrue(DB::table('investment_activities')->where('id', $dividend)->exists());
        $this->get(route('plan.investments.activity.delete', $dividend))->assertSee('Remove it anyway')->assertSee('Keep it as reconciled');
        $this->delete(route('plan.investments.activity.destroy', $dividend), ['reconciled_ok' => '1'])->assertRedirect(route('plan.investments.activity'));
        $this->assertFalse(DB::table('investment_activities')->where('id', $dividend)->exists());
        $this->assertSame(Reconciliation::FINISHED, $statement->refresh()->state);
    }

    public function test_activity_goes_in_an_investment_account_only(): void
    {
        $checking = $this->account('Everyday Checking', AccountKind::Checking, '100.00', '2026-01-31');

        $this->send('interest', ['account' => $checking->id, 'date' => '2026-09-30', 'amount' => '1.00'])
            ->assertSessionHasErrors(['account' => 'Everyday Checking is not an investment account. Choose a brokerage, retirement, crypto exchange or crypto wallet account.']);

        $this->expectExceptionMessage('Everyday Checking is of the Checking kind.');
        app(ActivityService::class)->add(['account_id' => $checking->id, 'kind' => 'interest', 'date' => '2026-09-30', 'amount_minor' => 100]);
    }
}
