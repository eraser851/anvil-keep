<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Import;
use App\Models\Transaction;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The smoke-check commands, until the screens exist.
 */
class CommandsTest extends TestCase
{
    use RunsOnEngines;

    /** @return array{int, string} */
    private function command(string $command, array $options = []): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call($command, $options, $output);

        return [$exit, $output->fetch()];
    }

    public function test_add_an_account_import_a_file_see_the_balances_and_undo(): void
    {
        [$exit, $output] = $this->command('keep:account:add', ['name' => 'Everyday Checking', '--opening' => '3046.32', '--on' => '2026-09-30', '--last-four' => '4417']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Added Everyday Checking', $output);
        $this->assertStringContainsString('Added the 29 starter categories.', $output);

        $file = base_path('tests/fixtures/imports/northfield-checking-oct-2026.csv');

        [$exit, $output] = $this->command('keep:import', ['file' => $file, '--account' => 'Everyday Checking']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('45 new, 0 possible duplicates, 0 already in Keep, 0 before the opening date, 2 not read', $output);
        $this->assertStringContainsString('Row 24: unreadable. The date 10/32/2026 is not a real date.', $output);
        $this->assertStringContainsString('Nothing was imported.', $output);
        $this->assertSame(0, Transaction::query()->count());

        [$exit, $output] = $this->command('keep:import', ['file' => $file, '--account' => 'Everyday Checking', '--commit' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Imported 45 transactions', $output);

        [$exit, $output] = $this->command('keep:balances', ['--on' => '2026-10-24']);
        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/Everyday Checking\s+\$4,338\.36/', $output);
        $this->assertStringContainsString('Balances at the end of October 24, 2026.', $output);

        $import = Import::query()->sole();
        [$exit, $output] = $this->command('keep:undo-import', ['import' => $import->id]);
        $this->assertStringContainsString('45 transactions to remove', $output);
        $this->assertSame(45, Transaction::query()->count());

        [$exit, $output] = $this->command('keep:undo-import', ['import' => $import->id, '--confirm' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_an_ofx_file_needs_its_accounts_chosen(): void
    {
        $this->command('keep:account:add', ['name' => 'Travel Rewards Visa', '--kind' => 'credit', '--opening' => '574.91', '--owed' => true, '--on' => '2026-09-30', '--institution' => 'Lakeshore Bank', '--last-four' => '7741']);
        $visa = Account::query()->sole();
        $this->assertSame(-57491, $visa->opening_balance_minor);

        [$exit, $output] = $this->command('keep:import', ['file' => base_path('tests/fixtures/imports/lakeshore-oct-2026.qfx'), '--commit' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Suggested: Travel Rewards Visa is at Lakeshore Bank and also ends in 7741.', $output);

        [$exit, $output] = $this->command('keep:import', ['file' => base_path('tests/fixtures/imports/lakeshore-oct-2026.qfx'), '--choose' => ['1='.$visa->id, '2=skip'], '--commit' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('They agree.', $output);
    }
}
