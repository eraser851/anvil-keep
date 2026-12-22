<?php

namespace App\Invest;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Account;
use App\Models\Security;
use App\Support\KeepException;
use App\Support\Saving;
use Illuminate\Support\Facades\DB;

/**
 * How a security's sales take lots in one account (Keep 0.5, plan section D,
 * decision Y6): first in, first out (the default, with no stored row),
 * chosen lots, or average cost for a fund or an exchange-traded fund.
 *
 * Keep's own rule, not a tax rule: the method is fixed once the holding has a
 * sale in that account (a sale, cash in lieu, the coin given in a trade or a
 * transfer's network fee: anything that made a sale piece); before then it
 * changes freely, and the lots are worked out again. holding_methods.fixed_at
 * says when the first sale fixed it ({@see self::stampFixed()}, after every
 * change of activity), and is emptied if that sale is removed.
 *
 * With chosen lots, a sale names its lots (the sale form offers them first); a
 * sale with no lots named, such as one imported from a file, is first in,
 * first out until its lots are chosen. Named lots decide a sale whatever the
 * method (plan step 6, decision e), except at average cost, which has none.
 */
final class HoldingMethods
{
    public function __construct(private readonly Lots $lots) {}

    public static function of(int $accountId, int $securityId): LotMethod
    {
        $method = DB::table('holding_methods')->where('account_id', $accountId)->where('security_id', $securityId)->value('method');

        return $method === null ? LotMethod::Fifo : LotMethod::from((string) $method);
    }

    /** Whether the holding has had a sale in the account, which fixes its method. */
    public static function isFixed(int $accountId, int $securityId): bool
    {
        return DB::table('sale_pieces')
            ->join('investment_activities', 'investment_activities.id', '=', 'sale_pieces.sale_activity_id')
            ->where('investment_activities.account_id', $accountId)
            ->where('investment_activities.security_id', $securityId)
            ->exists();
    }

    /** Set a holding's method, and work the lots out again. Refused once a sale has fixed it. */
    public function set(Account $account, Security $security, LotMethod $method): void
    {
        Saving::run(function () use ($account, $security, $method): void {
            $this->setNow($account, $security->refresh(), $method);
        });
    }

    /** set(), once it is this save's turn: the method and its sales are read as the last save left them. */
    private function setNow(Account $account, Security $security, LotMethod $method): void
    {
        $was = self::of($account->id, $security->id);

        if ($was === $method) {
            return;
        }

        if (self::isFixed($account->id, $security->id)) {
            throw new KeepException(sprintf(
                '%s in %s has a sale, so its method stays %s. This is Keep\'s own rule, to keep the record simple, not a tax rule.',
                $security->symbol,
                $account->name,
                self::words($was),
            ));
        }

        if ($method === LotMethod::Average && ! $security->type->allowsAverageCost()) {
            throw new KeepException(sprintf('Average cost is for funds and exchange-traded funds only. %s is a %s.', $security->symbol, mb_strtolower($security->type->label())));
        }

        DB::transaction(function () use ($account, $security, $method, $was): void {
            $now = Clock::utc();

            if ($method === LotMethod::Fifo) {
                DB::table('holding_methods')->where('account_id', $account->id)->where('security_id', $security->id)->delete();
            } elseif (DB::table('holding_methods')->where('account_id', $account->id)->where('security_id', $security->id)->exists()) {
                DB::table('holding_methods')->where('account_id', $account->id)->where('security_id', $security->id)->update(['method' => $method->value, 'updated_at' => $now]);
            } else {
                DB::table('holding_methods')->insert(['account_id' => $account->id, 'security_id' => $security->id, 'method' => $method->value, 'fixed_at' => null, 'created_at' => $now, 'updated_at' => $now]);
            }

            // Average cost pools the lots; the replay refuses a lot of unknown basis or a sale's named lots then.
            $this->lots->rebuild();
            History::record(Action::HOLDING_METHOD_SET, 'holding_method', $security->id, ['method' => $was->value, 'symbol' => $security->symbol], ['method' => $method->value, 'symbol' => $security->symbol], ['account_id' => $account->id]);
        });
    }

    /** holding_methods.fixed_at: stamped when a sale first fixes the method, emptied when none is left. */
    public function stampFixed(): void
    {
        foreach (DB::table('holding_methods')->get(['id', 'account_id', 'security_id', 'fixed_at']) as $row) {
            $fixed = self::isFixed((int) $row->account_id, (int) $row->security_id);

            if ($fixed && $row->fixed_at === null) {
                DB::table('holding_methods')->where('id', $row->id)->update(['fixed_at' => Clock::utc()]);
            } elseif (! $fixed && $row->fixed_at !== null) {
                DB::table('holding_methods')->where('id', $row->id)->update(['fixed_at' => null]);
            }
        }
    }

    /** "first in, first out", as a sentence says it. */
    public static function words(LotMethod $method): string
    {
        return match ($method) {
            LotMethod::Fifo => 'first in, first out',
            LotMethod::Chosen => 'chosen lots',
            LotMethod::Average => 'average cost',
        };
    }
}
