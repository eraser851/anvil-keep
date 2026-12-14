<?php

namespace Tests\Feature\Screens;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Category;
use App\Models\Transaction;
use App\Money\Money;
use App\Money\Price;
use DOMElement;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Every error under a field is tied to it, as on Anvil Books' pages (Books 0.5,
 * plan R8; the shared field component does the same): the message has an id, the
 * field names it in aria-describedby and is aria-invalid (a group of radio buttons
 * names it on its fieldset), and every field marked aria-invalid names a message
 * that is on the page. Each of Keep's own forms is sent with wrong answers and
 * shown again with its errors.
 */
class ErrorsTiedToFieldsTest extends TestCase
{
    use LoadsTheSample;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_every_form_ties_its_errors_to_their_fields(): void
    {
        $this->loadTheSample();
        $checking = $this->sampleAccount('Everyday Checking');
        $savings = $this->sampleAccount('Joint Savings');
        $groceries = Transaction::query()->where('account_id', $checking->id)->where('amount_minor', '<', 0)->whereNull('transfer_peer_id')->whereDoesntHave('splits')->orderByDesc('date')->firstOrFail();
        $costco = Transaction::query()->whereHas('splits')->orderByDesc('date')->firstOrFail();
        $category = Category::query()->orderBy('id')->firstOrFail();
        // Keep 0.5, step 8: an investment account and a security for the activity form.
        $brokerage = app(AccountService::class)->add('Brokerage', AccountKind::Brokerage, Money::of('100'), '2026-09-30');
        $security = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);

        $cases = [
            'an account' => [route('accounts.edit', $checking), 'put', route('accounts.update', $checking), ['name' => 'Everyday Checking', 'kind' => 'nope'], ['field-kind']],
            'a bill' => [route('bills.create'), 'post', route('bills.store'), ['name' => 'Gym', 'kind' => 'transfer', 'account' => '', 'transfer' => '', 'rhythm' => 'monthly', 'amount' => 'lots', 'next' => '2026-11-04'], ['b-account']],
            "a bill's amount" => [route('bills.create'), 'post', route('bills.store'), ['name' => 'Gym', 'kind' => 'bill', 'account' => $checking->id, 'rhythm' => 'monthly', 'amount' => 'lots', 'next' => '2026-11-04'], ['b-amount']],
            'a rule' => [route('rules.create'), 'post', route('rules.store'), ['name' => 'Coffee', 'match_field' => 'payee', 'match_op' => 'is', 'match_text' => 'Blue Bottle', 'amount_min' => 'lots', 'amount_max' => 'more', 'set_category' => $category->id], ['r-min']],
            "a rule's top amount" => [route('rules.create'), 'post', route('rules.store'), ['name' => 'Coffee', 'match_field' => 'payee', 'match_op' => 'is', 'match_text' => 'Blue Bottle', 'amount_min' => '2.00', 'amount_max' => 'more', 'set_category' => $category->id], ['r-max']],
            'a transaction' => [route('transactions.create'), 'post', route('transactions.store'), ['account' => '', 'date' => '2026-10-27', 'direction' => 'sideways', 'amount' => '', 'payee' => '', 'category' => '999999'], ['t-account']],
            "a transaction's amount" => [route('transactions.create'), 'post', route('transactions.store'), ['account' => $checking->id, 'date' => '2026-10-27', 'direction' => 'out', 'amount' => 'lots', 'payee' => 'Corner Store'], ['t-amount']],
            'a transfer' => [route('transfers.create'), 'post', route('transfers.store'), ['from' => '', 'to' => '', 'date' => '2026-10-27', 'amount' => ''], ['tr-from', 'tr-to']],
            "a transfer's amount" => [route('transfers.create'), 'post', route('transfers.store'), ['from' => $checking->id, 'to' => $savings->id, 'date' => '2026-10-27', 'amount' => 'lots'], ['tr-amount']],
            'marking a transfer' => [route('transactions.transfer', [$groceries, 'to' => $savings->id]), 'post', route('transactions.transfer.store', $groceries), ['to' => $savings->id, 'other' => 'neither'], []],
            'rebalancing a split' => [route('transactions.rebalance', [$costco, 'amount' => '231.58', 'direction' => 'out']), 'post', route('transactions.rebalance.store', $costco), ['amount' => 'lots', 'direction' => 'out', 'how' => 'manual'], ['t-amount']],
            'categorizing nothing' => [route('spending'), 'post', route('spending.categorize'), ['back' => route('spending'), 'category' => $category->id], []],
            'an investment sale' => [route('plan.investments.activity.form', 'sell'), 'post', route('plan.investments.activity.store', 'sell'), ['account' => $brokerage->id, 'date' => '2026-10-20', 'security' => $security->id, 'quantity' => '1.1234567', 'total' => '', 'action' => 'save'], ['field-quantity', 'field-total']],
            'a split' => [route('plan.investments.activity.form', 'split'), 'post', route('plan.investments.activity.store', 'split'), ['account' => '', 'date' => '', 'security' => '', 'ratio_new' => '0', 'ratio_old' => 'x', 'action' => 'save'], ['field-account', 'field-date', 'field-security', 'field-ratio-new', 'field-ratio-old']],
            'a transfer of a coin' => [route('plan.investments.activity.form', 'transfer'), 'post', route('plan.investments.activity.store', 'transfer'), ['account' => $brokerage->id, 'to' => $brokerage->id, 'date' => '2026-10-20', 'security' => $security->id, 'quantity' => '2', 'fee_quantity' => '0.1', 'action' => 'save'], ['field-to', 'field-fee-value']],
            'a security' => [route('plan.investments.securities.create'), 'post', route('plan.investments.securities.store'), ['symbol' => 'qrtz', 'name' => '', 'type' => 'stock', 'scale' => '40'], ['field-symbol', 'field-name', 'field-scale']],
            // Keep 0.5, step 9: a price by hand, one per security per day; a price file and its columns.
            'a price' => [route('plan.investments.prices'), 'post', route('plan.investments.prices.store'), ['security' => '', 'date' => '', 'price' => '1.0000000000001'], ['field-security', 'field-date', 'field-price']],
            'a price on a day that has one' => [route('plan.investments.prices'), 'post', route('plan.investments.prices.store'), ['security' => $security->id, 'date' => '2026-10-31', 'price' => '62.30'], ['field-date']],
            'a price file' => [route('plan.investments.prices.import', ['kind' => 'positions']), 'post', route('plan.investments.prices.import.upload'), ['kind' => 'positions', 'account' => $checking->id, 'date' => ''], ['pi-file', 'field-account', 'field-date']],
            // Keep 0.5, step 10: an activity file, with no account and no file.
            'holdings on a day that is not real' => [route('plan.investments.gains.unrealized'), 'get', route('plan.investments.gains.unrealized', ['date' => '2026-02-30']), [], ['field-date']],
            'an activity file' => [route('plan.investments.activity.import'), 'post', route('plan.investments.activity.import.upload'), ['account' => ''], ['ia-file', 'field-account']],
            'budget setup' => [route('budget.setup', ['month' => '2026-11']), 'post', route('budget.setup.store'), ['month' => '2026-11', 'amount' => [$this->firstBudgetCategory() => 'lots']], []],
        ];

        app(Prices::class)->add($security->id, '2026-10-31', Price::of('62.30'));

        foreach ($cases as $where => [$page, $method, $action, $data, $fields]) {
            $this->from($page)->{$method}($action, $data)->assertRedirect();
            $response = $this->get($page);
            $this->assertSame(200, $response->getStatusCode(), "{$where}: {$page} answered {$response->getStatusCode()} ".$response->headers->get('Location'));
            $html = $response->getContent();
            $shown = $this->assertErrorsAreTied($html, $where);

            $this->assertGreaterThan(0, $shown, "{$where}: no error under any field");

            foreach ($fields as $id) {
                $this->assertStringContainsString('id="'.$id.'-error"', $html, "{$where}: {$id} shows no error");
            }
        }

        $this->assertSame($checking->id, $this->sampleAccount('Everyday Checking')->id, 'Nothing was saved.');
    }

    private function firstBudgetCategory(): int
    {
        $html = $this->get(route('budget.setup', ['month' => '2026-11']))->getContent();
        preg_match('/name="amount\[(\d+)\]"/', $html, $match);
        $this->assertNotEmpty($match, 'Budget setup shows no amounts.');

        return (int) $match[1];
    }

    /** Checks the page's errors and returns how many there are under fields. */
    private function assertErrorsAreTied(string $html, string $where): int
    {
        $xpath = $this->xpath($this->htmlDocument($html));
        $describers = [];

        foreach ($xpath->query('//*[@aria-describedby]') as $element) {
            assert($element instanceof DOMElement);
            foreach (preg_split('/\s+/', trim($element->getAttribute('aria-describedby'))) ?: [] as $id) {
                $describers[$id][] = $element;
            }
        }

        $errors = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " error ")]');
        $ids = [];

        foreach ($errors as $error) {
            assert($error instanceof DOMElement);
            $text = trim($error->textContent);
            $id = $error->getAttribute('id');
            $this->assertNotSame('', $id, "{$where}: the error \"{$text}\" has no id");
            $this->assertArrayHasKey($id, $describers, "{$where}: no field names #{$id} (\"{$text}\")");
            $ids[] = $id;

            foreach ($describers[$id] as $owner) {
                $plainField = in_array($owner->nodeName, ['input', 'select', 'textarea'], true) && ! in_array($owner->getAttribute('type'), ['radio', 'checkbox'], true);

                if ($plainField) {
                    $this->assertSame('true', $owner->getAttribute('aria-invalid'), "{$where}: #{$owner->getAttribute('id')} names #{$id} but is not aria-invalid");
                }
            }
        }

        foreach ($xpath->query('//*[@aria-invalid="true"]') as $control) {
            assert($control instanceof DOMElement);
            $named = array_intersect(preg_split('/\s+/', trim($control->getAttribute('aria-describedby'))) ?: [], $ids);
            $this->assertNotEmpty($named, "{$where}: #{$control->getAttribute('id')} is aria-invalid but names no error on the page");
        }

        return count($ids);
    }
}
