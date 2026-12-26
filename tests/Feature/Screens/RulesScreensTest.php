<?php

namespace Tests\Feature\Screens;

use App\History\Action;
use App\History\History;
use App\Models\Import;
use App\Models\Rule;
use App\Models\Transaction;
use App\Money\Money;
use App\Transactions\TransactionService;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * Rules that learn, tidy names and transfers found on import (Keep 0.2, plan
 * decisions V5 to V7; mockups rule-offer, rules and import-review). The plan's
 * "Done when": a payee categorized by hand is offered as a rule; once
 * accepted, the next import categorizes it, and "apply to past" changes only
 * what it may.
 */
class RulesScreensTest extends TestCase
{
    use BuildsTheHousehold;
    use ParsesHtml;
    use RunsOnEngines;

    private const HEADER = '"Transaction Date","Posted Date","Description","Debit","Credit","Balance","Check Number","Memo"';

    public function test_a_payee_categorized_by_hand_becomes_a_rule_the_next_import_uses(): void
    {
        $this->buildTheHousehold();
        $chk = $this->accounts['chk'];
        $dining = $this->category('Food › Dining out');
        $fun = $this->category('Fun › Entertainment');

        // Two more coffees come in, before any rule.
        $this->at('2026-10-25 08:00');
        $this->importCsv('northfield-coffee-1.csv', [
            ['10/25/2026', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0511', '6.75', ''],
            ['10/25/2026', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0512', '4.50', ''],
        ]);
        [$first, $second] = Transaction::query()->where('bank_text', 'like', 'SQ *BLUE BOTTLE%')->where('date', '2026-10-25')->orderBy('id')->get()->all();
        $this->assertSame(['Blue Bottle Coffee', Transaction::BY_TIDY], [$first->payee, $first->payeeSetBy()]);

        // One of them is yours: Entertainment, by hand.
        app(TransactionService::class)->edit($second, ['category_id' => $fun->id]);

        // October 21's coffee, categorized by hand: Keep offers a rule (VM12).
        $october = Transaction::query()->where('bank_text', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423')->sole();
        $this->put(route('transactions.update', $october), [
            'account' => $chk->id, 'date' => '2026-10-21', 'direction' => 'out', 'amount' => '6.75',
            'payee' => 'Blue Bottle Coffee', 'category' => $dining->id, 'memo' => '',
        ])->assertRedirect(route('transactions.edit', $october));

        $this->get(route('transactions.edit', $october))->assertOk()
            ->assertSee('Do this for every Blue Bottle Coffee?')
            ->assertSee('A rule would set the category to <strong>Food › Dining out</strong> whenever the payee is <q>Blue Bottle Coffee</q> (the bank writes <q>SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423</q>).', false)
            ->assertSee('2 other transactions match, from Oct 25, 2026. 1 needs a category; all 2 still show the bank\'s name.', false)
            ->assertSee('Also apply it to those 2: give the 1 that need one Food › Dining out')
            ->assertSee('Make it a rule');
        $this->assertSame(0, Rule::query()->count(), 'nothing becomes a rule until you say so');

        // The offer's own form: make it a rule, and apply it to the past.
        $this->post(route('rules.store'), [
            'back' => route('transactions.edit', $october), 'name' => 'Blue Bottle Coffee', 'match_field' => Rule::PAYEE, 'match_op' => Rule::IS,
            'match_text' => 'Blue Bottle Coffee', 'set_payee' => '', 'set_category' => $dining->id, 'apply_past' => '1',
        ])->assertRedirect(route('transactions.edit', $october))->assertSessionHas('status', 'Made the rule Blue Bottle Coffee.');

        $rule = Rule::query()->sole();
        $this->assertSame([$dining->id, Transaction::BY_RULE, $rule->id], [$first->refresh()->category_id, $first->categorySetBy(), $first->category_rule_id]);
        $this->assertSame([$fun->id, Transaction::BY_YOU], [$second->refresh()->category_id, $second->categorySetBy()], 'your own choice stays');
        $this->assertSame(Action::TRANSACTION_BY_RULE, History::of('transaction', $first->id)->first()->action);
        $this->assertSame(['category' => 'Blue Bottle Coffee'], History::of('transaction', $first->id)->first()->new_values['rules']);

        // The next import: categorized by the rule, shown "By rule" in the review; a transfer suggested.
        $visa = $this->accounts['visa'];
        app(TransactionService::class)->add($visa, '2026-10-27', Money::of('120.00'), 'Payment, thank you');
        $this->at('2026-10-27 09:00');
        $token = $this->upload([
            ['10/26/2026', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0613', '5.25', ''],
            ['10/26/2026', 'LAKESHORE BANK CC PAYMENT ONLINE PMT', '120.00', ''],
        ]);
        $paymentLine = 3;

        $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSeeInOrder(['Blue Bottle Coffee', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0613', 'selected>Dining out</option>', 'Set by a rule'], false)
            ->assertSeeInOrder(['Lakeshore Bank CC', 'LAKESHORE BANK CC PAYMENT ONLINE PMT', 'Transfer: link with Travel Rewards Visa', '+$120.00 on Oct 27'])
            ->assertSee('Rules set 1 category')
            ->assertSee('1 transfer is suggested, not ticked.')
            ->assertDontSee('name="link['.$paymentLine.']" value="'.$visa->id.'" checked', false);

        $visaSide = Transaction::query()->where('account_id', $visa->id)->where('date', '2026-10-27')->sole();
        $this->post(route('imports.pending.commit', $token), ['link' => [$paymentLine => $visaSide->id]])->assertSessionHasNoErrors();

        $coffee = Transaction::query()->where('bank_text', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0613')->sole();
        $this->assertSame([$dining->id, Transaction::BY_RULE], [$coffee->category_id, $coffee->categorySetBy()]);
        $payment = Transaction::query()->where('bank_text', 'LAKESHORE BANK CC PAYMENT ONLINE PMT')->where('date', '2026-10-26')->sole();
        $this->assertSame($visaSide->id, $payment->transfer_peer_id);

        // Spending › Rules shows it, with what it set.
        $this->get(route('rules.index'))->assertOk()
            ->assertSeeInOrder(['1', 'Blue Bottle Coffee', 'When the payee is <q>Blue Bottle Coffee</q>: set the category to <strong>Food › Dining out</strong>.', 'Set 2 transactions in the last 12 months.'], false);
        $this->get(route('spending', ['rule' => $rule->id, 'month' => 'all']))->assertOk()->assertSee('What the rule Blue Bottle Coffee set.')->assertSee('Showing all 2.');
    }

    public function test_rules_run_in_order_turn_off_move_and_a_transfer_rule_links_on_import(): void
    {
        $this->buildTheHousehold();
        $chk = $this->accounts['chk'];
        $car = $this->accounts['car'];

        $this->post(route('rules.store'), ['name' => 'Car loan', 'match_field' => Rule::BANK, 'match_op' => Rule::STARTS_WITH, 'match_text' => 'NORTHFIELD LOAN PMT', 'account' => $chk->id, 'set_transfer' => $car->id, 'enabled' => '1'])->assertRedirect(route('rules.index'));
        $this->post(route('rules.store'), ['name' => 'Coffee', 'match_field' => Rule::PAYEE, 'match_op' => Rule::CONTAINS, 'match_text' => 'coffee', 'set_category' => $this->category('Food › Dining out')->id, 'enabled' => '1']);
        $this->post(route('rules.store'), ['name' => 'Peets', 'match_field' => Rule::PAYEE, 'match_op' => Rule::IS, 'match_text' => 'Peets Coffee', 'set_payee' => "Peet's", 'set_category' => $this->category('Fun › Entertainment')->id, 'enabled' => '1']);
        [$loan, $coffee, $peets] = Rule::query()->orderBy('position')->get()->all();

        $this->get(route('rules.index'))->assertSeeInOrder(['Car loan', 'mark it as a transfer to <strong>Car loan</strong>', 'Coffee', 'Peets'], false);

        // Peets moves up above Coffee: it wins the category now. Coffee turned off keeps its place.
        $this->post(route('rules.move', $peets), ['direction' => 'up'])->assertRedirect(route('rules.index'));
        $this->post(route('rules.toggle', $coffee))->assertRedirect(route('rules.index'));
        $this->assertSame([1, 2, 3, false], [$loan->refresh()->position, $peets->refresh()->position, $coffee->refresh()->position, $coffee->enabled]);
        $this->get(route('rules.index'))->assertSee('Off: it sets nothing until you turn it on.');

        $this->at('2026-11-14 09:00');
        $this->importCsv('northfield-november.csv', [
            ['11/02/2026', 'PEETS COFFEE 0412 OAKLAND CA', '5.40', ''],
            ['11/14/2026', 'NORTHFIELD LOAN PMT 5508', '389.47', ''],
        ]);

        $peetsRow = Transaction::query()->where('bank_text', 'PEETS COFFEE 0412 OAKLAND CA')->where('date', '2026-11-02')->sole();
        $this->assertSame(["Peet's", 'Fun › Entertainment', Transaction::BY_RULE], [$peetsRow->payee, $peetsRow->category->label(), $peetsRow->payeeSetBy()]);

        $loanRow = Transaction::query()->where('bank_text', 'NORTHFIELD LOAN PMT 5508')->where('date', '2026-11-14')->sole();
        $this->assertTrue($loanRow->isTransfer());
        $this->assertSame([$car->id, Transaction::OTHER_SIDE, $loan->id], [$loanRow->peer->account_id, $loanRow->peer->source, $loanRow->transfer_rule_id]);

        // "Apply to past" previews, then changes only what may change.
        $this->get(route('rules.apply'))->assertOk()->assertSee('would change');
        $this->post(route('rules.apply.store'))->assertRedirect(route('rules.index'));

        // Deleting a rule leaves what it set.
        $this->delete(route('rules.destroy', $peets))->assertRedirect(route('rules.index'));
        $this->assertSame("Peet's", $peetsRow->refresh()->payee);
        $this->assertNull($peetsRow->payee_rule_id);
    }

    public function test_change_the_order_shows_up_and_down_in_place_of_edit_and_turn_off(): void
    {
        $users = HouseholdRoles::make();
        $this->actingAs($users['dana']);
        $add = fn (string $name) => $this->post(route('rules.store'), ['name' => $name, 'match_field' => Rule::PAYEE, 'match_op' => Rule::IS, 'match_text' => $name, 'set_payee' => $name.' tidied', 'enabled' => '1'])->assertRedirect(route('rules.index'));
        $see = function (array $query = []): array {
            $x = $this->xpath($this->htmlDocument($this->get(route('rules.index', $query))->assertOk()->getContent()));
            $texts = static fn (string $q, $in = null): array => array_map(static fn ($n): string => trim(preg_replace('/\s+/', ' ', $n->textContent)), iterator_to_array($x->query($q, $in)));
            $rows = [];
            foreach ($x->query('//div[contains(@class, "row-actions")]') as $row) {
                $rows[] = $texts('.//a | .//button', $row);
            }

            return [$texts('//header//a[contains(@class, "button")] | //div[contains(@class, "page-actions")]//a'), $rows, $x];
        };

        // One rule: nothing to put in order, and the address alone does not offer it.
        $add('First');
        $this->assertSame([['Edit First', 'Turn off First']], $see()[1]);
        $this->assertSame([['Edit First', 'Turn off First']], $see(['order' => 1])[1]);
        $this->get(route('rules.index'))->assertDontSee('Change the order');

        $add('Second');
        $add('Third');
        [, $rows, $x] = $see();
        $this->assertSame([['Edit First', 'Turn off First'], ['Edit Second', 'Turn off Second'], ['Edit Third', 'Turn off Third']], $rows);
        $this->assertSame(1, $x->query('//a[@href="'.route('rules.index', ['order' => 1]).'"][normalize-space()="Change the order"]')->length);
        $this->assertSame(0, $x->query('//a[normalize-space()="Done"]')->length);

        // The order view: Up and Down only, no Up on the first, no Down on the last, and Done.
        [, $rows, $x] = $see(['order' => 1]);
        $this->assertSame([['Down: move First down'], ['Up: move Second up', 'Down: move Second down'], ['Up: move Third up']], $rows);
        $this->assertSame(1, $x->query('//a[@href="'.route('rules.index').'"][normalize-space()="Done"]')->length);
        $this->assertSame(0, $x->query('//a[normalize-space()="Change the order"]')->length);
        $this->assertSame(4, $x->query('//form[contains(@action, "/move")]/input[@name="order"][@value="1"]')->length);

        // A move goes back to the order view and says where the rule stands.
        $third = Rule::query()->where('name', 'Third')->sole();
        $this->post(route('rules.move', $third), ['direction' => 'up', 'order' => '1'])->assertRedirect(route('rules.index', ['order' => 1]))
            ->assertSessionHas('status', 'Moved Third up.')->assertSessionHas('status_detail', 'It is now number 2 of 3.');
        $this->get(route('rules.index', ['order' => 1]))->assertSeeInOrder(['Moved Third up.', 'It is now number 2 of 3.']);
        $this->assertSame([['Down: move First down'], ['Up: move Third up', 'Down: move Third down'], ['Up: move Second up']], $see(['order' => 1])[1]);

        // Someone who may only look is offered neither, whatever the address says.
        $this->actingAs($users['sam']);
        $this->assertSame([[], [], []], $see(['order' => 1])[1]);
        $this->get(route('rules.index', ['order' => 1]))->assertDontSee('Change the order')->assertDontSee('>Done<', false);
    }

    public function test_categorizing_many_of_one_payee_at_once_offers_a_rule_too(): void
    {
        $this->buildTheHousehold();
        $blue = Transaction::query()->where('payee', 'Blue Bottle Coffee')->sole();
        $back = route('spending', ['category' => 'none']);

        $this->post(route('spending.categorize'), ['picked' => [$blue->id], 'category' => $this->category('Food › Dining out')->id, 'back' => $back])
            ->assertRedirect($back)
            ->assertSessionHas('rule_offer', ['transaction' => $blue->id, 'payee' => false, 'category' => true]);

        $this->get($back)->assertOk()->assertSee('Do this for every Blue Bottle Coffee?')->assertSee('No other transaction matches yet.');
        $this->get($back)->assertDontSee('Do this for every Blue Bottle Coffee?', 'the offer shows once');
    }

    public function test_tidy_names_can_be_turned_off_and_existing_payees_tidied_on_request(): void
    {
        $this->buildTheHousehold();

        $this->post(route('settings.payees'), ['tidy' => '0'])->assertRedirect(route('imports.index'));
        $this->at('2026-10-25 08:00');
        $this->importCsv('northfield-raw.csv', [['10/25/2026', 'STARBUCKS STORE 08812 OAKLAND CA', '4.10', '']]);
        $raw = Transaction::query()->where('date', '2026-10-25')->where('bank_text', 'STARBUCKS STORE 08812 OAKLAND CA')->sole();
        $this->assertSame(['STARBUCKS STORE 08812 OAKLAND CA', Transaction::BY_BANK], [$raw->payee, $raw->payeeSetBy()]);

        $this->get(route('settings'))->assertSee('href="'.route('imports.index').'#payees-title"', false)->assertSee('Tidy payee names: off.');
        $this->get(route('imports.index'))->assertSee('id="payees-title">Tidy payee names</h2>', false)->assertSee('1 transaction still shows the bank\'s text as the payee.', false);
        $this->post(route('settings.payees.tidy'))->assertRedirect(route('imports.index'))->assertSessionHas('status', 'Tidied 1 payee.');
        $this->assertSame(['Starbucks', Transaction::BY_TIDY], [$raw->refresh()->payee, $raw->payeeSetBy()]);
        $this->assertSame('Costco', Transaction::query()->where('payee', 'Costco')->sole()->payee, 'a name you gave stays');
    }

    // ---------------------------------------------------------------------

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $rows date, text, debit, credit */
    private function csv(array $rows): string
    {
        $lines = [self::HEADER];

        foreach ($rows as [$date, $text, $debit, $credit]) {
            $lines[] = '"'.$date.'","'.$date.'","'.$text.'","'.$debit.'","'.$credit.'","1000.00","",""';
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $rows */
    private function importCsv(string $name, array $rows): Import
    {
        $token = $this->upload($rows, $name);
        $this->post(route('imports.pending.commit', $token))->assertSessionHasNoErrors();

        return Import::query()->orderByDesc('id')->firstOrFail();
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $rows */
    private function upload(array $rows, string $name = 'northfield-checking-oct-26.csv'): string
    {
        $response = $this->post(route('imports.upload'), ['file' => UploadedFile::fake()->createWithContent($name, $this->csv($rows)), 'account' => (string) $this->accounts['chk']->id]);
        $response->assertSessionHasNoErrors()->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertMatchesRegularExpression('#/imports/pending/[0-9a-f]{32}/review$#', $location);

        return (string) preg_replace('#^.*/imports/pending/([0-9a-f]{32})/.*$#', '$1', $location);
    }
}
