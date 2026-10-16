<?php

namespace Tests\Feature;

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

    public function test_the_health_route_answers_in_plain_text_without_remote_assets(): void
    {
        $response = $this->get('/up')->assertOk();

        $this->assertSame('OK', $response->getContent());
        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
    }
}
