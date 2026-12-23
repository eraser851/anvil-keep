<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksTaxYear;
use App\Invest\Gains;
use App\Models\TaxDocument;
use App\Models\User;
use App\Taxes\PackageData;
use App\Taxes\PackageFailed;
use App\Taxes\PackageMaker;
use App\Vault\VaultKeys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Taxes › Package (Keep 0.6, plan section F, Z14 to Z16; mockups package,
 * package-empty, package-failed): a ZIP for a tax year, made when asked and
 * not kept, with the sections the person ticks and the year's documents,
 * decrypted, only if ticked. Nothing is sent unless every file was made.
 */
final class TaxPackageController extends Controller
{
    use PicksTaxYear;

    public function __construct(private readonly PackageData $data, private readonly PackageMaker $maker) {}

    public function index(Request $request, VaultKeys $keys): View
    {
        [$year, $years] = $this->taxYear($request, array_map('intval', app(Gains::class)->years()));
        $data = $this->data->year($year);
        $anything = $this->data->hasAnything($year, $data);
        $data = $anything ? $data : null;
        $failedDocument = session('package_failed_document');

        return view('taxes.package', [
            'year' => $year,
            'years' => $years,
            'anything' => $anything,
            'data' => $data,
            'documents' => TaxDocument::query()->kept()->where('tax_year', $year)->whereNotNull('stored_file_id')->count(),
            'since' => $anything ? $this->maker->changesSince($year) : null,
            'failedDocument' => $failedDocument === null ? null : TaxDocument::query()->find($failedDocument),
            'vaultLocked' => $keys->passphraseMark() !== null && ! $keys->areUnlocked(),
            'chosen' => old('sections', array_keys(PackageData::SECTIONS)),
        ]);
    }

    public function make(Request $request): StreamedResponse|RedirectResponse
    {
        // Keep 0.7 (H5): a viewer may make a package, but the documents in one are files of the vault. Asked before anything is read.
        abort_if($request->filled('documents') && ! Gate::allows('open-vault-files'), 403);

        $values = $request->validate([
            'year' => ['required', 'integer', 'between:1900,2999'],
            'sections' => ['nullable', 'array'],
            'sections.*' => ['string'],
            'documents' => ['nullable', 'in:1'],
        ]);
        $year = (int) $values['year'];
        $back = redirect()->route('taxes.package', ['year' => $year]);

        if (! $this->data->hasAnything($year)) {
            return $back->withErrors(['form' => 'Nothing recorded for '.$year.': no tagged item, payment, document or sale. Nothing was downloaded.']);
        }

        /** @var User|null $user */
        $user = $request->user();

        try {
            $made = DB::transaction(fn (): array => $this->maker->make($year, array_values($values['sections'] ?? []), ($values['documents'] ?? null) === '1', $user));
        } catch (PackageFailed $e) {
            return $back->withInput()->withErrors(['form' => $e->getMessage()])->with('package_failed_document', $e->document?->id);
        }

        $maker = $this->maker;
        $response = new StreamedResponse(static function () use ($maker, $made): void {
            $maker->write($made, static function (string $bytes): void {
                echo $bytes;
                flush();
            });
        }, 200, [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'tax-package-'.$year.'.zip'));

        return $response;
    }

    /** Everything that changed in a year since its last package. */
    public function changes(Request $request): View|RedirectResponse
    {
        [$year, $years] = $this->taxYear($request, array_map('intval', app(Gains::class)->years()));
        $since = $this->maker->changesSince($year);

        if ($since === null) {
            return redirect()->route('taxes.package', ['year' => $year]);
        }

        return view('taxes.package-changes', ['year' => $year, 'years' => $years, 'since' => $since]);
    }
}
