<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use Anvil\Platform\Backup\BackupLine;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\KeySource;
use App\History\Action;
use App\History\History;
use App\Models\Transaction;
use App\Payees\TidyNames;
use App\Payees\UntidyPayees;
use App\Settings\HouseholdSettings;
use App\Support\Navigation;
use App\Support\Saving;
use App\Support\Show;
use App\Transactions\TransactionService;
use App\Vault\Passphrase;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Settings: one plain list that leads to each of its pages: the shared
 * platform's (General, Appearance, Household, Security, Backups, Updates, Export
 * and About), Keep's own People and Documents passphrase, and Imports. A person
 * sees only the ones they may open (App\Support\Navigation::settingsPages()).
 *
 * Keep 0.2 adds its own household setting (plan decision V5): tidy payee
 * names on import, on by default; existing payees change only if you ask. Its
 * forms are on Spending › Imports, and are answered here.
 */
class SettingsController extends Controller
{
    public function __invoke(Navigation $navigation, HouseholdSettings $settings, Passphrase $passphrase): View
    {
        $states = ['Imports' => ['words' => 'Tidy payee names: '.($settings->tidiesPayees() ? 'on.' : 'off.'), 'tone' => null]];

        if (Gate::allows('manage-household')) {
            $states['Documents passphrase'] = ['words' => $passphrase->isOn() ? 'On.' : 'Off.', 'tone' => null];
        }

        if (Gate::allows('manage-backups') && ($backups = $this->backups()) !== null) {
            $states['Backups'] = $backups;
        }

        return view('pages.settings', ['pages' => $navigation->settingsPages(), 'states' => $states]);
    }

    /**
     * How the backups are, in the words of the side rail's own line
     * (Anvil\Platform\Backup\BackupLine); an overdue one is named as such. Null
     * when it can't be read, as in the rail: the list still leads to Backups.
     *
     * @return array{words: string, tone: string|null}|null
     */
    private function backups(): ?array
    {
        try {
            $line = BackupLine::describe((new BackupRuns)->all(), (new KeySource)->isSet(), Clock::now(), route('backups.show', absolute: false));
        } catch (Throwable) {
            return null;
        }

        $words = $line['text'] !== '' ? $line['text'] : (string) $line['link'];

        return match ($line['tone']) {
            null => ['words' => $words.'.', 'tone' => null],
            'warning' => ['words' => 'Overdue: '.lcfirst($words), 'tone' => 'warning'],
            default => ['words' => $words, 'tone' => $line['tone']],
        };
    }

    public function payees(Request $request, HouseholdSettings $settings): RedirectResponse
    {
        $before = $settings->tidiesPayees();
        $settings->setTidiesPayees($request->boolean('tidy'));

        if ($before !== $settings->tidiesPayees()) {
            History::record(Action::SETTING_CHANGED, 'setting', null, ['tidy_payees' => $before], ['tidy_payees' => $settings->tidiesPayees()]);
        }

        return redirect()->route('imports.index')->with('status', $settings->tidiesPayees()
            ? 'Imports now tidy each payee from the bank\'s text.'
            : 'Imports now keep the bank\'s text as the payee.');
    }

    /** Tidy the payees that still show the bank's text, as you asked. */
    public function tidyExisting(UntidyPayees $untidy): RedirectResponse
    {
        $count = Saving::run(function () use ($untidy): int {
            $batch = History::batch();
            $count = 0;

            foreach ($untidy->all() as $transaction) {
                $tidy = TidyNames::tidy((string) $transaction->bank_text);
                $before = ['payee' => $transaction->payee];
                $transaction->payee = TransactionService::payee($tidy);
                $transaction->payee_source = Transaction::BY_TIDY;
                $transaction->save();
                History::record(Action::TRANSACTION_EDITED, 'transaction', $transaction->id, $before, ['payee' => $transaction->payee], ['account_id' => $transaction->account_id, 'import_id' => $transaction->import_id, 'batch' => $batch]);
                $count++;
            }

            return $count;
        });

        return redirect()->route('imports.index')->with('status', $count === 0 ? 'Every payee is already tidy, or yours.' : 'Tidied '.Show::count($count, 'payee').'.')
            ->with('status_detail', $count === 0 ? null : 'The bank\'s text is kept on each one. Payees you named yourself stayed as they were.');
    }
}
