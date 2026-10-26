<?php

namespace Tests\Feature\Screens;

use App\History\Action;
use App\History\History;
use App\Models\Category;
use App\Models\Transaction;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsTheHousehold;
use Tests\TestCase;

/**
 * Spending (plan items 8 and 9; mockup screen 7): the list with its filters,
 * the month's money in and out with transfers left out (KM1), the same by
 * category with the refund lowering its own category (KM17), and
 * categorizing many at once.
 */
class SpendingScreenTest extends TestCase
{
    use BuildsTheHousehold;
    use ParsesHtml;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTheHousehold();
    }

    public function test_octobers_money_in_and_out_and_what_needs_a_category(): void
    {
        $this->get(route('spending'))->assertOk()->assertSeeInOrder([
            'Only uncategorized (4)',
            'Money in', '$6,424.48', 'October, transfers left out',
            'Money out', '$5,152.23', 'October, transfers left out',
            'Left over', '$1,272.25', 'Money in less money out',
            'Need a category', '4', 'Show only these',
            'All accounts', 'October 2026',
        ])->assertSee('Showing 1 to 30 of 66.');
    }

    public function test_the_list_is_newest_first_and_shows_each_transfer_once(): void
    {
        $response = $this->get(route('spending'))->assertOk();

        // Newest first; within a day, the one added later first (TransactionList's order).
        $response->assertSeeInOrder([
            'Grand Lake Farmers Market', 'Apples and bread', 'Food › Groceries', 'Wallet cash', "\u{2212}\$24.00",
            'CHEVRON 0207713', 'Transportation › Fuel', 'Travel Rewards Visa', "\u{2212}\$52.04",
            'SQ *SIGHTGLASS COFFEE SAN FRANCISCO CA', 'Needs a category', 'Everyday Cash Mastercard', "\u{2212}\$5.50",
        ]);

        // "Everyday Checking → Travel Rewards Visa", no sign, and no box: a transfer takes no category (KM1).
        $response->assertSeeInOrder(['ATM WITHDRAWAL NORTHFIELD CU 1450 BROADWAY OAKLAND', 'Transfer', 'Everyday Checking <span aria-hidden="true">→</span><span class="visually-hidden">to</span> Wallet cash', '<span class="amount amount-transfer">$100.00</span>'], false);

        $xpath = $this->xpath($this->htmlDocument($response->getContent()));
        $transferRows = $xpath->query('//tr[contains(@class, "is-transfer")]');
        $this->assertGreaterThan(0, $transferRows->length);
        foreach ($transferRows as $row) {
            $this->assertSame(0, $xpath->query('.//input[@type="checkbox"]', $row)->length);
        }

        $this->get(route('spending', ['page' => 3]))->assertSee('Showing 61 to 66 of 66.')->assertSee('Previous page');
    }

    public function test_money_in_and_out_by_category(): void
    {
        $this->get(route('spending'))->assertOk()->assertSeeInOrder([
            'Money in and out by category',
            'Home › Rent or mortgage', '$1,850.00',
            'Food › Groceries', '$777.80',
            'Fun › Travel', '$730.60',
            'Shopping › Household', '$105.40',
            'Needs a category', '$76.25',
            'Health › Doctor', '$30.00',
            'Total', '$5,152.23',
            'Income › Paycheck', '$6,368.44',
            'Needs a category', '$45.00',
            'Income › Interest', '$11.04',
            'Total', '$6,424.48',
        ])->assertSee('<rect class="bar-fill" width="100.0" height="6"></rect>', false)
            ->assertSee('<rect class="bar-fill" width="42.0" height="6"></rect>', false);
    }

    public function test_the_filters(): void
    {
        $visa = $this->accounts['visa'];

        $this->get(route('spending', ['account' => $visa->id]))->assertOk()->assertSee('Showing all 14.')->assertSee('Travel Rewards Visa')
            ->assertSee('From Everyday Checking');

        $this->get(route('spending', ['uncategorized' => 1]))->assertSee('Showing all 4.')->assertSee('VENMO CASHOUT PPD ID 5264681992')->assertDontSee('Grand Lake Farmers Market');
        $this->get(route('spending', ['category' => 'none', 'month' => 'all']))->assertSee('Showing all 4.')->assertSee('All months');

        $groceries = $this->category('Food › Groceries');
        $this->get(route('spending', ['category' => $groceries->id]))->assertSee('Grand Lake Farmers Market')->assertDontSee('VENMO CASHOUT');

        $this->get(route('spending', ['q' => 'costco whse', 'month' => 'all']))->assertSee('Showing all 1.')->assertSee('Costco');
        $this->get(route('spending', ['q' => '64.00']))->assertSee('PAYPAL *INSTXFER MARKETPLACE SELLER 402-935-7733 CA')->assertSee('Showing all 1.');

        $this->get(route('spending', ['month' => '2026-09']))->assertOk()->assertSee('September 2026');
    }

    public function test_categorizing_several_at_once(): void
    {
        $dining = $this->category('Food › Dining out');
        $blue = Transaction::query()->where('payee', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423')->sole();
        $sight = Transaction::query()->where('payee', 'SQ *SIGHTGLASS COFFEE SAN FRANCISCO CA')->sole();
        $transfer = Transaction::query()->whereNotNull('transfer_peer_id')->firstOrFail();
        $back = route('spending', ['category' => 'none']);

        $this->post(route('spending.categorize'), ['picked' => [$blue->id, $sight->id, $transfer->id], 'category' => $dining->id, 'back' => $back])
            ->assertRedirect($back)
            ->assertSessionHas('status', 'Set Food › Dining out on 2 transactions.')
            ->assertSessionHas('status_detail', '1 transfer left as it was: a transfer takes no category.');

        $this->assertSame($dining->id, $blue->refresh()->category_id);
        $this->assertSame($dining->id, $sight->refresh()->category_id);
        $this->assertNull($transfer->refresh()->category_id);

        $entry = History::of('transaction', $blue->id)->first();
        $this->assertSame(Action::TRANSACTION_EDITED, $entry->action);
        $this->assertSame(2, History::batchSize($entry->batch));

        $this->get(route('spending'))->assertSee('Only uncategorized (2)');
    }

    public function test_categorizing_needs_ticks_and_a_category_and_refuses_a_retired_one(): void
    {
        $blue = Transaction::query()->where('payee', 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423')->sole();
        $video = Category::query()->where('name', 'Video rentals')->sole();

        $this->post(route('spending.categorize'), ['category' => $video->id])->assertSessionHasErrors('picked');
        $this->post(route('spending.categorize'), ['picked' => [$blue->id]])->assertSessionHasErrors('picked');
        $this->post(route('spending.categorize'), ['picked' => [$blue->id], 'category' => $video->id])
            ->assertSessionHasErrors(['form' => "Video rentals is retired, so it can't be chosen. Bring it back on the Categories page first."]);
        $this->assertNull($blue->refresh()->category_id);

        // Going back is only ever to an address of this site.
        $this->post(route('spending.categorize'), ['picked' => [$blue->id], 'category' => $this->category('Food › Dining out')->id, 'back' => 'https://example.com/elsewhere'])
            ->assertRedirect(route('spending'));
    }

    public function test_the_bulk_bar_works_without_the_page_script(): void
    {
        $xpath = $this->xpath($this->htmlDocument($this->get(route('spending'))->getContent()));

        $this->assertSame(1, $xpath->query('//form[@id="bulk-spending" and @method="post"]')->length);
        $boxes = $xpath->query('//table[@data-bulk-table="bulk-spending"]//tbody//input[@type="checkbox"]');
        $this->assertGreaterThan(20, $boxes->length);
        foreach ($boxes as $box) {
            $this->assertSame('bulk-spending', $box->getAttribute('form'));
            $this->assertSame('picked[]', $box->getAttribute('name'));
        }
    }
}
