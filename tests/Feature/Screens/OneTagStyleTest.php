<?php

namespace Tests\Feature\Screens;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * One tag style (Keep 0.3, mockup question WM23): every tag is the shared .status
 * (or .pill), in sentence case, with the words shown as they are written. Keep's own
 * .badge is gone, and no tag's words rely on the stylesheet for their capitals.
 */
class OneTagStyleTest extends TestCase
{
    public function test_keep_has_no_badge_of_its_own(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\.badge\b/', (string) file_get_contents(resource_path('css/keep.css')));

        foreach (File::allFiles(resource_path('views')) as $file) {
            $this->assertDoesNotMatchRegularExpression('/\bbadge\b/', $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_every_tag_typed_in_a_view_starts_with_a_capital(): void
    {
        $tags = 0;

        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all('/<span class="(?:status|pill)(?: [a-z-]+)*">([^<{@]+)/', $file->getContents(), $matches);

            foreach ($matches[1] as $words) {
                $tags++;
                $this->assertMatchesRegularExpression('/^[A-Z]/', $words, $file->getRelativePathname().': "'.$words.'"');
            }
        }

        $this->assertGreaterThan(20, $tags, 'the views were read');
    }

    public function test_the_shared_tag_style_is_sentence_case(): void
    {
        $css = (string) file_get_contents(base_path('packages/ui/resources/css/components.css'));

        foreach (['status', 'pill'] as $class) {
            $this->assertSame(1, preg_match('/(?<![-\w])\.'.$class.'\s*\{([^}]*)\}/', $css, $match), ".{$class} has one main block");
            $this->assertMatchesRegularExpression('/font-size:\s*0\.8rem;/', $match[1], ".{$class} size");
            $this->assertMatchesRegularExpression('/font-weight:\s*600;/', $match[1], ".{$class} weight");
        }

        foreach ([$css, (string) file_get_contents(resource_path('css/keep.css'))] as $sheet) {
            preg_match_all('/([^{}]+)\{([^}]*)\}/', $sheet, $blocks, PREG_SET_ORDER);
            foreach ($blocks as [, $selector, $body]) {
                if (preg_match('/\.(status|pill)\b/', $selector) === 1) {
                    $this->assertStringNotContainsString('text-transform', $body, trim($selector));
                    $this->assertStringNotContainsString('letter-spacing', $body, trim($selector));
                }
            }
        }
    }
}
