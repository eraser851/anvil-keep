<?php

namespace App\Console\Commands;

use App\Imports\ImportService;
use App\Models\Import;
use App\Support\KeepException;
use Illuminate\Console\Command;

/**
 * Undo an import from the command line (a smoke check until the screens
 * exist). Without --confirm it only says what the undo would do.
 */
class KeepUndoImportCommand extends Command
{
    protected $signature = 'keep:undo-import {import : The import\'s id} {--confirm : Undo it; without this, only show what would happen}';

    protected $description = 'Undo an import as a whole';

    public function handle(ImportService $imports): int
    {
        $import = Import::query()->find($this->argument('import'));

        if ($import === null) {
            $this->error('There is no import '.$this->argument('import').'.');

            return self::FAILURE;
        }

        if ($import->isActivityFile()) {
            $this->error('Import '.$import->id.' is an investment activity file. Undo it from Plan › Investments › Activity › Imports.');

            return self::FAILURE;
        }

        $summary = $imports->undoPreview($import);
        $this->line(sprintf('%s: %d transactions to remove; %d have a category now, %d payees were renamed, %d are transfers.', $import->file_name, $summary->transactionCount, $summary->categorized, $summary->renamed, $summary->transfers));

        foreach ($summary->balances as $balance) {
            $this->line(sprintf('  %s: %s to %s', $balance['account']->name, $balance['before']->format(), $balance['after']->format()));
        }

        if (! $this->option('confirm')) {
            $this->line('Nothing was undone. Add --confirm to undo it.');

            return self::SUCCESS;
        }

        try {
            $imports->undo($import);
        } catch (KeepException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The import was undone.');

        return self::SUCCESS;
    }
}
