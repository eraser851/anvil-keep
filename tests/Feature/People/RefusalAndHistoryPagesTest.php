<?php

namespace Tests\Feature\People;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\History\Action;
use App\History\WhatTheyDid;
use App\Models\Account;
use App\Models\HistoryEntry;
use App\Models\User;
use App\Money\Money;
use App\People\People;
use App\People\Role;
use Illuminate\Support\Facades\Auth;
use ReflectionClass;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\TestCase;

/**
 * The page a viewer or a member gets where their role says no, and What they
 * did (Keep 0.7, plan section B; mockups viewer-refused and person-activity).
 */
class RefusalAndHistoryPagesTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    /** @var array{dana: User, luis: User, sam: User, elena: User} */
    private array $users;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-24 15:00:00');
        $this->users = HouseholdRoles::make();
        $this->as('dana');
        $this->account = app(AccountService::class)->add('Lakeshore wallet', AccountKind::Cash, Money::of('10.00'), '2026-09-30');
    }

    public function test_a_viewer_is_told_plainly_and_shown_the_way_back(): void
    {
        $this->as('sam');

        $page = $this->get("/accounts/{$this->account->id}/edit")->assertForbidden()
            ->assertSee('Viewers can look but not change')
            ->assertSee('Dana Moreno')
            ->assertSee(route('accounts.index'), false)
            ->assertDontSee('Lakeshore wallet');
        $this->assertGreaterThan(0, $this->xpath($this->htmlDocument((string) $page->getContent()))->query('//nav[@aria-label="Main"]')->length, 'Keep\'s own page, with the way round it.');

        // Someone who has not chosen a password yet can't help.
        app(People::class)->add('Noor Haddad', 'noor', Role::Member);
        $this->get("/accounts/{$this->account->id}/edit")->assertSee('Ask Dana Moreno or Luis Moreno if something needs changing.');

        // The same for an account that isn't there: nothing was looked up.
        $text = fn (string $uri): string => trim((string) preg_replace('/\s+/', ' ', $this->xpath($this->htmlDocument((string) $this->get($uri)->assertForbidden()->getContent()))->query('//main')->item(0)->textContent));
        $this->assertSame($text("/accounts/{$this->account->id}/edit"), $text('/accounts/999999/edit'));

        $this->put("/accounts/{$this->account->id}", ['name' => 'Another'])->assertForbidden()->assertSee('Viewers can look but not change');
        $this->assertSame('Lakeshore wallet', $this->account->refresh()->name);
        $this->get('/taxes/documents/999999/open')->assertForbidden()->assertDontSee('Lakeshore wallet');

        $this->getJson("/accounts/{$this->account->id}/edit")->assertForbidden()->assertHeader('Content-Type', 'application/json');
    }

    public function test_a_member_is_told_who_can(): void
    {
        $this->as('luis');

        $this->get('/settings/people')->assertForbidden()->assertSee('Dana Moreno')->assertDontSee('Viewers can look but not change');
        $this->post('/settings/people', ['name' => 'Noor', 'sign_in_name' => 'noor', 'role' => 'member'])->assertForbidden();
        $this->assertSame(4, User::query()->count());
    }

    public function test_what_they_did_by_day_with_who_did_it(): void
    {
        $service = app(AccountService::class);
        $luis = HouseholdRoles::person($this->users['luis']);
        $this->as('luis');
        $service->update($this->account, ['name' => 'Lakeshore <b>tin</b>']);
        $this->travel(1)->days();
        $service->update($this->account, ['owner_user_id' => $this->users['luis']->id]);
        $this->as('dana');
        $service->add('Only Dana did this', AccountKind::Cash, Money::zero(), '2026-09-30');
        app(People::class)->changeRole($luis, Role::Viewer);

        $page = $this->get("/settings/people/{$luis->id}/history")->assertOk()
            ->assertSee('Lakeshore &lt;b&gt;tin&lt;/b&gt;', false)
            ->assertSee('(Shared, now Luis Moreno)')
            ->assertSee('Changed by Dana Moreno from a member to a viewer')
            ->assertDontSee('Only Dana did this');
        $days = [];
        foreach ($this->xpath($this->htmlDocument((string) $page->getContent()))->query('//main//h2') as $h) {
            $days[] = trim($h->textContent);
        }
        $this->assertSame(['October 25, 2026', 'October 24, 2026'], array_values(array_filter($days, static fn (string $d): bool => str_contains($d, '2026'))));

        $this->get("/settings/people/{$luis->id}/history?before=2026-10-25")->assertOk()->assertDontSee('Changed by Dana Moreno');
        $this->get("/settings/people/{$luis->id}/history?before=2026-02-31")->assertOk()->assertSee('Changed by Dana Moreno');
        $this->get('/settings/people/'.HouseholdRoles::person($this->users['sam'])->id.'/history')->assertOk()->assertDontSee('Lakeshore');
    }

    /** Everything Keep writes down has a sentence here, whatever its row's values are, or were before a newer Keep. */
    public function test_every_action_has_a_sentence(): void
    {
        $luis = HouseholdRoles::person($this->users['luis']);
        $actions = array_values((new ReflectionClass(Action::class))->getConstants());
        $this->assertGreaterThan(120, count($actions));

        foreach ($actions as $action) {
            HistoryEntry::query()->toBase()->where('user_id', $this->users['luis']->id)->delete();

            foreach ([[null, null], [[], []], [['name' => 'Old', 'amount' => '-3.00', 'date' => '2026-09-02', 'tag' => 'A tag', 'tax_year' => 2025], ['name' => 'New', 'amount' => '12.50', 'date' => '2026-10-02', 'month' => '2026-10', 'tag' => 'A tag', 'set_by' => 'rule', 'rule' => 'A rule', 'rules' => ['A rule'], 'role' => 'viewer', 'tax_year' => 2026]]] as [$old, $new]) {
                HistoryEntry::query()->toBase()->insert([
                    'user_id' => $this->users['luis']->id, 'action' => $action, 'subject_type' => explode('.', $action)[0], 'subject_id' => 999999,
                    'old_values' => $old === null ? null : json_encode($old), 'new_values' => $new === null ? null : json_encode($new), 'happened_at' => '2026-10-24 12:00:00',
                ]);
            }

            foreach (WhatTheyDid::of($luis)['days'] as $lines) {
                foreach ($lines as $line) {
                    $said = html_entity_decode(strip_tags((string) $line));
                    $this->assertMatchesRegularExpression('/^\p{Lu}.*\S/u', $said, $action);
                    $this->assertStringNotContainsString($action, $said);
                }
            }
        }
    }

    private function as(string $who): void
    {
        Auth::forgetGuards();
        $this->actingAs($this->users[$who]);
    }
}
