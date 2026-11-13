<?php

namespace Tests\Feature\Imports;

use App\Accounts\AccountKind;
use App\Categories\CategoryService;
use App\Imports\Apps\AppReader;
use App\Imports\Apps\AppSource;
use App\Imports\Apps\CategoryMatch;
use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Keep 0.3, coming from another app (plan decision W10; mockup questions
 * WM18 to WM20), against the sample files in HouseholdStatements/samples and
 * what expected.json works out for them without Keep's code: YNAB's register
 * export, Mint's and Monarch's transactions exports (one preset, told apart
 * by their columns) and QIF, each through the screens: the file, the
 * categories (suggested only by the same name; the others chosen as
 * statements.json says), the review with the transfer offered, and the
 * import. The samples were written to each format's published shape; they
 * are not files from those apps.
 */
class OtherAppsTest extends TestCase
{
    use MakesSmallHouseholds;
    use RunsOnEngines;

    private const DIR = 'tests/Support/HouseholdStatements/';

    /** @return array<string, array{0: string, 1: string}> */
    public static function files(): array
    {
        return [
            'YNAB' => ['ynab', AppSource::YNAB],
            'Mint' => ['mint', AppSource::MINT_MONARCH],
            'Monarch' => ['monarch', AppSource::MINT_MONARCH],
            'QIF' => ['qif', AppSource::QIF],
        ];
    }

    #[DataProvider('files')]
    public function test_each_sample_imports_with_its_categories_mapped_and_its_totals(string $key, string $source): void
    {
        $expected = $this->expected()['other_apps'][$key];
        $choices = $this->statements()['other_apps']['files'][$key]['choices'];
        $this->starter('Food › Groceries');
        $checking = $this->account('Test checking', AccountKind::Checking, '1000.00', '2025-08-31');
        $savings = $this->account('Rainy Day Savings', AccountKind::Savings, '0', '2025-08-31');
        $path = base_path(self::DIR.$expected['file']);

        // 1. The file, with where it comes from.
        $location = (string) $this->post(route('imports.upload'), ['source' => $source, 'account' => 'auto', 'file' => new UploadedFile($path, basename($path), null, null, true)])
            ->assertRedirect()->headers->get('Location');
        $this->assertSame(1, preg_match('~/imports/pending/([0-9a-f]{32})/categories$~', $location, $found), $location);
        $token = $found[1];

        // 2. The categories: each one the file names, the same-named ones suggested, the rest to choose.
        $page = $this->get(route('imports.pending.categories', $token))->assertOk()
            ->assertSee('Match the categories')
            ->assertSee('Choose a category')
            ->assertSee('tested with sample files written to each format')
            ->getContent();
        // In the order the file names them (Monarch's file is newest first).
        $sources = (new AppReader)->read((string) file_get_contents($path), $source)->categories();
        $this->assertEqualsCanonicalizing(array_keys($expected['mapping']), $sources);
        $form = ['account' => $checking->id, 'map' => []];

        foreach ($sources as $i => $name) {
            $this->assertStringContainsString(e($name), $page);
            $want = $this->category($expected['mapping'][$name]['to']);
            $select = $this->select($page, "map[{$i}]");

            if ($expected['mapping'][$name]['how'] === 'suggested') {
                $this->assertSame((string) $want->id, $select, "{$key}: {$name} suggested as {$want->label()}");
            } else {
                $this->assertSame('', $select, "{$key}: {$name} starts at Choose a category");
                $this->assertSame($expected['mapping'][$name]['to'], $choices[$name]);
            }

            $form['map'][$i] = $want->id;
        }

        $this->post(route('imports.pending.categories.store', $token), $form)->assertRedirect(route('imports.pending.review', $token));

        // 3. The review: the transfer is offered, not ticked.
        $review = $this->get(route('imports.pending.review', $token))->assertOk()
            ->assertSee('Match the categories')
            ->assertSee('Transfer: mark it as one with Rainy Day Savings')
            ->getContent();
        preg_match('/name="transfer\[(\d+)\]" value="'.$savings->id.'"/', $review, $m);
        $this->assertNotEmpty($m, 'the transfer is offered');
        $this->assertStringNotContainsString('value="'.$savings->id.'" checked', $review);

        // 4. Imported, the transfer ticked.
        $this->post(route('imports.pending.commit', $token), ['transfer' => [(int) $m[1] => $savings->id]])->assertRedirect();

        $rows = Transaction::query()->where('account_id', $checking->id)->with(['splits.category.group', 'category.group'])->orderBy('date')->orderBy('id')->get();
        $this->assertCount($expected['transactions'], $rows, "{$key}: transactions");
        $this->assertSame([$expected['first'], $expected['last']], [$rows->first()->date->format('Y-m-d'), $rows->last()->date->format('Y-m-d')]);
        $this->assertSame($expected['split'], $rows->filter(fn (Transaction $t): bool => $t->splits->isNotEmpty())->count(), "{$key}: split");
        $this->assertSame($expected['transfers'], $rows->filter(fn (Transaction $t): bool => $t->isTransfer())->count(), "{$key}: transfers");
        $this->assertSame($expected['transfers'], Transaction::query()->where('account_id', $savings->id)->count(), "{$key}: the other side, in Rainy Day Savings");

        $in = 0;
        $out = 0;
        $byCategory = [];

        foreach ($rows->reject(fn (Transaction $t): bool => $t->isTransfer()) as $t) {
            $t->amount_minor > 0 ? $in += $t->amount_minor : $out -= $t->amount_minor;

            foreach ($t->splits->isNotEmpty() ? $t->splits->map(fn ($l): array => [$l->category?->label(), $l->amount_minor])->all() : [[$t->category?->label(), $t->amount_minor]] as [$label, $cents]) {
                $byCategory[(string) $label] = ($byCategory[(string) $label] ?? 0) + $cents;
            }
        }

        ksort($byCategory);
        $this->assertSame([$expected['money_in'], $expected['money_out']], [$in, $out], "{$key}: money in and out");
        $this->assertSame($expected['by_category'], $byCategory, "{$key}: by category");
        $this->assertTrue(Transaction::query()->where('memo', $expected['memo_with_quotes'])->exists(), 'a memo with a comma and quotes');

        $import = Import::query()->sole();
        $this->assertSame([$key === 'qif' ? 'qif' : 'csv', $checking->id], [$import->format, $import->account_id]);
        $this->assertSame(['YNAB', 'Mint', 'Monarch', 'QIF'][array_search($key, ['ynab', 'mint', 'monarch', 'qif'], true)], $import->format_version);
    }

    public function test_the_readers_give_the_same_rows_whatever_the_line_ends(): void
    {
        $reader = new AppReader;

        foreach (self::files() as [$key, $source]) {
            $bytes = (string) file_get_contents(base_path(self::DIR.$this->expected()['other_apps'][$key]['file']));
            $lf = str_replace("\r\n", "\n", $bytes);
            $crlf = str_replace("\n", "\r\n", $lf);
            $describe = static fn (string $b): array => array_map(static fn ($r): array => [$r->date, $r->amount?->minor(), $r->bankText, $r->memo, $r->app?->payee, $r->app?->category, $r->app?->transferTo, $r->problem], $reader->read($b, $source)->rows);

            $this->assertSame($describe($lf), $describe($crlf), "{$key}: LF and CRLF read the same");
            $this->assertCount($this->expected()['other_apps'][$key]['transactions'], $describe($lf));
        }
    }

    public function test_qif_reads_day_first_dates_quickens_short_form_and_says_what_it_read(): void
    {
        $bytes = "!Type:CCard\nD 1/ 9'25\nT-12.50\nPCafe\n^\nD13/09/2025\nT1,000.00\nPRefund\nLOther income\n^\nD31/02/2025\nT-5\nPBad day\n^\n";
        $file = (new AppReader)->read($bytes, AppSource::QIF, dayFirst: true);

        $this->assertSame(['2025-09-01', '2025-09-13', null], array_map(static fn ($r): ?string => $r->date, $file->rows));
        $this->assertSame([-1250, 100000, null], array_map(static fn ($r): ?int => $r->amount?->minor(), $file->rows));
        $this->assertSame('The date 31/02/2025 is not a real date.', $file->rows[2]->problem);
        $this->assertSame('QIF, type CCard', $file->label);
        $this->assertStringContainsString('Day first', (string) $file->dateNote);
        $this->assertStringContainsString('short form', (string) $file->dateNote);
        $this->assertSame(['Other income'], $file->categories());

        // Month first, the same file reads its first date as January 9.
        $this->assertSame('2025-01-09', (new AppReader)->read($bytes, AppSource::QIF)->rows[0]->date);
    }

    public function test_a_qif_file_is_recognized_and_a_wrong_file_for_a_preset_is_refused_plainly(): void
    {
        $this->account();
        $ynab = base_path(self::DIR.'samples/ynab-register.csv');

        $this->post(route('imports.upload'), ['source' => AppSource::MINT_MONARCH, 'file' => new UploadedFile($ynab, 'ynab-register.csv', null, null, true)])
            ->assertSessionHasErrors(['file' => 'This doesn\'t look like a Mint or Monarch transactions export: Mint\'s has a Transaction Type column and Monarch\'s a Merchant column, and this file has neither. If it came from your bank, choose "Your bank or card".']);

        // Chosen as a bank's file, a .qif file is still read as QIF.
        $qif = base_path(self::DIR.'samples/checking.qif');
        $response = $this->post(route('imports.upload'), ['source' => 'bank', 'account' => 'auto', 'file' => new UploadedFile($qif, 'checking.qif', null, null, true)]);
        $this->assertStringEndsWith('/categories', (string) $response->headers->get('Location'));
        $this->get((string) $response->headers->get('Location'))->assertOk()
            ->assertSee('A QIF file names no account')
            ->assertSee('Month first: 09/01/2025 is September 1.')
            ->assertSee('Quicken')
            ->assertSee('One transaction is split in the file');
    }

    public function test_a_category_is_suggested_only_by_the_same_name(): void
    {
        $this->starter('Food › Groceries');
        $choosable = app(CategoryService::class)->choosable();
        $suggest = static fn (string $s): ?string => CategoryMatch::suggest($s, $choosable)?->label();

        $this->assertSame("Food \u{203A} Groceries", $suggest('Everyday Expenses: Groceries'));
        $this->assertSame("Food \u{203A} Groceries", $suggest('groceries'));
        $this->assertSame("Food \u{203A} Groceries", $suggest("Food \u{203A} Groceries"));
        $this->assertSame("Food \u{203A} Dining out", $suggest('Everyday Expenses: Dining Out'));
        $this->assertNull($suggest('Restaurants'));
        $this->assertNull($suggest('Grocery'));
        $this->assertNull($suggest('Inflow: Ready to Assign'));
    }

    // ---------------------------------------------------------------------

    /** The value chosen in a select, "" for its first, empty option. */
    private function select(string $page, string $name): string
    {
        $this->assertSame(1, preg_match('/<select[^>]*name="'.preg_quote($name, '/').'"[^>]*>(.*?)<\/select>/s', $page, $m), "no select {$name}");
        preg_match('/<option value="([^"]*)"\s+selected/', $m[1], $chosen);

        return $chosen[1] ?? '';
    }

    private function category(string $label): Category
    {
        [$group, $name] = explode(" \u{203A} ", $label);

        return Category::query()->where('name', $name)->whereHas('group', fn ($q) => $q->where('name', $group))->sole();
    }

    /** @return array<string, mixed> */
    private function expected(): array
    {
        return json_decode((string) file_get_contents(base_path(self::DIR.'expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function statements(): array
    {
        return json_decode((string) file_get_contents(base_path(self::DIR.'statements.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
