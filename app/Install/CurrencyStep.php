<?php

namespace App\Install;

use Anvil\Platform\Install\SetupStep;
use App\Money\Currency;
use InvalidArgumentException;

/**
 * Anvil Keep's own setup step: the install's one currency (plan decision K7),
 * US dollars unless another is chosen. It is saved as "currency" in
 * settings.json and read back at every start (see AppServiceProvider). Keep
 * never converts between currencies, and nothing changes it after setup:
 * every amount is stored in the currency's smallest unit, so changing it
 * would change what the stored numbers mean.
 *
 * Its page and form are App\Http\Controllers\Install\CurrencyController.
 */
final class CurrencyStep implements SetupStep
{
    /** The currencies setup offers, in the order it lists them, with US dollars first. */
    public const CHOICES = [
        'USD' => 'US dollar',
        'CAD' => 'Canadian dollar',
        'EUR' => 'Euro',
        'GBP' => 'British pound',
        'AUD' => 'Australian dollar',
        'NZD' => 'New Zealand dollar',
        'MXN' => 'Mexican peso',
        'INR' => 'Indian rupee',
        'JPY' => 'Japanese yen',
    ];

    public const DEFAULT = 'USD';

    public function name(): string
    {
        return 'currency';
    }

    public function welcomePhrase(): string
    {
        return 'choose your currency';
    }

    public function settingsKey(): string
    {
        return 'currency';
    }

    public function settingsValue(array $answers): mixed
    {
        return $answers['currency'];
    }

    public function checkSetting(mixed $value): mixed
    {
        if (! is_string($value) || ! array_key_exists($value, self::CHOICES)) {
            throw new InvalidArgumentException('The setting "currency" must be one of: '.implode(', ', array_keys(self::CHOICES)).'.');
        }

        return $value;
    }

    public function reviewView(): string
    {
        return 'install.review.currency';
    }

    public function finishingNote(): ?string
    {
        return 'Keep\'s starter categories are added the first time you open Keep.';
    }

    /** "US dollar (USD, $)", as setup lists it. */
    public static function label(string $code): string
    {
        $currency = Currency::of($code);
        $symbol = trim($currency->symbol);

        return (self::CHOICES[$code] ?? $code).' ('.$code.($symbol !== $code ? ', '.$symbol : '').')';
    }
}
