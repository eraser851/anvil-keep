<?php

namespace Tests\Feature;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Invest\ActivityService;
use App\Invest\Prices;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Money\Money;
use App\Money\Price;
use DOMElement;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTheOwner;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The views must work under a strict Content Security Policy: no inline
 * script, no style blocks, no style attributes and no event-handler attributes.
 */
class ViewsAreCspReadyTest extends TestCase
{
    use ActsAsTheOwner;
    use ParsesHtml;
    use RunsOnEngines;

    /**
     * @return array<string, array{string}>
     */
    public static function routes(): array
    {
        return [
            'home' => ['home'],
            'spending' => ['spending'],
            'accounts' => ['accounts.index'],
            'add an account' => ['accounts.create'],
            'add a transaction' => ['transactions.create'],
            'add a transfer' => ['transfers.create'],
            'categories' => ['categories.index'],
            'imports' => ['imports.index'],
            'import a statement' => ['imports.create'],
            'budget' => ['budget'],
            'set up a budget' => ['budget.setup'],
            'bills' => ['bills.index'],
            'add a bill' => ['bills.create'],
            'what repeats' => ['recurring.index'],
            'rules' => ['rules.index'],
            'add a rule' => ['rules.create'],
            'apply rules to the past' => ['rules.apply'],
            'subscriptions' => ['subscriptions'],
            'reports: spending by category' => ['reports.spending'],
            'reports: money in and out' => ['reports.in-out'],
            'reports: net worth' => ['reports.net-worth'],
            'plan' => ['plan'],
            'investment activity' => ['plan.investments.activity'],
            'add investment activity' => ['plan.investments.activity.create'],
            'securities' => ['plan.investments.securities'],
            'add a security' => ['plan.investments.securities.create'],
            'prices' => ['plan.investments.prices'],
            'import prices' => ['plan.investments.prices.import'],
            'import activity' => ['plan.investments.activity.import'],
            'past activity imports' => ['plan.investments.activity.imports'],
            'holdings' => ['plan.investments'],
            'realized gains' => ['plan.investments.gains'],
            'unrealized gains' => ['plan.investments.gains.unrealized'],
            'the gains summary' => ['plan.investments.gains.summary'],
            'received coins' => ['plan.investments.gains.received'],
            'how Keep works out gains' => ['plan.investments.gains.how'],
            'taxes' => ['taxes'],
            'settings' => ['settings'],
            'documents passphrase' => ['passphrase.show'],
            'choosing a passphrase' => ['passphrase.create'],
            'appearance' => ['appearance.edit'],
            'household' => ['branding.edit'],
            'export' => ['export.show'],
            'general' => ['general.edit'],
            'about' => ['about.show'],
        ];
    }

    public function test_there_are_view_files_to_check(): void
    {
        $this->assertNotEmpty($this->viewFiles());
    }

    public function test_view_sources_hold_no_inline_script_style_or_event_attributes(): void
    {
        foreach ($this->viewFiles() as $path => $source) {
            $this->assertSame(0, preg_match('/<script\b(?![^>]*\bsrc\s*=)/i', $source), "Inline <script> in {$path}");
            $this->assertSame(0, preg_match('/<style\b/i', $source), "<style> block in {$path}");
            $this->assertSame(0, preg_match('/\sstyle\s*=/i', $source), "style attribute in {$path}");
            $this->assertSame(0, preg_match('/\son[a-z]+\s*=/i', $source), "on*= attribute in {$path}");
            $this->assertSame(0, preg_match('/javascript\s*:/i', $source), "javascript: URL in {$path}");
        }
    }

    #[DataProvider('routes')]
    public function test_rendered_pages_hold_no_inline_script_style_or_event_attributes(string $route): void
    {
        $document = $this->htmlDocument($this->get(route($route))->assertOk()->getContent());
        $xpath = $this->xpath($document);

        $this->assertSame(0, $xpath->query('//script[not(@src)]')->length, 'Inline script');
        $this->assertSame(0, $xpath->query('//style')->length, 'Style block');
        $this->assertSame(0, $xpath->query('//*[@style]')->length, 'Style attribute');

        foreach ($xpath->query('//*') as $element) {
            /** @var DOMElement $element */
            foreach ($element->attributes as $attribute) {
                $this->assertStringStartsNotWith('on', strtolower($attribute->name), "Event attribute {$attribute->name} on <{$element->tagName}>");
            }
        }

        foreach ($xpath->query('//@href | //@src') as $attribute) {
            $value = strtolower(trim($attribute->value));

            $this->assertStringStartsNotWith('javascript:', $value);

            // The one link that leaves the app: About's link to the source code (product.json, "source"),
            // an ordinary link the person opens. Nothing is ever loaded from another site.
            if ($attribute->name === 'href' && $value === strtolower((string) config('anvil.source.url'))) {
                continue;
            }

            if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, '//')) {
                $this->assertSame('localhost', parse_url($value, PHP_URL_HOST), "Remote asset or link: {$value}");
            }
        }
    }

    /**
     * Keep 0.5: a holding's own page, which needs an account and a security in
     * its address, so it isn't in routes(): rendered with a little activity,
     * its chart and its tables, under the same rules.
     */
    public function test_a_holdings_page_holds_no_inline_script_style_or_event_attributes(): void
    {
        $account = app(AccountService::class)->add('Harborview Brokerage', AccountKind::Brokerage, Money::of('5000'), '2025-10-31');
        $security = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
        $service = app(ActivityService::class);
        $service->add(['account_id' => $account->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $security->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);
        $service->add(['account_id' => $account->id, 'kind' => 'sell', 'date' => '2026-04-30', 'security_id' => $security->id, 'quantity' => '10', 'amount_minor' => 60000, 'fee_minor' => 495]);
        app(Prices::class)->add($security->id, '2026-03-31', Price::of('58.10'));

        $xpath = $this->xpath($this->htmlDocument($this->get(route('plan.investments.holding', [$account, $security, 'date' => '2026-10-31']))->assertOk()->assertSee('Value over time')->getContent()));

        $this->assertSame(0, $xpath->query('//script[not(@src)]')->length, 'Inline script');
        $this->assertSame(0, $xpath->query('//style')->length, 'Style block');
        $this->assertSame(0, $xpath->query('//*[@style]')->length, 'Style attribute');

        foreach ($xpath->query('//*') as $element) {
            /** @var DOMElement $element */
            foreach ($element->attributes as $attribute) {
                $this->assertStringStartsNotWith('on', strtolower($attribute->name), "Event attribute {$attribute->name} on <{$element->tagName}>");
            }
        }
    }

    /**
     * Keep 0.5, step 12: Home, Spending › Accounts and the net-worth report
     * with an investment account (its Investments figure and group, the
     * dashed line, the "not advice" line), under the same rules.
     */
    public function test_pages_with_investments_hold_no_inline_script_style_or_event_attributes(): void
    {
        $account = app(AccountService::class)->add('Harborview Brokerage', AccountKind::Brokerage, Money::of('5000'), '2025-10-31');
        $security = app(Securities::class)->add('QRTZ', 'Quartzline Systems', SecurityType::Stock);
        app(ActivityService::class)->add(['account_id' => $account->id, 'kind' => 'opening', 'date' => '2025-10-31', 'security_id' => $security->id, 'quantity' => '40', 'acquired_on' => '2024-06-03', 'basis_minor' => 200000]);

        foreach ([route('home') => 'cash and holdings', route('accounts.index') => 'Harborview Brokerage', route('reports.net-worth', ['from' => '2025-11', 'to' => '2026-10']) => 'Investment accounts'] as $url => $shows) {
            $xpath = $this->xpath($this->htmlDocument($this->get($url)->assertOk()->assertSee($shows)->getContent()));

            $this->assertSame(0, $xpath->query('//script[not(@src)]')->length, "Inline script on {$url}");
            $this->assertSame(0, $xpath->query('//style')->length, "Style block on {$url}");
            $this->assertSame(0, $xpath->query('//*[@style]')->length, "Style attribute on {$url}");

            foreach ($xpath->query('//*') as $element) {
                /** @var DOMElement $element */
                foreach ($element->attributes as $attribute) {
                    $this->assertStringStartsNotWith('on', strtolower($attribute->name), "Event attribute {$attribute->name} on <{$element->tagName}> on {$url}");
                }
            }
        }
    }

    /** Blade reads an @ that follows a letter or a digit as text (an email address), so "word@if" prints itself. */
    public function test_no_blade_directive_is_glued_to_the_word_before_it(): void
    {
        foreach ($this->viewFiles() as $name => $source) {
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

            $this->assertDoesNotMatchRegularExpression('/\w@(?:[a-z]+\s*\(|end[a-z]+|else|empty|csrf|php)/i', $source, "A Blade directive in {$name} follows a word with nothing between them.");
        }
    }

    /**
     * @return array<string, string> path relative to resources/views => source
     */
    private function viewFiles(): array
    {
        $root = resource_path('views');
        $files = [];

        foreach (File::allFiles($root) as $file) {
            if (str_ends_with($file->getFilename(), '.php')) {
                $files[str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
            }
        }

        return $files;
    }
}
