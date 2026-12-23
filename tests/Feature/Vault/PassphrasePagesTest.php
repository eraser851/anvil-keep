<?php

namespace Tests\Feature\Vault;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\KeySource;
use App\Attachments\AttachmentService;
use App\Http\SecretFields;
use App\Models\HistoryEntry;
use App\Models\TaxDocument;
use App\Models\User;
use App\Taxes\DocumentService;
use App\Vault\Passphrase;
use App\Vault\RecoveryKey;
use App\Vault\Vault;
use App\Vault\VaultLocked;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSmallHouseholds;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * The pages of the documents passphrase (Keep 0.7, order step 5, plan section
 * C; mockups vault-off to documents-recover), each request from a browser with
 * its own cookies and a session in the database, as they are used. After each
 * test, nothing typed as a passphrase or shown as a recovery key is in the
 * database, in any session or in the log.
 */
class PassphrasePagesTest extends TestCase
{
    use MakesReceipts;
    use MakesSmallHouseholds;
    use ParsesHtml;
    use RunsOnEngines;
    use UsesThePassphrase;

    private const SETTINGS = '/settings/documents-passphrase';

    private const NEW = 'eleven slow boats on the lake';

    /** @var array<string, User> */
    private array $users;

    private TaxDocument $document;

    private string $pdf;

    /** @var list<string> what must be nowhere */
    private array $secrets = [self::PHRASE, self::NEW, 'too short', 'not the right passphrase'];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveTheServicesAddresses();
        $this->users = HouseholdRoles::make();
        $this->pdf = $this->receiptPdf('SYNTHETIC statement');
        $this->document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'Synthetic statement', 'kind' => 'other', 'from' => 'Lakeshore Bank', 'received_on' => '2026-10-20', 'note' => null], 's.pdf', $this->pdf);
        Event::listen(MessageLogged::class, function (MessageLogged $m): void {
            $this->logged[] = $m->message.json_encode($m->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });

        // The clock stands still unless a test moves it, so the wait a page says after a wrong try is the wait
        // there is, however slow the machine.
        $this->freezeTime();
    }

    /** Looked for in the rows of every table that could hold it, each session opened, and the log. */
    private function assertNoSecretIsKept(): void
    {
        $kept = implode("\n", $this->logged);

        foreach (DB::table('sessions')->pluck('payload') as $payload) {
            $kept .= "\n".base64_decode((string) $payload, true);
        }
        foreach (['activity_history', 'vault_keys', 'users', 'household_people'] as $table) {
            $kept .= "\n".json_encode(DB::table($table)->get(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        $this->assertStringContainsString('_token', $kept, 'the sessions were read');
        foreach ($this->secrets as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $kept);
            $this->assertStringNotContainsStringIgnoringCase(str_replace('-', '', $secret), $kept);
        }
    }

    private function keyOn(TestResponse $page): RecoveryKey
    {
        $page->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $groups = [];
        foreach ($this->xpath($this->htmlDocument((string) $page->getContent()))->query('//ol[@aria-label="The recovery key, in eight groups of four"]/li') as $li) {
            $groups[] = (string) preg_replace('/^Group \d|\s+/', '', trim($li->textContent));
        }
        $this->assertCount(8, $groups);
        $this->secrets[] = implode('-', $groups);

        return RecoveryKey::read(implode('-', $groups)) ?? $this->fail('not a recovery key');
    }

    private function on(): RecoveryKey
    {
        $recovery = $this->turnItOn($this->users['dana']);
        $this->secrets[] = $recovery->text();
        $this->lockEveryone();

        return $recovery;
    }

    /** The page a request leads to, as the same browser gets it. */
    private function follow(string $browser, TestResponse $response): TestResponse
    {
        $to = (string) $response->assertRedirect()->headers->get('Location');

        return $this->browse($browser, 'GET', (string) preg_replace('#^https?://[^/]+#', '', $to));
    }

    public function test_turning_it_on_in_two_steps(): void
    {
        $this->signInOn('a', $this->users['dana']);
        $this->browse('a', 'GET', '/settings')->assertOk()->assertSee(route('passphrase.show'));
        $this->browse('a', 'GET', self::SETTINGS)->assertOk()->assertSee('A passphrase for the documents')->assertSee(Passphrase::KEY_LOSS)->assertSee('These stay readable without it')->assertSee('Set a passphrase');
        $this->browse('a', 'GET', self::SETTINGS.'/set')->assertOk()->assertSee('Step 1 of 2')->assertSee(Passphrase::KEY_LOSS);

        // Too short, and the two words mistyped: only those two words come back.
        $short = $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/set', ['passphrase' => 'too short', 'passphrase_again' => 'too short', 'understood' => 'i undrestand']))
            ->assertSee('Passphrase: It has 9 characters; it needs at least 16.')->assertSee('Type “I understand”: Type the two words exactly.')->assertSee('value="i undrestand"', false)->assertDontSee('too short');
        $this->assertSame(2, substr_count((string) $short->getContent(), 'aria-invalid="true"'));
        $this->assertNoSecretIsKept();
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/set', ['passphrase' => self::PHRASE, 'passphrase_again' => self::PHRASE.' ', 'understood' => 'I understand']))
            ->assertSee('The same passphrase again: The two aren&#039;t the same. Type it again.', false);

        $page = $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/set', ['passphrase' => self::PHRASE, 'passphrase_again' => self::PHRASE, 'understood' => 'I understand']));
        $key = $this->keyOn($page->assertSee('Step 2 of 2')->assertSee(Passphrase::KEY_LOSS));
        $this->assertFalse(app(Passphrase::class)->isOn());

        // The sheet and the file, while the page is open.
        $sheet = $this->browse('a', 'GET', self::SETTINGS.'/recovery-key/print')->assertOk()->assertSee($key->text())->assertSee('Recovery key for the documents')->assertSee(Passphrase::KEY_LOSS)->assertSee('Back to the recovery key');
        $file = $this->browse('a', 'POST', self::SETTINGS.'/recovery-key/file')->assertOk()->assertSee($key->text());
        $this->assertStringContainsString('attachment; filename="documents-recovery-key.txt"', (string) $file->headers->get('Content-Disposition'));
        foreach ([$sheet, $file] as $answer) {
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        }

        // A group typed wrong: the answer is the page, filled in, and nothing of it is kept.
        $wrong = $this->browse('a', 'POST', self::SETTINGS.'/recovery-key', ['recovery_key_group_3' => 'ZZZZ', 'recovery_key_group_7' => $key->groups()[6]]);
        $this->assertSame($key->text(), $this->keyOn($wrong)->text());
        $wrong->assertSee('Group 3: That isn&#039;t group 3. Look again at the key above.', false)->assertSee('value="ZZZZ"', false)->assertSee('value="'.$key->groups()[6].'"', false)->assertDontSee('Group 7: ');
        $this->assertNoSecretIsKept();
        $this->assertFalse(app(Passphrase::class)->isOn());

        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/recovery-key', ['recovery_key_group_3' => strtolower($key->groups()[2]), 'recovery_key_group_7' => $key->groups()[6]]))
            ->assertSee('The passphrase is on.')->assertSee('1 document and every attachment are behind it.')->assertSee('The vault is unlocked in this session')->assertSee('Lock the vault now')->assertDontSee($key->text());
        $this->assertTrue(app(Passphrase::class)->isOn());

        // Step 2 is over: its key is nowhere to be had again.
        $this->follow('a', $this->browse('a', 'GET', self::SETTINGS.'/recovery-key/print'))->assertSee('no longer on screen');
        $this->browse('a', 'GET', self::SETTINGS.'/recovery-key')->assertRedirect(route('passphrase.show'));
        $this->browse('a', 'GET', self::SETTINGS.'/set')->assertRedirect(route('passphrase.show'));
        $this->assertNoSecretIsKept();
    }

    public function test_the_second_step_is_open_for_fifteen_minutes(): void
    {
        $this->signInOn('a', $this->users['dana']);
        $this->browse('a', 'GET', self::SETTINGS.'/recovery-key')->assertRedirect(route('passphrase.create'));
        $key = $this->keyOn($this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/set', ['passphrase' => self::PHRASE, 'passphrase_again' => self::PHRASE, 'understood' => 'I understand'])));
        $this->travel(16)->minutes();
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/recovery-key', ['recovery_key_group_3' => $key->groups()[2], 'recovery_key_group_7' => $key->groups()[6]]))->assertSee('Start again: a new one is made.');
        $this->assertFalse(app(Passphrase::class)->isOn());
        $this->assertNoSecretIsKept();
    }

    public function test_the_locked_page_unlocking_and_locking_by_hand(): void
    {
        $this->on();
        $this->signInOn('luis', $this->users['luis']);
        $id = $this->document->id;

        // Asked for while locked: led to the page with the box, which says what for.
        $locked = $this->follow('luis', $this->browse('luis', 'GET', "/taxes/documents/{$id}/open"));
        $locked->assertOk()->assertSee('The vault is locked')->assertSee('“Synthetic statement” opens after the vault is unlocked.')->assertSee('Unlocks the vault for you until you sign out, lock it, or leave Keep for 15 minutes.')
            ->assertSee('Titles stay readable while the vault is locked; the files don\'t.', false)->assertSee('from Lakeshore Bank')->assertSee('Oct 20, 2026')->assertSee('<span>Locked</span>', false)
            ->assertSee('Add a document')->assertSee('It opens after the vault is unlocked.')->assertDontSee('Download all documents')->assertDontSee('Check the files')->assertDontSee('Some documents can\'t be opened', false)
            ->assertDontSee('Settings › Documents passphrase');
        $this->browse('luis', 'GET', "/taxes/documents/{$id}")->assertOk()->assertSee('This document opens after the vault is unlocked.')->assertSee(e(route('taxes.documents', ['year' => 2026, 'after' => 'document-'.$id])), false)->assertDontSee('can\'t be opened', false);

        // Wrong, then too soon, then right.
        $typed = ['year' => 2026, 'after' => 'document-'.$id];
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/unlock', $typed + ['passphrase' => 'not the right passphrase']))
            ->assertSee('Documents passphrase: That passphrase doesn&#039;t open the vault.</a>', false)->assertSee('Wait 4 seconds before the next try.')->assertSee('The next try is possible in 4 seconds.')->assertSee('data-wait="4"', false)->assertDontSee('not the right passphrase')->assertSee('value="document-'.$id.'"', false);
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/unlock', $typed + ['passphrase' => self::PHRASE]))->assertSee('too soon after a wrong try');
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/unlock', $typed))->assertSee('Documents passphrase: Type the passphrase.');
        $this->travel(5)->seconds();
        $this->browse('luis', 'GET', '/taxes/documents')->assertDontSee('data-wait', false);
        $right = $this->browse('luis', 'POST', '/taxes/documents/unlock', $typed + ['passphrase' => self::PHRASE])->assertRedirect(route('taxes.documents.show', $id));
        $this->follow('luis', $right)->assertSee('The vault is unlocked.')->assertSee(route('taxes.documents.open', $id));
        $this->assertSame($this->pdf, $this->browse('luis', 'GET', "/taxes/documents/{$id}/open")->assertOk()->streamedContent());

        // In this session alone, and until it is locked by hand.
        $this->signInOn('dana', $this->users['dana']);
        $this->browse('dana', 'GET', "/taxes/documents/{$id}/open")->assertRedirect();
        $this->browse('luis', 'GET', '/taxes/documents')->assertSee('Lock the vault now')->assertSee('Download all documents for 2026')->assertSee('opened only for you, while the vault is unlocked');
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/lock'))->assertSee('The vault is locked.')->assertSee('Unlock to open a document');
        $this->browse('luis', 'GET', "/taxes/documents/{$id}/open")->assertRedirect();
        $this->assertNoSecretIsKept();
    }

    public function test_every_reader_leads_to_the_locked_page_and_back_to_where_it_was_asked(): void
    {
        $transaction = $this->typed($this->account('Everyday Checking'), '2026-12-01', '-10.00', 'Hardware store');
        $attachment = app(AttachmentService::class)->add($transaction, 'r.pdf', $this->receiptPdf('SYNTHETIC receipt'));
        $this->on();
        $this->signInOn('a', $this->users['dana']);

        $this->browse('a', 'GET', "/transactions/{$transaction->id}")->assertOk()->assertSee('Opens after the vault is unlocked')->assertSee(route('taxes.documents', ['after' => 'transaction-'.$transaction->id]))->assertSee('Attach a file');
        $this->browse('a', 'GET', '/taxes/package?year=2026')->assertOk()->assertSee('The vault is locked, so the documents can\'t be put in yet.', false);

        foreach ([
            ['GET', "/transactions/{$transaction->id}/attachments/{$attachment->id}", [], 'The file on that transaction opens', route('transactions.edit', $transaction).'#files'],
            ['POST', '/taxes/package', ['year' => 2026, 'sections' => ['tags'], 'documents' => '1'], 'The package wasn&#039;t made', route('taxes.package', ['year' => 2026])],
            ['GET', '/taxes/documents/download?year=2026', [], 'Unlock to open a document', route('taxes.documents', ['year' => 2026])],
            ['POST', '/taxes/documents/check', ['year' => 2026], 'Unlock to open a document', route('taxes.documents', ['year' => 2026])],
            ['GET', self::SETTINGS.'/new-recovery-key', [], 'That needs the vault unlocked.', route('passphrase.show')],
            ['POST', self::SETTINGS.'/new-recovery-key', [], 'That needs the vault unlocked.', route('passphrase.show')],
        ] as [$method, $uri, $data, $says, $then]) {
            $answer = $this->browse('a', $method, $uri, $data);
            parse_str((string) parse_url((string) $answer->headers->get('Location'), PHP_URL_QUERY), $query);
            $this->follow('a', $answer)->assertOk()->assertSee($says, false)->assertDontSee('SYNTHETIC');
            $this->browse('a', 'POST', '/taxes/documents/unlock', $query + ['passphrase' => self::PHRASE])->assertRedirect($then);
            $this->browse('a', 'POST', '/taxes/documents/lock');
        }

        // A script is answered as the app lock answers one.
        $this->withServerVariables(['HTTP_ACCEPT' => 'application/json']);
        $this->browse('a', 'GET', "/taxes/documents/{$this->document->id}/open")->assertStatus(423)->assertExactJson(['message' => VaultLocked::SAYS]);
        $this->withServerVariables([]);

        // Nothing written in the address by someone else leads anywhere.
        foreach (['https://example.test/', '//example.test', 'document-999999', 'document-1/../../x', ['x']] as $after) {
            $this->browse('a', 'GET', '/taxes/documents?'.http_build_query(['after' => $after]))->assertOk()->assertDontSee('example.test')->assertDontSee('data-vault-why', false);
            $this->browse('a', 'POST', '/taxes/documents/unlock', ['year' => 2026, 'after' => $after, 'passphrase' => self::PHRASE])->assertRedirect(route('taxes.documents', ['year' => 2026]));
            $this->browse('a', 'POST', '/taxes/documents/lock');
        }

        // Something that isn't text is nothing typed, not an error.
        $this->browse('a', 'POST', '/taxes/documents/unlock', ['passphrase' => ['x']])->assertRedirect();
        $this->assertNoSecretIsKept();
    }

    public function test_a_damaged_file_is_said_to_be_so_and_added_again_while_locked(): void
    {
        $this->on();
        file_put_contents(Vault::store()->path($this->document->storedFile->encrypted_sha256), 'damaged');
        $this->signInOn('a', $this->users['luis']);
        $this->browse('a', 'GET', "/taxes/documents/{$this->document->id}")->assertOk()->assertSee('This document can\'t be opened.', false)->assertSee('Add its file again')->assertDontSee('This document opens after');
    }

    public function test_a_viewer_sees_the_list_and_is_asked_for_nothing(): void
    {
        $this->on();
        $this->signInOn('sam', $this->users['sam']);
        $this->browse('sam', 'GET', '/taxes/documents')->assertOk()->assertSee('Synthetic statement')->assertDontSee('Unlock')->assertDontSee('name="passphrase"', false);
        $this->browse('sam', 'GET', "/taxes/documents/{$this->document->id}")->assertOk()->assertDontSee('Unlock the vault');

        foreach ([['POST', '/unlock'], ['GET', '/recover'], ['POST', '/recover'], ['POST', '/lock']] as [$method, $uri]) {
            $this->browse('sam', $method, '/taxes/documents'.$uri, ['passphrase' => self::PHRASE])->assertForbidden();
        }
        $this->assertUnlockedOn('sam', false);
        // The settings are the owner's, a member's neither.
        $this->signInOn('luis', $this->users['luis']);
        $this->browse('luis', 'GET', self::SETTINGS)->assertForbidden()->assertSee('The owner looks after this');
        $this->browse('luis', 'POST', self::SETTINGS.'/off', ['passphrase' => self::PHRASE, 'understood' => 'I understand'])->assertForbidden();
        $this->assertTrue(app(Passphrase::class)->isOn());
        $this->assertNoSecretIsKept();
    }

    public function test_a_forgotten_passphrase_and_the_recovery_key(): void
    {
        $key = $this->on();
        $this->signInOn('luis', $this->users['luis']);
        $this->browse('luis', 'GET', '/taxes/documents/recover?year=2026')->assertOk()->assertSee('Unlock with the recovery key')->assertSee('Synthetic statement')->assertSee('Use the passphrase instead');

        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/recover', ['year' => 2026, 'recovery_key' => $key->text(), 'new_passphrase' => 'too short', 'new_passphrase_again' => 'too short']))
            ->assertSee('A new passphrase: It has 9 characters; it needs at least 16.')->assertDontSee($key->text())->assertDontSee('too short');
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/recover', ['year' => 2026, 'recovery_key' => 'not one', 'new_passphrase' => self::NEW, 'new_passphrase_again' => self::NEW]))->assertSee('Recovery key: A recovery key is eight groups');
        $this->secrets[] = $another = RecoveryKey::make()->text();
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/recover', ['year' => 2026, 'recovery_key' => $another, 'new_passphrase' => self::NEW, 'new_passphrase_again' => self::NEW]))
            ->assertSee('Recovery key: That recovery key doesn&#039;t open the vault.</a>', false)->assertSee('The next try is possible in 4 seconds.');
        $this->assertNoSecretIsKept();

        $this->travel(5)->seconds();
        $this->follow('luis', $this->browse('luis', 'POST', '/taxes/documents/recover', ['year' => 2026, 'after' => 'document-'.$this->document->id, 'recovery_key' => strtolower($key->text()), 'new_passphrase' => self::NEW, 'new_passphrase_again' => self::NEW]))
            ->assertSee('The vault is unlocked, and the new passphrase is saved.')->assertSee('Synthetic statement');
        $this->browse('luis', 'GET', '/taxes/documents/recover')->assertRedirect(route('taxes.documents', ['year' => (int) now()->format('Y')]));
        $this->signInOn('dana', $this->users['dana']);
        $this->browse('dana', 'POST', '/taxes/documents/unlock', ['passphrase' => self::NEW]);
        $this->assertUnlockedOn('dana', true);
        $this->assertNoSecretIsKept();
    }

    public function test_changing_it_with_the_passphrase_and_with_the_recovery_key(): void
    {
        $key = $this->on();
        $this->signInOn('a', $this->users['dana']);
        $this->browse('a', 'POST', '/taxes/documents/unlock', ['passphrase' => self::PHRASE]);
        $this->browse('a', 'GET', self::SETTINGS.'/change')->assertOk()->assertSee(Passphrase::KEY_LOSS)->assertSee('The passphrase now')->assertSee('Use the recovery key instead');

        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/change', ['new_passphrase' => 'too short', 'understood' => 'no']))
            ->assertSee('The passphrase now: Type the passphrase.')->assertSee('A new passphrase: It has 9 characters')->assertSee('Type “I understand”: Type the two words exactly.');
        $form = ['new_passphrase' => self::NEW, 'new_passphrase_again' => self::NEW, 'understood' => 'I understand'];
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/change', $form + ['passphrase' => 'not the right passphrase']))->assertSee('The passphrase now: That passphrase doesn&#039;t open the vault.</a>', false)->assertSee('The next try is possible in 4 seconds.')->assertSee('value="I understand"', false);
        $this->travel(5)->seconds();
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/change', $form + ['passphrase' => self::PHRASE]))
            ->assertSee('The passphrase was changed.')->assertSee('The vault is locked in this session')->assertSee('Unlock the vault')->assertDontSee('Lock the vault now');
        $this->browse('a', 'POST', '/taxes/documents/unlock', ['after' => 'settings', 'passphrase' => self::NEW])->assertRedirect(route('passphrase.show'));

        // With the recovery key: the form comes back as it was asked for.
        $this->browse('a', 'GET', self::SETTINGS.'/change?with=recovery-key')->assertOk()->assertSee('name="recovery_key"', false)->assertSee('Use the passphrase instead');
        $form = ['with' => 'recovery-key', 'new_passphrase' => self::PHRASE, 'new_passphrase_again' => self::PHRASE];
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/change', $form + ['recovery_key' => $key->text()]))->assertSee('name="recovery_key"', false)->assertSee('Type the two words exactly.')->assertDontSee($key->text());
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/change', $form + ['recovery_key' => $key->text(), 'understood' => 'I understand']))->assertSee('The passphrase was changed.');
        $this->assertNoSecretIsKept();
    }

    public function test_a_new_recovery_key_is_shown_once(): void
    {
        $old = $this->on();
        $this->signInOn('a', $this->users['dana']);
        $this->browse('a', 'POST', '/taxes/documents/unlock', ['passphrase' => self::PHRASE]);
        $once = fn (): string => (string) $this->xpath($this->htmlDocument((string) $this->browse('a', 'GET', self::SETTINGS.'/new-recovery-key')->assertOk()->assertSee('Make a new recovery key?')->getContent()))->evaluate('string(//input[@name="once"]/@value)');

        $form = ['once' => $once()];
        $key = $this->keyOn($this->browse('a', 'POST', self::SETTINGS.'/new-recovery-key', $form)->assertSee('The new recovery key is in use.')->assertSee(Passphrase::KEY_LOSS));
        $this->assertNotSame($old->text(), $key->text());

        // Loading that page again sends the form again: no other key is made, and the one just printed still works.
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/new-recovery-key', $form))->assertSee('no other was made')->assertDontSee($key->text());
        $this->assertTrue(app(Passphrase::class)->isRecoveryKey($this->users['dana'], $key));
        $this->assertFalse(app(Passphrase::class)->isRecoveryKey($this->users['dana'], $old));

        $this->browse('a', 'POST', self::SETTINGS.'/recovery-key/print', ['recovery_key' => $key->text()])->assertOk()->assertSee($key->text())->assertSee('Close this tab');
        $this->browse('a', 'POST', self::SETTINGS.'/recovery-key/file', ['recovery_key' => $key->text()])->assertOk()->assertSee($key->text());
        foreach ([$old->text(), 'not one'] as $not) {
            $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/recovery-key/print', ['recovery_key' => $not]))->assertSee('no longer on screen')->assertDontSee($not);
        }
        $this->browse('a', 'GET', self::SETTINGS)->assertOk()->assertDontSee($key->text())->assertSee('The vault is unlocked in this session');
        $this->assertNoSecretIsKept();
    }

    public function test_turning_it_off(): void
    {
        $this->on();
        $this->signInOn('a', $this->users['dana']);
        $this->browse('a', 'GET', self::SETTINGS.'/off')->assertOk()->assertSee('Turn the passphrase off?');
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/off'))->assertSee('Passphrase: Type the passphrase.')->assertSee('Type the two words exactly.');
        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/off', ['passphrase' => 'not the right passphrase', 'understood' => 'I understand']))->assertSee('Passphrase: That passphrase doesn&#039;t open the vault.</a>', false);
        $this->assertTrue(app(Passphrase::class)->isOn());
        $this->travel(5)->seconds();

        $this->follow('a', $this->browse('a', 'POST', self::SETTINGS.'/off', ['passphrase' => self::PHRASE, 'understood' => 'I understand']))->assertSee('The passphrase is off.')->assertSee('A passphrase for the documents');
        $this->assertFalse(app(Passphrase::class)->isOn());
        $this->assertSame($this->pdf, $this->browse('a', 'GET', "/taxes/documents/{$this->document->id}/open")->assertOk()->streamedContent());
        $this->browse('a', 'GET', '/taxes/documents')->assertOk()->assertDontSee('Lock the vault now')->assertSee(route('passphrase.show'));

        foreach (['/change', '/new-recovery-key', '/off', '/older-backups'] as $page) {
            $this->browse('a', 'GET', self::SETTINGS.$page)->assertRedirect(route('passphrase.show'));
        }
        $this->follow('a', $this->browse('a', 'POST', '/taxes/documents/unlock', ['passphrase' => self::PHRASE]))->assertSee('The documents passphrase is off, so the vault isn&#039;t locked.', false);
        $this->follow('a', $this->browse('a', 'POST', '/taxes/documents/lock'))->assertSee('nothing to lock');
        $this->assertNoSecretIsKept();
    }

    public function test_the_backups_from_before_are_offered_named_and_removed(): void
    {
        $this->assertTrue(BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath()));
        $this->assertSame(0, Artisan::call('anvil:backup'));
        $old = glob($this->dataDirectory().'/backups/*.anvilbak') ?: [];
        $this->assertCount(1, $old);
        $this->travel(1)->minutes();
        $this->on();
        $this->travel(1)->minutes();
        $this->signInOn('a', $this->users['dana']);

        $this->browse('a', 'GET', self::SETTINGS)->assertOk()->assertSee('Remove the backups from before')->assertSee('1 backup was made before');
        $this->browse('a', 'GET', self::SETTINGS.'/older-backups')->assertOk()->assertSee('Remove 1 older backup?')->assertSee(basename($old[0]))->assertSee('without the passphrase');

        // None was made since, so one is made and checked, and then the older one goes.
        $this->follow('a', $this->browse('a', 'DELETE', self::SETTINGS.'/older-backups'))->assertSee('1 older backup was removed.')->assertSee('A new backup was made and checked first')->assertDontSee('Remove the backups from before');
        $this->assertFileDoesNotExist($old[0]);
        $this->assertCount(1, glob($this->dataDirectory().'/backups/*.anvilbak') ?: []);
        $this->follow('a', $this->browse('a', 'DELETE', self::SETTINGS.'/older-backups'))->assertSee('nothing was removed');
        $this->assertSame(1, HistoryEntry::query()->where('action', 'vault.old_backups_removed')->count());
    }

    public function test_without_a_backup_key_no_older_backup_is_removed(): void
    {
        $this->assertTrue(BackupKeyFile::create($key = app(KeySource::class)->defaultKeyFilePath()));
        $this->assertSame(0, Artisan::call('anvil:backup'));
        $this->travel(1)->minutes();
        $this->on();
        unlink($key);
        $this->signInOn('a', $this->users['dana']);
        $this->browse('a', 'GET', self::SETTINGS.'/older-backups')->assertOk()->assertSee('No backup key is set')->assertDontSee('Remove it</button>', false);
        $this->follow('a', $this->browse('a', 'DELETE', self::SETTINGS.'/older-backups'))->assertOk()->assertSee('That didn\'t work', false);
        $this->assertCount(1, glob($this->dataDirectory().'/backups/*.anvilbak') ?: []);
    }

    public function test_the_boxes_are_named_so_that_nothing_keeps_what_is_typed_in_them(): void
    {
        $views = '';
        foreach ([...glob(resource_path('views/passphrase/*.blade.php')), resource_path('views/taxes/unlock.blade.php'), resource_path('views/taxes/documents-recover.blade.php')] as $file) {
            $views .= file_get_contents($file);
        }
        preg_match_all('/name="((?:new_)?(?:passphrase|recovery_key)[a-z_]*)/', $views, $names);

        foreach (array_unique($names[1]) as $name) {
            $this->assertNotSame([], array_filter(SecretFields::NAMES, static fn (string $n): bool => str_starts_with($n, $name)), $name);
        }
        $trimmed = (new \ReflectionClass(TrimStrings::class))->getStaticPropertyValue('neverTrim');
        $handler = app(ExceptionHandler::class);
        $flashed = (new \ReflectionProperty($handler, 'dontFlash'))->getValue($handler);

        foreach (SecretFields::NAMES as $name) {
            // The app lock's own rule for what a form it holds may keep (AppLock::holdForm).
            $this->assertMatchesRegularExpression('/pass|secret|token|key|code/i', $name);
            $this->assertContains($name, $trimmed);
            $this->assertContains($name, $flashed);
        }
    }
}
