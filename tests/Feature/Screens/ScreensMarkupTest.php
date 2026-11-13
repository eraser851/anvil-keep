<?php

namespace Tests\Feature\Screens;

use App\Budget\BudgetService;
use App\Models\Import;
use App\Models\RecurringItem;
use App\Models\Rule;
use App\Models\Transaction;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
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
