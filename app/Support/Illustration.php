<?php

namespace App\Support;

use Anvil\Ui\Illustration as SharedIllustration;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * Keep's engraved illustrations for empty states (Keep 0.2, mockup question
 * VM18), from Anvil's brand set (brand/illustrations/keep, copied to
 * resources/illustrations). The shared Anvil\Ui\Illustration puts each one
 * inline, so it takes the theme's quiet ink through currentColor under the
 * strict Content Security Policy, and the shared stylesheet sizes it. This
 * class only refuses a name that is not one of Keep's drawings, so a view
 * that names the wrong one fails its test instead of showing nothing.
 */
final class Illustration
{
    public const NAMES = ['accounts', 'bills', 'budget', 'first-run', 'imports', 'no-results', 'proposals', 'rules', 'subscriptions'];

    public static function svg(string $name): HtmlString
    {
        if (! in_array($name, self::NAMES, true)) {
            throw new InvalidArgumentException("There is no illustration called \"{$name}\".");
        }

        return SharedIllustration::inline($name);
    }
}
