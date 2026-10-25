<?php

namespace App\Console\Commands;

use App\Imports\ImportRequest;
use App\Imports\ImportService;
use App\Imports\RowStatus;
use App\Models\Account;
use App\Support\KeepException;
use Illuminate\Console\Command;

/**
 * A smoke check of an import from the command line, until the screens exist:
 * shows the review, and with --commit imports the file.
 *
 *   php artisan keep:import statement.csv --account="Everyday Checking"
 *   php artisan keep:import statement.qfx --choose=2=7 --commit
 */
class KeepImportCommand extends Command
{
    protected $signature = 'keep:import
        {file : The OFX, QFX or CSV file}
        {--account= : The account (its name or id) for a CSV file, or for an OFX file with one account}
        {--choose=* : For an OFX file: statement=account, where account is an id, "new" or "skip" (for example 2=7)}
        {--keep=* : Row numbers of possible duplicates to keep}
        {--commit : Import the file; without it, only the review is shown}';

    protected $description = 'Review, and with --commit import, a statement file';

    public function handle(ImportService $imports): int
    {
        $path = (string) $this->argument('file');

        if (! is_file($path)) {
            $this->error("There is no file at {$path}.");

            return self::FAILURE;
        }

        $accountId = null;

        if (is_string($this->option('account')) && $this->option('account') !== '') {
            $wanted = (string) $this->option('account');
            $account = ctype_digit($wanted) ? Account::query()->find((int) $wanted) : Account::query()->where('name', $wanted)->first();

            if ($account === null) {
                $this->error('There is no account called '.$this->option('account').'.');

                return self::FAILURE;
            }

            $accountId = $account->id;
        }

        $choices = [];

        foreach ((array) $this->option('choose') as $choice) {
            [$position, $value] = array_pad(explode('=', (string) $choice, 2), 2, '');
            $choices[(int) $position] = ctype_digit($value) ? (int) $value : $value;
        }

        $request = ImportRequest::fromFile($path, $accountId)->with([
            'accounts' => $choices,
            'keep' => array_map('intval', (array) $this->option('keep')),
        ]);
        $preview = $imports->preview($request);

        $this->line(sprintf('%s · %s%s', $preview->fileName, $preview->formatLabel ?? strtoupper($preview->format), $preview->institution === null ? '' : ' · '.$preview->institution));

        foreach ($preview->notes as $note) {
            $this->line('  Note: '.$note);
        }

        if ($preview->dateReason !== null) {
            $this->line('  Dates: '.$preview->dateReason);
        }

        foreach ($preview->statements as $statement) {
            $this->newLine();
            $this->line(sprintf('Statement %d: %s (%s)', $statement->position, $statement->account?->name ?? 'no account yet', $statement->match));

            if ($statement->suggestionReason !== null) {
                $this->line('  '.$statement->suggestionReason);
            }

            if ($statement->error !== null) {
                $this->line('  '.$statement->error);
            }

            $this->line(sprintf(
                '  %d new, %d possible duplicates, %d already in Keep, %d before the opening date, %d not read',
                $statement->count(RowStatus::ADDED, RowStatus::DUPLICATE_KEPT),
                $statement->count(RowStatus::DUPLICATE_SKIPPED, RowStatus::DUPLICATE_KEPT),
                $statement->count(RowStatus::ALREADY),
                $statement->count(RowStatus::BEFORE_OPENING),
                $statement->count(RowStatus::UNREADABLE),
            ));

            foreach ($statement->rows as $row) {
                if ($row->status !== RowStatus::ADDED) {
                    $this->line(sprintf('    Row %d: %s. %s', $row->line(), str_replace('_', ' ', $row->status), (string) $row->reason));
                }
            }

            if ($statement->balanceBefore !== null) {
                $this->line(sprintf('  Balance %s to %s', $statement->balanceBefore->format(), $statement->balanceAfter->format()));
            }

            if ($statement->ledger !== null) {
                $this->line('  '.$statement->ledger->message);
            }
        }

        foreach ($preview->problems as $problem) {
            $this->warn($problem);
        }

        if (! $this->option('commit')) {
            $this->newLine();
            $this->line('Nothing was imported. Add --commit to import.');

            return $preview->canImport() ? self::SUCCESS : self::FAILURE;
        }

        try {
            $import = $imports->commit($request->with(['columns' => $preview->columns]));
        } catch (KeepException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Imported %d transactions (import %d); %d possible duplicates skipped.', $import->added_count, $import->id, $import->skipped_count));

        return self::SUCCESS;
    }
}
