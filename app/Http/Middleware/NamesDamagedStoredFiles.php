<?php

namespace App\Http\Middleware;

use App\Vault\FileProblems;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings › Backups and Settings › Export are the shared platform's pages.
 * When a backup or an export stops on a stored file that no longer matches
 * its checksum, the platform's message names the store and the checksum only
 * ('A stored file of "vault" in the data folder (…) no longer matches its
 * checksum…'). Keep adds, at the top of the page, what that file belongs to:
 * the tax document or the transaction it is attached to, with a link to each
 * (Keep 0.6, the damaged-document mark).
 *
 * The platform's views have no place for a product to add to, and Keep never
 * edits packages/ by hand, so this reads the page as sent and puts Keep's
 * notice just inside <main>. A page with no such message, or any other page,
 * is left exactly as it was.
 */
class NamesDamagedStoredFiles
{
    private const PATTERN = '/A stored file of (?:"|&quot;|&#34;|&#x22;)(vault|attachments)(?:"|&quot;|&#34;|&#x22;) in the data folder \(([0-9a-f]{64})\)/';

    public function __construct(private readonly FileProblems $problems) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || ! $request->routeIs('backups.show', 'export.show') || ! $response instanceof IlluminateResponse || $response->getStatusCode() !== 200) {
            return $response;
        }

        $html = (string) $response->getContent();

        if (preg_match_all(self::PATTERN, $html, $matches, PREG_SET_ORDER) === 0) {
            return $response;
        }

        $found = [];
        foreach ($matches as [, $store, $hash]) {
            $found[$store.'|'.$hash] ??= ['hash' => $hash, 'users' => $this->problems->users($store, $hash)];
        }

        $main = strpos($html, '<main id="main"');
        $end = $main === false ? false : strpos($html, '>', $main);

        if ($end === false) {
            return $response;
        }

        $notice = view('vault.damaged-files', ['found' => array_values($found)])->render();
        $response->setContent(substr($html, 0, $end + 1)."\n".$notice.substr($html, $end + 1));

        return $response;
    }
}
