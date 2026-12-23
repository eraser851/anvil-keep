<?php

namespace Tests\Feature\Platform;

use Anvil\Platform\Install\SetupDatabase;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use App\Install\CurrencyStep;
use App\Models\CategoryGroup;
use App\Models\User;
use App\Money\Currency;
use App\Providers\AppServiceProvider;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\FakeSetupDatabase;
use Tests\TestCase;

/**
 * Setting Keep up and signing in, on the shared platform (plan Part A items 2
 * and 3): the platform's wizard with the household (words from product.json)
 * and Keep's own step, the currency (plan decision K7), then the sign-in page
 * and Keep's Home.
 */
class SetupAndSignInTest extends TestCase
{
    use RunsOnEngines;
    use StartsUninstalled;

    private const PASSWORD = 'correct horse battery staple';

    protected function setUp(): void
    {
        parent::setUp();

        config(['anvil.database_from_environment' => false]);
        $this->app->instance(SetupDatabase::class, new FakeSetupDatabase);
        $this->post(route('install.unlock'), ['code' => app(SetupCode::class)->current()])->assertRedirect(route('install.database'));
    }

    public function test_the_wizard_is_the_platforms_with_the_household_and_keeps_currency_step(): void
    {
        $this->assertSame(['welcome', 'database', 'owner', 'business', 'currency', 'done'], Wizard::steps());

        $this->get(route('install.welcome'))->assertOk()->assertSee('name your household')->assertSee('choose your currency')->assertSee('Plans and taxes come in later versions.');
        $this->post(route('install.database.store'), ['driver' => 'sqlite', 'file' => 'keep.sqlite'])->assertRedirect(route('install.owner'));
        $this->post(route('install.owner.store'), ['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('install.business'));

        // The household step also asks for the time zone, which decides what "today" is.
        $this->get(route('install.business'))->assertOk()->assertSee('Your household')->assertSee('Household name')->assertSee('Time zone');
        $this->post(route('install.business.store'), ['name' => 'Moreno household', 'timezone' => 'America/Chicago'])->assertRedirect(route('install.currency'));

        $this->get(route('install.currency'))->assertOk()
            ->assertSee('Step 4 of 5')
            ->assertSee('<option value="USD" selected>US dollar (USD, $)</option>', false)
            ->assertSee('Euro (EUR, €)')
            ->assertSee('It can\'t be changed after setup, and Keep never converts between currencies.', false);

        $this->post(route('install.currency.store'), ['currency' => 'XYZ'])->assertSessionHasErrors(['currency' => 'Choose one of the currencies in the list.']);
        $this->post(route('install.currency.store'), ['currency' => 'CAD'])->assertRedirect(route('install.done'));

        $this->get(route('install.done'))->assertOk()
            ->assertSee('Moreno household')
            ->assertSee('Canadian dollar (CAD, $)')
            ->assertSee('Keep\'s starter categories are added the first time you open Keep.');

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $settings = json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['database', 'business', 'timezone', 'currency'], array_keys($settings));
        $this->assertSame('CAD', $settings['currency']);
        $this->assertSame('America/Chicago', $settings['timezone']);

        $marker = json_decode((string) file_get_contents(app(InstallState::class)->path()), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('keep', $marker['product']);

        // The currency chosen at setup is the install's from then on.
        (new AppServiceProvider($this->app))->boot();
        $this->assertSame('CAD', Currency::current()->code);
    }

    public function test_signing_in_opens_keeps_home_and_adds_the_starter_categories(): void
    {
        $this->post(route('install.database.store'), ['driver' => 'sqlite', 'file' => 'keep.sqlite']);
        $this->post(route('install.owner.store'), ['name' => 'Dana Moreno', 'email' => 'dana@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $this->post(route('install.business.store'), ['name' => 'Moreno household']);
        $this->post(route('install.currency.store'), ['currency' => 'USD']);
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->get('/')->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSee('Sign in to Anvil Keep');

        $this->post(route('login.store'), ['email' => 'dana@example.test', 'password' => 'wrong password'])->assertSessionHasErrors();
        $this->post(route('login.store'), ['email' => 'dana@example.test', 'password' => self::PASSWORD])->assertRedirect(route('home'));

        $this->assertSame(0, CategoryGroup::query()->count());
        $this->get('/')->assertOk()
            ->assertSee('<h1>Moreno household</h1>', false)
            ->assertSee('Add your first account')
            ->assertSeeText('Signed in as Dana Moreno')
            ->assertSee('Backups are not set up yet');
        $this->assertSame(10, CategoryGroup::query()->count());
        $this->assertSame(1, User::query()->count());

        $this->post(route('logout'))->assertRedirect();
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_the_currency_step_checks_its_setting(): void
    {
        $step = new CurrencyStep;

        $this->assertSame('EUR', $step->checkSetting('EUR'));
        $this->assertSame(['business', 'timezone', 'lock_minutes', 'currency'], (new SettingsStore)->carriedFields());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The setting "currency" must be one of: USD, CAD, EUR, GBP, AUD, NZD, MXN, INR, JPY.');

        $step->checkSetting('usd');
    }
}
