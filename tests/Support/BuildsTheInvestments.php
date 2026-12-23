<?php

namespace Tests\Support;

use App\Accounts\AccountKind;
use App\Accounts\AccountService;
use App\Invest\Prices;
use App\Invest\SymbolsOnDays;
use App\Money\Money;
use App\Money\Price;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Keep 0.4's household with 0.5's investment accounts, their activity and
 * their prices on top (InvestFixture), through Keep's own services, looked at
 * from a given moment.
 */
trait BuildsTheInvestments
{
    use BuildsThePlan;

    /** @var array<string, int> the fixture's account keys => ids */
    protected array $investAccounts = [];

    protected function withInvestments(string $now): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC'));
        $this->buildThePlan();
        $invest = InvestFixture::invest();
        $accounts = ['hsa' => $this->accounts['hsa']->id];
        foreach ($invest['new_accounts'] as $a) {
            $accounts[$a['key']] = app(AccountService::class)->add($a['name'], AccountKind::from($a['kind']), Money::ofMinor($a['opening_cash']), $a['opened'], $a['institution'], null, $a['tax_advantaged'])->id;
        }
        foreach ($invest['changed_accounts'] as $a) {
            app(AccountService::class)->update($this->accounts[$a['key']]->refresh(), ['kind' => AccountKind::from($a['kind']), 'tax_advantaged' => $a['tax_advantaged']]);
        }
        $ids = ['accounts' => $accounts, 'securities' => InvestFixture::insertSecurities($accounts)];
        InvestFixture::addThroughKeep($ids);

        $symbols = new SymbolsOnDays;
        foreach (InvestFixture::priceRows() as [$date, $symbol, $price]) {
            $id = $symbols->find($symbol, $date);
            if ($id !== null) {
                app(Prices::class)->add($id, $date, Price::of($price));
            }
        }
        $this->investAccounts = $accounts;

        // Building the household moves the clock as it goes; the pages are looked at from $now.
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC'));
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
    }
}
