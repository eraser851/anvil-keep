<?php

namespace App\Invest\ActivityFiles;

use App\Invest\HoldingMethods;
use App\Invest\LotMethod;
use App\Invest\PriceFiles\Numbers;
use App\Invest\PriceFiles\PriceFile;
use App\Invest\SymbolsOnDays;
use App\Models\Account;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Currency;
use App\Money\Money;
use App\Money\Price;
use App\Money\Quantity;
use App\Support\Show;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * One row of an activity file read (ActivityFile): its cells, its kind, its
 * numbers and the activity it makes, or why it makes none.
 */
final class ActivityRowReader
{
    private SymbolsOnDays $symbols;

    /** @var array<int, int> security id => scale */
    private array $scales;

    /** @var array<string, int> the file's column name => its index */
    private array $index;

    private string $currency;

    private ?Account $other;

    public function __construct(private readonly ActivityMapping $mapping, private readonly Account $account)
    {
        $this->symbols = new SymbolsOnDays;
        $this->scales = DB::table('securities')->pluck('scale', 'id')->map(static fn (mixed $s): int => (int) $s)->all();
        $this->index = array_flip($mapping->names);
        $this->currency = Currency::current()->code;
        $other = $mapping->transferAccountId === null ? null : Account::query()->find($mapping->transferAccountId);
        $this->other = $other !== null && $other->id !== $account->id && $other->kind->isInvestment() ? $other : null;
    }

    /** @param  array<int, string>  $cells */
    public function read(int $line, array $cells, string $typed): array
    {
        $cell = fn (string $role): string => $this->mapping->column($role) === null ? '' : trim((string) ($cells[$this->index[$this->mapping->column($role)]] ?? ''));
        $action = $cell('action');
        $kind = $action === '' ? null : $this->mapping->kindFor($action);
        $row = [
            'line' => $line, 'id' => mb_substr($cell('id'), 0, 100), 'date' => null, 'date_text' => $cell('date'), 'action' => $action, 'kind' => $kind,
            'symbol' => mb_strtoupper($cell('symbol')), 'quantity_text' => $cell('quantity'), 'money_text' => $this->mapping->column('amount') !== null ? $cell('amount') : $cell('value'),
            'money' => null, 'state' => ActivityFile::IMPORT, 'reason' => null, 'notes' => [], 'flipped' => false, 'needs' => null, 'typed' => $typed,
            'can_keep' => false, 'kept' => false, 'dup_of' => null, 'entry' => null, 'key' => '', 'other_symbol' => mb_strtoupper($cell('other_symbol')),
        ];

        [$shown] = Numbers::read($row['money_text'], $this->mapping->decimalMark);
        $row['money'] = $shown === null ? null : Money::of($shown->toScale(Currency::current()->digits, RoundingMode::HalfUp));

        if ($row['date_text'] !== '') {
            [$row['date']] = $this->mapping->dateFormat->read($row['date_text']);
        }

        if ($action === '') {
            return self::state($row, ActivityFile::UNREADABLE, 'There is no action.');
        }

        if ($kind === null) {
            return self::state($row, ActivityFile::UNKNOWN_ACTION, sprintf('Unknown action "%s": not imported', $action));
        }

        if ($kind === '') {
            return self::state($row, ActivityFile::SKIPPED, sprintf('"%s" is set to "Not imported" for this account', $action));
        }

        if ($row['date_text'] === '') {
            return self::state($row, ActivityFile::UNREADABLE, 'There is no date.');
        }

        if ($row['date'] === null) {
            [, $shaped] = $this->mapping->dateFormat->read($row['date_text']);

            return self::state($row, ActivityFile::UNREADABLE, $shaped ? "The date {$row['date_text']} is not a real date." : "\"{$row['date_text']}\" is not a date written as {$this->mapping->dateFormat->value}, like the other dates.");
        }

        try {
            return $this->kind($row, $kind, $cell);
        } catch (RowProblem $problem) {
            $row = self::state($row, $problem->state, $problem->getMessage());
            $row['needs'] = $problem->needs;

            if ($problem->typedError !== null) {
                $row['typed_error'] = $problem->typedError;
            }

            return $row;
        }
    }

    /** @param  callable(string): string  $cell */
    private function kind(array $row, string $kind, callable $cell): array
    {
        $date = (string) $row['date'];
        $fields = ['account_id' => $this->account->id, 'kind' => $kind, 'date' => $date, 'import_line' => $row['line'], 'external_id' => $row['id'] === '' ? null : $row['id']];
        $description = trim((string) preg_replace('/\s+/u', ' ', $cell('description')));
        $fields['memo'] = $description === '' ? null : mb_substr($description, 0, 255);
        $quantity = null;
        $category = null;

        switch ($kind) {
            case 'buy':
            case 'sell':
                $security = $this->security($row['symbol'], $date);
                $quantity = $this->quantity($cell, 'quantity', $security, $row);
                $price = $this->price($cell);
                $fee = $this->dollarFee($cell, $row['symbol']);
                $gross = $this->money($cell, 'value');

                if ($gross === null && ($amount = $this->money($cell, 'amount')) !== null) {
                    $gross = $kind === 'buy' ? $amount - $fee : $amount + $fee;

                    if ($gross < 0) {
                        throw new RowProblem(ActivityFile::UNREADABLE, 'The amount is less than the fee.');
                    }
                }

                if ($gross === null && $price !== null) {
                    $gross = $price->valueOf($quantity)->minor();
                }

                if ($gross === null) {
                    throw new RowProblem(ActivityFile::UNREADABLE, 'There is no amount or dollar value.');
                }

                $fields += ['security_id' => $security, 'quantity' => $quantity->toPlainString(), 'price' => $price?->toPlainString(), 'amount_minor' => $gross, 'fee_minor' => $fee];

                if ($kind === 'sell') {
                    $row['notes'][] = HoldingMethods::of($this->account->id, $security) === LotMethod::Average
                        ? 'Average cost, as this holding is set'
                        : 'First in, first out; you can choose its lots afterwards';
                }
                break;

            case 'dividend':
            case 'reinvested_dividend':
            case 'interest':
            case 'fee':
            case 'cash_in_lieu':
                $security = match ($kind) {
                    'interest' => null,
                    'fee' => $row['symbol'] === '' ? null : $this->security($row['symbol'], $date),
                    default => $this->security($row['symbol'], $date),
                };
                $amount = $this->money($cell, 'amount') ?? $this->money($cell, 'value');

                if ($amount === null) {
                    throw new RowProblem(ActivityFile::UNREADABLE, 'There is no amount.');
                }

                if ($amount === 0) {
                    throw new RowProblem(ActivityFile::UNREADABLE, 'The amount is zero.');
                }

                $fields += ['security_id' => $security, 'amount_minor' => $amount];

                if (in_array($kind, ['reinvested_dividend', 'cash_in_lieu'], true)) {
                    $quantity = $this->quantity($cell, 'quantity', $security, $row);
                    $fields['quantity'] = $quantity->toPlainString();
                }

                if ($kind === 'reinvested_dividend') {
                    $fields['price'] = $this->price($cell)?->toPlainString();
                }

                if ($kind === 'fee') {
                    $category = $this->mapping->feeCategoryId;
                }
                break;

            case 'received':
                $security = $this->security($row['symbol'], $date);
                $quantity = $this->quantity($cell, 'quantity', $security, $row);
                $value = $this->money($cell, 'value') ?? $this->money($cell, 'amount') ?? $this->typed($row, 'Value when received', 'Received coins need their value when received.');
                $fields += ['security_id' => $security, 'quantity' => $quantity->toPlainString(), 'amount_minor' => $value];
                $fields['memo'] ??= mb_substr($row['action'], 0, 255);
                $row['notes'][] = 'A new lot at the value given; listed under Received coins';
                break;

            case 'trade':
                $security = $this->security($row['symbol'], $date);
                $quantity = $this->quantity($cell, 'quantity', $security, $row);

                if ($row['other_symbol'] === '') {
                    throw new RowProblem(ActivityFile::UNREADABLE, 'There is no coin got.');
                }

                $got = $this->security($row['other_symbol'], $date);

                if ($got === $security) {
                    throw new RowProblem(ActivityFile::UNREADABLE, 'A trade gives one coin for another: the coin got is the coin given.');
                }

                $none = null;
                $gotQuantity = $this->quantity($cell, 'other_quantity', $got, $none);
                $value = $this->money($cell, 'value') ?? $this->money($cell, 'amount') ?? $this->typed($row, 'Dollar value of the trade', 'Coin for coin needs a dollar value.');
                $fee = $this->dollarFee($cell, $row['symbol']);
                $fields += ['security_id' => $security, 'quantity' => $quantity->toPlainString(), 'other_security_id' => $got, 'other_quantity' => $gotQuantity->toPlainString(), 'amount_minor' => $value, 'fee_minor' => $fee];
                $row['notes'][] = sprintf('For %s %s: a sale of the %s and a buy of the %s at %s', $gotQuantity, $row['other_symbol'], $row['symbol'], $row['other_symbol'], Money::ofMinor($value)->format());
                break;

            case 'transfer_out':
            case 'transfer_in':
                $security = $this->security($row['symbol'], $date);
                $quantity = $this->quantity($cell, 'quantity', $security, $row);

                if ($this->other === null) {
                    throw new RowProblem(ActivityFile::UNREADABLE, 'Choose the account transfers go to and come from, on the columns and actions step.');
                }

                $half = ['date' => $date, 'security_id' => $security, 'memo' => $fields['memo']];

                if ($kind === 'transfer_out') {
                    [$feeQuantity, $feeValue] = $this->networkFee($cell, $row, $security, $quantity);
                    $out = $half + ['account_id' => $this->account->id, 'quantity' => $quantity->toPlainString(), 'fee_quantity' => $feeQuantity?->toPlainString(), 'fee_minor' => $feeValue, 'import_line' => $row['line'], 'external_id' => $fields['external_id']];
                    $in = $half + ['account_id' => $this->other->id, 'quantity' => ($feeQuantity === null ? $quantity : $quantity->minus($feeQuantity))->toPlainString(), 'fee_quantity' => null, 'fee_minor' => null];
                    $row['notes'][] = $feeQuantity === null
                        ? sprintf('To %s', $this->other->name)
                        : sprintf('To %s; network fee %s %s at %s, a small sale', $this->other->name, $feeQuantity, $row['symbol'], Money::ofMinor((int) $feeValue)->format());
                } else {
                    $out = $half + ['account_id' => $this->other->id, 'quantity' => $quantity->toPlainString(), 'fee_quantity' => null, 'fee_minor' => null];
                    $in = $half + ['account_id' => $this->account->id, 'quantity' => $quantity->toPlainString(), 'fee_quantity' => null, 'fee_minor' => null, 'import_line' => $row['line'], 'external_id' => $fields['external_id']];
                    $row['notes'][] = sprintf('From %s; its half is added there', $this->other->name);
                }

                $row['entry'] = ['transfer' => ['out' => $out, 'in' => $in]];
                $row['key'] = ActivityFile::keyOf($date, $kind, $security, $quantity->toPlainString(), null);

                return $row;
        }

        $row['entry'] = ['fields' => $fields, 'category' => $category];
        $row['key'] = ActivityFile::keyOf($date, $kind, $fields['security_id'] ?? null, $fields['quantity'] ?? null, $fields['amount_minor'] ?? null);

        return $row;
    }

    private static function state(array $row, string $state, string $reason): array
    {
        $row['state'] = $state;
        $row['reason'] = $reason;
        $row['notes'] = [];
        $row['flipped'] = false;
        $row['entry'] = null;

        return $row;
    }

    /** The security a symbol names on the day. */
    private function security(string $symbol, string $date): int
    {
        if ($symbol === '') {
            throw new RowProblem(ActivityFile::UNREADABLE, 'There is no symbol.');
        }

        $id = $this->symbols->find($symbol, $date);

        if ($id === null) {
            throw new RowProblem(ActivityFile::UNKNOWN_SYMBOL, $this->symbols->isEverUsed($symbol)
                ? sprintf('%s isn\'t a security\'s symbol in Keep on %s, only on other days', $symbol, Show::shortDay($date))
                : sprintf('%s isn\'t a security in Keep', $symbol));
        }

        return $id;
    }

    /**
     * A quantity at its security's scale, without its sign; a row whose sign
     * is against the file's way is flagged ($row given).
     *
     * @param  callable(string): string  $cell
     */
    private function quantity(callable $cell, string $role, int $security, ?array &$row): Quantity
    {
        $text = $cell($role);
        $what = $role === 'quantity' ? 'quantity' : 'quantity got';

        if ($text === '') {
            throw new RowProblem(ActivityFile::UNREADABLE, "There is no {$what}.");
        }

        [$number, $problem] = Numbers::read($text, $this->mapping->decimalMark);

        if ($number === null) {
            throw new RowProblem(ActivityFile::UNREADABLE, 'The '.$what.': '.$problem);
        }

        $scale = $this->scales[$security] ?? 0;

        try {
            $quantity = Quantity::of($number->abs(), $scale);
        } catch (AmountException $e) {
            if ($e->getCode() === Quantity::TOO_LARGE) {
                throw new RowProblem(ActivityFile::UNREADABLE, sprintf('The %s %s is too large. Keep takes quantities under 1,000,000,000,000,000.', $what, $text));
            }

            throw new RowProblem(ActivityFile::UNREADABLE, sprintf('The %s %s has more decimal places than %s has (%d).', $what, $text, $this->symbols->symbolOn($security, (string) ($row['date'] ?? '9999-12-31')), $scale));
        }

        if ($quantity->isZero()) {
            throw new RowProblem(ActivityFile::UNREADABLE, "The {$what} is zero.");
        }

        if ($row !== null && $role === 'quantity') {
            $out = in_array($row['kind'], ActivityMapping::OUT_KINDS, true);
            $minusWanted = $this->mapping->sign === ActivityMapping::MINUS && $out;

            if ($number->isNegative() !== $minusWanted) {
                $row['flipped'] = true;
                $row['notes'][] = sprintf(
                    'Its quantity is %s where this file\'s %s are %s: read as %s %s',
                    $number->isNegative() ? 'minus' : 'plus',
                    $out ? self::plural((string) $row['kind']) : 'quantities of this kind',
                    $minusWanted ? 'minus' : 'plus',
                    self::article((string) $row['kind']),
                    $quantity,
                );
            }
        }

        return $quantity;
    }

    /** @param  callable(string): string  $cell */
    private function price(callable $cell): ?Price
    {
        $text = $cell('price');

        if ($text === '') {
            return null;
        }

        [$price, $problem] = PriceFile::price(ltrim($text, '-'), $this->mapping->decimalMark);

        if ($price === null) {
            throw new RowProblem(ActivityFile::UNREADABLE, 'The price: '.$problem);
        }

        return $price;
    }

    /**
     * Whole cents, a plus amount, from a money column, or null when it is
     * empty (or not mapped).
     *
     * @param  callable(string): string  $cell
     */
    private function money(callable $cell, string $role): ?int
    {
        if ($this->mapping->column($role) === null) {
            return null;
        }

        $text = $cell($role);

        if ($text === '') {
            return null;
        }

        [$number, $problem] = Numbers::read($text, $this->mapping->decimalMark);

        if ($number === null) {
            throw new RowProblem(ActivityFile::UNREADABLE, sprintf('The %s: %s', mb_strtolower(ActivityMapping::ROLES[$role]), $problem));
        }

        return Money::of($number->abs()->toScale(Currency::current()->digits, RoundingMode::HalfUp))->minor();
    }

    /**
     * A buy's, a sale's or a trade's fee in dollars: the fee column, or the
     * fee's dollar value when the fee is paid in dollars (the fee coin column
     * empty or the currency's code). A fee paid in a coin is refused here: a
     * buy's or a sale's fee is read in dollars.
     *
     * @param  callable(string): string  $cell
     */
    private function dollarFee(callable $cell, string $symbol): int
    {
        $fee = $this->money($cell, 'fee');

        if ($fee !== null) {
            return $fee;
        }

        $coin = mb_strtoupper($cell('fee_symbol'));

        if ($coin === '' || $coin === $this->currency) {
            return $this->money($cell, 'fee_value') ?? ($coin === $this->currency ? $this->money($cell, 'fee_quantity') : null) ?? 0;
        }

        if ($cell('fee_quantity') === '' && $cell('fee_value') === '') {
            return 0;
        }

        throw new RowProblem(ActivityFile::UNREADABLE, sprintf('The fee is paid in %s. Keep reads a buy\'s, a sale\'s or a trade\'s fee in dollars: add this one by hand.', $coin));
    }

    /**
     * A transfer's network fee in the coin sent, and its dollar value (plan
     * section E): none when the file gives no fee quantity.
     *
     * @param  callable(string): string  $cell
     * @return array{0: Quantity|null, 1: int|null}
     */
    private function networkFee(callable $cell, array &$row, int $security, Quantity $sent): array
    {
        $text = $cell('fee_quantity');
        $coin = mb_strtoupper($cell('fee_symbol'));

        if ($text === '' && $coin === '') {
            if ($this->money($cell, 'fee') > 0) {
                throw new RowProblem(ActivityFile::UNREADABLE, 'A transfer\'s fee in dollars isn\'t one Keep records on a transfer: add it as a stand-alone fee by hand, and take it out of the file.');
            }

            return [null, null];
        }

        if ($coin !== '' && $coin !== $row['symbol']) {
            throw new RowProblem(ActivityFile::UNREADABLE, sprintf('The fee is paid in %s, not in the %s sent. Keep reads a transfer\'s network fee in the coin sent: add any other fee by hand.', $coin, $row['symbol']));
        }

        $none = null;
        $fee = $this->quantity($cell, 'fee_quantity', $security, $none);

        if ($fee->compareTo($sent) >= 0) {
            throw new RowProblem(ActivityFile::UNREADABLE, 'The network fee is not less than the quantity sent.');
        }

        $value = $this->money($cell, 'fee_value') ?? $this->typed($row, 'Fee\'s dollar value', 'The network fee needs a dollar value.');

        return [$fee, $value];
    }

    /** A dollar value typed beside a refused row, or the refusal. */
    private function typed(array &$row, string $needs, string $refusal): int
    {
        if ($row['typed'] === '') {
            throw new RowProblem(ActivityFile::REFUSED, 'Refused: '.$refusal, $needs);
        }

        try {
            $money = AmountParser::parse($row['typed']);
        } catch (AmountException $e) {
            throw new RowProblem(ActivityFile::REFUSED, 'Refused: '.$refusal, $needs, $e->getMessage());
        }

        if ($money->isNegative()) {
            throw new RowProblem(ActivityFile::REFUSED, 'Refused: '.$refusal, $needs, 'Enter it as a plus amount.');
        }

        $row['notes'][] = sprintf('At the value you typed, %s', $money->format());

        return $money->minor();
    }

    private static function plural(string $kind): string
    {
        return match ($kind) {
            'sell' => 'sales',
            'trade' => 'trades',
            'transfer_out' => 'transfers out',
            'cash_in_lieu' => 'cash in lieu rows',
            default => 'rows',
        };
    }

    private static function article(string $kind): string
    {
        return match ($kind) {
            'sell' => 'a sale of',
            'buy' => 'a buy of',
            'trade' => 'a trade of',
            'transfer_out' => 'a transfer out of',
            'transfer_in' => 'a transfer in of',
            'cash_in_lieu' => 'cash in lieu for',
            'received' => 'received coins:',
            'reinvested_dividend' => 'a reinvestment of',
            default => 'a quantity of',
        };
    }
}
