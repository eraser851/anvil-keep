<?php

namespace App\Invest;

use App\Models\Account;
use App\Models\Category;
use App\Models\Security;
use App\Money\AmountException;
use App\Money\AmountParser;
use App\Money\Money;
use App\Money\Price;
use App\Money\Quantity;
use App\Support\DateOnly;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The activity form (Keep 0.5, plan sections C and I, mockups YM9 to YM25 and
 * YM47 to YM49): what a person typed for one kind, read into the fields
 * App\Invest\ActivityService takes, with every refusal tied to the field it is
 * about ("Coin for coin needs a dollar value." under the dollar value). The
 * service and the replay stay the authority: this only reads and checks what
 * can be checked before them.
 *
 * The form's kinds are the activity kinds, with a transfer between your own
 * accounts as one kind ("transfer": its two halves are made together).
 *
 * Typing:
 * - amounts as the rest of Keep reads them ("1,023.50", "$4.95"), always a
 *   plus amount; a buy's cost and a sale's proceeds may be zero, the rest
 *   must be more than zero, a fee zero or more;
 * - quantities in plain digits with one decimal point (commas between
 *   thousands are ignored), no more decimal places than the security has;
 * - a buy's or a sale's total may be left empty when a price is typed: it is
 *   then quantity x price, rounded once, half up, to the cent (plan section B).
 */
final class ActivityForm
{
    /** The kinds, in the order the first step lists them (mockup YM9). */
    public const KINDS = ['buy', 'sell', 'dividend', 'reinvested_dividend', 'interest', 'fee', 'split', 'cash_in_lieu', 'symbol_change', 'transfer', 'received', 'trade', 'opening'];

    /** What received coins were, as the form offers it (mockup YM23); kept as the memo when none is typed. */
    public const RECEIVED_WHAT = ['Staking reward', 'Other reward', 'Airdrop'];

    /** @var array<string, string> each refusal by its field's name */
    public array $errors = [];

    /** @var array<string, mixed> one activity's fields, for ActivityService::add() or change() */
    public array $fields = [];

    /** @var array{out: array<string, mixed>, in: array<string, mixed>}|null a transfer's two halves */
    public ?array $transfer = null;

    /** @var list<array{origin: int, quantity: string}>|null a sale's chosen lots; null for first in, first out */
    public ?array $picks = null;

    public ?int $category = null;

    public ?Security $security = null;

    public ?Account $account = null;

    /** The chosen lots asked for and given (a sale by chosen lots). */
    public bool $choosing = false;

    /** @param  array<string, mixed>  $input */
    private function __construct(public readonly string $kind, private readonly array $input) {}

    /** "Buy", and the line under it, as the first step lists each kind. */
    public static function title(string $kind): string
    {
        return match ($kind) {
            'transfer' => 'Transfer between your accounts',
            default => ActivityKind::from($kind)->label(),
        };
    }

    public static function lead(string $kind): string
    {
        return match ($kind) {
            'buy' => 'Shares, units or coins bought with the account\'s cash.',
            'sell' => 'Sold for cash. Uses lots by the holding\'s method, or the lots you choose.',
            'dividend' => 'Cash paid on a holding. Income › Dividends.',
            'reinvested_dividend' => 'A dividend that bought more of the same. A new lot.',
            'interest' => 'Interest on the account\'s cash. Income › Interest.',
            'fee' => 'An account fee on its own. Spending, in the category you choose.',
            'split' => 'More (or fewer) shares, the same basis and dates.',
            'cash_in_lieu' => 'Cash for a fraction of a share after a split or merger.',
            'symbol_change' => 'A new symbol, and name if it changed. Lots, basis and dates stay.',
            'transfer' => 'Lots move with their dates and basis. For a coin, the network fee too.',
            'received' => 'Staking, rewards or an airdrop: a new lot at the value you enter.',
            'trade' => 'One coin given for another, at a dollar value.',
            'opening' => 'What you held before you started, with its basis if you know it.',
            default => '',
        };
    }

    /** The form's kind of a stored activity: a transfer's either half is "transfer". */
    public static function kindOf(ActivityKind $kind): string
    {
        return in_array($kind, [ActivityKind::TransferOut, ActivityKind::TransferIn], true) ? 'transfer' : $kind->value;
    }

    /**
     * Read what was typed for a kind.
     *
     * @param  array<string, mixed>  $input
     */
    public static function read(string $kind, array $input): self
    {
        $form = new self($kind, $input);
        $form->parse();

        return $form;
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * What a stored activity's form shows: its fields as they were typed,
     * for its edit page (a transfer seen from the half that left).
     *
     * @return array<string, string>
     */
    public static function valuesOf(int $id): array
    {
        $row = DB::table('investment_activities')->where('id', $id)->first();
        $kind = ActivityKind::from((string) $row->kind);

        if ($kind === ActivityKind::TransferIn && $row->peer_activity_id !== null) {
            $row = DB::table('investment_activities')->where('id', $row->peer_activity_id)->first();
            $kind = ActivityKind::TransferOut;
        }

        $money = static fn (mixed $minor): string => $minor === null ? '' : Money::ofMinor((int) $minor)->toPlainString();
        $date = static fn (mixed $day): string => $day === null ? '' : substr((string) $day, 0, 10);
        $values = [
            'account' => (string) $row->account_id,
            'date' => $date($row->date),
            'security' => $row->security_id === null ? '' : (string) $row->security_id,
            'quantity' => (string) ($row->quantity ?? ''),
            'price' => (string) ($row->price === null ? '' : Price::of((string) $row->price)->plain()),
            'memo' => (string) ($row->memo ?? ''),
        ];

        $category = $row->transaction_id === null ? null : DB::table('transactions')->where('id', $row->transaction_id)->value('category_id');

        return $values + match ($kind) {
            ActivityKind::Buy, ActivityKind::Sell => ['total' => $money($row->amount_minor), 'fee' => $money($row->fee_minor)],
            ActivityKind::Dividend, ActivityKind::ReinvestedDividend, ActivityKind::Interest, ActivityKind::CashInLieu => ['amount' => $money($row->amount_minor)],
            ActivityKind::Fee => ['amount' => $money($row->amount_minor), 'category' => $category === null ? '' : (string) $category],
            ActivityKind::Split => ['ratio_new' => (string) $row->ratio_new, 'ratio_old' => (string) $row->ratio_old],
            ActivityKind::SymbolChange => ['new_symbol' => (string) $row->new_symbol, 'new_name' => (string) ($row->new_name ?? '')],
            ActivityKind::TransferOut => ['to' => (string) $row->other_account_id, 'fee_quantity' => (string) ($row->fee_quantity ?? ''), 'fee_value' => $money($row->fee_minor)],
            ActivityKind::Received => ['value' => $money($row->amount_minor)],
            ActivityKind::Trade => ['got' => (string) $row->other_security_id, 'got_quantity' => (string) $row->other_quantity, 'value' => $money($row->amount_minor), 'fee' => $money((int) $row->fee_minor === 0 ? null : $row->fee_minor)],
            ActivityKind::Opening => ['acquired_on' => $date($row->acquired_on), 'basis' => $money($row->basis_minor), 'basis_unknown' => $row->basis_unknown ? '1' : ''],
            default => [],
        };
    }

    // ---------------------------------------------------------------------

    private function parse(): void
    {
        if (! in_array($this->kind, self::KINDS, true)) {
            $this->errors['kind'] = 'Choose what happened.';

            return;
        }

        $this->account = $this->accountIn('account');
        $date = $this->date('date', 'Enter the date it happened.');
        $memo = $this->text('memo', 255, 'Keep the memo to 255 characters.');
        $base = ['account_id' => $this->account?->id, 'date' => $date, 'memo' => $memo];

        switch ($this->kind) {
            case 'buy':
            case 'sell':
                $this->security = $this->securityIn('security');
                $quantity = $this->quantity('quantity', $this->security);
                $price = $this->price('price');
                $total = $this->money('total', required: false, zero: true);
                $fee = $this->money('fee', required: false, zero: true) ?? 0;

                if ($total === null && ! isset($this->errors['total'])) {
                    if ($price !== null && $quantity !== null) {
                        $total = $price->valueOf($quantity)->minor();
                    } elseif (! isset($this->errors['price'])) {
                        $this->errors['total'] = $this->kind === 'buy' ? 'Enter the total cost, or the price a share.' : 'Enter the proceeds, or the price a share.';
                    }
                }

                $this->fields = $base + ['kind' => $this->kind, 'security_id' => $this->security?->id, 'quantity' => $quantity?->toPlainString(), 'price' => $price?->toPlainString(), 'amount_minor' => $total, 'fee_minor' => $fee];

                if ($this->kind === 'sell') {
                    $this->readPicks($quantity);
                }
                break;

            case 'dividend':
                $this->security = $this->securityIn('security');
                $this->fields = $base + ['kind' => 'dividend', 'security_id' => $this->security?->id, 'amount_minor' => $this->money('amount')];
                break;

            case 'reinvested_dividend':
                $this->security = $this->securityIn('security');
                $this->fields = $base + ['kind' => 'reinvested_dividend', 'security_id' => $this->security?->id, 'amount_minor' => $this->money('amount'), 'quantity' => $this->quantity('quantity', $this->security)?->toPlainString(), 'price' => $this->price('price')?->toPlainString()];
                break;

            case 'interest':
                $this->fields = $base + ['kind' => 'interest', 'security_id' => null, 'amount_minor' => $this->money('amount')];
                break;

            case 'fee':
                $this->security = $this->input('security') === '' ? null : $this->securityIn('security');
                $this->category = $this->categoryIn('category');
                $this->fields = $base + ['kind' => 'fee', 'security_id' => $this->security?->id, 'amount_minor' => $this->money('amount')];
                break;

            case 'split':
                $this->security = $this->securityIn('security');
                $new = $this->whole('ratio_new');
                $old = $this->whole('ratio_old');

                if ($new !== null && $old !== null && $new === $old) {
                    $this->errors['ratio_new'] = sprintf('%d new for %d old changes nothing. Enter the new shares for the old, such as 4 for 1.', $new, $old);
                }

                $this->fields = $base + ['kind' => 'split', 'security_id' => $this->security?->id, 'ratio_new' => $new, 'ratio_old' => $old];
                break;

            case 'cash_in_lieu':
                $this->security = $this->securityIn('security');
                $this->fields = $base + ['kind' => 'cash_in_lieu', 'security_id' => $this->security?->id, 'quantity' => $this->quantity('quantity', $this->security, 'Enter the fraction of a share paid in cash, such as 0.5.')?->toPlainString(), 'amount_minor' => $this->money('amount')];
                break;

            case 'symbol_change':
                $this->security = $this->securityIn('security');
                $new = $this->input('new_symbol');

                if ($new === '') {
                    $this->errors['new_symbol'] = 'Enter the new symbol.';
                }

                $this->fields = $base + ['kind' => 'symbol_change', 'security_id' => $this->security?->id, 'new_symbol' => $new, 'new_name' => $this->text('new_name', Securities::NAME_MAX, 'Keep the new name to '.Securities::NAME_MAX.' characters.')];
                break;

            case 'transfer':
                $this->security = $this->securityIn('security');
                $to = $this->accountIn('to', 'Choose the account it went to.');

                if ($to !== null && $this->account !== null && $to->id === $this->account->id) {
                    $this->errors['to'] = 'Choose another account: a transfer goes between two of your accounts.';
                }

                $sent = $this->quantity('quantity', $this->security);
                $feeQuantity = $this->input('fee_quantity') === '' ? null : $this->quantity('fee_quantity', $this->security, allowZero: true);
                $feeValue = $this->money('fee_value', required: false, zero: true);

                if ($feeQuantity !== null && $feeQuantity->isPositive() && $feeValue === null && ! isset($this->errors['fee_value'])) {
                    $this->errors['fee_value'] = 'The network fee needs a dollar value.';
                }

                if ($feeQuantity !== null && $sent !== null && $feeQuantity->compareTo($sent) >= 0) {
                    $this->errors['fee_quantity'] = 'The fee must be less than the quantity sent.';
                }

                $fee = $feeQuantity !== null && $feeQuantity->isPositive() ? $feeQuantity : null;
                $arrives = $sent === null ? null : ($fee === null ? $sent : $sent->minus($fee));

                $this->transfer = [
                    'out' => $base + ['security_id' => $this->security?->id, 'quantity' => $sent?->toPlainString(), 'fee_quantity' => $fee?->toPlainString(), 'fee_minor' => $fee === null ? null : $feeValue],
                    'in' => ['account_id' => $to?->id, 'date' => $date, 'security_id' => $this->security?->id, 'quantity' => $arrives?->toPlainString(), 'fee_quantity' => null, 'fee_minor' => null, 'memo' => $memo],
                ];
                break;

            case 'received':
                $this->security = $this->securityIn('security', 'Choose the coin.');
                $what = $this->input('what');
                $this->fields = $base + ['kind' => 'received', 'security_id' => $this->security?->id, 'quantity' => $this->quantity('quantity', $this->security)?->toPlainString(), 'amount_minor' => $this->money('value', zero: true, missing: 'Received coins need their value when received.')];

                if ($memo === null && in_array($what, self::RECEIVED_WHAT, true)) {
                    $this->fields['memo'] = $what;
                }
                break;

            case 'trade':
                $this->security = $this->securityIn('security', 'Choose the coin given.');
                $got = $this->securityIn('got', 'Choose the coin got.');

                if ($got !== null && $this->security !== null && $got->id === $this->security->id) {
                    $this->errors['got'] = 'Choose another coin: a trade gives one coin for another.';
                }

                $this->fields = $base + [
                    'kind' => 'trade',
                    'security_id' => $this->security?->id,
                    'quantity' => $this->quantity('quantity', $this->security)?->toPlainString(),
                    'other_security_id' => $got?->id,
                    'other_quantity' => $this->quantity('got_quantity', $got)?->toPlainString(),
                    'amount_minor' => $this->money('value', zero: true, missing: 'Coin for coin needs a dollar value.'),
                    'fee_minor' => $this->money('fee', required: false, zero: true) ?? 0,
                ];
                break;

            case 'opening':
                $this->security = $this->securityIn('security');
                $acquired = $this->date('acquired_on', 'Enter the day it was acquired, for the term.');

                if ($acquired !== null && $date !== null && $acquired > $date) {
                    $this->errors['acquired_on'] = 'It was acquired on or before the opening position\'s date.';
                }

                $unknown = $this->input('basis_unknown') === '1';
                $basis = $unknown ? null : $this->money('basis', zero: true, missing: 'Enter the basis, or tick "I don\'t know the basis".');

                if ($unknown && $this->input('basis') !== '') {
                    $this->errors['basis'] = 'Leave the basis empty when you don\'t know it, or untick "I don\'t know the basis".';
                }

                $this->fields = $base + ['kind' => 'opening', 'security_id' => $this->security?->id, 'quantity' => $this->quantity('quantity', $this->security)?->toPlainString(), 'acquired_on' => $acquired, 'basis_minor' => $basis, 'basis_unknown' => $unknown];
                break;
        }
    }

    /** A sale's chosen lots: "pick[origin]" quantities, when the lots are chosen. */
    private function readPicks(?Quantity $sold): void
    {
        $this->choosing = $this->input('lots') === 'chosen';

        if (! $this->choosing) {
            return;
        }

        $picks = [];
        $sum = $this->security === null ? null : Quantity::zero($this->security->scale);

        foreach ((array) ($this->input['pick'] ?? []) as $origin => $typed) {
            $text = self::plainNumber((string) $typed);

            if ($text === '' || $this->security === null) {
                continue;
            }

            try {
                $quantity = Quantity::of($text, $this->security->scale);
            } catch (AmountException $e) {
                $this->errors['picks'] = $e->getMessage();

                continue;
            }

            if ($quantity->isNegative()) {
                $this->errors['picks'] = 'Enter what you sell from each lot as zero or more.';

                continue;
            }

            if ($quantity->isPositive()) {
                $picks[] = ['origin' => (int) $origin, 'quantity' => $quantity->toPlainString()];
                $sum = $sum?->plus($quantity);
            }
        }

        if (! isset($this->errors['picks']) && $sold !== null && $sum !== null && ! $sum->equals($sold)) {
            $this->errors['picks'] = sprintf('The chosen lots add up to %s. The sale is %s.', $sum, $sold);
        }

        $this->picks = $picks;
    }

    private function input(string $name): string
    {
        $value = $this->input[$name] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function text(string $name, int $max, string $tooLong): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $this->input($name)));

        if (mb_strlen($value) > $max) {
            $this->errors[$name] = $tooLong;
        }

        return $value === '' ? null : $value;
    }

    private function date(string $name, string $missing): ?string
    {
        $value = $this->input($name);

        if ($value === '') {
            $this->errors[$name] = $missing;

            return null;
        }

        try {
            return DateOnly::text($value);
        } catch (InvalidArgumentException) {
            $this->errors[$name] = $missing;

            return null;
        }
    }

    private function accountIn(string $name, string $missing = 'Choose the investment account.'): ?Account
    {
        $id = $this->input($name);
        $account = ctype_digit($id) ? Account::query()->find((int) $id) : null;

        if ($account === null) {
            $this->errors[$name] = $missing;

            return null;
        }

        if (! $account->kind->isInvestment()) {
            $this->errors[$name] = sprintf('%s is not an investment account. Choose a brokerage, retirement, crypto exchange or crypto wallet account.', $account->name);

            return null;
        }

        return $account;
    }

    private function securityIn(string $name, string $missing = 'Choose a security or coin.'): ?Security
    {
        $id = $this->input($name);
        $security = ctype_digit($id) ? Security::query()->find((int) $id) : null;

        if ($security === null) {
            $this->errors[$name] = $missing;
        }

        return $security;
    }

    private function categoryIn(string $name): ?int
    {
        $id = $this->input($name);

        if ($id === '') {
            return null;
        }

        if (! ctype_digit($id) || ! Category::query()->whereKey((int) $id)->exists()) {
            $this->errors[$name] = 'Choose a category from the list.';

            return null;
        }

        return (int) $id;
    }

    /** Whole cents, a plus amount, or null when left empty and not required. */
    private function money(string $name, bool $required = true, bool $zero = false, ?string $missing = null): ?int
    {
        $typed = $this->input($name);

        if ($typed === '') {
            if ($required) {
                $this->errors[$name] = $missing ?? 'Enter the amount.';
            }

            return null;
        }

        try {
            $amount = AmountParser::parse($typed);
        } catch (AmountException $e) {
            $this->errors[$name] = $e->getMessage();

            return null;
        }

        if ($amount->isNegative()) {
            $this->errors[$name] = 'Enter it as a plus amount: the kind says which way the money goes.';

            return null;
        }

        if ($amount->isZero() && ! $zero) {
            $this->errors[$name] = 'Enter an amount more than zero.';

            return null;
        }

        return $amount->minor();
    }

    private function quantity(string $name, ?Security $security, ?string $missing = null, bool $allowZero = false): ?Quantity
    {
        $typed = self::plainNumber($this->input($name));

        if ($typed === '') {
            $this->errors[$name] = $missing ?? 'Enter the quantity.';

            return null;
        }

        if ($security === null) {
            return null;
        }

        try {
            $quantity = Quantity::of($typed, $security->scale);
        } catch (AmountException $e) {
            $this->errors[$name] = $e->getCode() === Quantity::TOO_LARGE ? $e->getMessage() : $e->getMessage().sprintf(' %s has up to %d.', $security->symbol, $security->scale);

            return null;
        }

        if ($quantity->isNegative() || ($quantity->isZero() && ! $allowZero)) {
            $this->errors[$name] = 'Enter a quantity above zero.';

            return null;
        }

        return $quantity;
    }

    private function price(string $name): ?Price
    {
        $typed = self::plainNumber(str_replace('$', '', $this->input($name)));

        if ($typed === '') {
            return null;
        }

        try {
            return Price::of($typed);
        } catch (AmountException $e) {
            $this->errors[$name] = $e->getMessage();

            return null;
        }
    }

    private function whole(string $name): ?int
    {
        $typed = $this->input($name);

        if (preg_match('/^\d{1,9}$/', $typed) !== 1 || (int) $typed < 1) {
            $this->errors[$name] = 'Both numbers must be whole numbers above zero.';

            return null;
        }

        return (int) $typed;
    }

    /** "1,234.5" as "1234.5": commas between thousands and spaces left out, a typographic minus read as one. */
    private static function plainNumber(string $text): string
    {
        return str_replace([',', ' ', "\u{00A0}", "\u{2212}"], ['', '', '', '-'], trim($text));
    }
}
