<?php

namespace Tests\Feature\Invest;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Balances\Balances;
use App\Balances\Lines;
use App\Budget\BudgetService;
use App\Invest\Activity;
use App\Invest\ActivityFiles\ActivityMappings;
use App\Invest\ActivityService;
use App\Invest\CashLegs;
use App\Invest\HoldingValue;
use App\Invest\Lots;
use App\Invest\Prices;
use App\Invest\Replay;
use App\Models\Account;
use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use App\Money\Money;
use App\Money\Price;
use App\Support\Month;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\BuildsThePlan;
use Tests\Support\InvestFixture;
use Tests\TestCase;

/**
 * Keep 0.5, step 10, against the fixture (tests/Support/HouseholdInvest): the
 * household's year, its 0.2 parts and the 0.4 extension built through Keep's
 * services; the four investment accounts added and the HSA changed, as
 * TradeLegsFixtureTest does; the activity no file carries typed by hand
 * through Keep's own path (the brokerage's opening positions, splits and
 * symbol change, the IRA's and the HSA's activity); then the brokerage's and
 * the exchange's sample activity files brought in through the import screens
 * (the file, the columns and actions, the review, the button), as a person
 * would, and the April 30 sale changed to its chosen lots afterwards, as
 * expected.json's note says.
 *
 * Checked against expected.json, worked out without Keep's code: every
 * activity (each imported row the fixture's own, field by field, the wallet's
 * halves of the two transfers added with them), the lots and sale pieces, every
 * cash row, each account's cash and holdings at every month end, what each
 * month's money in and out gains, October's spending and budget unchanged; then
 * the same two files imported again add nothing.
 *
 * The files carry no memo: an imported row's memo is the file's description,
 * so the stand-alone fee's and the interest's cash rows say the file's words
 * ("ACCOUNT MAINTENANCE FEE", "CREDIT INTEREST") where the fixture typed its
 * own. Everything else is the fixture's to the cent and the last decimal.
 */
class ActivityImportFixtureTest extends TestCase
{
    use BuildsThePlan;
    use RunsOnEngines;

    private function activityFile(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents(base_path('tests/Support/HouseholdInvest/samples/'.$name)));
    }

    private static function token(TestResponse $response): string
    {
        preg_match('~/import/([0-9a-f]{32})/~', (string) $response->headers->get('Location'), $m);

        return $m[1] ?? '';
    }

    public function test_the_sample_activity_files_import_as_the_fixtures_activity(): void
    {
        $this->buildThePlan();
        $expected = InvestFixture::expected();
        $invest = InvestFixture::invest();
        $balances = app(Balances::class);
        $lines = app(Lines::class);
        $months = $invest['months'];
        $before = $lines->byMonth($months[0], end($months));
        $needCategoryBefore = $balances->needCategory();

        // The accounts, as TradeLegsFixtureTest makes them.
        $accounts = ['hsa' => $this->accounts['hsa']->id];
        foreach ($invest['new_accounts'] as $a) {
            $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
        }
        foreach ($invest['changed_accounts'] as $a) {
            app(AccountService::class)->update($this->accounts[$a['key']]->refresh(), ['kind' => AccountKind::from($a['kind']), 'tax_advantaged' => $a['tax_advantaged']]);
        }
        $ids = ['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)];

        // What no file carries, typed by hand through Keep's own path, in the order entered.
        $service = app(ActivityService::class);
        $made = [];
        foreach ($invest['activities'] as $a) {
            if (($a['account'] === 'brk' && in_array($a['kind'], ['opening', 'split', 'symbol_change'], true)) || in_array($a['account'], ['ira', 'hsa'], true)) {
                $made[$a['id']] = $service->add(InvestFixture::fields($a, $ids));
            }
        }
        $this->assertCount(14, $made);

        // ---------- The brokerage's file, the first time: the columns and actions step, the review, the button.
        $upload = $this->post(route('plan.investments.activity.import.upload'), ['account' => $accounts['brk'], 'file' => $this->activityFile('brokerage-activity.csv')]);
        $token = self::token($upload);
        $upload->assertRedirect(route('plan.investments.activity.import.map', $token));

        $map = $this->get(route('plan.investments.activity.import.map', $token))->assertOk()
            ->assertSee('brokerage-activity.csv')->assertSee('20 rows')->assertSee('into Harborview Brokerage')
            ->assertSee('Keep guessed each column from its name')
            ->assertSee('Unknown: its rows are listed and not imported')
            ->assertSee('It is not tax or investment advice.');
        $html = (string) $map->getContent();
        foreach (['date' => 'Trade Date', 'action' => 'Action', 'symbol' => 'Symbol', 'description' => 'Description', 'quantity' => 'Quantity', 'price' => 'Price', 'amount' => 'Amount', 'fee' => 'Fee'] as $role => $column) {
            $this->assertMatchesRegularExpression('~<select id="map-'.$role.'" name="col_'.$role.'"[^>]*>.*?<option value="'.$column.'" selected~s', $html, "the {$role} column");
        }
        $this->assertMatchesRegularExpression('~name="sign" value="minus" checked~', $html, 'sales are minus in this file');
        // Each action guessed from Keep's words, Journal unknown; the fee category Bills › Interest and fees.
        $mapping = $invest['imports']['brokerage'];
        $inFile = ['Buy', 'Dividend', 'Sell', 'Fee', 'Reinvestment', 'Journal', 'Cash in Lieu', 'Interest'];
        foreach ($inFile as $i => $action) {
            $want = $mapping['actions'][$action] ?? '';
            $this->assertMatchesRegularExpression('~<select id="am-'.$i.'" name="action\['.$i.'\]"[^>]*>.*?<option value="'.$want.'" selected~s', $html, "{$action} guessed");
        }
        $feeCategory = $this->categoryId($mapping['fee_category']);
        $this->assertMatchesRegularExpression('~<option value="'.$feeCategory.'" selected>Interest and fees</option>~', $html);

        $columns = [];
        foreach ($mapping['columns'] as $role => $column) {
            $columns['col_'.$role] = $column;
        }
        $this->post(route('plan.investments.activity.import.map.store', $token), $columns + [
            'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'fee_category' => $feeCategory, 'transfer_account' => '', 'remember' => '1',
            'action' => array_map(static fn (string $a): string => $mapping['actions'][$a] ?? '', $inFile),
        ])->assertSessionHasNoErrors()->assertRedirect(route('plan.investments.activity.import.review', $token));

        $want = $expected['imports']['brokerage'];
        $review = $this->get(route('plan.investments.activity.import.review', $token))->assertOk()
            ->assertSee('<strong>18</strong> to import', false)
            ->assertSee('<strong>1</strong> duplicate, left out', false)
            ->assertSee('<strong>1</strong> set to "Not imported"', false)
            ->assertSee('<strong>1</strong> with its sign flipped, read by its action', false)
            ->assertSee('Duplicate of line 4: left out')
            ->assertSee('Its quantity is plus where this file&#039;s sales are minus: read as a sale of 50.000000', false)
            ->assertSee('First in, first out; you can choose its lots afterwards')
            ->assertSee('"Journal" is set to "Not imported" for this account')
            ->assertSee('Import 18 rows')
            ->assertDontSee('can\'t be imported as it is');
        $this->assertSame([5], array_column($want['duplicates'], 'line'));
        $this->assertSame([12], array_column($want['unknown_actions'], 'line'));
        $this->assertSame([8], array_column($want['sign_flipped'], 'line'));
        $this->assertSame(14, DB::table('investment_activities')->count(), 'The review adds nothing.');
        $this->assertStringContainsString('name="keep[5]"', (string) $review->getContent());

        $this->post(route('plan.investments.activity.import.commit', $token))->assertSessionHasNoErrors()
            ->assertRedirect(route('plan.investments.activity', ['account' => $accounts['brk']]));
        $this->get(route('plan.investments.activity', ['account' => $accounts['brk']]))->assertOk()
            ->assertSee('From brokerage-activity.csv: imported 18 activities into Harborview Brokerage.')->assertSee('2 rows left out, as the review listed.');
        $this->assertNotNull(app(ActivityMappings::class)->remembered($accounts['brk']));

        foreach ($want['imported'] as $row) {
            $made[$row['activity']] = (int) DB::table('investment_activities')->where('account_id', $accounts['brk'])->where('import_line', $row['line'])->value('id');
        }

        // The April 30 sale, imported first in, first out, changed afterwards to the lots named to the broker.
        $a22 = array_column($invest['activities'], null, 'id')['a22'];
        $this->post(route('plan.investments.activity.lots.store', $made['a22']), ['pick' => [$made['a03'] => '8', $made['a04'] => '12']])->assertSessionHasNoErrors();
        $this->assertSame([['origin' => $made['a03'], 'quantity' => '8.000000'], ['origin' => $made['a04'], 'quantity' => '12.000000']], DB::table('lot_picks')->where('sale_activity_id', $made['a22'])->orderBy('id')->get(['origin_activity_id', 'quantity'])->map(fn ($p) => ['origin' => (int) $p->origin_activity_id, 'quantity' => (string) $p->quantity])->all());
        $this->assertCount(2, $a22['picks']);

        // ---------- The exchange's file: the transfers' other halves go in the hardware wallet.
        $upload = $this->post(route('plan.investments.activity.import.upload'), ['account' => $accounts['exch'], 'file' => $this->activityFile('exchange-activity.csv')]);
        $token = self::token($upload);
        $upload->assertRedirect(route('plan.investments.activity.import.map', $token));
        $html = (string) $this->get(route('plan.investments.activity.import.map', $token))->assertOk()->getContent();
        $mapping = $invest['imports']['exchange'];
        foreach ($mapping['columns'] as $role => $column) {
            $this->assertMatchesRegularExpression('~<select id="map-'.str_replace('_', '-', $role).'" name="col_'.$role.'"[^>]*>.*?<option value="'.$column.'" selected~s', $html, "the {$role} column");
        }
        $inFile = ['Buy', 'Sell', 'Convert', 'Dust Conversion', 'Withdrawal', 'Staking Reward', 'Deposit'];
        foreach ($inFile as $i => $action) {
            $this->assertMatchesRegularExpression('~<select id="am-'.$i.'" name="action\['.$i.'\]"[^>]*>.*?<option value="'.($mapping['actions'][$action] ?? '').'" selected~s', $html, "{$action} guessed");
        }
        $columns = [];
        foreach ($mapping['columns'] as $role => $column) {
            $columns['col_'.$role] = $column;
        }
        // Without the account transfers go to, the step says so under that field.
        $this->from(route('plan.investments.activity.import.map', $token))->post(route('plan.investments.activity.import.map.store', $token), $columns + [
            'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'fee_category' => '', 'transfer_account' => '', 'remember' => '1',
            'action' => array_map(static fn (string $a): string => $mapping['actions'][$a] ?? '', $inFile),
        ])->assertSessionHasErrors(['transfer_account']);
        $this->post(route('plan.investments.activity.import.map.store', $token), $columns + [
            'format' => 'YYYY-MM-DD', 'decimal' => '.', 'sign' => 'minus', 'fee_category' => '', 'transfer_account' => $accounts[$mapping['transfer_account']], 'remember' => '1',
            'action' => array_map(static fn (string $a): string => $mapping['actions'][$a] ?? '', $inFile),
        ])->assertSessionHasNoErrors()->assertRedirect(route('plan.investments.activity.import.review', $token));

        $want = $expected['imports']['exchange'];
        $this->get(route('plan.investments.activity.import.review', $token))->assertOk()
            ->assertSee('<strong>8</strong> to import', false)
            ->assertSee('<strong>1</strong> duplicate, left out', false)
            ->assertSee('<strong>1</strong> set to "Not imported"', false)
            ->assertSee('<strong>2</strong> refused until you type a value', false)
            ->assertSee('<strong>1</strong> with its sign flipped, read by its action', false)
            ->assertSee('Duplicate of line 4 (ID TX-1003): left out')
            ->assertSee('Refused: '.$want['refused'][0]['reason'])->assertSee('Dollar value of the trade')
            ->assertSee('Refused: '.$want['refused'][1]['reason'])->assertSee('Fee&#039;s dollar value', false)
            ->assertSee('read as a sale of 0.01000000')
            ->assertSee('For 0.651234567890123456 ETH: a sale of the BTC and a buy of the ETH at $1,702.40')
            ->assertSee('To Hardware wallet; network fee 0.00001200 BTC at $1.14, a small sale')
            ->assertSee('From Hardware wallet; its half is added there')
            ->assertSee('Import 8 rows');
        $this->assertSame([[8, 'Coin for coin needs a dollar value.'], [10, 'The network fee needs a dollar value.']], array_map(static fn (array $r): array => [$r['line'], $r['reason']], $want['refused']));
        $this->post(route('plan.investments.activity.import.commit', $token))->assertSessionHasNoErrors();
        $this->get(route('plan.investments.activity', ['account' => $accounts['exch']]))->assertOk()->assertSee('From exchange-activity.csv: imported 8 activities into Coin exchange.');

        foreach ($want['imported'] as $row) {
            $made[$row['activity']] = (int) DB::table('investment_activities')->where('account_id', $accounts['exch'])->where('import_line', $row['line'])->value('id');
        }
        // The wallet's halves of the two transfers, made with them.
        $made['a30'] = (int) DB::table('investment_activities')->where('id', $made['a29'])->value('peer_activity_id');
        $made['a33'] = (int) DB::table('investment_activities')->where('id', $made['a34'])->value('peer_activity_id');
        $this->assertSame([$accounts['wal'], $accounts['wal']], [(int) DB::table('investment_activities')->where('id', $made['a30'])->value('account_id'), (int) DB::table('investment_activities')->where('id', $made['a33'])->value('account_id')]);

        // ---------- Every activity is the fixture's.
        $this->assertSame($expected['counts']['activities'], count($made));
        $this->assertSame($expected['counts']['activities'], DB::table('investment_activities')->count());
        $this->assertSame(array_values($made), array_values(array_unique($made)));
        foreach ($invest['activities'] as $a) {
            $this->assertSame(self::comparable(InvestFixture::fields($a, $ids)), self::comparable((array) DB::table('investment_activities')->where('id', $made[$a['id']])->first()), "{$a['id']} ({$a['kind']} on {$a['date']})");
        }
        $this->assertSame('ACCOUNT MAINTENANCE FEE', DB::table('investment_activities')->where('id', $made['a16'])->value('memo'), 'the memo is the file\'s description');

        $key = array_flip($made);
        $accountKey = array_flip($accounts);
        $this->assertTheLotsAndPieces($expected, $key, $accountKey, $ids);

        // ---------- Every cash row, as expected.json lists them (the fee's and the interest's payees are the file's words).
        $wanted = array_map(static fn (array $list): array => array_map(static fn (array $r): array => array_replace($r, ['what' => match ($r['activity']) {
            'a16' => 'ACCOUNT MAINTENANCE FEE',
            'a42' => 'CREDIT INTEREST',
            default => ucfirst($r['what']),
        }]), $list), $expected['cash']);
        $this->assertSame(self::sorted($wanted), self::sorted($this->cashRows($key, $accountKey)));

        // Each account's cash and holdings at every month end.
        foreach (InvestFixture::priceRows() as [$date, $symbol, $price]) {
            if (isset($ids['securities'][$symbol])) {
                app(Prices::class)->add($ids['securities'][$symbol], $date, Price::of($price));
            }
        }
        $history = app(Prices::class)->history();
        $scales = DB::table('securities')->pluck('scale', 'id')->map(static fn ($s): int => (int) $s)->all();
        $checked = 0;
        foreach ($expected['month_ends'] as $end) {
            $open = $this->openLotsOn($end['date']);
            foreach ($end['accounts'] as $account => $figures) {
                $this->assertSame($figures['cash'], $balances->on(Account::query()->findOrFail($accounts[$account]), $end['date'])?->minor(), "{$account} cash on {$end['date']}");
                $total = 0;
                foreach ($figures['holdings'] as $symbol => $h) {
                    $security = $ids['securities'][$symbol];
                    $v = HoldingValue::of($open[Replay::key($accounts[$account], $security)] ?? [], $scales[$security], $history->on($security, $end['date']), $end['date']);
                    $this->assertSame([$h['quantity'], $h['value'], $h['basis_open']], [$v->quantity->toPlainString(), $v->value->minor(), $v->basisOpen?->minor()], "{$account} {$symbol} on {$end['date']}");
                    $total += $v->value->minor();
                    $checked++;
                }
                $this->assertSame($figures['holdings_value'], $total, "{$account}'s holdings on {$end['date']}");
            }
        }
        $this->assertGreaterThan(80, $checked);

        // Each month: only the dividends, the interest and the fee are added; the trade legs are left out.
        $after = $lines->byMonth($months[0], end($months));
        $labels = Category::query()->with('group')->get()->mapWithKeys(fn (Category $c): array => [$c->id => $c->label()])->all();
        foreach ($months as $month) {
            $in = [];
            $out = [];
            foreach ($after[$month]->byCategory + $before[$month]->byCategory as $id => $unused) {
                $added = $after[$month]->of($id)->minus($before[$month]->of($id))->minor();
                if ($added > 0) {
                    $in[$labels[$id]] = $added;
                } elseif ($added < 0) {
                    $out[$labels[$id]] = -$added;
                }
            }
            $this->assertEquals($expected['income_and_spending_by_month'][$month]['money_in_added'], $in, "money in added in {$month}");
            $this->assertEquals($expected['income_and_spending_by_month'][$month]['money_out_added'], $out, "money out added in {$month}");
            $legs = (int) Transaction::query()->whereNotNull('investment_activity_id')->whereBetween('date', [Month::first($month)->format('Y-m-d'), Month::last($month)->format('Y-m-d')])->sum('amount_minor');
            $this->assertSame($expected['income_and_spending_by_month'][$month]['trade_legs_left_out'], $legs, "trade legs in {$month}");
        }
        $october = $expected['october_2026'];
        $spending = $balances->spendingMonth(2026, 10);
        $budget = app(BudgetService::class)->month('2026-10');
        $this->assertSame([$october['total_out'], $october['total_in']], [$spending->totalOut->minor(), $spending->totalIn->minor()]);
        $this->assertSame([$october['budget_spent_all'], $october['budget_spent_in_budgeted'], $october['budget_left']], [$budget->totalOut->minor(), $budget->totalSpent->minor(), $budget->totalLeft->minor()]);
        $this->assertSame($needCategoryBefore, $balances->needCategory());
        $this->assertSame([], app(CashLegs::class)->problems());

        // ---------- The same two files again: the remembered columns go straight to the review, and nothing is added.
        $snapshot = $this->snapshot();
        foreach (['brk' => ['brokerage-activity.csv', 18, 'already in Keep'], 'exch' => ['exchange-activity.csv', 8, 'already in Keep']] as $account => [$file, $already]) {
            $again = $this->post(route('plan.investments.activity.import.upload'), ['account' => $accounts[$account], 'file' => $this->activityFile($file)]);
            $token = self::token($again);
            $again->assertRedirect(route('plan.investments.activity.import.review', $token));
            $this->get(route('plan.investments.activity.import.review', $token))->assertOk()
                ->assertSee('<strong>0</strong> to import', false)->assertSee("<strong>{$already}</strong> already in Keep, left out", false)
                ->assertDontSee('Import 0 rows')->assertSee('Nothing in this file is added to Keep');
            $this->post(route('plan.investments.activity.import.commit', $token))->assertSessionHasNoErrors();
        }
        $this->assertSame($snapshot, $this->snapshot(), 'A second import of the same files adds nothing.');

        // ---------- December 14 (the follow-up to step 10): each file undone as a whole leaves what was typed by hand.
        $files = Import::query()->activityFiles()->orderBy('id')->get();
        $this->assertSame([['brokerage-activity.csv', 18], ['exchange-activity.csv', 8]], $files->map(fn (Import $f): array => [$f->file_name, $f->added_count])->all(), 'a file that adds nothing is not recorded');
        $this->assertSame(18, DB::table('investment_activities')->where('import_id', $files[0]->id)->count());
        $this->assertSame(10, DB::table('investment_activities')->where('import_id', $files[1]->id)->count(), 'the wallet\'s halves of the two transfers are the file\'s too');
        $this->get(route('plan.investments.activity.imports.undo', $files[0]->id))->assertOk()
            ->assertSee('The sale of QRTZ on Apr 30, 2026 in Harborview Brokerage: its lots were chosen.')
            ->assertSee('18 activities, in Harborview Brokerage;')->assertSee('Undo this file')->assertDontSee('can\'t be undone as things are', false);
        $this->get(route('plan.investments.activity.imports.undo', $files[1]->id))->assertOk()->assertSee('10 activities, in Coin exchange and Hardware wallet');
        foreach ($files as $file) {
            $this->post(route('plan.investments.activity.imports.undo.store', $file->id))->assertSessionHasNoErrors();
        }
        $this->assertSame(14, DB::table('investment_activities')->count());
        $this->assertSame(0, DB::table('investment_activities')->whereNotNull('import_id')->count());
        $hand = array_values(array_map(static fn (array $a): string => $a['id'], array_filter($invest['activities'], static fn (array $a): bool => ($a['account'] === 'brk' && in_array($a['kind'], ['opening', 'split', 'symbol_change'], true)) || in_array($a['account'], ['ira', 'hsa'], true))));
        $this->assertEqualsCanonicalizing(array_map(static fn (string $id): int => $made[$id], $hand), array_map('intval', DB::table('investment_activities')->pluck('id')->all()));
        $this->assertSame([], app(CashLegs::class)->problems());
        $this->assertEquals(app(Lots::class)->replay()->pieces, app(Lots::class)->rebuild()->pieces);
        $this->assertSame(count(app(Lots::class)->replay()->lots), DB::table('lots')->count());
        $this->assertSame($needCategoryBefore, $balances->needCategory());
    }

    /** The lots and pieces stored, against expected.json. */
    private function assertTheLotsAndPieces(array $expected, array $key, array $accountKey, array $ids): void
    {
        $this->assertSame($expected['counts']['lots_made'], DB::table('lots')->count());
        $open = [];
        $security = array_flip($ids['securities']);
        foreach (DB::table('lots')->orderBy('acquired_on')->orderBy('id')->get() as $lot) {
            if (preg_match('/^0\.?0*$/', (string) $lot->quantity_open) === 1) {
                continue;
            }
            $open[$accountKey[(int) $lot->account_id].'|'.$security[(int) $lot->security_id]][] = [
                'origin' => $key[(int) $lot->origin_activity_id],
                'acquired' => substr((string) $lot->acquired_on, 0, 10),
                'quantity_open' => (string) $lot->quantity_open,
                'basis_open' => $lot->basis_open_minor === null ? null : (int) $lot->basis_open_minor,
            ];
        }
        $wantedLots = array_filter($expected['lots_at_end']);
        ksort($wantedLots);
        ksort($open);
        $this->assertSame($wantedLots, $open);

        $pieces = DB::table('sale_pieces')->get()->map(static fn (object $p): array => [
            $key[(int) $p->sale_activity_id], $key[(int) $p->origin_activity_id], (string) $p->quantity, (int) $p->proceeds_minor,
            $p->basis_minor === null ? null : (int) $p->basis_minor, substr((string) $p->acquired_on, 0, 10), substr((string) $p->sold_on, 0, 10), (string) $p->term,
        ])->all();
        $wantedPieces = array_map(static fn (array $p): array => [$p['sale'], $p['origin'], $p['quantity'], $p['proceeds'], $p['basis'], $p['acquired'], $p['sold'], $p['term']], $expected['sale_pieces']);
        sort($pieces);
        sort($wantedPieces);
        $this->assertSame($wantedPieces, $pieces);
    }

    /** @return array<string, list<array<string, mixed>>> each investment account's cash rows, as expected.json lists them */
    private function cashRows(array $key, array $accountKey): array
    {
        $rows = Transaction::query()->with('category.group')
            ->where(fn ($q) => $q->whereNotNull('investment_activity_id')->orWhereIn('id', DB::table('investment_activities')->whereNotNull('transaction_id')->pluck('transaction_id')->all()))
            ->orderBy('date')->orderBy('id')->get();
        $own = DB::table('investment_activities')->whereNotNull('transaction_id')->pluck('id', 'transaction_id')->all();
        $found = [];
        foreach ($rows as $row) {
            $found[$accountKey[$row->account_id]][] = [
                'date' => $row->date->format('Y-m-d'),
                'amount' => $row->amount_minor,
                'what' => $row->payee,
                'trade_leg' => $row->isTradeLeg(),
                'category' => $row->category?->label(),
                'activity' => $key[$row->investment_activity_id ?? $own[$row->id]],
            ];
        }

        return $found;
    }

    private static function sorted(array $byAccount): array
    {
        ksort($byAccount);
        foreach ($byAccount as &$list) {
            usort($list, static fn (array $x, array $y): int => [$x['date'], $x['activity'], -$x['amount']] <=> [$y['date'], $y['activity'], -$y['amount']]);
        }

        return $byAccount;
    }

    /**
     * An activity's columns as the comparison reads them: the fixture's fields,
     * without the memo (a file carries its own words) and with a network fee of
     * nothing written as none (the fixture's send-back states a fee of 0; the
     * file has no fee for it).
     */
    private static function comparable(array $row): array
    {
        $fields = array_keys(InvestFixture::fields(InvestFixture::invest()['activities'][0], ['accounts' => ['brk' => 0], 'securities' => ['HLI' => 0]]));
        $out = [];
        foreach (array_diff($fields, ['memo']) as $field) {
            $value = $row[$field] ?? null;
            $out[$field] = match ($field) {
                'date', 'acquired_on' => $value === null ? null : substr((string) $value, 0, 10),
                'basis_unknown' => (bool) $value,
                'account_id', 'security_id', 'other_account_id', 'other_security_id', 'amount_minor', 'basis_minor', 'ratio_new', 'ratio_old' => $value === null ? null : (int) $value,
                'fee_quantity' => $value === null || preg_match('/^0\.?0*$/', (string) $value) === 1 ? null : (string) $value,
                default => $value === null ? null : (string) $value,
            };
        }
        if ($out['kind'] === 'transfer_out' && $out['fee_quantity'] === null) {
            $out['fee_minor'] = null;
        } elseif ($row['fee_minor'] !== null) {
            $out['fee_minor'] = (int) $row['fee_minor'];
        }

        return $out;
    }

    /** What a second import must leave as it was. */
    private function snapshot(): array
    {
        return [
            'activities' => DB::table('investment_activities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'lots' => DB::table('lots')->count(),
            'pieces' => DB::table('sale_pieces')->count(),
            'cash' => Transaction::query()->orderBy('id')->get(['id', 'account_id', 'date', 'amount_minor', 'payee'])->toArray(),
            'history' => DB::table('activity_history')->count(),
        ];
    }

    private function categoryId(string $label): int
    {
        [$group, $name] = explode(" \u{203A} ", $label);

        return (int) DB::table('categories')->join('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->where('category_groups.name', $group)->where('categories.name', $name)->value('categories.id');
    }

    private function openLotsOn(string $date): array
    {
        $lots = app(Lots::class);
        $all = $lots->activities();
        $peers = [];
        foreach ($all as $a) {
            if ($a->date <= $date && $a->peerActivityId !== null) {
                $peers[(int) $a->peerActivityId] = true;
            }
        }

        return $lots->replayer()->run(array_values(array_filter($all, static fn (Activity $a): bool => $a->date <= $date || isset($peers[(int) $a->id]))))->openLots();
    }
}
