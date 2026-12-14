<?php

namespace App\Invest\PriceFiles;

use App\Settings\HouseholdSettings;
use App\Support\KeepException;
use JsonException;

/**
 * The columns remembered for price files and positions files (Keep 0.5, plan
 * section F: "mapped like the transaction CSV, remembered"): a price file's
 * for the install (a price file belongs to no account), a positions file's
 * for its account, as a statement's are. They are kept with the household's
 * settings (keep_settings), so they travel in exports and backups. A file
 * whose columns are the same goes straight to the preview next time.
 */
final class PriceFileMappings
{
    public function __construct(private readonly HouseholdSettings $settings) {}

    /** The remembered columns for this kind of file (and account), or null. */
    public function remembered(string $kind, ?int $accountId): ?PriceFileColumns
    {
        $json = $this->settings->get(self::name($kind, $accountId));

        if ($json === null || $json === '') {
            return null;
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);

            return is_array($data) ? PriceFileColumns::fromArray($data) : null;
        } catch (JsonException|KeepException) {
            return null;
        }
    }

    public function remember(PriceFileColumns $columns, ?int $accountId): void
    {
        $this->settings->set(self::name($columns->kind, $accountId), json_encode($columns->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** "price_file_columns", or "positions_file_columns:12" for account 12. */
    public static function name(string $kind, ?int $accountId): string
    {
        return $kind === PriceFileColumns::POSITIONS ? 'positions_file_columns:'.(int) $accountId : 'price_file_columns';
    }
}
