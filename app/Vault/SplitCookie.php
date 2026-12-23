<?php

namespace App\Vault;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as Cookies;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The browser's half of a secret whose other half is in the session (Keep 0.7,
 * H12): a cookie no script can read, never sent from another site, sent over
 * HTTPS only where the request came over it, for this host alone, and gone
 * when the browser closes. The server keeps no copy.
 */
final class SplitCookie
{
    public static function send(Request $request, string $name, #[SensitiveParameter] string $half): void
    {
        Cookies::queue(self::cookie($request, $name, base64_encode($half), 0));
    }

    /** The half the browser sent, or null for none, or for something that can't be one. */
    public static function read(Request $request, string $name): ?string
    {
        $sent = $request->cookie($name);
        $half = is_string($sent) ? base64_decode($sent, true) : false;

        return $half === false || strlen($half) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ? null : $half;
    }

    public static function forget(Request $request, string $name): void
    {
        Cookies::queue(self::cookie($request, $name, '', 1));
    }

    private static function cookie(Request $request, string $name, #[SensitiveParameter] string $value, int $expires): Cookie
    {
        return Cookie::create($name, $value, $expires, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT);
    }
}
