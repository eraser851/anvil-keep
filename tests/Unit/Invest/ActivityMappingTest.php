<?php

namespace Tests\Unit\Invest;

use App\Accounts\AccountKind;
use App\Imports\Csv\CsvReader;
use App\Imports\Csv\DateFormat;
use App\Invest\ActivityFiles\ActivityFileGuesser;
use App\Invest\ActivityFiles\ActivityMapping;
use App\Invest\ActivityFiles\MappingException;
use Tests\TestCase;

/**
 * Keep 0.5, step 10: an activity file's columns and actions. The guess on the
 * fixture's two sample files (tests/Support/HouseholdInvest/samples) matches
 * invest.json's "imports" mappings; withdrawals and deposits are transfers
 * only in a crypto account; a mapping's refusals name their field; actions
 * are matched without regard to case or spaces, and "Not imported" is kept
 * apart from an action never seen.
 */
class ActivityMappingTest extends TestCase
{
    private static function sample(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Support/HouseholdInvest/samples/'.$name));
    }

    public function test_the_guess_on_the_sample_files_is_the_fixtures_mapping(): void
    {
        $imports = json_decode((string) file_get_contents(base_path('tests/Support/HouseholdInvest/invest.json')), true, 512, JSON_THROW_ON_ERROR)['imports'];
        $guesser = new ActivityFileGuesser;

        foreach (['brokerage' => ['brokerage-activity.csv', AccountKind::Brokerage, ['Journal']], 'exchange' => ['exchange-activity.csv', AccountKind::CryptoExchange, ['Dust Conversion']]] as $key => [$file, $kind, $unknown]) {
            $guess = $guesser->guess((new CsvReader)->read(self::sample($file)), $kind, 'USD');
            $columns = array_filter($guess['columns']);
            $wanted = $imports[$key]['columns'];
            ksort($columns);
            ksort($wanted);
            $this->assertSame($wanted, $columns, "{$key}'s columns");
            $this->assertSame(DateFormat::YearMonthDay, $guess['date_format']);
            $this->assertSame(['.', ActivityMapping::MINUS], [$guess['decimal_mark'], $guess['sign']]);
            $this->assertSame($unknown, $guess['unknown']);
            $known = array_filter($imports[$key]['actions'], static fn ($k): bool => $k !== '');
            $guessed = array_intersect_key($guess['actions'], $known);
            ksort($known);
            ksort($guessed);
            $this->assertSame($known, $guessed, "{$key}'s actions");
        }
    }

    public function test_withdrawals_and_deposits_are_transfers_only_in_a_crypto_account(): void
    {
        $this->assertSame('transfer_out', ActivityFileGuesser::kindOf('Withdrawal', AccountKind::CryptoExchange));
        $this->assertSame('transfer_in', ActivityFileGuesser::kindOf('deposit', AccountKind::CryptoWallet));
        $this->assertNull(ActivityFileGuesser::kindOf('Withdrawal', AccountKind::Brokerage));
        $this->assertSame('reinvested_dividend', ActivityFileGuesser::kindOf('Reinvestment', AccountKind::Brokerage));
    }

    public function test_a_mappings_refusals_name_their_field(): void
    {
        $names = ['Date', 'Action', 'Amount', 'Value'];
        $cases = [
            'date' => [['action' => 'Action', 'amount' => 'Amount'], ActivityMapping::MINUS],
            'amount' => [['date' => 'Date', 'action' => 'Action'], ActivityMapping::MINUS],
            'value' => [['date' => 'Date', 'action' => 'Action', 'amount' => 'Amount', 'value' => 'Amount'], ActivityMapping::MINUS],
            'sign' => [['date' => 'Date', 'action' => 'Action', 'amount' => 'Amount'], 'sideways'],
        ];

        foreach ($cases as $field => [$columns, $sign]) {
            try {
                new ActivityMapping($names, true, $columns, DateFormat::YearMonthDay, '.', $sign);
                $this->fail("{$field} is refused.");
            } catch (MappingException $e) {
                $this->assertSame($field, $e->field, $e->getMessage());
            }
        }
    }

    public function test_actions_match_without_regard_to_case_or_spaces(): void
    {
        $mapping = new ActivityMapping(['Date', 'Action', 'Amount'], true, ['date' => 'Date', 'action' => 'Action', 'amount' => 'Amount'], actions: ['Cash in Lieu' => 'cash_in_lieu', 'Journal' => '']);
        $this->assertSame('cash_in_lieu', $mapping->kindFor('  CASH IN  LIEU '));
        $this->assertSame('', $mapping->kindFor('journal'), 'Not imported');
        $this->assertNull($mapping->kindFor('Spin-off'), 'Never seen');
        $this->assertEquals($mapping, ActivityMapping::fromArray($mapping->toArray()));
    }
}
