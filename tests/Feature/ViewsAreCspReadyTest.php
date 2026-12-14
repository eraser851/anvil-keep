<?php

namespace Tests\Feature;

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
            'taxes' => ['taxes'],
            'settings' => ['settings'],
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
