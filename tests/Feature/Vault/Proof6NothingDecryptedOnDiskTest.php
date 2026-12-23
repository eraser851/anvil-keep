<?php

namespace Tests\Feature\Vault;

use App\Models\TaxDocument;
use App\Taxes\DocumentService;
use App\Vault\Vault;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * KEEP_0.7_PLAN.md section E, proof 6: with the passphrase on and the vault
 * unlocked, opening a document writes no decrypted byte to the disk. Looked
 * for while the bytes are being sent, not only afterwards.
 */
class Proof6NothingDecryptedOnDiskTest extends TestCase
{
    use MakesReceipts;
    use RunsOnEngines;
    use StartsSignedOut;
    use UsesThePassphrase;

    private const LINE = 'A line that must never be on disk in the clear';

    /** @return list<string> files in the data folder, or new in the system's temporary folder, that hold the line */
    private function filesWithTheLine(array $temporaryBefore): array
    {
        $files = array_diff(glob(sys_get_temp_dir().'/*') ?: [], $temporaryBefore);

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dataDirectory(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }

        return array_values(array_filter($files, static fn (string $f): bool => is_file($f) && str_contains((string) @file_get_contents($f), self::LINE)));
    }

    public function test_proof_6_no_decrypted_byte_is_on_disk_when_a_document_is_opened_while_unlocked(): void
    {
        $users = HouseholdRoles::make();
        $plain = $this->receiptPdf(self::LINE);
        $this->assertStringContainsString(self::LINE, $plain, 'the line can be looked for');
        $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'Synthetic', 'kind' => 'other', 'from' => null, 'received_on' => null, 'note' => null], 's.pdf', $plain);
        $this->turnItOn($users['dana']);
        $this->giveTheServicesAddresses();
        $this->signInOn('one', $users['dana']);
        $before = glob(sys_get_temp_dir().'/*') ?: [];

        $uri = route('taxes.documents.open', $document, false);
        $this->browse('one', 'GET', $uri)->assertRedirect(route('taxes.documents', ['year' => 2026, 'after' => 'document-'.$document->id]));
        $this->unlockOn('one')->assertOk();
        $response = $this->browse('one', 'GET', $uri)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $this->filesWithTheLine($before), 'before a byte is sent');
        $this->assertSame($plain, $response->streamedContent());
        $this->assertSame([], $this->filesWithTheLine($before), 'after');

        // And while they are being sent.
        app(Vault::class)->stream(TaxDocument::query()->with('storedFile')->sole()->storedFile, function (string $chunk) use ($before): void {
            $this->assertStringContainsString(self::LINE, $chunk);
            $this->assertSame([], $this->filesWithTheLine($before), 'while it is sent');
        });
        $this->assertSame([], glob($this->dataDirectory().'/tmp/.anvil-vault-*') ?: []);
    }
}
