<?php

namespace App\Http\Controllers;

use App\Categories\CategoryService;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Models\Transaction;
use App\Money\AmountEntry;
use App\Money\AmountException;
use App\Money\Money;
use App\Support\Saving;
use App\Transactions\SplitLine;
use App\Transactions\SplitService;
use App\Transactions\TransactionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Splits (Keep 0.2, plan decision V4; mockup question VM11): undoing a split,
 * and rebalancing the lines when a split transaction's amount changes. The
 * split itself is made and changed on the transaction's own page
 * (TransactionController).
 *
 * When the amount changes, the difference goes to the largest line (chosen in
 * advance), another line, a new line that needs a category, or the lines as
 * you type them. Nothing is saved until the lines add up.
 */
class SplitController extends Controller
{
    use RefusesPlainly;

    public function __construct(
        private readonly SplitService $splits,
        private readonly CategoryService $categories,
    ) {}

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        // Keep 0.6: the tax tags every line shares stay on the whole unless unticked.
        $this->splits->unsplit($transaction, keepSharedTags: ! $request->boolean('asked') || $request->boolean('keep_tags'));

        return redirect()->route('transactions.edit', $transaction)->with('status', 'Undid the split.')
            ->with('status_detail', 'The whole amount is in the largest line\'s category now. Change it below if you like.');
    }

    /** The amount changed: where does the difference go? */
    public function rebalance(Request $request, Transaction $transaction): View|RedirectResponse
    {
        $transaction->load(['account', 'splits.category.group']);

        try {
            $new = AmountEntry::read((string) $request->query('direction', $transaction->amount()->isNegative() ? AmountEntry::OUT : AmountEntry::IN), (string) $request->query('amount', ''));
        } catch (AmountException $e) {
            return redirect()->route('transactions.edit', $transaction)->withErrors(['amount' => $e->getMessage()]);
        }

        if ($transaction->splits->isEmpty() || $new->equals($transaction->amount())) {
            return redirect()->route('transactions.edit', $transaction);
        }

        $sign = $new->isNegative() ? -1 : 1;
        $lines = $transaction->splits->map(fn ($l): SplitLine => new SplitLine($l->category_id, $l->amount(), $l->memo))->all();

        return view('transactions.rebalance', [
            'transaction' => $transaction,
            'new' => $new,
            'reconciledOk' => $request->boolean('reconciled_ok'),
            'difference' => $new->minus($transaction->amount()),
            'largest' => SplitService::largest($lines),
            'categories' => $this->categories->choosable(),
            'rows' => TransactionController::splitRows(array_map(fn (SplitLine $l): array => ['category' => $l->categoryId, 'amount' => $l->amount->minor() * $sign, 'memo' => (string) $l->memo], $lines), count($lines)),
        ]);
    }

    public function saveRebalance(Request $request, Transaction $transaction, TransactionService $transactions): RedirectResponse
    {
        try {
            $new = AmountEntry::read((string) $request->input('direction'), (string) $request->input('amount'));
        } catch (AmountException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        $how = (string) $request->input('rebalance', SplitService::TO_LARGEST);

        if ($how === 'hand') {
            $lines = TransactionController::linesFrom($request, $new);

            if ($lines instanceof RedirectResponse) {
                return $lines;
            }
        } else {
            $lines = null;
        }

        return $this->orBack(function () use ($request, $transactions, $transaction, $new, $lines, $how): RedirectResponse {
            $saved = Saving::run(function () use ($request, $transactions, $transaction, $new, $lines, $how): bool {
                // Read once it is this save's turn, so the difference goes into the lines as they are now.
                $transaction->refresh();

                // Reconciled since its form was sent, so nobody was asked yet.
                if ($transaction->isReconciled() && ! $new->equals($transaction->amount()) && ! $request->boolean('reconciled_ok')) {
                    return false;
                }

                $lines ??= match (true) {
                    str_starts_with($how, 'line-') => $this->splits->rebalanced($transaction, $new, SplitService::TO_LINE, (int) substr($how, 5)),
                    $how === SplitService::TO_NEW_LINE => $this->splits->rebalanced($transaction, $new, SplitService::TO_NEW_LINE),
                    default => $this->splits->rebalanced($transaction, $new, SplitService::TO_LARGEST),
                };

                $transactions->edit($transaction, ['amount' => $new, 'splits' => $lines]);

                return true;
            });

            if (! $saved) {
                // The transaction's own form asks, with the new amount in it, and comes back here.
                return redirect()->route('transactions.edit', $transaction)->withInput($request->only(['amount', 'direction']))->with('reconciled_ask', true);
            }

            return redirect()->route('transactions.edit', $transaction)->with('status', 'Saved the new amount, '.$new->abs()->formatUnsigned().', with the lines rebalanced.');
        });
    }

    /** For the view: an amount in the transaction's direction, as typed. */
    public static function plain(Money $amount): string
    {
        return $amount->abs()->toPlainString();
    }
}
