<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\AmountEntry;
use App\Money\AmountException;
use App\Transactions\TransactionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A transaction (plan item 5, plan decision K4): adding one by hand, editing
 * it (categorizing one at a time is part of this), and deleting it after a
 * confirm that says what the balance becomes and what happens if the same row
 * is imported again (mockup question KM15). Every change is kept in the
 * activity history, which the edit page shows.
 *
 * An amount is a "Money out" or "Money in" choice and a positive amount; a
 * typed minus sign also means money out (KM14). It is stored signed.
 */
class TransactionController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly TransactionService $transactions,
        private readonly CategoryService $categories,
    ) {}

    public function create(Request $request): View
    {
        $accounts = Account::query()->active()->orderBy('name')->get();

        return view('transactions.create', [
            'accounts' => $accounts,
            'categories' => $this->categories->choosable(),
            'values' => [
                'account' => old('account', $request->query('account', $accounts->first()?->id)),
                'date' => old('date', now()->format('Y-m-d')),
                'direction' => old('direction', AmountEntry::OUT),
                'amount' => old('amount', ''),
                'payee' => old('payee', ''),
                'category' => old('category', ''),
                'memo' => old('memo', ''),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        try {
            $amount = AmountEntry::read($data['direction'], (string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($request, $data, $amount): RedirectResponse {
            $account = Account::query()->findOrFail($data['account']);
            $transaction = $this->transactions->add(
                $account,
                $data['date'],
                $amount,
                (string) $data['payee'],
                isset($data['category']) ? (int) $data['category'] : null,
                $data['memo'] ?? null,
            );

            $status = "Added {$transaction->payee}: {$transaction->amount()->formatSigned()} in {$account->name}.";

            if ($request->boolean('again')) {
                return redirect()->route('transactions.create', ['account' => $account->id])->with('status', $status);
            }

            return redirect()->route('accounts.show', $account)->with('status', $status);
        });
    }

    public function edit(Transaction $transaction): View
    {
        $transaction->load(['account', 'category.group', 'peer.account', 'import']);
        $amount = $transaction->amount();

        return view('transactions.edit', [
            'transaction' => $transaction,
            'accounts' => Account::query()->where(fn ($q) => $q->whereNull('archived_at')->orWhere('id', $transaction->account_id))->orderBy('name')->get(),
            'categories' => $this->categories->choosable(),
            'history' => Describe::entries(History::of('transaction', $transaction->id)),
            'values' => [
                'account' => old('account', $transaction->account_id),
                'date' => old('date', $transaction->date->format('Y-m-d')),
                'direction' => old('direction', $amount->isNegative() ? AmountEntry::OUT : AmountEntry::IN),
                'amount' => old('amount', $amount->abs()->toPlainString()),
                'payee' => old('payee', $transaction->payee),
                'category' => old('category', $transaction->category_id),
                'memo' => old('memo', (string) $transaction->memo),
            ],
        ]);
    }

    public function update(Request $request, Transaction $transaction): RedirectResponse
    {
        $data = $this->validated($request);

        try {
            $amount = AmountEntry::read($data['direction'], (string) $data['amount']);
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($transaction, $data, $amount): RedirectResponse {
            $changes = [
                'account_id' => (int) $data['account'],
                'date' => $data['date'],
                'amount' => $amount,
                'payee' => (string) $data['payee'],
                'memo' => $data['memo'] ?? null,
            ];

            // A transfer takes no category, so its form has none to change.
            if (! $transaction->isTransfer()) {
                $changes['category_id'] = isset($data['category']) ? (int) $data['category'] : null;
            }

            $this->transactions->edit($transaction, $changes);

            return redirect()->route('transactions.edit', $transaction)->with('status', 'Saved the changes.');
        });
    }

    public function confirmDelete(Transaction $transaction): View
    {
        $transaction->load(['account', 'category.group', 'peer.account', 'import']);

        return view('transactions.delete', [
            'transaction' => $transaction,
            'preview' => $this->transactions->deletePreview($transaction),
        ]);
    }

    public function destroy(Transaction $transaction): RedirectResponse
    {
        $account = $transaction->account;
        $payee = $transaction->payee;

        return $this->orBack(function () use ($transaction, $account, $payee): RedirectResponse {
            $this->transactions->delete($transaction);

            return redirect()->route('accounts.show', $account)->with('status', "Deleted {$payee}.")
                ->with('status_detail', 'The change history keeps a record of it.');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'account' => ['required', 'integer', Rule::exists('accounts', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'direction' => ['required', Rule::in([AmountEntry::OUT, AmountEntry::IN])],
            'amount' => ['required', 'string', 'max:40'],
            'payee' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'memo' => ['nullable', 'string', 'max:2000'],
        ], [
            'account.required' => 'Choose the account.',
            'account.exists' => 'Choose one of your accounts.',
            'date.required' => 'Choose the date.',
            'date.date_format' => 'Choose the date.',
            'direction.required' => 'Choose Money out or Money in.',
            'direction.in' => 'Choose Money out or Money in.',
            'amount.required' => 'Enter an amount.',
            'payee.required' => 'Enter a payee: who you paid, or who paid you.',
            'payee.max' => 'Keep the payee to 255 characters.',
            'category.exists' => 'That category no longer exists. Choose another.',
        ]);
    }
}
