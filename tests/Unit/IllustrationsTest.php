<?php

namespace Tests\Unit;

use App\Support\Illustration;
use Tests\TestCase;

/**
 * Keep's engraved illustrations (Keep 0.2, mockup question VM18; Anvil's
 * brand/illustrations/README.md): single-colour SVGs put inline, so they take
 * the theme's ink under the strict CSP, and decorative only.
 */
class IllustrationsTest extends TestCase
{
    public function test_each_drawing_is_decorative_and_has_no_style_of_its_own(): void
    {
        $files = glob(resource_path('illustrations/*.svg')) ?: [];
        $this->assertSame(Illustration::NAMES, array_map(static fn (string $f): string => basename($f, '.svg'), $files));

        foreach ($files as $file) {
            $svg = (string) file_get_contents($file);
            $name = basename($file);

            $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 160 120" fill="none" stroke="currentColor"', $svg, $name);
            $this->assertStringContainsString('aria-hidden="true" focusable="false"', $svg, $name);
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=|<style|<script|<text|<title|<image|href=|on[a-z]+\s*=|gradient|filter|opacity/i', $svg, $name);
            $this->assertLessThan(2600, strlen($svg), $name);
        }
    }

    public function test_it_is_put_inline_with_its_class(): void
    {
        $this->assertStringStartsWith('<svg class="illustration" xmlns="http://www.w3.org/2000/svg"', (string) Illustration::svg('budget'));

        $this->expectException(\InvalidArgumentException::class);
        Illustration::svg('no-such-drawing');
    }
}
