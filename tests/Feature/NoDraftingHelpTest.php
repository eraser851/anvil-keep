<?php

namespace Tests\Feature;

use App\Models\User;
use App\Sample\SampleHousehold;
use FilesystemIterator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\HouseholdRoles;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * "Done when › The words" of Keep 0.7: no drafting-help word anywhere. Keep has
 * no AI, so no page, menu, button or help text mentions one: every page that
 * opens is opened by the owner, with nothing in Keep and on the sample
 * household, and the pages' sources are searched too, for the ones that need a
 * state this walk doesn't make.
 */
class NoDraftingHelpTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;

    /** Words of the help the plan defines and leaves for after 1.0, and of the services it would use. "Draft" alone is a word banks print. */
    private const WORDS = '/(?<![\w.-])(?:AI|A\.I\.|GPT|LLM|xAI)(?![\w-])|(?i:artificial intelligence|drafting help|drafted for you|language model|local model|machine learning|chat ?bot|\bassistant\b|\bollama\b|\banthropic\b|\bopenai\b|\bclaude\b|\bgemini\b|\bchatgpt\b|\bAPI key\b|accept the (?:ticked )?suggestions|no draft for this one)|\bSuggested: /';

    /** The name in an address => the table its row is in. */
    private const ROWS = [
        'account' => 'accounts', 'activity' => 'investment_activities', 'category' => 'categories', 'document' => 'tax_documents',
        'goal' => 'goals', 'import' => 'imports', 'item' => 'recurring_items', 'payment' => 'tax_payments', 'person' => 'household_people',
        'planned' => 'planned_items', 'plan' => 'debt_plans', 'reconciliation' => 'reconciliations', 'rule' => 'rules',
        'security' => 'securities', 'tag' => 'tax_tags', 'transaction' => 'transactions',
    ];

    public function test_on_every_page_of_a_fresh_install(): void
    {
        Http::preventStrayRequests();
        $this->assertSame([], $this->walk($this->owner(), 60));
    }

    public function test_on_every_page_of_the_sample_household(): void
    {
        Http::preventStrayRequests();
        $owner = $this->owner();
        $this->actingAs($owner);
        app(SampleHousehold::class)->load();
        $this->assertSame([], $this->walk($owner, 80));
    }

    public function test_the_words_are_looked_for_as_a_page_would_write_them(): void
    {
        foreach (['Set up AI', 'Suggested: Groceries', 'Drafting help', 'your OpenAI key', 'a local model', 'Ask the assistant'] as $said) {
            $this->assertMatchesRegularExpression(self::WORDS, $said);
        }
        foreach (['MEMBERSHIP DRAFT', 'Paid', 'AIR FRANCE', 'maintained', 'Suggested tax tag', 'email'] as $not) {
            $this->assertDoesNotMatchRegularExpression(self::WORDS, $not);
        }
    }

    public function test_in_no_source_of_a_page(): void
    {
        $found = [];
        $files = 0;

        foreach (['resources/views', 'resources/js', 'packages/ui/resources/views', 'packages/ui/resources/js', 'packages/platform/resources/views', 'app', 'routes'] as $folder) {
            if (! is_dir(base_path($folder))) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
                $files++;
                preg_match_all(self::WORDS, (string) file_get_contents($file->getPathname()), $m);
                foreach ($m[0] as $word) {
                    $found[] = $folder.'/'.$file->getFilename().': '.$word;
                }
            }
        }

        $this->assertGreaterThan(300, $files);
        // Since Keep 0.2 an import's review says why it suggests a transfer (the date and amount match) and which account a file is for (the last four digits match). Code works both out; it is no help of this kind.
        $this->assertSame(['resources/views/new-rows.blade.php: Suggested: ', 'app/ImportService.php: Suggested: ', 'app/ImportService.php: Suggested: '], $found);
        $this->assertSame([], preg_grep('/\b(?:ai|draft|assistant|suggest)/i', array_keys(PermissionsMatrix::routes())) ?: [], 'No address of one either.');
    }

    private function owner(): User
    {
        return HouseholdRoles::make()['dana'];
    }

    /** @return list<string> the pages that say one, and the word */
    private function walk(User $owner, int $atLeast): array
    {
        $said = [];
        $opened = 0;

        foreach (PermissionsMatrix::routes() as $key => $route) {
            if (! str_starts_with($key, 'GET ')) {
                continue;
            }

            $row = true;
            $uri = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use (&$row): string {
                $id = isset(self::ROWS[$m[1]]) ? DB::table(self::ROWS[$m[1]])->min('id') : null;
                $row = $row && $id !== null;

                return (string) $id;
            }, $route->uri());

            if (! $row) {
                continue; // Nothing in Keep for it; its source is searched above.
            }

            Auth::forgetGuards();
            $response = $this->actingAs($owner)->get('/'.ltrim((string) $uri, '/'));
            $this->assertLessThan(500, $response->getStatusCode(), $key);
            $opened += $this->isAPage($response) ? 1 : 0;

            if ($this->isAPage($response) && preg_match(self::WORDS, html_entity_decode((string) $response->getContent(), ENT_QUOTES), $m) === 1) {
                $said[] = "{$key}: {$m[0]}";
            }
        }

        // And signed out.
        Auth::forgetGuards();
        $this->app['session']->flush();
        $this->assertDoesNotMatchRegularExpression(self::WORDS, (string) $this->get('/login')->assertOk()->getContent());
        $this->assertGreaterThan($atLeast, $opened);

        return $said;
    }

    private function isAPage(TestResponse $response): bool
    {
        return $response->getStatusCode() === 200 && str_contains((string) $response->headers->get('Content-Type'), 'text/html');
    }
}
