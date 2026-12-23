<?php

namespace Tests\Feature\Platform;

use App\Models\HouseholdPerson;
use App\Models\User;
use App\People\Role;
use DOMElement;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Settings after the shared platform's fixes (Keep 0.3, the sync at Books
 * db13deb): General (the time zone) and Household and Export are for the owner
 * only, as Backups and Updates were; About is for everyone, last in the list.
 * The owner is the first account (Anvil\Platform\Support\Owner), so these tests
 * use real accounts.
 */
class SettingsOwnerAndAboutTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    private function account(string $name, string $email): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make('a long test password')]);

        // The first is the owner; anyone after them is a member of the household (Keep 0.7).
        if (User::query()->count() > 1) {
            HouseholdPerson::query()->create(['user_id' => $user->id, 'role' => Role::Member, 'active' => true]);
        }

        return $user;
    }

    /** @return list<string> the Settings page's own list of pages, in order */
    private function settingsLinks(): array
    {
        $links = $this->xpath($this->htmlDocument($this->get(route('settings'))->assertOk()->getContent()))
            ->query('//nav[@aria-label="Settings"]//a');

        return array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($links));
    }

    public function test_the_owner_sees_general_first_and_about_last(): void
    {
        $this->actingAs($this->account('Dana Moreno', 'dana@example.test'));

        $this->assertSame(['General', 'Appearance', 'Household', 'People', 'Security', 'Documents passphrase', 'Backups', 'Updates', 'Export', 'About'], $this->settingsLinks());

        $this->get(route('general.edit'))->assertOk()->assertSee('<h1>General</h1>', false)->assertSee('Time zone');
        $this->get(route('branding.edit'))->assertOk();
        $this->get(route('export.show'))->assertOk();
    }

    public function test_the_look_for_everyone_offers_every_theme_and_marks_glacier_as_the_default(): void
    {
        $this->actingAs($this->account('Dana Moreno', 'dana@example.test'));

        $page = $this->get(route('appearance.edit'))->assertOk()
            ->assertSee('<option value="glacier" selected>Glacier (the default)</option>', false);

        foreach (['harbor' => 'Harbor', 'claret' => 'Claret', 'pewter' => 'Pewter', 'lichen' => 'Lichen', 'linen' => 'Linen'] as $key => $name) {
            $page->assertSee('<option value="'.$key.'">'.$name.'</option>', false);
        }
    }

    public function test_a_second_account_sees_only_what_it_may_use(): void
    {
        $this->account('Dana Moreno', 'dana@example.test');
        $this->actingAs($this->account('Sam Moreno', 'sam@example.test'));

        $this->assertSame(['Appearance', 'About'], $this->settingsLinks());

        $page = $this->get(route('settings'))->assertOk();
        $page->assertDontSee('href="'.route('general.edit').'"', false)
            ->assertDontSee('href="'.route('branding.edit').'"', false)
            ->assertDontSee('href="'.route('export.show').'"', false)
            ->assertDontSee('href="'.route('security.edit').'"', false);

        foreach (['general.edit', 'security.edit', 'branding.edit', 'export.show'] as $name) {
            $this->get(route($name))->assertForbidden();
        }

        // Keep's own household setting (tidy payee names) stays for every account.
        $page->assertSee('Tidy payee names');
    }

    public function test_about_opens_in_keeps_shell_with_the_source_link_from_product_json(): void
    {
        $this->actingAs($this->account('Dana Moreno', 'dana@example.test'));

        $html = $this->get(route('about.show'))->assertOk()
            ->assertSee('<h1>About</h1>', false)
            ->assertSee('GNU Affero General Public License, version 3 or later.')
            ->assertSee('Third-party notices')
            ->getContent();

        $product = json_decode((string) file_get_contents(base_path('product.json')), true, 8, JSON_THROW_ON_ERROR);
        $xpath = $this->xpath($this->htmlDocument($html));

        $this->assertSame(1, $xpath->query('//main//a[@href="'.$product['source']['url'].'"]')->length, 'About has no link to the source');
        $this->assertSame(['Settings'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($xpath->query('//aside//nav[@aria-label="Main"]//a[@aria-current="page"]'))));
    }

    public function test_general_marks_settings_as_the_current_page(): void
    {
        $this->actingAs($this->account('Dana Moreno', 'dana@example.test'));

        $xpath = $this->xpath($this->htmlDocument($this->get(route('general.edit'))->assertOk()->getContent()));

        $this->assertSame(['Settings'], array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($xpath->query('//aside//nav[@aria-label="Main"]//a[@aria-current="page"]'))));
    }

    public function test_product_json_names_the_source_and_holds_the_contact_placeholder(): void
    {
        $product = json_decode((string) file_get_contents(base_path('product.json')), true, 8, JSON_THROW_ON_ERROR);

        $this->assertMatchesRegularExpression('#^https://github\.com/[\w.-]+/anvil-keep$#', $product['source']['url']);
        $this->assertSame($product['source']['url'].'/tree/v{version}', $product['source']['version_url']);
        $this->assertSame('CONTACT-ADDRESS-NOT-SET', $product['contact']['email']);
        $this->assertSame($product['source']['url'], config('anvil.source.url'));
        $this->assertSame($product['source']['version_url'], config('anvil.source.version_url'));
    }
}
