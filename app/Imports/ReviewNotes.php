<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Payees\TidyNames;
use App\Rules\RuleService;
use App\Rules\RuleSubject;
use App\Settings\HouseholdSettings;
use App\Support\DateOnly;
use App\Transactions\TransferService;
use Illuminate\Support\Collection;

/**
 * What the import review shows beside each new row in Keep 0.2 (plan
 * decisions V5 to V7; mockup questions VM14 and VM15): the tidy name with the
 * bank's text under it, "By rule" beside what a rule will set (a payee, a
 * category, a transfer), and a suggested transfer when the row mirrors a
 * transaction in another of your accounts (the opposite amount within 5
 * days, not linked yet), never ticked. Keep 0.3: a rule's transfer that
 * can't be made (the other side is split, say) says why, and the row is
 * imported as it is (fix A.7).
 */
final class ReviewNotes
{
    public function __construct(
        private readonly RuleService $rules,
        private readonly HouseholdSettings $settings,
    ) {}

    /**
     * @return array<int, array{payee: string, payee_rule: string|null, category: Category|null, category_rule: string|null, transfer: Account|null, transfer_rule: string|null, transfer_problem: string|null, suggestion: Transaction|null}> by row number
     */
    public function for(ImportPreview $preview): array
    {
        $rules = $this->rules->all();
        $tidy = $this->settings->tidiesPayees();
        $days = (int) config('keep.transfer_match_days', 5);
        $notes = [];
        $suggested = [];
        $categories = Category::query()->with('group')->get()->keyBy('id');
        $accounts = Account::query()->get()->keyBy('id');

        foreach ($preview->statements as $statement) {
            $account = $statement->account;

            if ($account === null) {
                continue;
            }

            foreach ($statement->rows as $row) {
                if (! $row->adds() || $row->row->amount === null || $row->row->date === null) {
                    continue;
                }

                $bank = $row->row->bankText;
                $name = $bank === null ? '(no description)' : ($tidy ? TidyNames::tidy($bank) : $bank);
                $decision = $this->rules->decide(RuleSubject::row($bank, (int) $account->id, $row->row->amount), $rules);
                $suggestion = null;
                $transfer = $decision->transfer === null ? null : ($accounts[$decision->transfer->set_transfer_account_id] ?? null);
                $problem = $transfer === null || ! $account->exists ? null
                    : app(TransferService::class)->forRule((int) $account->id, (string) $row->row->date, $row->row->amount->minor(), $transfer)['problem'];

                if ($decision->transfer === null && $account->exists) {
                    $date = DateOnly::parse($row->row->date);
                    $suggestion = Transaction::query()
                        ->where('account_id', '!=', $account->id)
                        ->whereIn('account_id', Account::query()->active()->select('id'))
                        ->where('amount_minor', -$row->row->amount->minor())
                        ->whereNull('transfer_peer_id')
                        ->whereNull('investment_activity_id')
                        ->whereDoesntHave('splits')
                        ->whereBetween('date', [$date->subDays($days)->format('Y-m-d'), $date->addDays($days)->format('Y-m-d')])
                        ->whereNotIn('id', $suggested)
                        ->with('account')
                        ->get()
                        ->sortBy(fn (Transaction $t): array => [abs($t->date->diffInDays($date)), $t->id])
                        ->first();

                    if ($suggestion !== null) {
                        $suggested[] = $suggestion->id;
                    }
                }

                $notes[$row->line()] = [
                    'payee' => $decision->payee?->set_payee ?? ($name !== '' ? $name : (string) $bank),
                    'payee_rule' => $decision->payee?->name,
                    'category' => $decision->category === null ? null : ($categories[$decision->category->set_category_id] ?? null),
                    'category_rule' => $decision->category?->name,
                    'transfer' => $transfer,
                    'transfer_rule' => $decision->transfer?->name,
                    'transfer_problem' => $problem,
                    'suggestion' => $suggestion,
                ];
            }
        }

        return $notes;
    }

    /**
     * How many rows the rules set, by action, and how many transfers are suggested.
     *
     * @param  array<int, array<string, mixed>>  $notes
     * @return array{categories: int, transfers: int, names: int, rows: int, suggested: int}
     */
    public static function counts(array $notes): array
    {
        $c = (new Collection($notes));

        return [
            'categories' => $c->whereNotNull('category_rule')->count(),
            'transfers' => $c->filter(fn (array $n): bool => $n['transfer_rule'] !== null && $n['transfer_problem'] === null)->count(),
            'names' => $c->whereNotNull('payee_rule')->count(),
            'rows' => $c->filter(fn (array $n): bool => $n['category_rule'] !== null || ($n['transfer_rule'] !== null && $n['transfer_problem'] === null) || $n['payee_rule'] !== null)->count(),
            'suggested' => $c->whereNotNull('suggestion')->count(),
        ];
    }
}
