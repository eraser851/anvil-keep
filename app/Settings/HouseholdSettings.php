<?php

namespace App\Settings;

use App\Models\KeepSetting;

/**
 * The household's own settings that travel with its finances in every export
 * and backup (the keep_settings table):
 *
 * - how the household budgets: an amount per category ("classic", the
 *   default) or envelopes (plan decision V3);
 * - whether imported payees are tidied (on by default, plan decision V5).
 */
final class HouseholdSettings
{
    public const BUDGET_MODE = 'budget_mode';

    public const TIDY_PAYEES = 'tidy_payees';

    public const CLASSIC = 'classic';

    public const ENVELOPE = 'envelope';

    public function budgetMode(): string
    {
        return $this->get(self::BUDGET_MODE) === self::ENVELOPE ? self::ENVELOPE : self::CLASSIC;
    }

    public function envelopes(): bool
    {
        return $this->budgetMode() === self::ENVELOPE;
    }

    public function setBudgetMode(string $mode): void
    {
        $this->set(self::BUDGET_MODE, $mode === self::ENVELOPE ? self::ENVELOPE : self::CLASSIC);
    }

    public function tidiesPayees(): bool
    {
        return $this->get(self::TIDY_PAYEES) !== '0';
    }

    public function setTidiesPayees(bool $on): void
    {
        $this->set(self::TIDY_PAYEES, $on ? '1' : '0');
    }

    public function get(string $name): ?string
    {
        return KeepSetting::query()->where('name', $name)->value('value');
    }

    public function set(string $name, ?string $value): void
    {
        KeepSetting::query()->updateOrCreate(['name' => $name], ['value' => $value]);
    }
}
