<?php

namespace Tests\Feature\Taxes;

use Anvil\Core\Clock;
use App\Attachments\AttachmentService;
use App\History\Action;
use App\Models\Attachment;
use App\Models\HistoryEntry;
use App\Models\StoredFile;
use App\Models\Transaction;
use App\Vault\AttachmentUpgrade;
use App\Vault\Vault;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceipts;
use Tests\TestCase;

/**
 * Keep 0.6: 0.4's attachments brought into the vault (KEEP_0.6_PLAN.md
 * section B, Z7, Risks; "Done when": "an install with 0.4 attachments,
 * upgraded to 0.6, has every attachment encrypted and opening to its original
 * SHA-256, and none left in the clear"). Each file is encrypted to a new file,
 * checked by decrypting it, and only then is the plain one removed; a run
 * stopped at any step carries on at the next, and nothing is lost.
 */
class VaultUpgradeTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use RunsOnEngines;

    /**
     * Three files attached as Keep 0.4 kept them (in the clear, named by their
     * SHA-256, no stored file), one of them on two transactions.
     *
     * @return array<string, string> plain SHA-256 => bytes
     */
    private function attachAsKeep04Did(): array
    {
        $account = $this->account('Everyday Checking');
        $a = $this->typed($account, '2026-10-01', '-10.00', 'Hardware store');
        $b = $this->typed($account, '2026-10-02', '-20.00', 'Pharmacy');
        $files = ['a.pdf' => $this->receiptPdf('one'), 'b.png' => $this->receiptPng(), 'c.pdf' => $this->receiptPdf('three')];
        $plain = [];
        $store = AttachmentService::store();

        foreach ($files as $name => $bytes) {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $hash = $store->putStream($stream);
            fclose($stream);
            $plain[$hash] = $bytes;
            DB::table('attachments')->insert(['transaction_id' => $a->id, 'original_name' => $name, 'media_type' => str_ends_with($name, '.png') ? 'image/png' : 'application/pdf', 'size_bytes' => strlen($bytes), 'sha256' => $hash, 'stored_file_id' => null, 'added_by' => null, 'created_at' => '2026-10-24 09:00:00', 'updated_at' => '2026-10-24 09:00:00']);
        }

        // The same PDF on a second transaction, one file in the store for both.
        DB::table('attachments')->insert(['transaction_id' => $b->id, 'original_name' => 'same.pdf', 'media_type' => 'application/pdf', 'size_bytes' => strlen($files['a.pdf']), 'sha256' => hash('sha256', $files['a.pdf']), 'stored_file_id' => null, 'added_by' => null, 'created_at' => '2026-10-24 09:00:00', 'updated_at' => '2026-10-24 09:00:00']);
        $this->assertCount(3, $store->hashes());

        return $plain;
    }

    /** @param  array<string, string>  $plain */
    private function assertAllEncryptedAndOpening(array $plain): void
    {
        $this->assertSame([], AttachmentService::store()->hashes(), 'none left in the clear');
        $this->assertSame(0, Attachment::query()->whereNull('stored_file_id')->count());
        $this->assertSame(3, StoredFile::query()->count());
        $this->assertCount(3, Vault::store()->hashes());

        foreach (Vault::store()->hashes() as $hash) {
            $bytes = (string) file_get_contents(Vault::store()->path($hash));
            $this->assertStringNotContainsString('%PDF', $bytes);
            $this->assertStringNotContainsString("\x89PNG", $bytes);
        }

        foreach (Attachment::query()->with('transaction')->get() as $attachment) {
            $response = $this->get(route('transactions.attachments.show', [$attachment->transaction, $attachment]))->assertOk();
            $this->assertSame($plain[$attachment->sha256], $response->streamedContent());
            $this->assertSame($attachment->sha256, hash('sha256', $response->streamedContent()), 'opens to its original SHA-256');
        }
    }

    public function test_the_upgrade_encrypts_every_attachment_and_leaves_none_in_the_clear(): void
    {
        $plain = $this->attachAsKeep04Did();

        // Before: they open from the clear store, as in 0.4.
        $first = Attachment::query()->with('transaction')->orderBy('id')->firstOrFail();
        $this->assertSame($plain[$first->sha256], $this->get(route('transactions.attachments.show', [$first->transaction, $first]))->streamedContent());
        $this->assertSame(['files' => 3, 'attachments' => 4, 'plain_left' => 3], app(AttachmentUpgrade::class)->pending());
        $this->get(route('taxes.documents'))->assertSeeText('3 files left');

        [$exit, $output] = $this->runCommand('keep:vault:upgrade');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted 3, removed 3 plain files', $output);
        $this->assertAllEncryptedAndOpening($plain);
        $entry = HistoryEntry::query()->where('action', Action::VAULT_ATTACHMENTS_ENCRYPTED)->sole();
        $this->assertSame(3, $entry->new_values['encrypted']);

        // Run again: nothing to do, and no second history line.
        [$exit, $output] = $this->runCommand('keep:vault:upgrade');
        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VAULT_ATTACHMENTS_ENCRYPTED)->count());
        $this->get(route('taxes.documents'))->assertDontSeeText('files left');
    }

    public function test_stopped_after_a_file_is_saved_but_before_its_plain_copy_goes_it_carries_on(): void
    {
        $plain = $this->attachAsKeep04Did();

        try {
            app(AttachmentUpgrade::class)->run(null, static function (string $hash, string $step): void {
                if ($step === 'encrypted') {
                    throw new RuntimeException('The power went out.');
                }
            });
            $this->fail('the run was meant to stop');
        } catch (RuntimeException $e) {
            $this->assertSame('The power went out.', $e->getMessage());
        }

        // Halfway: one file encrypted and its rows saved, its plain copy still there; the others untouched. Every one opens.
        $this->assertSame(1, StoredFile::query()->count());
        $this->assertCount(3, AttachmentService::store()->hashes());
        foreach (Attachment::query()->with('transaction')->get() as $attachment) {
            $this->assertSame($plain[$attachment->sha256], $this->get(route('transactions.attachments.show', [$attachment->transaction, $attachment]))->streamedContent());
        }

        $result = app(AttachmentUpgrade::class)->run();
        $this->assertSame(2, $result['encrypted']);
        $this->assertSame(3, $result['removed'], 'the plain copy left by the stopped run is checked, then removed');
        $this->assertAllEncryptedAndOpening($plain);
    }

    public function test_stopped_after_the_encrypted_file_is_written_but_before_its_rows_are_saved_nothing_is_lost(): void
    {
        $plain = $this->attachAsKeep04Did();

        // The rows' change fails: the encrypted copy is in the vault, no attachment points at it, the plain file is kept.
        $hash = array_key_first($plain);
        app(Vault::class)->put($plain[$hash]);
        $this->assertSame(1, StoredFile::query()->count());
        $this->assertSame(0, Attachment::query()->whereNotNull('stored_file_id')->count());
        $this->assertCount(3, AttachmentService::store()->hashes());

        // And an encrypted file with no row at all (a put stopped before its row), an hour old: swept by the next run.
        $orphan = Vault::store()->putStream($this->stream('not a row of anyone'));
        touch(Vault::store()->path($orphan), Clock::utc()->getTimestamp() - 7200);
        $young = Vault::store()->putStream($this->stream('a put still running'));

        $result = app(AttachmentUpgrade::class)->run();
        $this->assertSame(3, $result['encrypted']);
        $this->assertFalse(Vault::store()->has($orphan), 'an old file no row names is swept');
        $this->assertTrue(Vault::store()->has($young), 'a new one may be a put still running');
        Vault::store()->delete($young);
        $this->assertAllEncryptedAndOpening($plain);
    }

    public function test_a_file_missing_or_damaged_before_the_upgrade_is_left_as_it_was_and_said(): void
    {
        $plain = $this->attachAsKeep04Did();
        $hash = array_key_first($plain);
        file_put_contents(AttachmentService::store()->path($hash), 'damaged before the upgrade');

        [$exit, $output] = $this->runCommand('keep:vault:upgrade');
        $this->assertSame(1, $exit, 'something is left');
        $this->assertStringContainsString('1 missing or damaged', $output);
        $this->assertSame(2, StoredFile::query()->count());
        $this->assertSame(2, Attachment::query()->whereNull('stored_file_id')->count(), 'both rows of the damaged file');

        $damaged = Attachment::query()->with('transaction')->where('sha256', $hash)->orderBy('id')->firstOrFail();
        $this->get(route('transactions.attachments.show', [$damaged->transaction, $damaged]))
            ->assertSessionHasErrors(['form' => $damaged->original_name.' is damaged in the data folder: its bytes no longer match. Restore a backup to bring it back, or remove it.']);
    }

    public function test_the_upgrade_runs_after_migrate(): void
    {
        $plain = $this->attachAsKeep04Did();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        // Nothing was pending, so the event that starts it did not fire.
        $this->assertSame(3, app(AttachmentUpgrade::class)->pending()['files']);

        event(new MigrationsEnded('up'));
        $this->assertAllEncryptedAndOpening($plain);
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /** @return array{0: int, 1: string} */
    private function runCommand(string $command, array $parameters = []): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call($command, $parameters, $output);

        return [$exit, $output->fetch()];
    }
}
