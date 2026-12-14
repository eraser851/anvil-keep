<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\History\Action;
use App\Invest\ActivityService;
use App\Invest\HoldingMethods;
use App\Invest\LotMethod;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\Security;
use App\Models\Transaction;
use App\Money\Money;
use App\Support\KeepException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.5, step 8: the four investment account kinds and their
 * tax-advantaged tick (mockup YM31), an "Other" account changed to an
 * investment kind with its rows kept (the fixture's HSA), the securities
 * (plan section B: list, add, edit, delete), and how a holding's sales take
 * lots (section D).
 */
class SecuritiesAndAccountsTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00', 'UTC'));
    }

    public function test_the_four_investment_kinds_and_the_tax_advantaged_tick(): void
    {
        $this->assertSame(['brokerage', 'retirement', 'crypto_exchange', 'crypto_wallet'], array_map(fn (AccountKind $k) => $k->value, AccountKind::investment()));
        $this->assertSame([false, true, false, false], array_map(fn (AccountKind $k) => $k->taxAdvantagedByDefault(), AccountKind::investment()));
        $this->assertFalse(AccountKind::Other->isInvestment());

        $form = $this->get(route('accounts.create'))->assertOk();
        $doc = $this->xpath($this->htmlDocument($form->getContent()));
        $this->assertSame(['Banking', 'Investments'], array_map(fn ($g) => $g->getAttribute('label'), iterator_to_array($doc->query('//select[@name="kind"]/optgroup'))));
        $this->assertSame(['Brokerage', 'Retirement', 'Crypto exchange', 'Crypto wallet'], array_map(fn ($o) => $o->textContent, iterator_to_array($doc->query('//select[@name="kind"]/optgroup[@label="Investments"]/option'))));
        $this->assertSame(1, $doc->query('//option[@value="retirement"][@data-tax-default]')->length);
        $this->assertSame(1, $doc->query('//input[@type="checkbox"][@name="tax_advantaged"][@aria-describedby="field-tax-advantaged-help"]')->length);

        $base = ['opened_on' => '2025-10-31', 'opening' => '1000.00', 'opening_sign' => 'have'];
        $this->post(route('accounts.store'), $base + ['name' => 'Retirement IRA', 'kind' => 'retirement', 'tax_advantaged' => '1'])->assertRedirect();
        $this->post(route('accounts.store'), $base + ['name' => 'Harborview Brokerage', 'kind' => 'brokerage', 'tax_advantaged' => '0'])->assertRedirect();
        // Ticked on a banking kind, it is left off: the tick is for investment accounts.
        $this->post(route('accounts.store'), $base + ['name' => 'Everyday Checking', 'kind' => 'checking', 'tax_advantaged' => '1'])->assertRedirect();
        $this->assertSame(['Everyday Checking' => false, 'Harborview Brokerage' => false, 'Retirement IRA' => true], Account::query()->orderBy('name')->get()->mapWithKeys(fn (Account $a) => [$a->name => $a->tax_advantaged])->all());

        // Added in code with no tick given, a retirement account is tax-advantaged.
        $this->assertTrue(app(AccountService::class)->add('Old 401(k)', AccountKind::Retirement, Money::zero(), '2025-10-31')->tax_advantaged);

        // The investment account's pages carry the "not advice" line and its activity links; a checking account's don't.
        $ira = Account::query()->where('name', 'Retirement IRA')->sole();
        $this->get(route('accounts.show', $ira))->assertOk()->assertSee('It is not tax or investment advice.')->assertSee('Add investment activity');
        $this->get(route('accounts.edit', $ira))->assertOk()->assertSee('How sales take lots')->assertSee('It is not tax or investment advice.');
        $checking = Account::query()->where('name', 'Everyday Checking')->sole();
        $this->get(route('accounts.show', $checking))->assertOk()->assertDontSee('It is not tax or investment advice.')->assertDontSee('Add investment activity');
    }

    public function test_an_other_account_becomes_a_retirement_account_and_keeps_its_rows(): void
    {
        $hsa = $this->account('Health savings (HSA)', AccountKind::Other, '5000.00', '2025-10-31');
        $this->typed($hsa, '2026-02-01', '-120.00', 'Pharmacy');
        $rows = Transaction::query()->where('account_id', $hsa->id)->count();

        $this->put(route('accounts.update', $hsa), ['name' => $hsa->name, 'kind' => 'retirement', 'tax_advantaged' => '1', 'opened_on' => '2025-10-31', 'opening' => '5000.00', 'opening_sign' => 'have'])->assertRedirect();
        $hsa->refresh();
        $this->assertSame([AccountKind::Retirement, true], [$hsa->kind, $hsa->tax_advantaged]);
        $this->assertSame($rows, Transaction::query()->where('account_id', $hsa->id)->count());
        $entry = HistoryEntry::query()->where('subject_type', 'account')->where('subject_id', $hsa->id)->where('action', 'account.edited')->latest('id')->first();
        $this->assertSame(['kind' => 'other', 'tax_advantaged' => false], array_intersect_key($entry->old_values, ['kind' => 1, 'tax_advantaged' => 1]));

        // With activity, it stays an investment account, and it can't be deleted.
        $fund = app(Securities::class)->add('MWIDX', 'Meadowridge Index Fund', SecurityType::Fund);
        app(ActivityService::class)->add(['account_id' => $hsa->id, 'kind' => 'buy', 'date' => '2026-03-02', 'security_id' => $fund->id, 'quantity' => '10', 'amount_minor' => 50000, 'fee_minor' => 0]);
        $this->from(route('accounts.edit', $hsa))->put(route('accounts.update', $hsa), ['name' => $hsa->name, 'kind' => 'other', 'opened_on' => '2025-10-31', 'opening' => '5000.00', 'opening_sign' => 'have'])
            ->assertSessionHasErrors('form');
        $this->assertSame(AccountKind::Retirement, $hsa->refresh()->kind);
        // Between investment kinds it changes freely.
        app(AccountService::class)->update($hsa, ['kind' => AccountKind::Brokerage]);
        $this->assertSame(AccountKind::Brokerage, $hsa->refresh()->kind);
    }

    public function test_securities_are_listed_added_edited_and_deleted(): void
    {
        $this->get(route('plan.investments.securities'))->assertOk()->assertSee('No securities yet.');

        $this->post(route('plan.investments.securities.store'), ['symbol' => ' qrtz ', 'name' => 'Quartzline  Systems', 'type' => 'stock', 'scale' => ''])->assertRedirect(route('plan.investments.securities'));
        $qrtz = Security::query()->sole();
        $this->assertSame(['QRTZ', 'Quartzline Systems', SecurityType::Stock, 6], [$qrtz->symbol, $qrtz->name, $qrtz->type, $qrtz->scale]);
        $this->assertTrue(HistoryEntry::query()->where('action', Action::SECURITY_ADDED)->where('subject_id', $qrtz->id)->exists());

        $this->from(route('plan.investments.securities.create'))->post(route('plan.investments.securities.store'), ['symbol' => 'Qrtz', 'name' => 'Another', 'type' => 'stock'])
            ->assertSessionHasErrors(['symbol' => 'QRTZ is already the symbol of Quartzline Systems. Two accounts holding the same security share it.']);
        $this->from(route('plan.investments.securities.create'))->post(route('plan.investments.securities.store'), ['symbol' => 'BRK B', 'name' => '', 'type' => 'stock'])
            ->assertSessionHasErrors(['symbol', 'name']);
        $this->post(route('plan.investments.securities.store'), ['symbol' => 'ETH', 'name' => 'Ether', 'type' => 'crypto', 'scale' => '18'])->assertRedirect();

        $list = $this->get(route('plan.investments.securities'))->assertOk()->assertSeeInOrder(['ETH', 'Ether', 'Crypto', '18', 'QRTZ', 'Quartzline Systems', 'Stock', '6']);
        $doc = $this->xpath($this->htmlDocument($list->getContent()));
        $this->assertSame(1, $doc->query('//nav[@aria-label="Investments"]//a[@aria-current="page"][.="Securities"]')->length);

        // Its decimal places: raised with activity (each quantity written again), never lowered then.
        $brokerage = $this->account('Brokerage', AccountKind::Brokerage, '1000.00', '2025-10-31');
        $buy = app(ActivityService::class)->add(['account_id' => $brokerage->id, 'kind' => 'buy', 'date' => '2026-03-02', 'security_id' => $qrtz->id, 'quantity' => '1.5', 'amount_minor' => 9000, 'fee_minor' => 0]);
        $this->from(route('plan.investments.securities.edit', $qrtz))->put(route('plan.investments.securities.update', $qrtz), ['symbol' => 'QRTZ', 'name' => 'Quartzline Systems', 'type' => 'stock', 'scale' => '4'])
            ->assertSessionHasErrors('form');
        $this->put(route('plan.investments.securities.update', $qrtz), ['symbol' => 'QRTZ', 'name' => 'Quartzline Systems', 'type' => 'stock', 'scale' => '8'])->assertRedirect(route('plan.investments.securities'));
        $this->assertSame(8, $qrtz->refresh()->scale);
        $this->assertSame('1.50000000', DB::table('investment_activities')->where('id', $buy)->value('quantity'));
        $this->assertSame('1.50000000', DB::table('lots')->where('origin_activity_id', $buy)->value('quantity_open'));
        $edited = HistoryEntry::query()->where('action', Action::SECURITY_EDITED)->where('subject_id', $qrtz->id)->sole();
        $this->assertSame([['scale' => 6], ['scale' => 8]], [$edited->old_values, $edited->new_values]);
        $this->get(route('plan.investments.securities.edit', $qrtz))->assertOk()->assertSee('Decimal places changed from &quot;6&quot; to &quot;8&quot;.', false);

        // Deleting: refused while activity names it; one with nothing is deleted.
        $this->get(route('plan.investments.securities.delete', $qrtz))->assertOk()->assertSee('It can\'t be deleted', false);
        $this->delete(route('plan.investments.securities.destroy', $qrtz))->assertSessionHasErrors('form');
        $eth = Security::query()->where('symbol', 'ETH')->sole();
        $this->delete(route('plan.investments.securities.destroy', $eth))->assertRedirect(route('plan.investments.securities'));
        $this->assertNull(Security::query()->find($eth->id));
    }

    public function test_how_sales_take_lots_is_set_until_the_first_sale_fixes_it(): void
    {
        $brokerage = $this->account('Brokerage', AccountKind::Brokerage, '10000.00', '2025-10-31');
        $fund = app(Securities::class)->add('TGTM', 'Tallgrass Total Market ETF', SecurityType::Etf);
        $stock = app(Securities::class)->add('HLI', 'Harbor Lane Industries', SecurityType::Stock);
        $service = app(ActivityService::class);
        $service->add(['account_id' => $brokerage->id, 'kind' => 'buy', 'date' => '2026-01-05', 'security_id' => $fund->id, 'quantity' => '10', 'amount_minor' => 100000, 'fee_minor' => 0]);
        $service->add(['account_id' => $brokerage->id, 'kind' => 'buy', 'date' => '2026-02-05', 'security_id' => $fund->id, 'quantity' => '10', 'amount_minor' => 120000, 'fee_minor' => 0]);
        $service->add(['account_id' => $brokerage->id, 'kind' => 'buy', 'date' => '2026-01-05', 'security_id' => $stock->id, 'quantity' => '10', 'amount_minor' => 50000, 'fee_minor' => 0]);

        $page = $this->get(route('accounts.edit', $brokerage))->assertOk();
        $doc = $this->xpath($this->htmlDocument($page->getContent()));
        $this->assertSame(['fifo', 'chosen', 'average'], array_map(fn ($o) => $o->getAttribute('value'), iterator_to_array($doc->query('//select[@name="method['.$fund->id.']"]/option'))));
        $this->assertSame(['fifo', 'chosen'], array_map(fn ($o) => $o->getAttribute('value'), iterator_to_array($doc->query('//select[@name="method['.$stock->id.']"]/option'))), 'average cost for funds and ETFs only');

        $this->put(route('accounts.methods', $brokerage), ['method' => [$fund->id => 'average', $stock->id => 'fifo']])->assertRedirect(route('accounts.edit', $brokerage).'#methods');
        $this->assertSame(LotMethod::Average, HoldingMethods::of($brokerage->id, $fund->id));
        $this->assertTrue(HistoryEntry::query()->where('action', Action::HOLDING_METHOD_SET)->exists());
        $this->expectsRefusal(fn () => app(HoldingMethods::class)->set($brokerage, $stock, LotMethod::Average), 'Average cost is for funds and exchange-traded funds only. HLI is a stock.');

        // At average cost a sale takes the pooled basis: $2,200.00 for 20, $110.00 a share, so 5 are $550.00.
        $sale = $service->add(['account_id' => $brokerage->id, 'kind' => 'sell', 'date' => '2026-03-05', 'security_id' => $fund->id, 'quantity' => '5', 'amount_minor' => 60000, 'fee_minor' => 0]);
        $this->assertSame(55000, (int) DB::table('sale_pieces')->where('sale_activity_id', $sale)->sum('basis_minor'));
        $this->assertNotNull(DB::table('holding_methods')->where('account_id', $brokerage->id)->where('security_id', $fund->id)->value('fixed_at'), 'the first sale fixes it');
        $this->expectsRefusal(fn () => app(HoldingMethods::class)->set($brokerage, $fund, LotMethod::Fifo), 'TGTM in Brokerage has a sale, so its method stays average cost.');
        $this->get(route('accounts.edit', $brokerage))->assertSee('Fixed by its first sale here.');

        // Removing the sale frees it again.
        $service->remove($sale);
        $this->assertNull(DB::table('holding_methods')->where('account_id', $brokerage->id)->where('security_id', $fund->id)->value('fixed_at'));
        app(HoldingMethods::class)->set($brokerage, $fund, LotMethod::Fifo);
        $this->assertSame(0, DB::table('holding_methods')->count(), 'first in, first out is the default, with no row');
    }

    private function expectsRefusal(callable $action, string $start): void
    {
        try {
            $action();
            $this->fail('Expected a refusal: '.$start);
        } catch (KeepException $e) {
            $this->assertStringStartsWith($start, $e->getMessage());
        }
    }
}
