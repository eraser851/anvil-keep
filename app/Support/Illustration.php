<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * Keep's engraved illustrations for empty states (Keep 0.2, mockup question
 * VM18), from Anvil's brand set (brand/illustrations/keep, copied to
 * resources/illustrations). Each is put inline, so it takes its colour from
 * the theme (".empty-state .illustration { color: var(--muted) }") under the
 * strict Content Security Policy: no style attribute, no <style>, no image
 * request. They are decorative: aria-hidden, with nothing the words beside
 * them don't say.
 */
final class Illustration
{
    public const NAMES = ['accounts', 'bills', 'budget', 'first-run', 'imports', 'no-results', 'proposals', 'rules', 'subscriptions'];

    /** @var array<string, string> */
    private static array $cache = [];

    public static function svg(string $name): HtmlString
    {
        if (! in_array($name, self::NAMES, true)) {
            throw new InvalidArgumentException("There is no illustration called \"{$name}\".");
        }

        $svg = self::$cache[$name] ??= trim((string) file_get_contents(resource_path('illustrations/'.$name.'.svg')));

        return new HtmlString(preg_replace('/^<svg /', '<svg class="illustration" ', $svg, 1) ?? $svg);
    }
}
