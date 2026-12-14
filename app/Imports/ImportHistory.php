<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\Import;
use App\Models\ImportStatement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the pages say about past imports: the latest one, each account's last
 * import, and which accounts an import went into. Undone imports don't count
 * as an account's last import.
 */
final class ImportHistory
{
    /** The newest import that was not undone, or null. */
    public function latest(): ?Import
    {
        return Import::query()->statementFiles()->whereNull('undone_at')->orderByDesc('imported_at')->orderByDesc('id')->first();
    }

    /**
     * Each account's last import that was not undone: account id => when.
     *
     * @return array<int, CarbonImmutable>
     */
    public function lastByAccount(): array
    {
        $rows = ImportStatement::query()
            ->join('imports', 'imports.id', '=', 'import_statements.import_id')
            ->whereNull('imports.undone_at')
            ->whereNotNull('import_statements.account_id')
            ->groupBy('import_statements.account_id')
            ->selectRaw('import_statements.account_id as account_id, max(imports.imported_at) as last_at')
            ->get();

        $last = [];

        foreach ($rows as $row) {
            $last[(int) $row->account_id] = CarbonImmutable::parse((string) $row->last_at, 'UTC');
        }

        return $last;
    }

    /** One account's last import that was not undone, or null. */
    public function lastFor(Account $account): ?Import
    {
        return Import::query()
            ->statementFiles()
            ->whereNull('undone_at')
            ->whereIn('id', ImportStatement::query()->where('account_id', $account->id)->select('import_id'))
            ->orderByDesc('imported_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The accounts an import went into, in the file's order.
     *
     * @return Collection<int, Account>
     */
    public function accountsOf(Import $import): Collection
    {
        $ids = ImportStatement::query()->where('import_id', $import->id)->whereNotNull('account_id')->orderBy('position')->pluck('account_id');
        $accounts = Account::query()->whereKey($ids)->get()->keyBy('id');

        return $ids->map(static fn (int $id): ?Account => $accounts[$id] ?? null)->filter()->values();
    }

    /** "Travel Rewards Visa and Emergency Fund". */
    public function accountNames(Import $import): string
    {
        $names = $this->accountsOf($import)->pluck('name')->all();

        return match (count($names)) {
            0 => 'No account',
            1 => $names[0],
            default => implode(', ', array_slice($names, 0, -1)).' and '.end($names),
        };
    }
}
