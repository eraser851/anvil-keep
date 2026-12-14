<?php

namespace Tests\Feature\Screens;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Budget\BudgetService;
use App\Invest\ActivityForm;
use App\Invest\ActivityService;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Import;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\Transaction;
use App\Money\Money;
use App\Money\Price;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\Support\LoadsTheSample;
use Tests\TestCase;

/**
 * Every one of Keep's screens, filled with the mockups' household, under the
 * strict Content Security Policy: no inline script, style block, style
 * attribute or event attribute, nothing from another site; and markup that a
 * screen reader can follow: every id once, every label naming a field that
 * exists, every form control labelled, every form that changes something
 * sent by POST with its token.
 */
class ScreensMarkupTest extends TestCase
{
    use BuildsTheHousehold;
    use LoadsTheSample;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_every_screen_with_the_household_in_it(): void
    {
        $this->buildTheHousehold();

        $costco = Transaction::query()->where('payee', 'Costco')->sole();
        $transfer = Transaction::query()->whereNotNull('transfer_peer_id')->where('amount_minor', '<', 0)->firstOrFail();
        $csv = Import::query()->where('file_name', 'northfield-checking-oct-2026.csv')->sole();
        $chk = $this->accounts['chk'];

        $pages = [
            'home' => route('home'),
            'spending' => route('spending'),
            'spending, one account' => route('spending', ['account' => $this->accounts['visa']->id]),
            'spending, all months' => route('spending', ['month' => 'all']),
            'accounts' => route('accounts.index'),
            'an account' => route('accounts.show', [$chk, 'on' => '2026-09-30']),
            'an account, page 2' => route('accounts.show', [$chk, 'page' => 2]),
            'add an account' => route('accounts.create'),
            'edit an account' => route('accounts.edit', $this->accounts['visa']),
            'add a transaction' => route('transactions.create'),
            'add a transfer' => route('transfers.create'),
            'a transaction' => route('transactions.edit', $costco),
            'a transfer' => route('transactions.edit', $transfer),
            'delete a transaction' => route('transactions.delete', $costco),
            'mark a transfer' => route('transactions.transfer', [$costco, 'to' => $this->accounts['visa']->id]),
            'categories' => route('categories.index'),
            'imports' => route('imports.index'),
            'import a statement' => route('imports.create'),
            'an import' => route('imports.show', $csv),
            'undo an import' => route('imports.undo', $csv),
            'settings' => route('settings'),
            'budget' => route('budget'),
        ];

        // The steps of the import flow, with a file waiting.
        $this->at('2026-10-24 12:30');
        $upload = $this->post(route('imports.upload'), ['file' => UploadedFile::fake()->createWithContent('lakeshore-oct-2026.qfx', (string) file_get_contents($this->sample('lakeshore-oct-2026.qfx'))), 'account' => 'auto']);
        $review = (string) $upload->headers->get('Location');
        $token = (string) preg_replace('#^.*/pending/([0-9a-f]{32})/.*$#', '$1', $review);
        $pages['import review (QFX)'] = $review;
        $pages['import accounts (QFX)'] = route('imports.pending.accounts', $token);

        $upload = $this->post(route('imports.upload'), ['file' => UploadedFile::fake()->createWithContent('northfield-no-header.csv', (string) file_get_contents($this->sample('northfield-no-header.csv'))), 'account' => (string) $chk->id]);
        $columns = (string) $upload->headers->get('Location');
        $pages['import columns (CSV)'] = str_contains($columns, '/columns') ? $columns : (string) preg_replace('#/review$#', '/columns', $columns);

        foreach ($pages as $label => $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), "{$label}: HTTP {$response->getStatusCode()}");
            $this->assertMarkup((string) $response->getContent(), $label);
        }

    }

    /**
     * Keep 0.2's screens, with the sample household in them: the budget (the
     * month, setup, a category, envelope mode and a month before the first
     * budget), the bill calendar and its list, what repeats, an item's form,
     * Subscriptions, Rules and their form and preview, a split transaction
     * and its rebalance step, the rule offer, the sample's removal, Home and
     * Settings.
     */
    public function test_every_0_2_screen_with_the_sample_household_in_it(): void
    {
        $this->loadTheSample();

        $costco = $this->sampleTransaction('2026-10-18', 'Costco');
        $plain = $this->sampleTransaction('2026-10-02', 'Trader Joe S');
        $item = RecurringItem::query()->where('name', 'Spotify')->sole();
        $rule = Rule::query()->where('name', 'Costco')->sole();
        $travel = $this->sampleCategory('Fun › Travel');

        $pages = [
            'home with the summary' => route('home'),
            'budget, October' => route('budget', ['month' => '2026-10']),
            'budget, before the first' => route('budget', ['month' => '2025-12']),
            'set up November' => route('budget.setup', ['month' => '2026-11']),
            'set up from the average' => route('budget.setup', ['month' => '2026-11', 'start' => 'average']),
            'a budget category' => route('budget.category', [$travel, 'month' => '2026-10']),
            'bills, the grid' => route('bills.index', ['month' => '2026-10']),
            'bills, the list' => route('bills.index', ['month' => '2026-10', 'view' => 'list']),
            'add a bill' => route('bills.create'),
            'edit a bill' => route('bills.edit', $item),
            'what repeats' => route('recurring.index'),
            'subscriptions' => route('subscriptions'),
            'reports: spending by category' => route('reports.spending', ['from' => '2025-11', 'to' => '2026-10']),
            'reports: money in and out' => route('reports.in-out', ['from' => '2025-11', 'to' => '2026-10']),
            'reports: net worth' => route('reports.net-worth', ['from' => '2025-11', 'to' => '2026-10']),
            'rules' => route('rules.index'),
            'add a rule' => route('rules.create'),
            'edit a rule' => route('rules.edit', $rule),
            'apply rules to the past' => route('rules.apply'),
            'a split transaction' => route('transactions.edit', $costco),
            'rebalancing a split' => route('transactions.rebalance', [$costco, 'amount' => '231.58', 'direction' => 'out']),
            'splitting a transaction' => route('transactions.split', $plain),
            'spending, what a rule set' => route('spending', ['rule' => $rule->id, 'month' => 'all']),
            'spending, nothing matches' => route('spending', ['month' => '2026-09', 'q' => 'zoo']),
            'remove the sample' => route('sample.remove'),
            'settings' => route('settings'),
        ];

        foreach ($pages as $label => $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), "{$label}: HTTP {$response->getStatusCode()}");
            $this->assertMarkup((string) $response->getContent(), $label);
            $this->assertStringContainsString('Sample data.', (string) $response->getContent(), "{$label}: the sample banner");
        }

        // The rule offer, after a payee renamed and a category chosen by hand.
        $sightglass = $this->sampleTransaction('2026-10-23', 'Sightglass Coffee');
        $this->put(route('transactions.update', $sightglass), [
            'account' => $sightglass->account_id, 'date' => '2026-10-23', 'direction' => 'out', 'amount' => '5.50',
            'payee' => 'Sightglass', 'category' => $this->sampleCategory('Food › Dining out')->id, 'memo' => '',
        ]);
        $html = (string) $this->get(route('transactions.edit', $sightglass))->assertOk()->assertSee('Do this for every Sightglass Coffee?')->getContent();
        $this->assertMarkup($html, 'the rule offer');

        // Envelope mode.
        app(BudgetService::class)->setMode('envelope');
        $this->assertMarkup((string) $this->get(route('budget', ['month' => '2026-10']))->assertOk()->assertSee('To assign')->getContent(), 'envelope mode');
    }

    /**
     * Keep 0.5, step 8: Plan › Investments with a little activity in it: the
     * list, the kind step, every kind's form (with a preview and with a
     * sale's lots to choose), changing and removing an activity, a sale's
     * lots, the securities and an investment account's edit page.
     */
    public function test_every_investment_screen(): void
    {
        $brokerage = app(AccountService::class)->add('Harborview Brokerage', AccountKind::Brokerage, Money::of('5000'), '2025-10-31');
        $qrtz = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
        $service = app(ActivityService::class);
        $opening = $service->add(['account_id' => $brokerage->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $qrtz->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);
        $sale = $service->add(['account_id' => $brokerage->id, 'kind' => 'sell', 'date' => '2026-04-30', 'security_id' => $qrtz->id, 'quantity' => '10', 'amount_minor' => 60000, 'fee_minor' => 495]);

        $pages = [
            'investment activity' => route('plan.investments.activity'),
            'investment activity, one account' => route('plan.investments.activity', ['account' => $brokerage->id]),
            'add activity' => route('plan.investments.activity.create'),
            'change an activity' => route('plan.investments.activity.edit', $sale),
            'remove an activity' => route('plan.investments.activity.delete', $sale),
            'remove an activity, refused' => route('plan.investments.activity.delete', $opening),
            "a sale's lots" => route('plan.investments.activity.lots', $sale),
            'securities' => route('plan.investments.securities'),
            'add a security' => route('plan.investments.securities.create'),
            'edit a security' => route('plan.investments.securities.edit', $qrtz),
            'delete a security' => route('plan.investments.securities.delete', $qrtz),
            'an investment account' => route('accounts.show', $brokerage),
            'edit an investment account' => route('accounts.edit', $brokerage),
            'prices, none yet' => route('plan.investments.prices'),
            'import prices' => route('plan.investments.prices.import'),
            'import a positions file' => route('plan.investments.prices.import', ['kind' => 'positions']),
            'import activity' => route('plan.investments.activity.import'),
            // Keep 0.5, step 11: Holdings, Gains' four views, and a security's retire control.
            'holdings' => route('plan.investments'),
            'holdings in one account on a day' => route('plan.investments', ['account' => $brokerage->id, 'date' => '2026-04-30']),
            'realized gains' => route('plan.investments.gains'),
            'realized gains, filtered' => route('plan.investments.gains', ['year' => '2026', 'account' => $brokerage->id, 'term' => 'long']),
            'unrealized gains' => route('plan.investments.gains.unrealized'),
            'the gains summary' => route('plan.investments.gains.summary', ['year' => '2026']),
            'received coins, none' => route('plan.investments.gains.received'),
            // Keep 0.5, step 14: "How Keep works out gains".
            'how Keep works out gains' => route('plan.investments.gains.how'),
            // Keep 0.5: a holding's own page (its lots, value over time and activity), today and on a day.
            'a holding' => route('plan.investments.holding', [$brokerage, $qrtz]),
            'a holding on a day' => route('plan.investments.holding', [$brokerage, $qrtz, 'date' => '2026-04-30']),
            'a holding before it was held' => route('plan.investments.holding', [$brokerage, $qrtz, 'date' => '2025-01-31']),
            // Keep 0.5, step 12: Home, Spending › Accounts and the net-worth report with an investment account.
            'home with investments' => route('home'),
            'accounts with investments' => route('accounts.index'),
            'net worth with investments' => route('reports.net-worth', ['from' => '2025-11', 'to' => '2026-10']),
        ];
        foreach (ActivityForm::KINDS as $kind) {
            $pages["the {$kind} form"] = route('plan.investments.activity.form', [$kind, 'account' => $brokerage->id, 'security' => $qrtz->id]);
        }

        foreach ($pages as $label => $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), "{$label}: HTTP {$response->getStatusCode()}");
            $this->assertMarkup((string) $response->getContent(), $label);
        }

        // Keep 0.5, step 9: the Prices page with prices and a missing month end, a price's page,
        // and both kinds of file through their columns and their previews.
        $prices = app(Prices::class);
        foreach (['2026-01-31' => '57.40', '2026-03-31' => '58.10', '2026-04-30' => '58.90'] as $day => $price) {
            $prices->add($qrtz->id, $day, Price::of($price));
        }
        $this->assertMarkup((string) $this->get(route('plan.investments.prices', ['security' => $qrtz->id]))->assertOk()->assertSee('Values on this day use')->getContent(), 'prices');
        $this->assertMarkup((string) $this->get(route('plan.investments.prices.edit', (int) DB::table('security_prices')->value('id')))->assertOk()->getContent(), 'a price');
        $files = [
            'a price file' => [['kind' => 'prices'], "Date,Symbol,Price\n2026-04-30,QRTZ,59.10\n2026-05-29,QRTZ,60\n2026-05-29,ZZZQ,1\n2026-06-30,QRTZ,lots\n"],
            'a positions file' => [['kind' => 'positions', 'account' => $brokerage->id, 'date' => '2026-05-29'], "Symbol,Quantity,Price,Market Value\nQRTZ,31,60,1860\nZZZQ,1,1,1\n"],
        ];
        foreach ($files as $label => [$fields, $csv]) {
            $upload = $this->post(route('plan.investments.prices.import.upload'), $fields + ['file' => UploadedFile::fake()->createWithContent('file.csv', $csv)]);
            preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $token);
            $this->assertMarkup((string) $this->get(route('plan.investments.prices.import.columns', $token[1]))->assertOk()->getContent(), "{$label}'s columns");
            $this->post(route('plan.investments.prices.import.columns.store', $token[1]), ['symbol' => 'Symbol', 'date' => 'Date', 'format' => 'YYYY-MM-DD', 'price' => 'Price', 'quantity' => 'Quantity', 'value' => 'Market Value'])->assertRedirect(route('plan.investments.prices.import.preview', $token[1]));
            $this->assertMarkup((string) $this->get(route('plan.investments.prices.import.preview', $token[1]))->assertOk()->assertSee('flag-mark', false)->getContent(), "{$label}'s preview");
        }

        // Keep 0.5, step 10: an activity file through its columns and actions and its review, with
        // a duplicate, an unknown action, an unknown symbol, a flipped sign and a refused coin trade.
        $csv = "Date,Action,Symbol,Quantity,Amount\n2026-05-01,Buy,QRTZ,2,-120.00\n2026-05-01,Buy,QRTZ,2,-120.00\n2026-05-04,Journal,,,0\n2026-05-05,Buy,ZZZQ,1,-1\n2026-05-06,Sell,QRTZ,1,61.00\n2026-05-07,Convert,QRTZ,1,\n";
        $upload = $this->post(route('plan.investments.activity.import.upload'), ['account' => $brokerage->id, 'file' => UploadedFile::fake()->createWithContent('activity.csv', $csv)]);
        preg_match('~/import/([0-9a-f]{32})/~', (string) $upload->headers->get('Location'), $token);
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.import.map', $token[1]))->assertOk()->assertSee('Unknown: its rows')->getContent(), 'an activity file\'s columns and actions');
        $this->post(route('plan.investments.activity.import.map.store', $token[1]), ['col_date' => 'Date', 'col_action' => 'Action', 'col_symbol' => 'Symbol', 'col_quantity' => 'Quantity', 'col_amount' => 'Amount', 'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'action' => ['buy', '', 'sell', 'trade']])
            ->assertRedirect(route('plan.investments.activity.import.review', $token[1]));
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.import.review', $token[1]))->assertOk()->assertSee('flag-mark', false)->assertSee('row-state', false)->getContent(), 'an activity file\'s review');

        // December 14 (the follow-up to step 10): the file imported, its list and its undo page, and a file whose undo is refused.
        $this->post(route('plan.investments.activity.import.commit', $token[1]))->assertSessionHasNoErrors();
        $file = (int) DB::table('imports')->where('kind', 'activity')->value('id');
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.imports'))->assertOk()->assertSee('activity.csv')->getContent(), 'past activity imports');
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.imports', ['account' => $brokerage->id]))->assertOk()->getContent(), 'past activity imports, one account');
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.imports.undo', $file))->assertOk()->assertSee('Undo this file')->getContent(), 'undo an activity file');
        $later = $service->add(['account_id' => $brokerage->id, 'kind' => 'sell', 'date' => '2026-10-21', 'security_id' => $qrtz->id, 'quantity' => '31', 'amount_minor' => 186000]);
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.imports.undo', $file))->assertOk()->assertSee('It can\'t be undone as things are', false)->getContent(), 'undo an activity file, refused');
        $service->remove($later);

        // A sale's form with its preview and its lots to choose.
        $fields = ['account' => $brokerage->id, 'date' => '2026-10-20', 'security' => $qrtz->id, 'quantity' => '5', 'total' => '300.00', 'fee' => ''];
        $this->from(route('plan.investments.activity.form', 'sell'))->post(route('plan.investments.activity.store', 'sell'), $fields + ['action' => 'choose']);
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.form', 'sell'))->assertOk()->assertSee('Sell from these lots')->getContent(), 'choosing a sale\'s lots');
        $this->from(route('plan.investments.activity.form', 'sell'))->post(route('plan.investments.activity.store', 'sell'), $fields + ['action' => 'preview']);
        $this->assertMarkup((string) $this->get(route('plan.investments.activity.form', 'sell'))->assertOk()->assertSee('Sale pieces')->getContent(), 'a sale\'s preview');
    }

    private function assertMarkup(string $html, string $label): void
    {
        $xpath = $this->xpath($this->htmlDocument($html));

        // The strict Content Security Policy.
        $this->assertSame(0, $xpath->query('//script[not(@src)]')->length, "{$label}: an inline <script>");
        $this->assertSame(0, $xpath->query('//style')->length, "{$label}: a <style> block");
        $this->assertSame(0, $xpath->query('//*[@style]')->length, "{$label}: a style attribute");
        $this->assertSame(0, $xpath->query("//@*[starts-with(translate(name(), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), 'on')]")->length, "{$label}: an on* attribute");

        foreach ($xpath->query('//@href | //@src | //@action | //@formaction') as $attribute) {
            $value = strtolower(trim($attribute->value));
            $this->assertStringStartsNotWith('javascript:', $value, "{$label}: a javascript: address");
            $this->assertDoesNotMatchRegularExpression('~^(https?:)?//(?!localhost(:\d+)?(/|$))~', $value, "{$label}: points to another site: {$value}");
        }

        // Every id once.
        $ids = [];
        foreach ($xpath->query('//@id') as $attribute) {
            $this->assertArrayNotHasKey($attribute->value, $ids, "{$label}: the id \"{$attribute->value}\" is used twice");
            $ids[$attribute->value] = true;
        }

        // Every label names a field that exists; every visible control has a label.
        foreach ($xpath->query('//label[@for]') as $labelElement) {
            /** @var DOMElement $labelElement */
            $this->assertArrayHasKey($labelElement->getAttribute('for'), $ids, "{$label}: a label for \"{$labelElement->getAttribute('for')}\", which does not exist");
        }

        foreach ($xpath->query('//input[not(@type="hidden")] | //select | //textarea') as $control) {
            /** @var DOMElement $control */
            $this->assertTrue($this->isLabelled($xpath, $control), "{$label}: the field \"{$control->getAttribute('name')}\" has no label");
        }

        // A form that changes something posts, with its token.
        foreach ($xpath->query('//form') as $form) {
            /** @var DOMElement $form */
            if (strtolower($form->getAttribute('method')) === 'post') {
                $this->assertSame(1, $xpath->query('.//input[@name="_token"]', $form)->length, "{$label}: a form posts without its token");
            }
        }

        // Every aria-describedby and aria-labelledby names elements that exist.
        foreach ($xpath->query('//@aria-describedby | //@aria-labelledby') as $attribute) {
            foreach (preg_split('/\s+/', trim($attribute->value)) ?: [] as $id) {
                $this->assertArrayHasKey($id, $ids, "{$label}: {$attribute->name} names \"{$id}\", which does not exist");
            }
        }
    }

    private function isLabelled(DOMXPath $xpath, DOMElement $control): bool
    {
        if ($control->hasAttribute('aria-label') || $control->hasAttribute('aria-labelledby')) {
            return true;
        }

        $id = $control->getAttribute('id');

        if ($id !== '' && $xpath->query('//label[@for="'.$id.'"]')->length > 0) {
            return true;
        }

        for ($parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if ($parent->tagName === 'label') {
                return true;
            }
        }

        return false;
    }
}
