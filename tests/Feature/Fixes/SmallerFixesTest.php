<?php

namespace Tests\Feature\Fixes;

use App\Budget\BudgetService;
use App\Imports\ImportRequest;
use App\Imports\Ofx\OfxReader;
use App\Imports\PendingImports;
use App\Imports\RowStatus;
use App\Models\RecurringItem;
use App\Models\Transaction;
use App\Money\Money;
use App\Recurring\RecurringService;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, the smaller fixes of A.10, each shown failing on 0.2 first.
 */
class SmallerFixesTest extends TestCase
{
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_the_split_lines_show_the_installs_currency(): void
    {
        config(['keep.currency' => 'EUR']);
        $groceries = $this->starter('Food › Groceries');
        $shop = $this->typed($this->account(), '2026-03-04', '-21.50', 'Marché', $groceries);

        $this->get(route('transactions.split', $shop))->assertOk()
            ->assertSee('<span class="money-prefix" aria-hidden="true">€</span>', false)
            ->assertSee('Left to split: <strong>€0.00</strong>', false)
            ->assertSee('data-currency-symbol="€"', false)
            ->assertSee('data-currency-digits="2"', false)
            ->assertDontSee('<span class="money-prefix" aria-hidden="true">$</span>', false);

        // The page script writes what the page gives it, not a dollar sign of its own.
        $script = (string) file_get_contents(resource_path('js/keep.js'));
        $this->assertStringNotContainsString('`$${', $script);
        $this->assertStringNotContainsString("'\$0.00'", $script);
    }

    public function test_a_twenty_digit_amount_gets_a_message_not_an_error_page(): void
    {
        $account = $this->account();

        $this->post(route('transactions.store'), ['account' => $account->id, 'date' => '2026-03-04', 'direction' => 'out', 'amount' => '12345678901234567890', 'payee' => 'Too much'])
            ->assertSessionHasErrors(['amount']);
        $this->assertSame(0, Transaction::query()->count());

        $this->get(route('spending', ['q' => '12345678901234567890']))->assertOk();
    }

    public function test_search_finds_accented_capitals_on_every_engine(): void
    {
        $this->typed($this->account(), '2026-03-04', '-21.50', 'ÉPICERIE LAFLEUR');

        $this->get(route('spending', ['q' => 'épicerie', 'month' => 'all']))->assertOk()->assertSee('ÉPICERIE LAFLEUR');
        $this->get(route('spending', ['q' => 'Épicerie', 'month' => 'all']))->assertOk()->assertSee('ÉPICERIE LAFLEUR');
    }

    public function test_a_payee_with_a_bar_can_be_confirmed(): void
    {
        $account = $this->account(on: now()->subMonths(6)->startOfMonth()->subDay()->format('Y-m-d'));

        foreach ([4, 3, 2, 1] as $back) {
            $this->typed($account, now()->subMonths($back)->startOfMonth()->addDays(9)->format('Y-m-d'), '-25.00', 'Pine|Oak Gym');
        }

        $this->post(route('recurring.confirm'), ['payee' => 'Pine|Oak Gym', 'direction' => 'out'])->assertSessionHasNoErrors();
        $this->assertSame('Pine|Oak Gym', RecurringItem::query()->sole()->payee);
    }

    public function test_an_ofx_name_in_cdata_is_read(): void
    {
        $file = (new OfxReader)->read('<?xml version="1.0"?><?OFX OFXHEADER="200" VERSION="220"?>'
            .'<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>USD</CURDEF><BANKACCTFROM><BANKID>1</BANKID><ACCTID>0000-0000-1234</ACCTID><ACCTTYPE>CHECKING</ACCTTYPE></BANKACCTFROM>'
            .'<BANKTRANLIST><DTSTART>20260301</DTSTART><DTEND>20260331</DTEND>'
            .'<STMTTRN><TRNTYPE>DEBIT</TRNTYPE><DTPOSTED>20260304</DTPOSTED><TRNAMT>-8.25</TRNAMT><FITID>Q1</FITID><NAME><![CDATA[BAKER & SONS <MAIN ST>]]></NAME><MEMO><![CDATA[Bread]]></MEMO></STMTTRN>'
            .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>');

        $row = $file->statements[0]->rows[0];
        $this->assertSame(['BAKER & SONS <MAIN ST>', 'Bread'], [$row->bankText, $row->memo]);
    }

    public function test_a_bank_id_in_other_letters_is_the_same_id_on_every_engine(): void
    {
        $account = $this->account();
        $this->imports()->commit($this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'abc-1']]));

        $same = $this->imports()->preview($this->ofx($account, [['2026-03-02', '-12.50', 'CORNER CAFE', 'ABC-1']]))->statements[0]->rows[0];
        $this->assertSame(RowStatus::ALREADY, $same->status);

        $this->imports()->commit($this->ofx($account, [['2026-04-02', '-12.50', 'CORNER CAFE', 'ABC-1']]));
        $this->assertSame(['abc-1', 'ABC-1#2'], Transaction::query()->orderBy('id')->pluck('fitid')->all());
    }

    public function test_a_month_with_a_zero_budget_still_carries_a_rollover(): void
    {
        $fun = $this->starter('Fun › Entertainment');
        $account = $this->account();
        $budget = app(BudgetService::class);
        $budget->setAmounts('2026-02', [$fun->id => Money::of('100')]);
        $budget->setRollover($fun, true);
        $budget->setAmounts('2026-03', [$fun->id => null]);
        $budget->setAmounts('2026-04', [$fun->id => Money::of('100')]);
        $this->typed($account, '2026-02-10', '-40.00', 'Cinema', $fun);
        $this->typed($account, '2026-03-10', '-10.00', 'Cinema', $fun);

        $march = app(BudgetService::class)->month('2026-03')->line('Fun › Entertainment');
        $this->assertNotNull($march, 'March has no line for a rollover category with money carried in.');
        $this->assertSame(['$0.00', '$60.00', '$10.00', '$50.00'], [$march->budgeted->format(), $march->carriedIn->format(), $march->spent->format(), $march->left->format()]);

        $april = app(BudgetService::class)->month('2026-04')->line('Fun › Entertainment');
        $this->assertSame(['$50.00', '$150.00'], [$april->carriedIn->format(), $april->available->format()]);
    }

    public function test_moving_a_transaction_onto_a_bank_id_already_in_that_account_is_refused_plainly(): void
    {
        $main = $this->account('Main checking');
        $other = $this->account('Other checking');
        $this->imports()->commit($this->ofx($main, [['2026-03-02', '-12.50', 'CORNER CAFE', 'X1']]));
        $this->imports()->commit(new ImportRequest('other.ofx', $this->ofx($other, [['2026-03-02', '-12.50', 'CORNER CAFE', 'X1']])->bytes, $other->id));
        $moving = Transaction::query()->where('account_id', $other->id)->sole();

        $this->put(route('transactions.update', $moving), [
            'account' => $main->id, 'date' => '2026-03-02', 'direction' => 'out', 'amount' => '12.50', 'payee' => $moving->payee, 'memo' => '',
        ])->assertSessionHasErrors(['form']);
        $this->assertSame($other->id, $moving->refresh()->account_id);
    }

    public function test_subscriptions_show_the_name_plainly_and_head_every_column(): void
    {
        $account = $this->account();
        app(RecurringService::class)->add(['name' => 'Streambox', 'kind' => RecurringItem::SUBSCRIPTION, 'account_id' => $account->id, 'rhythm' => 'monthly', 'amount' => Money::of('9.99'), 'next_date' => '2026-12-04']);

        $html = $this->get(route('subscriptions'))->assertOk()->getContent();
        $xpath = $this->xpath($this->htmlDocument($html));

        $table = $xpath->query('//table[.//caption[contains(., "Active subscriptions")]]')->item(0);
        $this->assertNotNull($table);
        $this->assertStringNotContainsString('quiet-head', (string) $table->getAttribute('class'), 'The column headings are hidden.');
        $name = $xpath->query('.//tbody//th[@scope="row"]', $table)->item(0);
        $this->assertStringContainsString('row-name', (string) $name->getAttribute('class'));
        $this->assertMatchesRegularExpression('/\.row-name\s*\{[^}]*text-transform:\s*none/', (string) file_get_contents(resource_path('css/keep.css')));
    }

    public function test_the_bulk_bar_never_says_none_selected(): void
    {
        $this->typed($this->account(), '2026-03-04', '-21.50', 'Corner market');

        $this->get(route('spending', ['month' => 'all']))->assertOk()
            ->assertSee('data-bulk-none="Tick transactions to sort them"', false)
            ->assertSee('data-bulk-none="Apply to the ticked ones"', false);

        $script = (string) file_get_contents(resource_path('js/keep.js'));
        $this->assertStringContainsString('data-bulk-none', $script);
    }

    public function test_the_csv_preview_box_can_be_scrolled_by_keyboard(): void
    {
        $account = $this->account();
        $token = app(PendingImports::class)->put('activity.csv', "Date,Description,Amount,Reference,Category,Card member,Location\n03/04/2026,CORNER CAFE,-12.50,R1,Food,DANA,Springvale\n", $account->id, 1);

        $html = $this->get(route('imports.pending.columns', $token))->assertOk()->getContent();
        $box = $this->xpath($this->htmlDocument($html))->query('//div[contains(@class, "scroll-box")]')->item(0);

        $this->assertNotNull($box);
        $this->assertSame(['0', 'region'], [$box->getAttribute('tabindex'), $box->getAttribute('role')]);
        $this->assertNotSame('', $box->getAttribute('aria-labelledby'));
    }
}
