<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ApplicationBootsTest extends TestCase
{
    public function test_the_application_boots_as_anvil_keep(): void
    {
        $this->assertTrue($this->app->isBooted());
        $this->assertSame('Anvil Keep', config('anvil.name'));
        $this->assertSame('keep', config('anvil.product'));
        $this->assertSame('Anvil Keep', config('app.name'));
    }

    public function test_the_health_check_is_the_platforms_and_answers_in_plain_text(): void
    {
        $response = $this->get('/up')->assertOk();

        $this->assertSame('OK', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('Anvil\Platform\Http\Controllers\HealthController', app('router')->getRoutes()->getByName('health')->getActionName());
        $this->assertFileDoesNotExist(app_path('Http/Controllers/HealthController.php'));
    }

    public function test_keeps_own_fingerprint_command_is_gone_and_the_shared_one_is_there(): void
    {
        $commands = array_keys(Artisan::all());

        $this->assertContains('anvil:schema:fingerprint', $commands);
        $this->assertNotContains('keep:schema:fingerprint', $commands);
    }
}
