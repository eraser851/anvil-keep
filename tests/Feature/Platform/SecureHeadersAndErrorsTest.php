<?php

namespace Tests\Feature\Platform;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The shared platform's secure headers on Keep's pages, and Keep's error
 * pages (copied from Anvil Books, on the shared plain layout).
 */
class SecureHeadersAndErrorsTest extends TestCase
{
    use RunsOnEngines;

    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

    /**
     * @return array<string, array{0: string}>
     */
    public static function addresses(): array
    {
        return [
            'home' => ['/'],
            'spending' => ['/spending'],
            'accounts' => ['/accounts'],
            'categories' => ['/categories'],
            'import a statement' => ['/imports/new'],
            'settings' => ['/settings'],
            'appearance' => ['/settings/appearance'],
            'health check' => ['/up'],
            'a page that does not exist' => ['/no/such/page'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_every_response_carries_the_exact_policy_and_the_other_headers(string $address): void
    {
        $this->get($address)
            ->assertHeader('Content-Security-Policy', self::POLICY)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_a_missing_page_and_a_missing_account_get_keeps_error_page(): void
    {
        $this->get('/no/such/page')->assertNotFound()->assertSee('Page not found')->assertSee('Go to the home page');
        $this->get('/accounts/999999')->assertNotFound()->assertSee('Page not found');
        $this->get('/imports/pending/'.str_repeat('a', 32).'/review')->assertNotFound();
    }
}
