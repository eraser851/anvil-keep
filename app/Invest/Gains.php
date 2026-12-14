<?php

namespace App\Invest;

use App\Export\CsvWriter;
use App\Export\Plain;
use App\Models\Account;
use App\Money\Money;
use App\Money\Quantity;
use App\Support\Show;
use Illuminate\Support\Facades\DB;

/**
 * Realized gains, the capital-gains summary for a tax year and the received
 * coins (Keep 0.5, plan section H, step 11; mockups YM35 to YM40).
 *
 * Every figure is the replay's: the sale pieces and received coins of
 * {@see Lots::replay()} over the stored activity, nothing worked out again
 * here but sums of whole cents. Wash sales and any other rule that can change
 * a gain are not computed (Y10): the pages say so in their first lines.
 *
 * The summary for a year (Y14): the pieces sold that year, short term and long
 * term, with their proceeds, basis and gain added up; a piece in a
 * tax-advantaged account is left out and counted; a piece whose basis is
 * missing is left out and counted; a network fee's piece counts like any
 * other; received coins are listed apart and are in no total.
 */
final class Gains
{
    private ?ReplayResult $result = null;

    public function __construct(private readonly Lots $lots) {}

    /**
     * Every sale piece, in the replay's order, with what the pages show of it.
     *
     * @return list<array{piece: SalePiece, symbol: string, account: Account, what: string, note: ?string, tax_advantaged: bool, basis_missing: bool}>
     */
    public function pieces(?string $year = null, ?int $accountId = null, ?Term $term = null): array
    {
        $accounts = Account::query()->get()->keyBy('id');
        $activities = DB::table('investment_activities')->get(['id', 'kind', 'date', 'other_security_id', 'peer_activity_id', 'other_account_id'])->keyBy('id');
        $rows = [];

        foreach ($this->result()->pieces as $piece) {
            if ($year !== null && substr($piece->soldOn, 0, 4) !== $year) {
                continue;
            }

            if ($accountId !== null && (int) $piece->accountId !== $accountId) {
                continue;
            }

            if ($term !== null && $piece->term !== $term) {
                continue;
            }

            $account = $accounts[(int) $piece->accountId];
            $sale = $activities[(int) $piece->saleActivityId] ?? null;
            $rows[] = [
                'piece' => $piece,
                'symbol' => Securities::symbolOn((int) $piece->securityId, $piece->soldOn),
                'account' => $account,
                'what' => self::what($piece->saleKind),
                'note' => self::note($piece, $sale),
                'tax_advantaged' => (bool) $account->tax_advantaged,
                'basis_missing' => $piece->basis === null,
            ];
        }

        return $rows;
    }

    /** How many sales, trades and fees the pieces come from. */
    public static function saleCount(array $rows): int
    {
        return count(array_unique(array_map(static fn (array $r): string => (string) $r['piece']->saleActivityId, $rows)));
    }

    /** @return list<string> the years with a sale piece, latest first */
    public function years(): array
    {
        $years = array_values(array_unique(array_map(static fn (SalePiece $p): string => substr($p->soldOn, 0, 4), $this->result()->pieces)));
        rsort($years);

        return $years;
    }

    /**
     * The capital-gains summary for a tax year.
     *
     * @return array{
     *   year: string,
     *   short: array{pieces: int, proceeds: Money, basis: Money, gain: Money},
     *   long: array{pieces: int, proceeds: Money, basis: Money, gain: Money},
     *   counted: list<array<string, mixed>>,
     *   basis_missing: list<array<string, mixed>>,
     *   tax_advantaged: list<array<string, mixed>>,
     *   received: list<array<string, mixed>>,
     * }
     */
    public function summary(string $year): array
    {
        $totals = [Term::Short->value => self::zero(), Term::Long->value => self::zero()];
        $counted = [];
        $missing = [];
        $advantaged = [];

        foreach ($this->pieces($year) as $row) {
            if ($row['tax_advantaged']) {
                $advantaged[] = $row;

                continue;
            }

            if ($row['basis_missing']) {
                $missing[] = $row;

                continue;
            }

            $piece = $row['piece'];
            $t = &$totals[$piece->term->value];
            $t['pieces']++;
            $t['proceeds'] = $t['proceeds']->plus($piece->proceeds);
            $t['basis'] = $t['basis']->plus($piece->basis);
            $t['gain'] = $t['gain']->plus($piece->gain());
            unset($t);
            $counted[] = $row;
        }

        return [
            'year' => $year,
            'short' => $totals[Term::Short->value],
            'long' => $totals[Term::Long->value],
            'counted' => $counted,
            'basis_missing' => $missing,
            'tax_advantaged' => $advantaged,
            'received' => $this->received($year),
        ];
    }

    /**
     * Coins received (staking, rewards, airdrops), oldest first: the day, the
     * account, the coin, the quantity, the value entered when received (its
     * basis), and what it was (the activity's memo). Listed apart: in no
     * income total and no sale (plan sections E and H).
     *
     * @return list<array{id: int, date: string, account: Account, symbol: string, quantity: Quantity, value: Money, what: string}>
     */
    public function received(?string $year = null): array
    {
        $accounts = Account::query()->get()->keyBy('id');
        $memos = DB::table('investment_activities')->where('kind', ActivityKind::Received->value)->pluck('memo', 'id');
        $scales = DB::table('securities')->pluck('scale', 'id');
        $rows = [];

        foreach ($this->result()->received as $activity) {
            if ($year !== null && substr($activity->date, 0, 4) !== $year) {
                continue;
            }

            $rows[] = [
                'id' => (int) $activity->id,
                'date' => $activity->date,
                'account' => $accounts[(int) $activity->accountId],
                'symbol' => Securities::symbolOn((int) $activity->securityId, $activity->date),
                'quantity' => Quantity::of((string) $activity->quantity, (int) ($scales[(int) $activity->securityId] ?? 18)),
                'value' => Money::ofMinor((int) $activity->amountMinor),
                'what' => trim((string) ($memos[(int) $activity->id] ?? '')),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return $rows;
    }

    /**
     * The pieces as CSV (0.3's formula-safe rules): one row per piece, the
     * amounts as plain numbers, the basis and gain empty when missing.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function csv(array $rows): string
    {
        $csv = new CsvWriter(['Security', 'Account', 'What', 'Quantity', 'Acquired', 'Sold', 'Net proceeds', 'Basis', 'Gain or loss', 'Term', 'Note']);

        foreach ($rows as $row) {
            $piece = $row['piece'];
            $csv->row([
                $row['symbol'],
                $row['account']->name,
                $row['what'],
                new Plain($piece->quantity->toPlainString()),
                new Plain($piece->acquiredOn),
                new Plain($piece->soldOn),
                new Plain($piece->proceeds->toPlainString()),
                new Plain($piece->basis?->toPlainString() ?? ''),
                new Plain($piece->gain()?->toPlainString() ?? ''),
                $piece->term === Term::Long ? 'Long' : 'Short',
                self::csvNote($row),
            ]);
        }

        return $csv->contents();
    }

    private function result(): ReplayResult
    {
        return $this->result ??= $this->lots->replay();
    }

    /** @return array{pieces: int, proceeds: Money, basis: Money, gain: Money} */
    private static function zero(): array
    {
        return ['pieces' => 0, 'proceeds' => Money::zero(), 'basis' => Money::zero(), 'gain' => Money::zero()];
    }

    private static function what(ActivityKind $kind): string
    {
        return match ($kind) {
            ActivityKind::Trade => 'trade',
            ActivityKind::TransferOut, ActivityKind::TransferIn => 'network fee',
            ActivityKind::CashInLieu => 'cash in lieu',
            default => 'sale',
        };
    }

    /** "Traded for ETH", "Network fee on the Aug 20 transfer", "Cash in lieu of a fraction". */
    private static function note(SalePiece $piece, ?object $sale): ?string
    {
        return match ($piece->saleKind) {
            ActivityKind::Trade => $sale?->other_security_id === null ? 'Traded for another coin' : 'Traded for '.Securities::symbolOn((int) $sale->other_security_id, $piece->soldOn),
            ActivityKind::TransferOut, ActivityKind::TransferIn => 'Network fee on the '.Show::monthDay($piece->soldOn).' transfer',
            ActivityKind::CashInLieu => 'Cash in lieu of a fraction',
            default => null,
        };
    }

    /** @param  array<string, mixed>  $row */
    private static function csvNote(array $row): string
    {
        $notes = array_filter([
            $row['note'],
            $row['basis_missing'] ? 'Basis missing: left out of the summary\'s totals, counted' : null,
            $row['tax_advantaged'] ? 'Tax-advantaged: left out of the summary' : null,
        ]);

        return implode('; ', $notes);
    }
}
