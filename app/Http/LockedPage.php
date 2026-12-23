<?php

namespace App\Http;

use App\Models\TaxDocument;
use App\Models\Transaction;
use App\Vault\VaultLocked;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a request for a vault file gets while the vault is locked (Keep 0.7,
 * plan section C; mockup documents-locked). Every reader throws VaultLocked,
 * and this is the one answer to it:
 *
 *  - a page or a form leads to Taxes › Documents, which has the box to unlock
 *    it, and to which the address carries what was asked for;
 *  - a script gets 423, HTTP's "Locked", as the app lock answers one.
 *
 * After unlocking, the person is back at the page the file is on, and opens it
 * from there: a file is never sent as the answer to a passphrase. What the
 * address carries is one of the forms below, read here and nowhere else, so
 * nothing in it can lead out of Keep.
 */
final class LockedPage
{
    private const AFTER = '/^(?:document-(?<document>[0-9]{1,18})|transaction-(?<transaction>[0-9]{1,18})|package|settings)$/D';

    public static function for(VaultLocked $locked, Request $request): Response
    {
        if ($request->expectsJson()) {
            return self::json($locked);
        }

        $document = $request->route('document');
        $transaction = $request->route('transaction');
        $year = $request->input('year');
        $year = $document instanceof TaxDocument ? $document->tax_year : (is_scalar($year) && preg_match('/^[0-9]{4}$/D', (string) $year) === 1 ? (int) $year : null);

        $after = match (true) {
            $document instanceof TaxDocument => 'document-'.$document->id,
            $transaction instanceof Transaction => 'transaction-'.$transaction->id,
            $request->routeIs('taxes.package*') => 'package',
            $request->routeIs('passphrase.*') => 'settings',
            default => null,
        };

        return redirect()->route('taxes.documents', array_filter(['year' => $year, 'after' => $after]));
    }

    /** What the address asked to go on with, or null when it is nothing Keep wrote there. */
    public static function after(Request $request): ?string
    {
        $after = $request->input('after');

        return is_string($after) && preg_match(self::AFTER, $after) === 1 ? $after : null;
    }

    /** Said on the locked page: why the person is there. Null when they came by themselves. */
    public static function why(?string $after): ?string
    {
        if ($after === null) {
            return null;
        }

        preg_match(self::AFTER, $after, $match);
        $title = ($match['document'] ?? '') === '' ? null : TaxDocument::query()->whereKey((int) $match['document'])->value('title');

        return match (true) {
            $title !== null => "“{$title}” opens after the vault is unlocked. You come back to its page then.",
            ($match['transaction'] ?? '') !== '' => 'The file on that transaction opens after the vault is unlocked. You come back to the transaction then.',
            $after === 'package' => 'The package wasn\'t made: the documents in it can be read only after the vault is unlocked. You come back to the package then.',
            $after === 'settings' => 'That needs the vault unlocked. Nothing was changed. You come back to Settings then.',
            default => null,
        };
    }

    /** The page to go on with once the vault is unlocked. */
    public static function onwards(?string $after, int $year): RedirectResponse
    {
        preg_match(self::AFTER, (string) $after, $match);

        return match (true) {
            ($match['document'] ?? '') !== '' && TaxDocument::query()->whereKey((int) $match['document'])->exists() => redirect()->route('taxes.documents.show', (int) $match['document']),
            ($match['transaction'] ?? '') !== '' && Transaction::query()->whereKey((int) $match['transaction'])->exists() => redirect()->to(route('transactions.edit', (int) $match['transaction']).'#files'),
            $after === 'package' => redirect()->route('taxes.package', ['year' => $year]),
            $after === 'settings' => redirect()->route('passphrase.show'),
            default => redirect()->route('taxes.documents', ['year' => $year]),
        };
    }

    private static function json(VaultLocked $locked): JsonResponse
    {
        return response()->json(['message' => $locked->getMessage()], 423);
    }
}
