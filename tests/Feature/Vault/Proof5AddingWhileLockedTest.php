<?php

namespace Tests\Feature\Vault;

use App\Attachments\AttachmentService;
use App\Models\Attachment;
use App\Models\StoredFile;
use App\Models\TaxDocument;
use App\Models\User;
use App\Taxes\PackageData;
use App\Vault\AttachmentUpgrade;
use App\Vault\Vault;
use App\Vault\VaultCrypto;
use App\Vault\VaultKeys;
use App\Vault\VaultLocked;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * KEEP_0.7_PLAN.md section E, proof 5: every way a file comes in works with
 * the passphrase on and the vault locked, and each file settles at the next
 * unlock into the wrap every other file has.
 */
class Proof5AddingWhileLockedTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use RunsOnEngines;
    use UsesThePassphrase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = HouseholdRoles::make()['dana'];
    }

    /** Settled: sealed as 0.6 seals it, and it opens to its SHA-256. */
    private function assertSettled(StoredFile $file, string $plain): void
    {
        $file->refresh();
        $this->assertNull($file->sealed_while_locked);
        $key = VaultCrypto::openFileKey($file->wrapped_file_key, (string) app(VaultKeys::class)->open($file->vault_key_id), $file->encrypted_sha256, $file->plain_sha256);
        $this->assertSame(32, strlen((string) $key));
        $this->assertSame(hash('sha256', $plain), hash('sha256', app(Vault::class)->bytes($file)));
    }

    public function test_proof_5_a_tax_document_and_an_attachment_added_on_their_pages_while_locked(): void
    {
        $this->turnItOn($this->owner);
        $transaction = $this->typed($this->account('Everyday Checking'), '2026-12-01', '-10.00', 'Hardware store');
        $pdf = $this->receiptPdf('SYNTHETIC statement');
        $png = $this->receiptPng();

        $this->post(route('taxes.documents.store'), ['tax_year' => 2026, 'year' => 2026, 'title' => 'Synthetic statement', 'kind' => 'other', 'file' => UploadedFile::fake()->createWithContent('s.pdf', $pdf)])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('transactions.attachments.store', $transaction), ['file' => UploadedFile::fake()->createWithContent('r.png', $png)])->assertRedirect()->assertSessionHasNoErrors();

        $document = TaxDocument::query()->with('storedFile')->sole();
        $attachment = Attachment::query()->sole();
        $stored = StoredFile::query()->findOrFail($attachment->stored_file_id);
        $this->assertNotNull($document->storedFile->sealed_while_locked);
        $this->assertNotNull($stored->sealed_while_locked);

        // Locked: every reader leads a person to the page that unlocks it, and answers a script 423; the document's own page still shows its details.
        foreach ([
            [route('taxes.documents.open', $document), ['year' => 2026, 'after' => 'document-'.$document->id]],
            [route('transactions.attachments.show', [$transaction, $attachment]), ['after' => 'transaction-'.$transaction->id]],
            [route('taxes.documents.download', ['year' => 2026]), ['year' => 2026]],
        ] as [$uri, $query]) {
            $this->get($uri)->assertRedirect(route('taxes.documents', $query))->assertDontSee('SYNTHETIC');
            $this->getJson($uri)->assertStatus(423)->assertJson(['message' => VaultLocked::SAYS]);
        }
        $package = ['year' => 2026, 'sections' => array_keys(PackageData::SECTIONS), 'documents' => '1'];
        $this->post(route('taxes.package.make'), $package)->assertRedirect(route('taxes.documents', ['year' => 2026, 'after' => 'package']));
        $this->postJson(route('taxes.package.make'), $package)->assertStatus(423);
        $this->post(route('taxes.documents.check'))->assertRedirect(route('taxes.documents'));
        $this->postJson(route('taxes.documents.check'))->assertStatus(423);
        $this->get(route('taxes.documents.show', $document))->assertOk()->assertSee('Synthetic statement')->assertDontSee("This document can't be opened.", false);

        $this->assertSame(2, $this->unlockHere($this->owner));
        $this->assertSettled($document->storedFile, $pdf);
        // A picture is drawn again before it is kept: what it must open to is what was kept.
        $this->assertSame($attachment->sha256, $stored->plain_sha256);
        $this->assertSettled($stored, app(Vault::class)->bytes($stored->refresh()));
    }

    public function test_proof_5_the_same_file_added_twice_while_locked_is_kept_once_and_a_damaged_one_is_stored_again(): void
    {
        $settled = app(Vault::class)->put('settled before');
        $this->turnItOn($this->owner);
        $this->assertSame($settled->wrapped_file_key, app(Vault::class)->put('settled before')->wrapped_file_key);
        $a = app(Vault::class)->put('added while locked');
        $this->assertSame($a->encrypted_sha256, app(Vault::class)->put('added while locked')->encrypted_sha256);

        file_put_contents(Vault::store()->path($settled->encrypted_sha256), 'damaged');
        $again = app(Vault::class)->put('settled before');
        $this->assertSame($settled->id, $again->id);
        $this->assertNotNull($again->sealed_while_locked);

        $this->assertSame(2, $this->unlockHere($this->owner));
        $this->assertSettled($a, 'added while locked');
        $this->assertSettled($again, 'settled before');
        $this->assertCount(2, Vault::store()->hashes());
    }

    /** @return array<string, string> SHA-256 => bytes: two files as Keep 0.4 kept them, in the clear */
    private function attachAsKeep04Did(): array
    {
        $t = $this->typed($this->account('Everyday Checking'), '2026-10-01', '-10.00', 'Hardware store');
        $plain = [];

        foreach (['one', 'two'] as $name) {
            $bytes = $this->receiptPdf('SYNTHETIC '.$name);
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $hash = AttachmentService::store()->putStream($stream);
            fclose($stream);
            $plain[$hash] = $bytes;
            DB::table('attachments')->insert(['transaction_id' => $t->id, 'original_name' => $name.'.pdf', 'media_type' => 'application/pdf', 'size_bytes' => strlen($bytes), 'sha256' => $hash, 'stored_file_id' => null, 'added_by' => null, 'created_at' => '2026-10-24 09:00:00', 'updated_at' => '2026-10-24 09:00:00']);
        }

        return $plain;
    }

    public function test_proof_5_the_attachment_upgrade_runs_while_locked_and_after_a_stopped_run(): void
    {
        $this->turnItOn($this->owner);
        $plain = $this->attachAsKeep04Did();

        try {
            app(AttachmentUpgrade::class)->run(null, static function (string $hash, string $step): void {
                throw new RuntimeException('The power went out.');
            });
            $this->fail('the run was meant to stop');
        } catch (RuntimeException $e) {
            $this->assertSame('The power went out.', $e->getMessage());
        }

        $this->assertCount(2, AttachmentService::store()->hashes());
        $this->assertSame(0, Artisan::call('keep:vault:upgrade'));
        $this->assertSame([], AttachmentService::store()->hashes(), 'none left in the clear');
        $this->assertCount(2, Vault::store()->hashes());

        $this->assertSame(2, $this->unlockHere($this->owner));
        foreach (Attachment::query()->get() as $attachment) {
            $this->assertSettled(StoredFile::query()->findOrFail($attachment->stored_file_id), $plain[$attachment->sha256]);
        }
    }

    public function test_proof_5_turning_it_on_encrypts_what_was_still_in_the_clear(): void
    {
        $this->attachAsKeep04Did();
        $this->turnItOn($this->owner);
        $this->assertSame([], AttachmentService::store()->hashes());
        $this->assertSame(0, StoredFile::query()->whereNotNull('sealed_while_locked')->count());
    }
}
