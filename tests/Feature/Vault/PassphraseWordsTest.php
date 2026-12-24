<?php

namespace Tests\Feature\Vault;

use App\Taxes\DocumentService;
use App\Vault\Passphrase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\HouseholdRoles;
use Tests\Support\MakesReceipts;
use Tests\Support\UsesThePassphrase;
use Tests\TestCase;

/**
 * "Done when › The words" of Keep 0.7, on every page about the documents
 * passphrase as it is shown: the sentence about losing both, word for word, as
 * its own marked paragraph; and none of the words 0.6 forbids.
 */
class PassphraseWordsTest extends TestCase
{
    use MakesReceipts;
    use ParsesHtml;
    use RunsOnEngines;
    use UsesThePassphrase;

    private const SENTENCE = "If you forget the passphrase and lose the recovery key, your documents can't be opened by anyone: not by you, not by Keep, not by anyone who works on it.";

    private const FORBIDDEN = ['deductible', 'deduction', 'you owe', 'you can claim', 'eligible', 'underpaid', 'penalty', 'refund estimate'];

    private const SETTINGS = '/settings/documents-passphrase';

    /** @var list<string> the pages seen */
    private array $seen = [];

    public function test_the_sentence_word_for_word_and_no_forbidden_word_on_every_page(): void
    {
        $this->freezeTime();
        $this->giveTheServicesAddresses();
        $users = HouseholdRoles::make();
        $document = app(DocumentService::class)->add(['tax_year' => 2026, 'title' => 'Synthetic statement', 'kind' => 'other', 'from' => null, 'received_on' => null, 'note' => null], 's.pdf', $this->receiptPdf('SYNTHETIC statement'));
        $this->signInOn('a', $users['dana']);

        // Turning it on: before it, both steps, a form sent back, and the key's sheet and file.
        $this->says('a', self::SETTINGS);
        $this->says('a', self::SETTINGS.'/set');
        $this->browse('a', 'POST', self::SETTINGS.'/set', ['passphrase' => 'short'])->assertRedirect();
        $this->says('a', self::SETTINGS.'/set');
        $this->browse('a', 'POST', self::SETTINGS.'/set', ['passphrase' => self::PHRASE, 'passphrase_again' => self::PHRASE, 'understood' => 'I understand'])->assertRedirect();
        $page = $this->says('a', self::SETTINGS.'/recovery-key');
        $this->says('a', self::SETTINGS.'/recovery-key/print');
        $this->assertStringContainsString(self::SENTENCE, (string) $this->browse('a', 'POST', self::SETTINGS.'/recovery-key/file')->assertOk()->getContent());
        $this->isSaidOn('step 2, sent back', $this->browse('a', 'POST', self::SETTINGS.'/recovery-key', ['recovery_key_group_3' => 'ZZZZ', 'recovery_key_group_7' => 'ZZZZ']));
        $groups = [];
        foreach ($this->xpath($this->htmlDocument((string) $page->getContent()))->query('//ol[@aria-label="The recovery key, in eight groups of four"]/li') as $li) {
            $groups[] = (string) preg_replace('/^Group \d|\s+/', '', trim($li->textContent));
        }
        $this->browse('a', 'POST', self::SETTINGS.'/recovery-key', ['recovery_key_group_3' => $groups[2], 'recovery_key_group_7' => $groups[6]])->assertRedirect();
        $this->assertTrue(app(Passphrase::class)->isOn());

        // While it is on: wherever a passphrase or a recovery key is replaced.
        $this->says('a', self::SETTINGS.'/change');
        $this->says('a', self::SETTINGS.'/change?with=recovery-key');
        $confirm = $this->says('a', self::SETTINGS.'/new-recovery-key');
        $once = (string) $this->xpath($this->htmlDocument((string) $confirm->getContent()))->evaluate('string(//input[@name="once"]/@value)');
        $this->isSaidOn('the new recovery key', $this->browse('a', 'POST', self::SETTINGS.'/new-recovery-key', ['once' => $once]));

        // The other pages it brings: no forbidden word.
        foreach (['/off', '/older-backups', ''] as $other) {
            $this->noForbiddenWord('a', self::SETTINGS.$other);
        }
        $this->noForbiddenWord('a', '/taxes/documents');
        $this->browse('a', 'POST', '/taxes/documents/lock')->assertRedirect();
        foreach (['/taxes/documents', '/taxes/documents/recover', "/taxes/documents/{$document->id}", '/taxes/package?year=2026', self::SETTINGS] as $locked) {
            $this->noForbiddenWord('a', $locked);
        }
        $this->browse('a', 'POST', '/taxes/documents/unlock', ['passphrase' => 'not the right passphrase'])->assertRedirect();
        $this->noForbiddenWord('a', '/taxes/documents');

        // Every view that shows the constant was one of these.
        $views = array_filter(glob(resource_path('views/passphrase/*.blade.php')) ?: [], static fn (string $view): bool => str_contains((string) file_get_contents($view), 'KEY_LOSS'));
        $this->assertEqualsCanonicalizing(['change', 'new-key', 'new-key-confirm', 'off', 'recovery-key', 'set', 'sheet'], array_values(array_map(static fn (string $view): string => basename($view, '.blade.php'), $views)));
        $this->assertCount(10, $this->seen);
    }

    public function test_no_view_of_people_or_the_passphrase_uses_a_forbidden_word(): void
    {
        $views = [...glob(resource_path('views/passphrase/*.blade.php')) ?: [], ...glob(resource_path('views/people/*.blade.php')) ?: []];
        $this->assertGreaterThan(12, count($views));

        foreach ($views as $view) {
            $this->assertNoForbiddenWord((string) file_get_contents($view), basename($view));
        }
    }

    private function says(string $browser, string $uri): TestResponse
    {
        return $this->isSaidOn($uri, $this->browse($browser, 'GET', $uri));
    }

    private function isSaidOn(string $page, TestResponse $response): TestResponse
    {
        $response->assertOk();
        $said = $this->xpath($this->htmlDocument((string) $response->getContent()))->query('//p[@class="key-loss"]');
        $this->assertSame(1, $said->length, $page);
        $this->assertSame(self::SENTENCE, $said->item(0)?->textContent, $page);
        $this->assertNoForbiddenWord((string) $response->getContent(), $page);
        $this->seen[] = $page;

        return $response;
    }

    private function noForbiddenWord(string $browser, string $uri): void
    {
        $response = $this->browse($browser, 'GET', $uri);
        $this->assertContains($response->getStatusCode(), [200, 302], $uri);
        $this->assertNoForbiddenWord((string) $response->getContent(), $uri);
    }

    private function assertNoForbiddenWord(string $html, string $where): void
    {
        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, html_entity_decode($html, ENT_QUOTES), "{$where} says \"{$word}\".");
        }
    }
}
