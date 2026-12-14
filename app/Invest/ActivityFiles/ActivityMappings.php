<?php

namespace App\Invest\ActivityFiles;

use Anvil\Core\Clock;
use App\Support\KeepException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * The activity file mappings remembered per investment account (Keep 0.5,
 * plan section G: "actions are mapped to kinds once per account"), in the
 * investment_mappings table the plan's section K made for them: the columns
 * (with the decimal mark, the fee category and the transfer account) as JSON,
 * the key of the file's column names, the actions as JSON, the sign rule and
 * the date format. One row per account; it goes with the account, and travels
 * in exports and backups with every table.
 */
final class ActivityMappings
{
    /** The account's remembered mapping, or null. */
    public function remembered(int $accountId): ?ActivityMapping
    {
        $row = DB::table('investment_mappings')->where('account_id', $accountId)->first();

        if ($row === null) {
            return null;
        }

        try {
            $columns = json_decode((string) $row->columns, true, 8, JSON_THROW_ON_ERROR);
            $actions = json_decode((string) $row->actions, true, 4, JSON_THROW_ON_ERROR);

            if (! is_array($columns) || ! is_array($actions)) {
                return null;
            }

            return ActivityMapping::fromArray($columns + ['actions' => $actions, 'sign' => (string) $row->sign_rule, 'date_format' => (string) $row->date_format]);
        } catch (JsonException|KeepException) {
            return null;
        }
    }

    /**
     * The actions the account has mapped, whatever the columns of its files,
     * so a file whose columns changed starts with them.
     *
     * @return array<string, string>
     */
    public function rememberedActions(int $accountId): array
    {
        $json = DB::table('investment_mappings')->where('account_id', $accountId)->value('actions');

        try {
            $actions = $json === null ? [] : json_decode((string) $json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($actions) ? array_map('strval', $actions) : [];
    }

    public function remember(int $accountId, ActivityMapping $mapping): void
    {
        $data = $mapping->toArray();
        $actions = $data['actions'];
        unset($data['actions'], $data['sign'], $data['date_format']);
        $now = Clock::utc();
        $values = [
            'columns_key' => $mapping->key(),
            'columns' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'actions' => json_encode((object) $actions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'sign_rule' => $mapping->sign,
            'date_format' => $mapping->dateFormat->value,
            'updated_at' => $now,
        ];

        if (DB::table('investment_mappings')->where('account_id', $accountId)->exists()) {
            DB::table('investment_mappings')->where('account_id', $accountId)->update($values);
        } else {
            DB::table('investment_mappings')->insert($values + ['account_id' => $accountId, 'created_at' => $now]);
        }
    }
}
