<?php

namespace App\Invest;

use Illuminate\Support\Facades\DB;

/**
 * Which security a file's symbol names on a day (Keep 0.5, plan step 9): the
 * security whose symbol was that one on the row's day, so a file of October
 * that says LNMG finds the security renamed from LNTN in August, and a file of
 * July that says LNTN finds it too ({@see Securities::namesOn()}). Symbols are
 * matched in capitals, trimmed. Everything is read once, for a whole file.
 */
final class SymbolsOnDays
{
    /** @var array<int, string> security id => its current symbol */
    private array $symbols = [];

    /** @var array<int, list<object>> security id => its symbol changes, in the order they take effect */
    private array $changes = [];

    public function __construct()
    {
        $this->symbols = DB::table('securities')->orderBy('id')->pluck('symbol', 'id')->map(static fn (mixed $s): string => mb_strtoupper((string) $s))->all();

        foreach (DB::table('investment_activities')->where('kind', ActivityKind::SymbolChange->value)->orderBy('date')->orderBy('id')->get(['security_id', 'date', 'old_symbol', 'new_symbol']) as $change) {
            $this->changes[(int) $change->security_id][] = $change;
        }
    }

    /** The security the symbol names on the day, or null when none does. */
    public function find(string $symbol, string $day): ?int
    {
        $symbol = mb_strtoupper(trim($symbol));

        if ($symbol === '') {
            return null;
        }

        foreach (array_keys($this->symbols) as $id) {
            if ($this->symbolOn($id, $day) === $symbol) {
                return $id;
            }
        }

        return null;
    }

    /** Whether the symbol is one of Keep's on some day: a security's now, or one a symbol change replaced or gave. */
    public function isEverUsed(string $symbol): bool
    {
        $symbol = mb_strtoupper(trim($symbol));

        if (in_array($symbol, $this->symbols, true)) {
            return true;
        }

        foreach ($this->changes as $changes) {
            foreach ($changes as $change) {
                if (in_array($symbol, [mb_strtoupper((string) $change->old_symbol), mb_strtoupper((string) $change->new_symbol)], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A security's symbol on a day: before its first symbol change, the one that change replaced. */
    public function symbolOn(int $securityId, string $day): string
    {
        $changes = $this->changes[$securityId] ?? [];

        if ($changes === []) {
            return $this->symbols[$securityId] ?? '';
        }

        $symbol = (string) $changes[0]->old_symbol;

        foreach ($changes as $change) {
            if (substr((string) $change->date, 0, 10) > substr($day, 0, 10)) {
                break;
            }

            $symbol = (string) $change->new_symbol;
        }

        return mb_strtoupper($symbol);
    }
}
