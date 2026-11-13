<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Keep 0.3's expected figures for the Moreno household (HouseholdStatements/
 * expected.json) are what HouseholdStatements/expectations.php works out, they
 * add up, and they tie to the 0.2 figures in HouseholdYear/expected.json.
 * Nothing here uses Keep's code (none of 0.3 is built yet), so the test does
 * not boot the application.
 */
class HouseholdStatementsExpectationsTest extends TestCase
{
    private const DIR = __DIR__.'/../Support/HouseholdStatements';

    /** @return array<string, mixed> */
    private function statements(): array
    {
        return json_decode((string) file_get_contents(self::DIR.'/expected.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function year(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Support/HouseholdYear/expected.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_expected_json_is_what_the_script_works_out(): void
    {
        $computed = require self::DIR.'/expectations.php';
        $json = json_encode($computed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame((string) file_get_contents(self::DIR.'/expected.json'), $json);
    }

    public function test_the_statements_chain_and_add_up(): void
    {
        $s = $this->statements();
        $opening = ['chk' => 787038, 'visa' => -69631];

        foreach ($s['statements'] as $account => $info) {
            $this->assertCount(12, $info['statements']);
            $previous = $opening[$account];
            foreach ($info['statements'] as $st) {
                $this->assertSame($previous, $st['opening'], "{$account} {$st['end']}");
                $listed = array_sum(array_column($st['on_statement'], 'amount')) + array_sum(array_column($st['bank_only'], 'amount'));
                $this->assertSame($st['opening'] + $listed, $st['closing']);
                $this->assertSame($st['money_in'] - $st['money_out'], $listed);
                $this->assertSame($st['closing'] - $st['ticked_balance'], $st['difference']);
                $previous = $st['closing'];
            }
        }

        // Every statement reconciles by ticking, except October's checking, which has the fee Keep doesn't.
        foreach ($s['statements'] as $account => $info) {
            foreach ($info['statements'] as $st) {
                $this->assertSame($account === 'chk' && $st['month'] === '2026-10' ? -200 : 0, $st['difference'], "{$account} {$st['month']}");
            }
        }
    }

    public function test_october_checking_worked_by_hand(): void
    {
        $oct = $this->statements()['statements']['chk']['statements'][11];

        // Keep's balance on October 20 is $4,520.68. Not yet at the bank: check 1043 ($120.00) and
        // Starbucks on the 20th ($7.15). At the bank and not in Keep: the $2.00 fee.
        // So the statement says 4,520.68 + 120.00 + 7.15 - 2.00 = $4,645.83.
        $this->assertSame(452068, $oct['keep_balance_on_end']);
        $this->assertSame([-12000, -715], array_column($oct['outstanding'], 'amount'));
        $this->assertSame(452068 + 12000 + 715 - 200, $oct['closing']);
        $this->assertSame(464583, $oct['closing']);
        $this->assertSame(0, $oct['after_adding_what_the_bank_has']['difference']);

        // The card's October statement: Keep's -$1,653.35 on the 18th, less Home Depot's -$126.33 posted the 19th.
        $card = $this->statements()['statements']['visa']['statements'][11];
        $this->assertSame([-165335, -152702], [$card['keep_balance_on_end'], $card['closing']]);
    }

    public function test_the_three_cases_of_a_difference(): void
    {
        $r = $this->statements()['reconciling'];

        $this->assertSame(-200, $r['bank_fee']['help']['difference']);
        $this->assertSame([], $r['bank_fee']['help']['amount_is_the_difference']);
        $this->assertSame(['Riverside Piano Studio', 'Starbucks'], array_column($r['bank_fee']['help']['unticked_near_the_date'], 'payee'));

        $this->assertSame(2723, $r['duplicate']['ticked_everything']['difference']);
        $this->assertCount(1, $r['duplicate']['help']['duplicates']);

        $this->assertSame([235148, 231548, -3600], [$r['transposed']['statement_says'], $r['transposed']['typed'], $r['transposed']['difference']]);
        $this->assertSame(0, $r['transposed']['difference'] % 9);
        $this->assertSame(231548, $r['transposed']['help']['two_figures_swapped']['typed_balance']);

        $this->assertSame($r['ofx_balance_offered']['balance'], $r['ofx_balance_offered']['keep_balance_that_day']);
    }

    public function test_net_worth_ties_to_the_year_balances(): void
    {
        $s = $this->statements();
        $balances = $this->year()['balances'];
        $previous = array_sum($balances['2025-10-31']);

        foreach ($s['net_worth'] as $month => $n) {
            $this->assertSame(array_sum($balances[$n['day']]), $n['net_worth'], $month);
            $this->assertSame($n['net_worth'], array_sum($n['groups']));
            $this->assertSame($n['net_worth'] - $previous, $n['change']);
            $this->assertSame($s['reports']['money_in_and_out']['months'][$month]['net'], $n['change'], "{$month}: net worth changes by money in less money out");
            $previous = $n['net_worth'];
        }
        $this->assertSame(1195320, $s['net_worth']['2026-10']['net_worth']);
    }

    public function test_reports_equal_spending_and_budget(): void
    {
        $s = $this->statements()['reports'];
        $y = $this->year();

        foreach ($s['spending_by_category']['months'] as $month) {
            $actuals = $y['actuals'][$month];
            foreach ($s['spending_by_category']['categories'] as $category => $byMonth) {
                $this->assertSame($actuals['out'][$category] ?? 0, $byMonth[$month], "{$month} {$category}");
            }
            foreach ($actuals['out'] as $category => $amount) {
                $this->assertArrayHasKey($category, $s['spending_by_category']['categories']);
            }
            $this->assertSame($actuals['needs_category_out'], $s['spending_by_category']['needs_a_category'][$month]);
            $this->assertSame($actuals['total_out'], $s['spending_by_category']['totals'][$month]);
            $this->assertSame($actuals['total_in'], $s['money_in_and_out']['months'][$month]['in']);
            $this->assertSame($actuals['total_out'], $s['money_in_and_out']['months'][$month]['out']);

            $budget = $y['budget'][$month];
            if ($budget['budgeted']) {
                $this->assertSame($budget['total_out'], $s['spending_by_category']['totals'][$month]);
                foreach ($budget['categories'] as $category => $c) {
                    $this->assertSame($c['actual'], $s['spending_by_category']['categories'][$category][$month] ?? 0, "{$month} {$category}");
                }
            }
        }
        $this->assertSame(array_sum($s['spending_by_category']['totals']), $s['spending_by_category']['range_total']);
        $this->assertSame(array_sum($s['spending_by_category']['group_totals']) + array_sum($s['spending_by_category']['needs_a_category']), $s['spending_by_category']['range_total']);
        $this->assertSame(['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'], array_keys($s['home_six_months']));
    }

    public function test_the_export_sample(): void
    {
        $e = $this->statements()['export'];

        $this->assertSame('Date,Account,Payee,Bank text,Category,Memo,Amount,Currency,Transfer account,Reconciled,Transaction id,Split line,Bank id', $e['header']);
        $this->assertSame([
            "2026-10-12,Everyday Checking,Oakland Zoo Tickets,OAKLAND ZOO TICKETS OAKLAND CA,Fun \u{203A} Entertainment,\"'=54.00 for three, Sunday\",-54.00,USD,,2026-10-20,{id},,",
            "2026-10-18,Everyday Checking,Costco,COSTCO WHSE #0123 SAN LEANDRO CA,Food \u{203A} Groceries,Groceries and a new kettle,-168.59,USD,,2026-10-20,{id},1,",
            "2026-10-18,Everyday Checking,Costco,COSTCO WHSE #0123 SAN LEANDRO CA,Shopping \u{203A} Household,Electric kettle,-44.99,USD,,2026-10-20,{id},2,",
        ], $e['sample_rows']);
        // The Costco lines add up to the transaction: 168.59 + 44.99 = 213.58.
        $this->assertSame(21358, 16859 + 4499);
        $this->assertSame($this->statements()['reports']['money_in_and_out']['months']['2026-10']['net'], $e['sum_of_amounts']);
    }

    public function test_the_import_scenarios(): void
    {
        $i = $this->statements()['imports'];

        $this->assertSame(5, $i['w4_typed_match']['rows'][1]['days_apart']);
        $this->assertSame(421836 - 4611, $i['w4_typed_match']['balance_if_matched']);
        $this->assertSame($i['w2_reused_ids']['second']['bank_says'], $i['w2_reused_ids']['second']['balance_after']);
        $this->assertSame(-3971, $i['w2_reused_ids']['second']['with_0_2']['short_by']);

        foreach (['northfield-checking-2026-10-27.csv', 'pinecrest-2026-10-25.qfx', 'pinecrest-2026-10-27.qfx'] as $file) {
            $this->assertFileExists(self::DIR.'/samples/'.$file);
        }
    }

    public function test_the_files_from_other_apps(): void
    {
        $o = $this->statements()['other_apps'];

        foreach (['ynab', 'mint', 'monarch', 'qif'] as $key) {
            $this->assertFileExists(self::DIR.'/'.$o[$key]['file']);
            // Nine rows, one of them a transfer: in $2,840.77, out $2,037.80 in every file.
            $this->assertSame([9, 1, 284077, 203780], [$o[$key]['transactions'], $o[$key]['transfers'], $o[$key]['money_in'], $o[$key]['money_out']], $key);
            $this->assertSame($o[$key]['money_in'] - $o[$key]['money_out'], array_sum($o[$key]['by_category']), $key);
        }
        // QIF's Costco is split: groceries 121.88 and household 36.49.
        $this->assertSame(1, $o['qif']['split']);
        $this->assertSame(-3649, $o['qif']['by_category']["Shopping \u{203A} Household"]);
        // YNAB has one income category, so its interest lands in Paycheck until changed.
        $this->assertSame(284077, $o['ynab']['by_category']["Income \u{203A} Paycheck"]);
    }
}
