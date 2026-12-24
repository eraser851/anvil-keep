<?php

namespace Tests\Feature\People;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Models\Account;
use App\Models\User;
use App\Money\Money;
use App\People\People;
use App\People\Whose;
use App\Support\Month;
use DOMXPath;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\GivesTheAccounts;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * The Whose choice on the pages themselves (Keep 0.7, plan section B, H6;
 * mockups accounts-whose, accounts-whose-luis and account-edit-whose): what
 * Accounts, Home, Spending and Reports print for each choice is
 * HouseholdPeople/expected.json's, read from the page. WhoseTest has the
 * services' figures.
 */
class WhosePagesTest extends TestCase
{
    use BuildsThePlan;
    use GivesTheAccounts;
    use ParsesHtml;
    use RunsOnEngines;

    public function test_every_choices_figures_on_every_page(): void
    {
        $this->theHousehold();
        $expected = $this->expected();

        foreach ($this->choices() as $key => $whose) {
            if ($key === 'elena') {
                continue; // Turned off and nothing is theirs: not a choice (below).
            }

            $query = $whose->isEveryone() ? [] : ['whose' => $whose->key];

            // Accounts: every account of theirs with its balance, and the total.
            $today = $expected['accounts_today'];
            $page = $this->page(route('accounts.index', $query));
            $this->assertChosen($page, $whose);
            $theirs = array_filter($today['accounts'], static fn (array $a): bool => $a['archived'] === null && ($key === 'everyone' || ($a['whose'] ?? 'shared') === $key));
            $rows = [];
            foreach ($page->query('//table[contains(@class, "txn-table")]/tbody/tr') as $row) {
                $rows[self::text($page->query('./th/a', $row)->item(0))] = self::text($page->query('.//span[@class="amount"]', $row)->item(0));
            }
            ksort($rows);
            $want = array_column(array_map(static fn (array $a): array => [$a['name'], self::money($a['balance'])], $theirs), 1, 0);
            ksort($want);
            $this->assertSame($want, $rows, "Accounts, {$key}");
            if ($theirs !== []) {
                $this->assertSame(self::money($today['by_whose'][$key]['total']), self::text($page->query('//tfoot//span[@class="amount"]')->item(0)), "Accounts' total, {$key}");
            }
            if ($whose->isEveryone()) {
                // Each choice's total; someone with no account has none to show.
                $this->assertSame(['Shared' => self::money(785672), 'Dana Moreno' => self::money(309448), 'Luis Moreno' => self::money(-105800), 'Everyone' => self::money(989320)], self::stats($page));
            }

            // Home.
            $home = $expected['home']['by_whose'][$key];
            $page = $this->page(route('home', $query));
            $this->assertChosen($page, $whose);
            $stats = self::stats($page);
            $this->assertSame([self::money($home['cash']), self::money($home['credit_cards']), self::money($home['net_worth'])], [$stats['Cash'], $stats['Credit cards'], $stats['Net worth']], "Home, {$key}");
            $body = self::text($page->document->documentElement);
            $this->assertStringContainsString($home['cards_owed'] === 0 ? 'Nothing owed on cards' : 'Owed on '.$home['cards_owed'].' card', $body);
            if (! $whose->isEveryone()) {
                $this->assertStringContainsString(self::money($home['spent_in_budgeted_october']).' of the spending is from', $body, "Home's budget, {$key}");
            }

            // Spending, every month.
            foreach ($expected['months']['by_whose'][$key] as $month => $m) {
                $page = $this->page(route('spending', ['month' => $month] + $query));
                $stats = self::stats($page);
                $this->assertSame([self::money($m['in']), self::money($m['out']), self::money($m['net'])], [$stats['Money in'], $stats['Money out'], $stats['Left over']], "Spending, {$key}, {$month}");
            }

            // Reports, on the page and as a file.
            $range = ['from' => '2025-11', 'to' => '2026-10'];
            $months = $expected['months']['by_whose'][$key];
            $body = self::text($this->page(route('reports.in-out', $range + $query))->document->documentElement);
            $worth = self::text($this->page(route('reports.net-worth', $range + $query))->document->documentElement);
            $spending = self::text($this->page(route('reports.spending', $range + $query))->document->documentElement);
            $inOutCsv = self::csv((string) $this->get(route('reports.in-out', ['format' => 'csv'] + $range + $query))->assertOk()->getContent());
            $worthCsv = self::csv((string) $this->get(route('reports.net-worth', ['format' => 'csv'] + $range + $query))->assertOk()->getContent());

            foreach ($months as $month => $m) {
                $this->assertStringContainsString(self::money($m['in']).' '.self::money($m['out']).' '.Money::ofMinor($m['net'])->formatSigned(), $body, "In and out, {$key}, {$month}");
                $this->assertStringContainsString(self::money($m['out']), $spending, "Spending report, {$key}, {$month}");
                $this->assertStringContainsString(self::money($expected['net_worth']['by_whose'][$key][$month]['net_worth']), $worth, "Net worth, {$key}, {$month}");
                $this->assertTrue(self::has($inOutCsv, $month, [$m['in'], $m['out'], $m['net']]), "In and out CSV, {$key}, {$month}");
                $this->assertTrue(self::has($worthCsv, $month, [$expected['net_worth']['by_whose'][$key][$month]['net_worth']]), "Net worth CSV, {$key}, {$month}");
            }
        }
    }

    /**
     * "Shared + each person = Everyone on every page with totals": every figure
     * printed for Everyone is the sum of what the same page prints for Shared and
     * for each person, in every table and stat of the pages and every cell of the
     * reports' files, categories included.
     */
    public function test_what_the_pages_print_adds_up_to_everyone(): void
    {
        $this->theHousehold();
        $printed = [];

        foreach ($this->choices() as $key => $whose) {
            if ($key !== 'elena') {
                $printed[$key] = $this->everyFigure($whose->isEveryone() ? [] : ['whose' => $whose->key]);
            }
        }

        $this->assertSame(['everyone', 'shared', 'dana', 'luis', 'sam'], array_keys($printed));
        $everyone = $printed['everyone'];
        unset($printed['everyone']);
        $sum = [];
        foreach ($printed as $figures) {
            foreach ($figures as $what => $cents) {
                $sum[$what] = ($sum[$what] ?? 0) + $cents;
            }
        }

        // A category or account with nothing in it for a choice isn't printed there, and is $0.00.
        $wrong = [];
        foreach ($everyone + $sum as $what => $cents) {
            if (($everyone[$what] ?? 0) !== ($sum[$what] ?? 0)) {
                $wrong[] = $what.': '.($everyone[$what] ?? 0).' is not '.($sum[$what] ?? 0);
            }
        }

        $this->assertSame([], $wrong);
        foreach (['accounts total', 'home Cash', 'spending 2026-10 Money out', 'spending 2026-10 table', 'spending report table', 'in and out table', 'net worth table', 'spending report file', 'in and out file', 'net worth file'] as $there) {
            $this->assertNotSame([], array_filter($everyone, static fn (int $cents, string $what): bool => $cents !== 0 && str_starts_with($what, $there), ARRAY_FILTER_USE_BOTH), $there);
        }
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, int> where a figure is printed => its cents
     */
    private function everyFigure(array $query): array
    {
        $figures = [];
        $range = ['from' => '2025-11', 'to' => '2026-10'];
        $total = $this->page(route('accounts.index', $query))->query('//tfoot//span[@class="amount"]')->item(0);
        $figures['accounts total'] = $total === null ? 0 : self::cents(self::text($total)); // Someone with no account.

        foreach (['Cash', 'Credit cards', 'Net worth'] as $stat) {
            $figures['home '.$stat] = self::cents(self::stats($this->page(route('home', $query)))[$stat]);
        }

        foreach (['2026-05', '2026-10'] as $month) {
            $page = $this->page(route('spending', ['month' => $month] + $query));
            foreach (['Money in', 'Money out', 'Left over'] as $stat) {
                $figures["spending {$month} {$stat}"] = self::cents(self::stats($page)[$stat]);
            }
            $figures += self::cells($page, 'breakdown', "spending {$month} table");
        }

        foreach (['spending report' => 'reports.spending', 'in and out' => 'reports.in-out', 'net worth' => 'reports.net-worth'] as $name => $route) {
            $figures += self::cells($this->page(route($route, $range + $query)), 'report-table', $name.' table');
            $rows = self::csv((string) $this->get(route($route, ['format' => 'csv'] + $range + $query))->assertOk()->getContent());
            $columns = array_shift($rows);
            foreach ($rows as $row) {
                foreach ($row as $i => $cell) {
                    if (preg_match('/^-?\d+\.\d\d$/', $cell) === 1) {
                        $label = $row[0].($columns[1] === 'Category' ? ' › '.$row[1] : '');
                        $figures["{$name} file: {$label}: {$columns[$i]}"] = self::cents($cell);
                    }
                }
            }
        }

        return $figures;
    }

    /** @return array<string, int> each amount in the page's tables of this class, by its table, group, row and column */
    private static function cells(DOMXPath $page, string $class, string $where): array
    {
        $cells = [];

        foreach ($page->query("//table[contains(@class, '{$class}')]") as $table) {
            $caption = self::text($page->query('./caption', $table)->item(0));
            $columns = array_map(self::text(...), iterator_to_array($page->query('./thead/tr/th', $table)));
            $group = '';

            foreach ($page->query('.//tbody/tr | .//tfoot/tr', $table) as $row) {
                if ($page->query('./th[@scope="rowgroup"]', $row)->length === 1) {
                    $group = self::text($row);

                    continue;
                }

                $in = $row->parentNode?->nodeName === 'tfoot' ? 'foot' : $group;
                $of = self::text($page->query('./*[1]', $row)->item(0));
                $in = $of === 'Needs a category' ? '' : $in; // Under no group, whichever came last.
                foreach ($page->query('./*', $row) as $i => $cell) {
                    $amount = $page->query('.//*[@class="amount"]', $cell)->item(0);
                    if ($amount !== null) {
                        $cells["{$where}: {$columns[0]}/{$columns[$i]}, ".preg_replace('/ (?:Shared|Dana|Luis|Sam).*$/', '', $caption).": {$in} › {$of}"] = self::cents(self::text($amount));
                    }
                }
            }
        }

        return $cells;
    }

    private static function cents(string $printed): int
    {
        $plain = str_replace(["\u{2212}", '$', ',', '+', ' '], ['-', '', '', '', ''], $printed);
        self::assertMatchesRegularExpression('/^-?\d+\.\d\d$/', $plain, $printed);

        return (int) str_replace('.', '', $plain);
    }

    public function test_the_choice_stays_in_the_address(): void
    {
        $this->theHousehold();
        $luis = (string) $this->users['luis']->id;

        // Every link to one of the four pages keeps it, and a report says it where it is printed.
        foreach (['home', 'spending', 'reports.spending', 'reports.in-out', 'reports.net-worth'] as $route) {
            $page = $this->page(route($route, ['whose' => $luis]));
            foreach ($page->query('//main//a[@href]') as $a) {
                if ($route === 'home' && str_contains($a->getAttribute('href'), 'category=none')) {
                    continue; // What needs doing is the household's.
                }

                $path = (string) parse_url($a->getAttribute('href'), PHP_URL_PATH);
                parse_str((string) parse_url($a->getAttribute('href'), PHP_URL_QUERY), $q);
                if (in_array($path, ['/accounts', '/spending', '/spending/export', '/reports', '/spending/reports', '/spending/reports/in-and-out', '/spending/reports/net-worth'], true)) {
                    $this->assertSame($luis, $q['whose'] ?? null, "{$route}: ".$a->getAttribute('href'));
                }
            }
            if (str_starts_with($route, 'reports.')) {
                $this->assertStringContainsString('Luis Moreno', self::text($page->query('//p[contains(@class, "report-print-title")]')->item(0)));
            }
        }

        // The file of a filtered list has their rows only, and says whose.
        $form = $this->page(route('spending.export', ['whose' => $luis, 'month' => '2026-05']));
        $this->assertSame($luis, $form->query('//form//input[@name="whose"]')->item(0)?->getAttribute('value'));
        $file = $this->get(route('reports.in-out', ['whose' => $luis, 'format' => 'csv']));
        $this->assertStringContainsString('luis-moreno', (string) $file->headers->get('Content-Disposition'));
    }

    public function test_a_choice_nobody_offered_is_everyone(): void
    {
        $this->theHousehold();

        foreach (['nonsense', '999999', (string) $this->users['elena']->id] as $other) {
            foreach (['accounts.index', 'home', 'spending', 'reports.net-worth'] as $route) {
                $this->assertChosen($this->page(route($route, ['whose' => $other])), Whose::everyone());
            }
        }

        $this->get('/accounts?whose[]=1')->assertOk();
    }

    public function test_someone_turned_off_is_offered_while_an_account_is_theirs(): void
    {
        $this->theHousehold();
        app(People::class)->turnOff(HouseholdRoles::person($this->users['sam']));
        $this->assertSame(['Everyone', 'Shared', 'Dana Moreno', 'Luis Moreno'], $this->offered());

        app(People::class)->turnOff(HouseholdRoles::person($this->users['luis']));
        $this->assertSame(['Everyone', 'Shared', 'Dana Moreno', 'Luis Moreno'], $this->offered(), 'Two accounts are still theirs.');
    }

    public function test_the_account_form(): void
    {
        $this->users = HouseholdRoles::make();
        $this->travelTo('2026-10-24 18:00');
        $this->actingAs($this->users['dana']);
        $account = app(AccountService::class)->add('Test cash', AccountKind::Cash, Money::of('10.00'), '2026-09-30');
        $names = fn (string $uri): array => array_map(self::text(...), iterator_to_array($this->page($uri)->query('//input[@name="whose"]/following-sibling::span[1]')));

        $this->assertSame(['Shared', 'Dana Moreno', 'Luis Moreno', 'Sam Moreno'], $names("/accounts/{$account->id}/edit"));
        $this->assertSame(['Shared', 'Dana Moreno', 'Luis Moreno', 'Sam Moreno'], $names('/accounts/new'));

        $form = ['name' => 'Test cash', 'kind' => 'cash', 'opening_sign' => 'have', 'opening' => '10.00', 'opened_on' => '2026-09-30'];
        $this->from("/accounts/{$account->id}/edit")->put("/accounts/{$account->id}", $form + ['whose' => (string) $this->users['luis']->id])->assertSessionHasNoErrors();
        $this->assertSame($this->users['luis']->id, $account->refresh()->owner_user_id);
        $this->assertSame((string) $this->users['luis']->id, $this->page("/accounts/{$account->id}/edit")->query('//input[@name="whose"][@checked]')->item(0)?->getAttribute('value'));

        foreach ([(string) $this->users['elena']->id, '999999', 'everyone'] as $refused) {
            $this->from("/accounts/{$account->id}/edit")->put("/accounts/{$account->id}", $form + ['whose' => $refused])->assertSessionHasErrors();
            $this->assertSame($this->users['luis']->id, $account->refresh()->owner_user_id);
        }

        $this->post('/accounts', ['name' => 'Test tin', 'kind' => 'cash', 'opening_sign' => 'have', 'opening' => '5.00', 'opened_on' => '2026-09-30', 'whose' => (string) $this->users['dana']->id])->assertSessionHasNoErrors();
        $this->assertSame($this->users['dana']->id, Account::query()->where('name', 'Test tin')->sole()->owner_user_id);
    }

    public function test_a_household_of_one_sees_no_choice_anywhere(): void
    {
        $this->travelTo('2026-10-24 18:00');
        $dana = User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => 'a long test password']);
        $this->actingAs($dana);
        $account = app(AccountService::class)->add('Test cash', AccountKind::Cash, Money::of('10.00'), '2026-09-30');

        foreach (['/', '/accounts', '/accounts?whose=shared', "/accounts/{$account->id}/edit", '/accounts/new', '/spending', '/spending/reports', '/spending/reports/in-and-out', '/spending/reports/net-worth'] as $uri) {
            $page = $this->page($uri);
            $this->assertSame(0, $page->query('//*[@name="whose"]')->length, $uri);
            $this->assertStringNotContainsString('Whose', self::text($page->query('//main')->item(0)), $uri);
        }
    }

    private function theHousehold(): void
    {
        $this->buildThePlan();
        $this->giveTheAccounts($this->accounts);
        $this->at('2026-10-24 18:00');
        $this->actingAs($this->users['dana']);
    }

    private function page(string $uri): DOMXPath
    {
        return $this->xpath($this->htmlDocument((string) $this->get($uri)->assertOk()->getContent()));
    }

    /** @return list<string> what the Whose choice offers on Accounts */
    private function offered(): array
    {
        Auth::forgetGuards();
        $this->actingAs($this->users['dana']);

        return array_map(self::text(...), iterator_to_array($this->page('/accounts')->query('//select[@name="whose"]/option')));
    }

    private function assertChosen(DOMXPath $page, Whose $whose): void
    {
        $this->assertSame($whose->label, self::text($page->query('//select[@name="whose"]/option[@selected]')->item(0)));
    }

    /** @return array<string, string> a stat strip's figures by their label */
    private static function stats(DOMXPath $page): array
    {
        $stats = [];

        foreach ($page->query('//*[contains(@class, "stat-strip")]/div') as $div) {
            $stats[self::text($page->query('./p', $div)->item(0))] = self::text($page->query('./strong', $div)->item(0));
        }

        return $stats;
    }

    private static function text(?\DOMNode $node): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $node?->textContent));
    }

    private static function money(int $cents): string
    {
        return Money::ofMinor($cents)->format();
    }

    /** @return list<list<string>> */
    private static function csv(string $contents): array
    {
        return array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim(str_replace("\r", '', preg_replace('/^\x{FEFF}/u', '', $contents) ?? $contents))));
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  list<int>  $cents
     */
    private static function has(array $rows, string $month, array $cents): bool
    {
        foreach ($rows as $row) {
            if (str_contains($row[0], $month) || str_contains($row[0], Month::label($month))) {
                $row = array_map(static fn (string $cell): string => str_replace([',', '$', "\u{2212}"], ['', '', '-'], $cell), $row);

                return array_diff(array_map(static fn (int $c): string => Money::ofMinor($c)->toPlainString(), $cents), $row) === [];
            }
        }

        return false;
    }
}
