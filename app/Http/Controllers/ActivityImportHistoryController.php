<?php

namespace App\Http\Controllers;

use App\Accounts\AccountKind;
use App\Invest\ActivityFiles\ActivityImports;
use App\Invest\DisplayOrder;
use App\Models\Account;
use App\Models\Import;
use App\Models\User;
use App\Support\KeepException;
use App\Support\Show;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Plan › Investments › Activity › Imports (Keep 0.5, plan section G, the
 * follow-up to step 10): the activity files imported, of one investment
 * account or all, newest first, and undoing one as a whole
 * (App\Invest\ActivityFiles\ActivityImports).
 *
 * The mockup's review says a file "can be undone as a whole from Spending ›
 * Imports"; that page, its "last imported" and its undo are a bank
 * statement's, so an activity file is listed and undone here, and Spending ›
 * Imports points here when there is one.
 */
class ActivityImportHistoryController extends Controller
{
    public function __construct(private readonly ActivityImports $imports) {}

    public function index(Request $request): View
    {
        $accounts = DisplayOrder::accounts(Account::query()->whereIn('kind', array_map(static fn (AccountKind $k): string => $k->value, AccountKind::investment()))->get());
        $account = ctype_digit((string) $request->query('account')) ? (int) $request->query('account') : null;
        $files = $this->imports->list($account);
        $into = [];

        foreach ($files as $file) {
            $ids = DB::table('investment_activities')->where('import_id', $file->id)->distinct()->pluck('account_id')->map(static fn (mixed $id): int => (int) $id)->all();
            $names = $accounts->whereIn('id', array_values(array_unique([...array_filter([$file->account_id]), ...$ids])))->pluck('name')->all();
            $into[$file->id] = Show::list($names === [] ? ['an account that was deleted'] : $names);
        }

        return view('investments.import.history', [
            'files' => $files,
            'into' => $into,
            'accounts' => $accounts,
            'account' => $account,
            'still' => DB::table('investment_activities')->whereIn('import_id', $files->modelKeys())->groupBy('import_id')->selectRaw('import_id, count(*) as total')->pluck('total', 'import_id')->map(static fn (mixed $n): int => (int) $n)->all(),
        ]);
    }

    public function confirmUndo(int $import): View|RedirectResponse
    {
        $file = self::file($import);

        if ($file->isUndone()) {
            return redirect()->route('plan.investments.activity.imports', ['account' => $file->account_id])
                ->with('status', 'That file was undone on '.$file->undone_at->format('M j, Y').'.');
        }

        $summary = $this->imports->undoPreview($file);
        $rows = DB::table('investment_activities')->whereIn('id', $summary['ids'])->orderBy('date')->orderBy('id')->get();

        return view('investments.import.undo', [
            'file' => $file,
            'summary' => $summary,
            'rows' => InvestmentActivityController::listRows($rows),
            'by' => $file->user_id === null ? null : User::query()->whereKey($file->user_id)->value('name'),
            'account' => Account::query()->find($file->account_id),
        ]);
    }

    public function undo(Request $request, int $import): RedirectResponse
    {
        $file = self::file($import);
        $back = redirect()->route('plan.investments.activity.imports.undo', $file->id);

        // A file with cash on a finished statement is undone only from the page that asked first.
        if (! $file->isUndone() && ! $request->boolean('reconciled_ok') && $this->imports->undoPreview($file)['reconciled'] !== []) {
            return $back;
        }

        try {
            $removed = $this->imports->undo($file, $request->boolean('reconciled_ok'));
        } catch (KeepException $e) {
            return $back->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('plan.investments.activity.imports', ['account' => $file->account_id])
            ->with('status', sprintf('Undid the import of %s: removed %s.', $file->file_name, Show::count($removed, 'activity', 'activities')))
            ->with('status_detail', 'Their cash went with them, and the lots were worked out again. The change history keeps a record of the import and of the undo.');
    }

    private static function file(int $id): Import
    {
        $file = Import::query()->find($id);

        abort_if($file === null || ! $file->isActivityFile(), 404);

        return $file;
    }
}
