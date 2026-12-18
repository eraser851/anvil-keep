<?php

namespace App\Taxes;

use Anvil\Core\Clock;
use Anvil\Platform\Pdf\PdfException;
use Anvil\Platform\Pdf\PdfRenderer;
use Anvil\Platform\SettingsStore;
use App\Export\CsvWriter;
use App\Export\Plain;
use App\History\Action;
use App\History\History;
use App\Models\TaxDocument;
use App\Models\TaxPackage;
use App\Models\User;
use App\Money\Money;
use App\Support\Show;
use App\Support\ZipStream;
use App\Vault\Vault;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Makes a tax year's package (Keep 0.6, plan section F, Z14 to Z16, Z21): the
 * PDF summary, one CSV per section ticked, the documents decrypted if ticked,
 * and manifest.json with every file's name, size and SHA-256. Everything is
 * made and checked before a byte is sent (a document that can't be opened,
 * or a PDF that can't be made, stops it with the reason: mockup
 * package-failed), then the ZIP is streamed and not kept. The row in
 * tax_packages records that it was made and what each of its rows said, so
 * the year can show what changed since.
 */
final class PackageMaker
{
    /** The sign rule, as the PDF's first page and the CSVs' columns say it (Z21; expected.json "sign_rule"). */
    public const SIGN_RULE = 'Amounts are what was spent, given, withheld or paid. A refund shows with a minus and lowers its total. Each CSV row also has recorded_amount, the amount as Keep stores it, with a minus for money out.';

    /** The words on the first page and every page, in full (plan section F). */
    public const DISCLAIMER = 'This package lists what you recorded in Anvil Keep. It is not a tax return and not tax advice. Your preparer and you decide what applies.';

    public function __construct(
        private readonly PackageData $data,
        private readonly Vault $vault,
        private readonly PdfRenderer $pdf,
    ) {}

    /**
     * Make every file of the package, ready to send.
     *
     * @param  list<string>  $sections  keys of PackageData::SECTIONS
     * @return array{files: array<string, string>, documents: Collection<int, TaxDocument>, names: array<int, string>, manifest: string, made_at: CarbonImmutable, pages: int}
     *
     * @throws PackageFailed
     */
    public function make(int $year, array $sections, bool $withDocuments, ?User $user): array
    {
        $sections = array_values(array_filter(array_keys(PackageData::SECTIONS), static fn (string $s): bool => in_array($s, $sections, true)));

        if ($sections === []) {
            throw new PackageFailed('Choose at least one section.');
        }

        $documents = collect();

        if ($withDocuments) {
            $documents = TaxDocument::query()->kept()->with('storedFile')->where('tax_year', $year)->whereNotNull('stored_file_id')->orderBy('id')->get();

            foreach ($documents as $document) {
                if ($document->storedFile === null || ! $this->vault->opens($document->storedFile)) {
                    throw new PackageFailed('The package for '.$year.' wasn\'t made, and nothing was downloaded. The document “'.$document->title.'” can\'t be opened with this install\'s key, so Keep couldn\'t put it in the package.', $document);
                }
            }
        }

        $madeAt = CarbonImmutable::instance(Clock::now());
        $data = $this->data->year($year);
        $files = [];

        try {
            // Two passes: dompdf leaves the page total empty in the running line, so the first pass counts
            // the pages and the second writes "page N of {total}" (the total doesn't change the layout).
            $first = $this->pdf->render($this->pdfHtml($year, $sections, $data, $madeAt, $user, 0), self::css(), 'letter', 'portrait', $madeAt);
            $pages = self::pageCount($first);
            $files['summary.pdf'] = $this->pdf->render($this->pdfHtml($year, $sections, $data, $madeAt, $user, $pages), self::css(), 'letter', 'portrait', $madeAt);
        } catch (PdfException $e) {
            throw new PackageFailed('The package for '.$year.' wasn\'t made, and nothing was downloaded. The PDF summary couldn\'t be made: '.$e->getMessage());
        }

        foreach ($sections as $section) {
            $files[PackageData::SECTIONS[$section]['file']] = self::csv($section, $data[$section]['rows']);
        }

        $names = DocumentsYear::zipNames($documents);
        $entries = [];

        foreach ($files as $name => $bytes) {
            $entries[] = ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }

        foreach ($documents as $document) {
            $entries[] = ['name' => $names[$document->id], 'size' => (int) $document->storedFile->plain_bytes, 'sha256' => $document->storedFile->plain_sha256];
        }

        $manifest = json_encode([
            'made_by' => 'Anvil Keep',
            'keep_version' => (string) config('anvil.version'),
            'made_at' => $madeAt->utc()->format('Y-m-d\TH:i:s\Z'),
            'tax_year' => $year,
            'sections' => $sections,
            'with_documents' => $withDocuments,
            'sign_rule' => self::SIGN_RULE,
            'files' => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        TaxPackage::query()->create([
            'tax_year' => $year,
            'made_at' => $madeAt,
            'made_by' => $user?->id,
            'manifest_sha256' => hash('sha256', $manifest),
            'sections' => implode(',', $sections),
            'with_documents' => $withDocuments,
            'contents' => self::contents($data, $sections),
        ]);

        History::record(Action::TAX_PACKAGE_MADE, 'tax_year', $year, null, [
            'sections' => implode(', ', array_map(static fn (string $s): string => PackageData::SECTIONS[$s]['title'], $sections)),
            'documents' => $withDocuments ? $documents->count() : 0,
            'manifest_sha256' => hash('sha256', $manifest),
        ]);

        return ['files' => $files, 'documents' => $documents, 'names' => $names, 'manifest' => $manifest, 'made_at' => $madeAt, 'pages' => $pages];
    }

    /**
     * Write the package's ZIP: the PDF and CSVs, the documents decrypted as
     * they stream, then the manifest.
     *
     * @param  array{files: array<string, string>, documents: Collection<int, TaxDocument>, names: array<int, string>, manifest: string, made_at: CarbonImmutable, pages: int}  $made
     */
    public function write(array $made, callable $sink): void
    {
        $zip = new ZipStream($sink, $made['made_at']);

        foreach ($made['files'] as $name => $bytes) {
            $zip->addString($name, $bytes);
        }

        foreach ($made['documents'] as $document) {
            $file = $document->storedFile;
            $zip->add($made['names'][$document->id], fn (callable $write) => $this->vault->stream($file, $write));
        }

        $zip->addString('manifest.json', $made['manifest']);
        $zip->finish();
    }

    /**
     * The PDF's page as HTML (data: URIs only; no fonts or pictures from outside).
     *
     * @param  list<string>  $sections
     * @param  array<string, mixed>  $data
     */
    public function pdfHtml(int $year, array $sections, array $data, CarbonImmutable $madeAt, ?User $user, int $pages = 0): string
    {
        $household = (string) (app(SettingsStore::class)->business()['name'] ?? '');

        $html = view('taxes.package-pdf', [
            'year' => $year,
            'sections' => $sections,
            'data' => $data,
            'household' => $household,
            'madeOn' => $madeAt->format('F j, Y'),
            'by' => $user?->name,
            'pages' => $pages,
            'disclaimer' => self::DISCLAIMER,
            'signRule' => self::SIGN_RULE,
        ])->render();

        // The page margins go in the document itself: dompdf reads @page only from the HTML it loads, not from
        // a stylesheet added after (so not from package.css), and a view may hold no <style> (ViewsAreCspReadyTest).
        // This HTML is only ever given to the PDF library, never served to a browser.
        return str_replace('</head>', '<style>'.self::PAGE_MARGINS.'</style></head>', $html);
    }

    /** US Letter margins wide enough to hold the running line and the footer wholly on the paper. */
    public const PAGE_MARGINS = '@page { margin: 0.85in 0.75in 0.95in; }';

    /** How many pages a PDF dompdf made has: its page tree's count. */
    public static function pageCount(string $pdf): int
    {
        preg_match_all('#/Type\s*/Page[^s]#', $pdf, $m);

        return count($m[0]);
    }

    /** The PDF's styles: white paper, black ink, the PDF library's own font. */
    public static function css(): string
    {
        $css = file_get_contents(resource_path('pdf/package.css'));

        if ($css === false) {
            throw new RuntimeException('The package\'s PDF styles are missing.');
        }

        return $css;
    }

    /**
     * One section's CSV. Money columns are plain decimals with two places:
     * `amount` by the Taxes rule, `recorded_amount` with Keep's own sign.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function csv(string $section, array $rows): string
    {
        $columns = self::columns($section);
        $csv = new CsvWriter(array_keys($columns));

        foreach ($rows as $row) {
            $cells = [];

            foreach ($columns as $name => $type) {
                $value = $name === 'reference' ? $row['ref'] : ($row[$name] ?? null);
                $cells[] = match (true) {
                    $value === null => null,
                    $type === 'money' => new Plain(Money::ofMinor((int) $value)->toPlainString()),
                    $type === 'plain' => new Plain((string) $value),
                    $type === 'bool' => new Plain($value ? 'yes' : 'no'),
                    $type === 'list' => implode('; ', (array) $value),
                    default => (string) $value,
                };
            }

            $csv->row($cells);
        }

        return $csv->contents();
    }

    /**
     * Each CSV's columns and how each is written.
     *
     * @return array<string, string>
     */
    public static function columns(string $section): array
    {
        $item = [
            'reference' => 'text', 'transaction_id' => 'plain', 'split_line_id' => 'plain', 'line' => 'plain',
            'date' => 'plain', 'tax_year' => 'plain', 'moved_from' => 'plain', 'moved_reason' => 'text',
            'account' => 'text', 'payee' => 'text', 'bank_text' => 'text', 'category' => 'text', 'line_memo' => 'text',
            'tag' => 'text', 'purpose' => 'text', 'set_by' => 'text', 'rule_id' => 'plain',
            'amount' => 'money', 'recorded_amount' => 'money',
        ];

        return match ($section) {
            'tags', 'medical' => $item,
            'charitable' => [
                'reference' => 'text', 'transaction_id' => 'plain', 'split_line_id' => 'plain', 'gift_id' => 'plain', 'line' => 'plain',
                'date' => 'plain', 'tax_year' => 'plain', 'moved_from' => 'plain', 'moved_reason' => 'text',
                'account' => 'text', 'payee' => 'text', 'bank_text' => 'text', 'category' => 'text', 'line_memo' => 'text', 'description' => 'text',
                'tag' => 'text', 'set_by' => 'text', 'rule_id' => 'plain', 'documents' => 'list', 'mark' => 'text',
                'amount' => 'money', 'recorded_amount' => 'money',
            ],
            'payments' => [
                'reference' => 'text', 'kind_of_row' => 'text', 'payment_id' => 'plain', 'transaction_id' => 'plain', 'split_line_id' => 'plain', 'line' => 'plain',
                'tax_year' => 'plain', 'paid_to' => 'text', 'kind' => 'text', 'period' => 'text', 'due_on' => 'plain', 'paid_on' => 'plain',
                'date' => 'plain', 'account' => 'text', 'payee' => 'text', 'bank_text' => 'text', 'category' => 'text', 'line_memo' => 'text', 'tag' => 'text',
                'amount' => 'money', 'recorded_amount' => 'money',
            ],
            'gains' => [
                'reference' => 'text', 'sale_activity_id' => 'plain', 'origin_activity_id' => 'plain', 'what' => 'text', 'account' => 'text', 'symbol' => 'text',
                'quantity' => 'plain', 'acquired' => 'plain', 'sold' => 'plain', 'term' => 'text',
                'proceeds' => 'money', 'basis' => 'money', 'gain' => 'money', 'basis_missing' => 'bool', 'tax_advantaged' => 'bool', 'left_out_because' => 'text',
            ],
            'income' => [
                'reference' => 'text', 'transaction_id' => 'plain', 'split_line_id' => 'plain', 'line' => 'plain', 'date' => 'plain',
                'account' => 'text', 'payee' => 'text', 'category' => 'text', 'line_memo' => 'text',
                'amount' => 'money', 'recorded_amount' => 'money',
            ],
            default => throw new RuntimeException('No section '.$section),
        };
    }

    /**
     * What each row of the package said, by its lasting key, for "Changed
     * since": a fingerprint of the row (without its reference, which is
     * numbered afresh) and a short description.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $sections
     * @return array<string, array{0: string, 1: string}>
     */
    public static function contents(array $data, array $sections): array
    {
        $out = [];

        foreach ($sections as $section) {
            foreach ($data[$section]['rows'] as $row) {
                $fingerprint = $row;
                unset($fingerprint['ref']);
                $out[$section.'|'.$row['key']] = [substr(hash('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR)), 0, 16), self::describe($section, $row)];
            }
        }

        return $out;
    }

    /**
     * What changed in a year since its last package: rows added, removed or
     * changed in the sections it held. Null when no package was made.
     *
     * @return array{package: TaxPackage, changes: list<string>}|null
     */
    public function changesSince(int $year): ?array
    {
        $package = TaxPackage::query()->where('tax_year', $year)->orderByDesc('made_at')->orderByDesc('id')->first();

        if ($package === null) {
            return null;
        }

        $then = $package->contents;
        $now = self::contents($this->data->year($year), $package->sectionList());
        $changes = [];

        foreach ($now as $key => [$fingerprint, $description]) {
            if (! isset($then[$key])) {
                $changes[] = 'Added: '.$description;
            } elseif ($then[$key][0] !== $fingerprint) {
                $changes[] = $then[$key][1] === $description ? 'Changed: '.$description : 'Changed: '.$then[$key][1].', now '.$description;
            }
        }

        foreach ($then as $key => [, $description]) {
            if (! isset($now[$key])) {
                $changes[] = 'No longer counted: '.$description;
            }
        }

        return ['package' => $package, 'changes' => $changes];
    }

    /** @param  array<string, mixed>  $row */
    private static function describe(string $section, array $row): string
    {
        $title = PackageData::SECTIONS[$section]['title'];

        if ($section === 'gains') {
            return $title.': '.$row['symbol'].' in '.$row['account'].', sold '.Show::shortDay($row['sold']).', net proceeds '.Money::ofMinor((int) $row['proceeds'])->format();
        }

        return $title.': '.($row['payee'] ?? $row['paid_to'] ?? '').', '.Show::shortDay($row['date'] ?? null).', '.Money::ofMinor((int) $row['amount'])->format();
    }
}
