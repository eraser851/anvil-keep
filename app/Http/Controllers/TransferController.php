<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Account;
use App\Models\Transaction;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Recurring\RecurringService;
use App\Support\DateOnly;
use App\Transactions\TransferService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Transfers between your own accounts (plan decision K3): a linked pair that
 * moves both balances and never counts as money in or out (mockup question
 * KM1). Added by hand as a pair, or marked: Keep looks in the other account
 * for the same amount the other way within five days and offers the closest
 * one not yet linked, or adds the other side (KM16). A transfer can be
 * unlinked.
 */
class TransferController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly TransferService $transfers) {}

    public function create(Request $request): View
    {
        $accounts = Account::query()->active()->orderBy('name')->get();
        $from = old('from', $request->query('from', $accounts->first()?->id));

        return view('transfers.create', [
            'accounts' => $accounts,
            'values' => [
                'from' => $from,
                'to' => old('to', $accounts->first(fn (Account $a): bool => (string) $a->id !== (string) $from)?->id),
                'date' => old('date', Clock::date()),
                'amount' => old('amount', ''),
                'memo' => old('memo', ''),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'from' => ['required', 'integer', Rule::exists('accounts', 'id')],
            'to' => ['required', 'integer', Rule::exists('accounts', 'id'), 'different:from'],
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', 'max:40'],
            'memo' => ['nullable', 'string', 'max:2000'],
        ], [
            'from.required' => 'Choose the account the money left.',
            'to.required' => 'Choose the account the money went to.',
            'to.different' => 'A transfer goes between two different accounts.',
            'date.required' => 'Choose the date.',
            'date.date_format' => 'Choose the date.',
            'amount.required' => 'Enter the amount that moved.',
        ]);

        try {
            $amount = AmountParser::parse((string) $data['amount'])->abs();
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return $this->orBack(function () use ($data, $amount): RedirectResponse {
            $from = Account::query()->findOrFail($data['from']);
            $to = Account::query()->findOrFail($data['to']);
            $out = $this->transfers->add($from, $to, $data['date'], $amount, $data['memo'] ?? null);
            app(RecurringService::class)->refreshAll(DateOnly::today());

            return redirect()->route('accounts.show', $from)->with('status', "Added a transfer of {$amount->formatUnsigned()} from {$from->name} to {$to->name}.");
        });
    }

    /** Mark as a transfer: choose the other account, then the other side Keep found, or add it. */
    public function mark(Request $request, Transaction $transaction): View|RedirectResponse
    {
        if ($transaction->isTransfer()) {
            return redirect()->route('transactions.edit', $transaction)->withErrors(['form' => 'This is already a transfer. Unlink it first.']);
        }

        $accounts = Account::query()->active()->whereKeyNot($transaction->account_id)->orderBy('name')->get();
        $to = $accounts->firstWhere('id', (int) $request->query('to', old('to', 0)));

        return view('transfers.mark', [
            'transaction' => $transaction->load('account'),
            'accounts' => $accounts,
            'to' => $to,
            'candidates' => $to === null ? collect() : $this->transfers->candidates($transaction, $to),
            'days' => (int) config('keep.transfer_match_days', 5),
        ]);
    }

    public function storeMark(Request $request, Transaction $transaction): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', 'integer', Rule::exists('accounts', 'id')],
            'other' => ['required', 'string', 'regex:/^(add|link:\d+)$/'],
        ], [
            'to.required' => 'Choose the account the money went to.',
            'other.required' => 'Choose the other side: link it with one Keep found, or add it.',
            'other.regex' => 'Choose the other side: link it with one Keep found, or add it.',
        ]);

        return $this->orBack(function () use ($transaction, $data): RedirectResponse {
            $to = Account::query()->findOrFail($data['to']);

            if ($data['other'] === 'add') {
                $this->transfers->markWithNewSide($transaction, $to);
            } else {
                $other = Transaction::query()->where('account_id', $to->id)->findOrFail((int) substr($data['other'], 5));
                $this->transfers->link($transaction, $other);
            }

            app(RecurringService::class)->refreshAll(DateOnly::today());

            return redirect()->route('transactions.edit', $transaction)->with('status', "Marked as a transfer with {$to->name}.");
        });
    }

    public function unlink(Transaction $transaction): RedirectResponse
    {
        return $this->orBack(function () use ($transaction): RedirectResponse {
            $account = $transaction->account;
            $this->transfers->unlink($transaction);
            app(RecurringService::class)->refreshAll(DateOnly::today());

            // A side Keep added only to be the other side goes with the link.
            if (! Transaction::query()->whereKey($transaction->id)->exists()) {
                return redirect()->route('accounts.show', $account)->with('status', 'Unlinked the transfer.')
                    ->with('status_detail', 'This side was added by Keep only to be the other side, so it was deleted.');
            }

            return redirect()->route('transactions.edit', $transaction)->with('status', 'Unlinked the transfer.')
                ->with('status_detail', 'It is an ordinary transaction again and needs a category.');
        });
    }
}
