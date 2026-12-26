<?php

namespace Tests\Feature\People;

use App\History\WhatTheyDid;
use App\Models\Account;
use App\Models\TaxDocument;
use App\Money\Money;
use App\Reconcile\ReconciliationService;
use App\Sample\SampleHousehold;
use DOMElement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\BuildsTheTaxYear;
use Tests\Support\HouseholdRoles;
use Tests\Support\PermissionsMatrix;
use Tests\TestCase;

/**
 * A page offers no one what the matrix refuses them (Keep 0.7, order step 3):
 * every GET page a viewer and a member can open is opened by them, on the
 * fixture's whole tax year, on the sample household and with nothing in Keep
 * at all, and every form and every link on it leads where they may go.
 */
class ViewerIsOfferedNoChangeTest extends TestCase
{
    use BuildsThePlan;
    use BuildsTheTaxYear;
    use ParsesHtml;
    use RunsOnEngines;

    /** The pages about a person's own sign-in: their forms are theirs. */
    private const PAGES = ['read', 'package', 'everyone', 'first-sign-in'];

    /** Addresses whose query shows something more. */
    private const ALSO_WITH = [
        'spending' => ['month=all', 'month=2031-01', 'q=nothing-has-this-payee'],
        'taxes/documents' => ['add=1', 'year=2030', 'year=2025'],
        'taxes' => ['year=2030', 'year=2025'],
        'taxes/payments' => ['year=2030', 'year=2025', 'year=2027'],
        'taxes/charitable' => ['year=2025'],
        'taxes/gains' => ['year=2025'],
        'budget' => ['month=2026-09', 'month=2031-01'],
        'plan/cash-flow' => ['days=90'],
        'spending/rules' => ['order=1'],
        'taxes/tags' => ['order=1'],
    ];

    /** How many rows of each kind a page is opened with. */
    private const ROWS = 12;

    public function test_on_the_fixtures_whole_tax_year(): void
    {
        $this->buildTheTaxYear();
        $this->addTheTaxYearsInvestments();
        $this->addThePlan();
        app(ReconciliationService::class)->start(Account::query()->where('name', 'Joint Savings')->sole(), '2026-10-20', Money::of('12650.00'));
        $old = TaxDocument::query()->whereNull('removed_at')->firstOrFail();
        $old->forceFill(['removed_at' => now()->subDays(60)])->save();
        $users = HouseholdRoles::make();

        $this->assertSame([], $this->walk($users['sam'], 'viewer'));
        $this->assertSame([], $this->walk($users['luis'], 'member'));

        // What they did, with all of the fixture's history as one person's: every line is whole, to its end.
        DB::table('activity_history')->update(['user_id' => $users['luis']->id]);
        $before = null;
        $broken = $said = [];

        do {
            $page = WhatTheyDid::of(HouseholdRoles::person($users['luis']), $before);
            foreach ($page['days'] as $day => $lines) {
                foreach ($lines as $line) {
                    $text = html_entity_decode(strip_tags((string) $line));
                    $said[] = $text;
                    if (preg_match('/^\p{Lu}/u', $text) !== 1 || preg_match('/“”|\s{2}|\s[,:.]|[,:]$|\b(of|to|for|in|on|from|by)$|\b[a-z]+_[a-z_]+\b|\(\)|one no longer here|account that was deleted/u', $text) === 1) {
                        $broken[] = "{$day}: {$text}";
                    }
                }
            }
            $this->assertNotSame($before ?? '', $page['earlier']);
            $before = $page['earlier'];
        } while ($before !== null);

        $this->assertSame([], array_values(array_unique($broken)));
        $this->assertGreaterThan(100, count($said));
    }

    public function test_with_nothing_in_keep(): void
    {
        $users = HouseholdRoles::make();

        $this->assertSame([], $this->walk($users['sam'], 'viewer'));
        $this->assertSame([], $this->walk($users['luis'], 'member'));
    }

    public function test_on_the_sample_household(): void
    {
        $users = HouseholdRoles::make();
        $this->actingAs($users['dana']);
        app(SampleHousehold::class)->load();

        $this->assertSame([], $this->walk($users['sam'], 'viewer'));
        $this->assertSame([], $this->walk($users['luis'], 'member'));
        $this->actingAs($users['dana'])->get('/')->assertSee(route('sample.remove'));
    }

    /** @return list<string> what a page offers that this person would be refused */
    private function walk($user, string $role): array
    {
        $matrix = PermissionsMatrix::matrix();
        $offered = [];
        $opened = 0;

        foreach (PermissionsMatrix::routes() as $key => $route) {
            if (! str_starts_with($key, 'GET ') || ! in_array($matrix['routes'][$key], self::PAGES, true)) {
                continue;
            }

            foreach ($this->addresses($route->uri()) as $uri) {
                Auth::forgetGuards();
                $response = $this->actingAs($user)->get($uri);
                $this->assertNotContains($response->getStatusCode(), [403, 500], "{$key} ({$uri})");
                $type = (string) $response->headers->get('Content-Type');

                if ($response->getStatusCode() !== 200 || ! str_contains($type, 'text/html')) {
                    continue;
                }

                $opened++;

                foreach ($this->leadsTo((string) $response->getContent()) as [$method, $address, $words]) {
                    $to = $this->keyOf($method, $address);

                    if ($to !== null && $matrix['rules'][$matrix['routes'][$to]][$role] === 'refused') {
                        $offered["{$key} offers {$to}, “{$words}”"] = true;
                    }
                }
            }
        }

        $this->assertGreaterThan(40, $opened);

        return array_keys($offered);
    }

    /** @return list<string> the page with real rows in its address, or none where there is no row */
    private function addresses(string $uri): array
    {
        $tables = [
            'account' => 'accounts', 'transaction' => 'transactions', 'import' => 'imports', 'reconciliation' => 'reconciliations',
            'category' => 'categories', 'goal' => 'goals', 'plan' => 'debt_plans', 'tag' => 'tax_tags', 'document' => 'tax_documents',
        ];

        if (str_contains($uri, '{account}/{security}')) {
            return DB::table('lots')->select('account_id', 'security_id')->distinct()->orderBy('account_id')->orderBy('security_id')->limit(self::ROWS)->get()
                ->map(static fn (object $l): string => '/'.strtr($uri, ['{account}' => $l->account_id, '{security}' => $l->security_id]))->all();
        }

        if (preg_match('/\{(\w+)\}/', $uri, $m) !== 1) {
            return ['/'.ltrim($uri, '/'), ...array_map(static fn (string $query): string => '/'.$uri.'?'.$query, self::ALSO_WITH[$uri] ?? [])];
        }

        $this->assertArrayHasKey($m[1], $tables, "A row for {$uri}");
        // The first ones, and for transactions the last ones too: other kinds of row.
        $ids = DB::table($tables[$m[1]])->orderBy('id')->limit(self::ROWS)->pluck('id')->merge(DB::table($tables[$m[1]])->orderByDesc('id')->limit(self::ROWS)->pluck('id'))->unique();

        if ($m[1] === 'transaction') {
            $ids = $ids->merge(DB::table('transactions')->whereNotNull('transfer_peer_id')->limit(2)->pluck('id'))->merge(DB::table('transaction_splits')->limit(2)->pluck('transaction_id'))->unique();
        }

        return $ids->map(static fn ($id): string => '/'.str_replace($m[0], (string) $id, $uri))->values()->all();
    }

    /** @return list<array{0: string, 1: string, 2: string}> method, address and words of every form, button and link */
    private function leadsTo(string $html): array
    {
        $xpath = $this->xpath($this->htmlDocument($html));
        $found = [];

        foreach ($xpath->query('//a[@href]') as $a) {
            /** @var DOMElement $a */
            $found[] = ['GET', $a->getAttribute('href'), trim((string) preg_replace('/\s+/', ' ', $a->textContent))];
        }

        foreach ($xpath->query('//form') as $form) {
            /** @var DOMElement $form */
            $spoofed = $xpath->query('.//input[@name="_method"]', $form)->item(0);
            $method = strtoupper($spoofed instanceof DOMElement ? $spoofed->getAttribute('value') : ($form->getAttribute('method') ?: 'GET'));
            $found[] = [$method, $form->getAttribute('action'), 'form'];

            foreach ($xpath->query('.//*[@formaction]', $form) as $button) {
                /** @var DOMElement $button */
                $found[] = [strtoupper($button->getAttribute('formmethod') ?: $method), $button->getAttribute('formaction'), trim($button->textContent)];
            }
        }

        return $found;
    }

    /** The matrix's row an address belongs to, or null for one that is not Keep's. */
    private function keyOf(string $method, string $address): ?string
    {
        if ($address === '' || str_starts_with($address, '#') || (str_starts_with($address, 'http') && ! str_starts_with($address, config('app.url')))) {
            return null;
        }

        $route = Route::getRoutes()->match(Request::create($address, $method));

        return $route->isFallback ? null : PermissionsMatrix::key($route);
    }
}
