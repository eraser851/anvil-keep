<?php

namespace App\Http;

use Illuminate\Http\Request;

/**
 * The boxes a documents passphrase or a recovery key is typed in (Keep 0.7,
 * plan section C). What is typed is used exactly as it is, so it is not
 * trimmed, and it is never put back into a page by way of the session: named
 * in bootstrap/app.php beside the platform's own "passphrase".
 *
 * Every name has "pass" or "key" in it: that is what keeps a form sent while
 * the app is locked from holding these (Anvil\Platform\Lock\AppLock::holdForm).
 */
final class SecretFields
{
    public const NAMES = [
        'passphrase', 'passphrase_again', 'new_passphrase', 'new_passphrase_again',
        'recovery_key', 'recovery_key_group_3', 'recovery_key_group_7',
    ];

    /** The services' names for what was wrong => the boxes on the pages. */
    private const BOXES = [
        'group_3' => 'recovery_key_group_3',
        'group_7' => 'recovery_key_group_7',
    ];

    /** What was typed in one of them, as it is; empty when there is nothing, or something that isn't text. */
    public static function typed(Request $request, string $box): string
    {
        $typed = $request->input($box);

        return is_string($typed) ? $typed : '';
    }

    /**
     * @param  array<string, string>  $errors  from App\Vault\PassphraseRefused
     * @param  string  $again  the box for "again"
     * @return array<string, string>
     */
    public static function errors(array $errors, string $again): array
    {
        $boxes = self::BOXES + ['again' => $again];
        $named = [];

        foreach ($errors as $field => $message) {
            $named[$boxes[$field] ?? $field] = $message;
        }

        return $named;
    }
}
