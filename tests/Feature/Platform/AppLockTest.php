<?php

namespace Tests\Feature\Platform;

use Anvil\Platform\SettingsStore;
use App\Models\User;
use DOMElement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\ParsesHtml;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The app lock in Keep (Keep 0.4, plan decision X16; the shared platform's,
 * synced at Books fbedc9a, where its own tests are). These check what Keep
 * adds around it: Settings > Security is on Keep's Settings page and counts as
 * Settings in the sidebar, Keep's own pages are locked like the platform's,
 * "Lock now" is in both account menus while the lock is on, and the lock page
 * shows nothing of the household.
 */
class AppLockTest extends TestCase
{
    use ParsesHtml;
    use RunsOnEngines;

    private const PASSWORD = 'a long test password';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-18 10:00:00');
        app(SettingsStore::class)->write(['business' => ['name' => 'Moreno household', 'address' => null], 'timezone' => 'America/Chicago', 'currency' => 'USD']);
        $this->actingAs(User::query()->create(['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => Hash::make(self::PASSWORD)]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_security_is_on_the_settings_page_and_counts_as_settings_in_the_sidebar(): void
    {
        $settings = $this->xpath($this->htmlDocument($this->get(route('settings'))->assertOk()->getContent()));
        $this->assertSame(1, $settings->query('//nav[@aria-label="Settings"]//a[@href="'.route('security.edit').'"]')->length);
        $this->assertSame(1, $settings->query('//a[@href="'.route('security.edit').'" and contains(@class, "button")]')->length);

        $page = $this->xpath($this->htmlDocument($this->get(route('security.edit'))->assertOk()->assertSee('<h1>Security</h1>', false)->getContent()));
        $current = array_map(static fn (DOMElement $a): string => trim($a->textContent), iterator_to_array($page->query('//nav[@aria-label="Main"]//a[@aria-current="page"]')));
        $this->assertSame(['Settings'], $current);
    }

    public function test_lock_now_is_in_both_account_menus_only_while_the_lock_is_on(): void
    {
        $this->assertSame(0, $this->lockNowForms());

        $this->post(route('security.update'), ['lock' => '15'])->assertRedirect();
        $this->assertSame(15, app(SettingsStore::class)->lockMinutes());

        // The sidebar footer's and the phone menu's (shown up to 1050 px).
        $this->assertSame(2, $this->lockNowForms());
    }

    public function test_keeps_own_pages_are_locked_after_the_limit_and_unlocking_returns_to_the_page_asked_for(): void
    {
        app(SettingsStore::class)->updateLockMinutes(5);

        $this->get(route('spending'))->assertOk();
        Carbon::setTestNow(Carbon::now()->addMinutes(6));
        $this->get(route('budget'))->assertRedirect(route('lock.show'));

        $lock = $this->get(route('lock.show'))->assertOk()->assertSee('Locked')->assertDontSee('Moreno household');
        $lock->assertDontSee('Dana Moreno');

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])->assertRedirect(route('budget'));
        $this->get(route('budget'))->assertOk();
    }

    public function test_lock_now_locks_the_next_page(): void
    {
        app(SettingsStore::class)->updateLockMinutes(60);

        $this->get(route('home'))->assertOk();
        $this->post(route('lock.now'))->assertRedirect(route('lock.show'));
        $this->get(route('spending'))->assertRedirect(route('lock.show'));
    }

    private function lockNowForms(): int
    {
        return $this->xpath($this->htmlDocument($this->get(route('home'))->assertOk()->getContent()))
            ->query('//form[@action="'.route('lock.now').'"]//button[@type="submit"]')->length;
    }
}
