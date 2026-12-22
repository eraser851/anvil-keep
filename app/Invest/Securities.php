<?php

namespace App\Invest;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Security;
use App\Support\KeepException;
use App\Support\Saving;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Securities and coins (Keep 0.5, plan section B, decision Y4): adding,
 * changing and deleting them, and the symbol each one had on a day.
 *
 * The rules:
 * - A symbol is yours: Keep never looks one up. It is kept in capitals, with
 *   no spaces, up to 20 characters, and no two securities share one (a symbol
 *   a security gave up in a symbol change can be taken by another).
 * - Its scale is how many decimal places its quantities have: 6 for shares,
 *   funds and bonds, 8 for coins by default, up to 18. It can be raised at any
 *   time (the quantities already stored are written at the new scale, through
 *   ActivityService::rescale()); it can be lowered only while no activity
 *   names it, so no quantity is ever cut.
 * - A fund or exchange-traded fund set to average cost in an account stays a
 *   fund or exchange-traded fund (average cost is for those only, Y6).
 * - One that any activity or price names can't be deleted.
 * - Its symbol and name change on a day with a "Symbol change" activity (plan
 *   section C), never by editing it here once a symbol change names it: the
 *   security then shows its latest symbol, and earlier activity shows the
 *   symbol in force on its own date ({@see self::symbolOn()}).
 *
 * Every change is in the history, on the security.
 */
final class Securities
{
    public const SYMBOL_MAX = 20;

    public const NAME_MAX = 100;

    public function add(string $symbol, string $name, SecurityType $type, ?int $scale = null): Security
    {
        $values = [
            'symbol' => self::symbol($symbol),
            'name' => self::name($name),
            'type' => $type,
            'scale' => self::scale($scale ?? $type->defaultScale()),
        ];
        self::refuseTaken($values['symbol'], null);

        return DB::transaction(function () use ($values): Security {
            $security = Security::query()->create($values);
            History::record(Action::SECURITY_ADDED, 'security', $security->id, null, self::snapshot($security));

            return $security;
        });
    }

    /**
     * @param  array{symbol?: string, name?: string, type?: SecurityType, scale?: int}  $changes
     */
    public function update(Security $security, array $changes): Security
    {
        return Saving::run(fn (): Security => $this->updateNow($security->refresh(), $changes));
    }

    /** update(), once it is this save's turn: what it checks and writes is as the last save left it. */
    private function updateNow(Security $security, array $changes): Security
    {
        $values = [];

        if (array_key_exists('symbol', $changes)) {
            $values['symbol'] = self::symbol($changes['symbol']);
        }

        if (array_key_exists('name', $changes)) {
            $values['name'] = self::name($changes['name']);
        }

        if (array_key_exists('type', $changes)) {
            $values['type'] = $changes['type'];
        }

        $scale = array_key_exists('scale', $changes) ? self::scale($changes['scale']) : $security->scale;
        $renamed = (isset($values['symbol']) && $values['symbol'] !== $security->symbol) || (isset($values['name']) && $values['name'] !== $security->name);

        if ($renamed && DB::table('investment_activities')->where('kind', ActivityKind::SymbolChange->value)->where('security_id', $security->id)->exists()) {
            throw new KeepException(sprintf('%s has a symbol change in its activity, so its symbol and name come from there. Change that activity, or add another symbol change.', $security->symbol));
        }

        if (isset($values['symbol'])) {
            self::refuseTaken($values['symbol'], $security->id);
        }

        if (isset($values['type']) && ! $values['type']->allowsAverageCost() && DB::table('holding_methods')->where('security_id', $security->id)->where('method', LotMethod::Average->value)->exists()) {
            throw new KeepException(sprintf('%s is held at average cost in an account, which is for funds and exchange-traded funds only. Change that account\'s lot method first.', $security->symbol));
        }

        $used = self::activityCount($security->id) > 0;

        if ($scale < $security->scale && $used) {
            throw new KeepException(sprintf('%s has activity, so its decimal places can\'t go below %d: a quantity would be cut. They can be raised.', $security->symbol, $security->scale));
        }

        return DB::transaction(function () use ($security, $values, $scale, $used): Security {
            $before = self::snapshot($security);
            $security->fill($values);

            if ($scale !== $security->scale) {
                if ($used) {
                    // Every stored quantity of it written again at the new scale, and the lots worked out again.
                    app(ActivityService::class)->rescale($security->id, $scale);
                }

                $security->scale = $scale;
            }

            $security->save();
            $after = self::snapshot($security);
            $changed = array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before)));

            if ($changed !== []) {
                History::record(Action::SECURITY_EDITED, 'security', $security->id, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }

            return $security;
        });
    }

    /**
     * Retire a security (Keep 0.5, step 11; deferred from step 8): it is left
     * out of the pickers (the activity form, a price by hand) from now on,
     * and its activity, lots, prices and history stay as they are. Holdings
     * and gains still show it wherever it is held or was sold. Recorded in
     * its history ("Retired changed from no to yes.").
     */
    public function retire(Security $security): Security
    {
        return Saving::run(function () use ($security): Security {
            $security->refresh();

            if ($security->retired_at !== null) {
                return $security;
            }

            $security->retired_at = Clock::utc();
            $security->save();
            History::record(Action::SECURITY_EDITED, 'security', $security->id, ['retired' => false], ['retired' => true]);

            return $security;
        });
    }

    /** Bring a retired security back, so it can be chosen again. */
    public function unretire(Security $security): Security
    {
        return Saving::run(function () use ($security): Security {
            $security->refresh();

            if ($security->retired_at === null) {
                return $security;
            }

            $security->retired_at = null;
            $security->save();
            History::record(Action::SECURITY_EDITED, 'security', $security->id, ['retired' => true], ['retired' => false]);

            return $security;
        });
    }

    public function delete(Security $security): void
    {
        Saving::run(function () use ($security): void {
            $security->refresh();
            $count = self::activityCount($security->id);

            if ($count > 0) {
                throw new KeepException(sprintf("%s is named by %d investment %s, so it can't be deleted.", $security->symbol, $count, $count === 1 ? 'activity' : 'activities'));
            }

            if (DB::table('security_prices')->where('security_id', $security->id)->exists()) {
                throw new KeepException(sprintf("%s has prices, so it can't be deleted.", $security->symbol));
            }

            $snapshot = self::snapshot($security);
            $id = $security->id;
            DB::table('holding_methods')->where('security_id', $id)->delete();
            $security->delete();
            History::record(Action::SECURITY_DELETED, 'security', $id, $snapshot, null);
        });
    }

    /**
     * Securities to choose from, by symbol: those not retired, and the one
     * given even when it is.
     *
     * @return Collection<int, Security>
     */
    public function choosable(?int $including = null): Collection
    {
        return DisplayOrder::securities(Security::query()
            ->where(fn ($q) => $q->whereNull('retired_at')->when($including !== null, fn ($q) => $q->orWhere('id', $including)))
            ->get());
    }

    /** How many activities name a security, as the one held, the coin got in a trade, or a transfer's. */
    public static function activityCount(int $securityId): int
    {
        return DB::table('investment_activities')->where('security_id', $securityId)->orWhere('other_security_id', $securityId)->count();
    }

    /**
     * The symbol a security had on a day: before its first symbol change, the
     * symbol that change replaced; from each change's date, its new symbol
     * (Keep 0.5, December 13: "earlier activity still shows under the
     * security"). With no symbol change, its symbol.
     */
    public static function symbolOn(int $securityId, string $day): string
    {
        return self::namesOn($securityId, $day)['symbol'];
    }

    /**
     * The symbol and name a security had on a day ({@see self::symbolOn()}).
     *
     * @return array{symbol: string, name: string}
     */
    public static function namesOn(int $securityId, string $day): array
    {
        $changes = self::symbolChanges($securityId);
        $security = DB::table('securities')->where('id', $securityId)->first(['symbol', 'name']);

        if ($changes === []) {
            return ['symbol' => (string) $security?->symbol, 'name' => (string) $security?->name];
        }

        $symbol = (string) $changes[0]->old_symbol;
        $name = (string) $changes[0]->old_name;

        foreach ($changes as $change) {
            if (substr((string) $change->date, 0, 10) > substr($day, 0, 10)) {
                break;
            }

            $symbol = (string) $change->new_symbol;
            $name = $change->new_name === null || $change->new_name === '' ? $name : (string) $change->new_name;
        }

        return ['symbol' => $symbol, 'name' => $name];
    }

    /**
     * A security's symbol changes in the order they take effect: by date, then
     * the order they were entered.
     *
     * @return list<object>
     */
    public static function symbolChanges(int $securityId): array
    {
        return DB::table('investment_activities')->where('kind', ActivityKind::SymbolChange->value)->where('security_id', $securityId)
            ->orderBy('date')->orderBy('id')->get(['id', 'date', 'old_symbol', 'new_symbol', 'old_name', 'new_name'])->all();
    }

    /** A symbol as Keep keeps it: trimmed, in capitals, checked. */
    public static function symbol(string $symbol): string
    {
        $symbol = mb_strtoupper(trim($symbol));

        if ($symbol === '') {
            throw new KeepException('Enter the symbol, such as VTI or BTC.');
        }

        if (preg_match('/\s/u', $symbol) === 1) {
            throw new KeepException('A symbol has no spaces. Use the one your broker or exchange shows, such as BRK.B.');
        }

        if (mb_strlen($symbol) > self::SYMBOL_MAX) {
            throw new KeepException('Keep the symbol to '.self::SYMBOL_MAX.' characters.');
        }

        return $symbol;
    }

    /** Refuse a symbol another security already has. */
    public static function refuseTaken(string $symbol, ?int $exceptId): void
    {
        $other = Security::query()->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->get(['id', 'symbol', 'name'])
            ->first(fn (Security $s): bool => mb_strtoupper($s->symbol) === mb_strtoupper($symbol));

        if ($other !== null) {
            throw new KeepException(sprintf('%s is already the symbol of %s. Two accounts holding the same security share it.', $symbol, $other->name));
        }
    }

    /** A name as Keep keeps it: spaces tidied, checked. */
    public static function name(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '') {
            throw new KeepException('Give the security a name, such as the fund\'s or the company\'s.');
        }

        if (mb_strlen($name) > self::NAME_MAX) {
            throw new KeepException('Keep the name to '.self::NAME_MAX.' characters.');
        }

        return $name;
    }

    private static function scale(mixed $scale): int
    {
        if (! is_int($scale) && ! (is_string($scale) && preg_match('/^\d{1,2}$/', $scale) === 1)) {
            throw new KeepException('Enter the decimal places as a whole number from 0 to 18.');
        }

        $scale = (int) $scale;

        if ($scale < 0 || $scale > 18) {
            throw new KeepException('Enter the decimal places as a whole number from 0 to 18.');
        }

        return $scale;
    }

    /** @return array<string, mixed> */
    private static function snapshot(Security $security): array
    {
        return [
            'symbol' => $security->symbol,
            'name' => $security->name,
            'type' => $security->type->value,
            'scale' => $security->scale,
        ];
    }
}
