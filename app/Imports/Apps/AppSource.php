<?php

namespace App\Imports\Apps;

/**
 * Where an imported file comes from (Keep 0.3, plan decision W10; mockup
 * import-from-app): your bank or card (CSV, OFX or QFX, as before), or
 * another app's export, read with its columns set (the presets) or as QIF.
 * Keep's own transaction export is recognized by its column names, so it
 * can be imported back (the round trip, W7).
 */
final class AppSource
{
    public const BANK = 'bank';

    public const YNAB = 'ynab';

    /** One choice for both: Keep tells them apart by their column names (WM18). */
    public const MINT_MONARCH = 'mint-monarch';

    public const QIF = 'qif';

    /** Keep's own transaction export, recognized by its columns. */
    public const KEEP = 'keep';

    /** The choices on the import page, in their order. */
    public const CHOICES = [self::BANK, self::YNAB, self::MINT_MONARCH, self::QIF];

    /** Sources read by App\Imports\Apps\AppReader, with the categories step. */
    public static function isApp(?string $source): bool
    {
        return in_array($source, [self::YNAB, self::MINT_MONARCH, self::QIF, self::KEEP], true);
    }
}
