<?php

namespace App\Http\Controllers;

use App\History\Describe;
use App\History\History;
use App\Http\Controllers\Concerns\RefusesPlainly;
use App\Invest\DisplayOrder;
use App\Invest\Securities;
use App\Invest\SecurityType;
use App\Models\Security;
use App\Support\KeepException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Plan › Investments › Securities (Keep 0.5, plan section B, step 8): the
 * stocks, funds, bonds and coins Keep's activity names. No mockup draws this
 * page; it follows the other lists and forms. A symbol is stored in capitals,
 * not shared by two securities; its decimal places can be raised at any time
 * and lowered only before it has activity. Once a symbol change names a
 * security, its symbol and name come from its symbol changes.
 */
class SecurityController extends Controller
{
    use RefusesPlainly;

    public function __construct(private readonly Securities $securities) {}

    public function index(): View
    {
        $counts = DB::table('investment_activities')->selectRaw('security_id, count(*) as n')->whereNotNull('security_id')->groupBy('security_id')->pluck('n', 'security_id')->all();

        return view('investments.securities.index', [
            'securities' => DisplayOrder::securities(Security::query()->get()),
            'counts' => $counts,
            'renamed' => DB::table('investment_activities')->where('kind', 'symbol_change')->distinct()->pluck('security_id')->map(static fn ($id): int => (int) $id)->all(),
        ]);
    }

    public function create(): View
    {
        return view('investments.securities.form', ['security' => null, 'types' => SecurityType::cases(), 'history' => [], 'renamed' => false, 'used' => 0]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->orBack(function () use ($data): RedirectResponse {
            $security = $this->securities->add($data['symbol'], $data['name'], SecurityType::from($data['type']), $data['scale'] === null ? null : (int) $data['scale']);

            return redirect()->route('plan.investments.securities')->with('status', "Added {$security->symbol}.")
                ->with('status_detail', 'It can now be chosen on the activity form.');
        });
    }

    public function edit(Security $security): View
    {
        return view('investments.securities.form', [
            'security' => $security,
            'types' => SecurityType::cases(),
            'history' => Describe::entries(History::of('security', $security->id)),
            'renamed' => DB::table('investment_activities')->where('kind', 'symbol_change')->where('security_id', $security->id)->exists(),
            'used' => Securities::activityCount($security->id),
        ]);
    }

    public function update(Request $request, Security $security): RedirectResponse
    {
        $data = $this->validated($request);
        $renamed = DB::table('investment_activities')->where('kind', 'symbol_change')->where('security_id', $security->id)->exists();
        $changes = ['type' => SecurityType::from($data['type'])] + ($data['scale'] === null ? [] : ['scale' => (int) $data['scale']]);

        // A security named by a symbol change keeps the symbol and name its symbol changes give it.
        if (! $renamed) {
            $changes += ['symbol' => $data['symbol'], 'name' => $data['name']];
        }

        return $this->orBack(function () use ($security, $changes): RedirectResponse {
            $security = $this->securities->update($security, $changes);

            return redirect()->route('plan.investments.securities')->with('status', "Saved {$security->symbol}.");
        });
    }

    /** Retire a security: left out of the pickers; its activity, lots, prices and history stay (Keep 0.5, step 11). */
    public function retire(Security $security): RedirectResponse
    {
        $this->securities->retire($security);

        return redirect()->route('plan.investments.securities.edit', $security)->with('status', "Retired {$security->symbol}.")
            ->with('status_detail', 'It is no longer offered on the activity form or for a price typed by hand. Its activity, lots, prices and history stay.');
    }

    /** Bring a retired security back, so it can be chosen again. */
    public function unretire(Security $security): RedirectResponse
    {
        $this->securities->unretire($security);

        return redirect()->route('plan.investments.securities.edit', $security)->with('status', "Brought {$security->symbol} back.")
            ->with('status_detail', 'It can be chosen on the activity form again.');
    }

    public function confirmDelete(Security $security): View
    {
        return view('investments.securities.delete', ['security' => $security, 'used' => Securities::activityCount($security->id), 'priced' => DB::table('security_prices')->where('security_id', $security->id)->exists()]);
    }

    public function destroy(Security $security): RedirectResponse
    {
        $symbol = $security->symbol;

        return $this->orBack(function () use ($security, $symbol): RedirectResponse {
            $this->securities->delete($security);

            return redirect()->route('plan.investments.securities')->with('status', "Deleted {$symbol}.")
                ->with('status_detail', 'The change history keeps a record of it.');
        });
    }

    /** @return array{symbol: string, name: string, type: string, scale: ?string} */
    private function validated(Request $request): array
    {
        $exceptId = $request->route('security')?->id;
        $renamed = $exceptId !== null && DB::table('investment_activities')->where('kind', 'symbol_change')->where('security_id', $exceptId)->exists();

        $validator = Validator::make($request->all(), [
            'symbol' => ['nullable', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::enum(SecurityType::class)],
            'scale' => ['nullable', 'integer', 'min:0', 'max:18'],
        ], [
            'type.required' => 'Choose what kind of security it is.',
            'type.enum' => 'Choose one of the types in the list.',
            'scale.integer' => 'Enter the decimal places as a whole number from 0 to 18.',
            'scale.min' => 'Enter the decimal places as a whole number from 0 to 18.',
            'scale.max' => 'Enter the decimal places as a whole number from 0 to 18.',
            'symbol.max' => 'Keep the symbol to '.Securities::SYMBOL_MAX.' characters.',
            'name.max' => 'Keep the name to '.Securities::NAME_MAX.' characters.',
        ]);

        // The symbol's and the name's refusals under their own fields (Securities says them), with the others.
        $validator->after(function ($validator) use ($request, $exceptId, $renamed): void {
            if ($renamed) {
                return;
            }

            $checks = [
                'symbol' => fn () => Securities::refuseTaken(Securities::symbol((string) $request->input('symbol', '')), $exceptId),
                'name' => fn () => Securities::name((string) $request->input('name', '')),
            ];

            foreach ($checks as $field => $check) {
                if ($validator->errors()->has($field)) {
                    continue;
                }

                try {
                    $check();
                } catch (KeepException $e) {
                    $validator->errors()->add($field, $e->getMessage());
                }
            }
        });

        $data = $validator->validate();

        return [
            'symbol' => (string) ($data['symbol'] ?? ''),
            'name' => (string) ($data['name'] ?? ''),
            'type' => (string) $data['type'],
            'scale' => isset($data['scale']) ? (string) $data['scale'] : null,
        ];
    }
}
