<?php

namespace Tests\Feature\Release;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * scripts/check-quantities.php: no Keep code adds up, compares or sorts a
 * quantity or a price in SQL (Keep 0.5, plan decision Y4); they are text, and
 * their arithmetic is App\Money\Quantity and App\Money\Price in PHP. Each test
 * writes a small application folder in the test's own data folder and runs
 * the script on it as a separate PHP process, as CI does.
 */
class CheckQuantitiesScriptTest extends TestCase
{
    /** @param  list<string>  $arguments */
    private function script(array $arguments = []): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-quantities.php', '--root', $this->dataDirectory(), ...$arguments]);
    }

    private function file(string $path, string $contents): void
    {
        $full = $this->dataDirectory().'/'.$path;

        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0700, true);
        }

        file_put_contents($full, $contents);
    }

    private function phpFile(string $path, string $body): void
    {
        $this->file($path, "<?php\n\nnamespace App;\n\nclass Example\n{\n    public function run(): mixed\n    {\n{$body}\n    }\n}\n");
    }

    /** @return array<string, array{string, string}> */
    public static function arithmetic(): array
    {
        return [
            'a sum in SQL' => ['        return DB::table(\'lots\')->sum(\'quantity_open\');', '->sum()'],
            'a sum with the table named' => ['        return $query->sum(\'lots.quantity_open\');', '->sum()'],
            'a sum on a collection' => ['        return $lots->sum(\'quantity\');', '->sum()'],
            'the largest price' => ['        return DB::table(\'security_prices\')->max(\'price\');', '->max()'],
            'an increment' => ['        return $lot->increment(\'quantity_open\', 5);', '->increment()'],
            'sorting by a quantity' => ['        return Lot::query()->orderByDesc(\'quantity_open\')->get();', '->orderByDesc()'],
            'a greater-than in a where' => ['        return Lot::query()->where(\'quantity_open\', \'>\', \'0\')->get();', 'compares a quantity or price as text'],
            'a between' => ['        return $q->whereBetween(\'price\', [\'1\', \'2\']);', '->whereBetween()'],
            'a raw select' => ['        return DB::table(\'lots\')->selectRaw(\'quantity_open * 2 as twice\')->get();', 'raw SQL (->selectRaw)'],
            'DB::raw' => ['        return DB::table(\'sale_pieces\')->select(DB::raw(\'quantity\'))->get();', 'raw SQL (DB::raw)'],
            'a quoted SUM(' => ['        $sql = "select SUM(fee_quantity) from investment_activities";', 'a quoted SQL SUM('],
            'a quoted CAST(' => ['        $sql = \'CAST(other_quantity AS REAL)\';', 'a quoted SQL CAST('],
        ];
    }

    #[DataProvider('arithmetic')]
    public function test_sql_arithmetic_on_a_quantity_or_price_fails_and_the_line_is_named(string $line, string $shown): void
    {
        $this->phpFile('app/Example.php', $line);

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('app/Example.php:9: ', $result->output());
        $this->assertStringContainsString($shown, $result->output());
        $this->assertStringContainsString('FAIL: 1 line with SQL arithmetic on a quantity or price', $result->output());
    }

    public function test_what_is_not_arithmetic_passes(): void
    {
        $this->phpFile('app/Example.php', implode("\n", [
            // Reading and writing the text, equality, money columns, and words in comments and prose.
            '        $lots = DB::table(\'lots\')->where(\'account_id\', 1)->get([\'quantity_open\', \'basis_open_minor\']);',
            '        DB::table(\'lots\')->insert([\'quantity_open\' => $q->toPlainString()]);',
            '        $sum = DB::table(\'lots\')->sum(\'basis_open_minor\');',
            '        $same = DB::table(\'lot_picks\')->where(\'quantity\', $q->toPlainString())->exists();',
            '        // DB::table(\'lots\')->sum(\'quantity_open\') would add text in SQL.',
            '        $words = \'The price from Oct 3, the quantity you entered\';',
            '        return Quantity::sum($quantities, 6);',
        ]));
        $this->file('resources/views/lots.blade.php', "{{-- ->sum('quantity') in a comment --}}\n<td>{{ \$lot->quantity_open }}</td>\n");

        $result = $this->script();

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: 2 files checked', $result->output());
    }

    public function test_routes_views_and_the_database_folder_are_read_too(): void
    {
        $this->file('routes/web.php', "<?php\n\nRoute::get('/', fn () => DB::table('lots')->sum('quantity_open'));\n");
        $this->file('resources/views/total.blade.php', "<p>{{ \$lots->sum('quantity_open') }}</p>\n");
        $this->file('database/seeders/Seed.php', "<?php\n\nDB::table('lots')->orderBy('quantity_open')->get();\n");

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('routes/web.php:3: ', $result->output());
        $this->assertStringContainsString('resources/views/total.blade.php:1: ', $result->output());
        $this->assertStringContainsString('database/seeders/Seed.php:3: ', $result->output());
        $this->assertStringContainsString('FAIL: 3 lines', $result->output());
    }

    public function test_an_allowance_needs_a_reason_and_something_to_allow(): void
    {
        $this->phpFile('app/Example.php', implode("\n", [
            '        // quantity-ok: the screen sorts these again in PHP; this only groups them',
            '        $a = DB::table(\'lots\')->orderBy(\'quantity_open\')->get();',
            '        $b = DB::table(\'lots\')->max(\'price\'); // quantity-ok:',
            '        // quantity-ok: nothing here',
            '        $c = 1;',
        ]));

        $result = $this->script();

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('NOTE: app/Example.php:10: allowed: the screen sorts these again in PHP', $result->output());
        $this->assertStringContainsString('app/Example.php:11: "quantity-ok:" needs a reason after it', $result->output());
        $this->assertStringContainsString('app/Example.php:12: "quantity-ok:" allows nothing', $result->output());
        $this->assertStringContainsString('FAIL: 2 lines', $result->output());
    }

    public function test_usage_errors(): void
    {
        $this->assertSame(2, $this->script()->exitCode(), 'an empty folder has no code');
        $this->assertSame(2, $this->script(['--nope'])->exitCode());
    }

    public function test_this_repository_passes(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/check-quantities.php']);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('PASS: ', $result->output());
    }

    public function test_ci_and_the_local_scripts_run_it(): void
    {
        foreach (['.github/workflows/ci.yml', 'scripts/ci-local.sh', 'scripts/ci-local.ps1'] as $file) {
            $this->assertStringContainsString('scripts/check-quantities.php', (string) file_get_contents(base_path($file)), $file.' does not run the quantities check');
        }
    }
}
