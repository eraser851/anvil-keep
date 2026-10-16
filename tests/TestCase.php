<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // tests/bootstrap.php sets a reason when the chosen database engine
        // is not configured. Skip before the application boots.
        if (defined('ANVIL_TEST_SKIP_REASON') && ANVIL_TEST_SKIP_REASON !== null) {
            $this->markTestSkipped(ANVIL_TEST_SKIP_REASON);
        }

        parent::setUp();

        // The built assets are not needed to test pages.
        $this->withoutVite();
    }
}
