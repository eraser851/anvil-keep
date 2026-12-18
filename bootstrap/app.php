<?php

use Anvil\Platform\Wiring;
use App\Http\Middleware\NamesDamagedStoredFiles;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The secure headers on every response, the setup guard, the sign-in
        // redirects, the cookie and trimming exceptions: the shared platform's
        // (see Anvil Books' docs/shared-platform.md).
        Wiring::middleware($middleware);

        // Keep 0.6: on Settings › Backups and Export, what a damaged stored file belongs to, with a link
        // (the platform's message names only its checksum). Every other page passes through untouched.
        $middleware->appendToGroup('web', NamesDamagedStoredFiles::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Wiring::exceptions($exceptions);

        // Keep 0.4 (X15): a file attached to a transaction that makes the request larger than
        // 10 MB (the platform's LimitRequestSize) or than PHP takes is refused before anything
        // runs, the session included: a bare "413" page. Send the person back to the
        // transaction's page instead, which says why (it reads the flag; nothing the visitor
        // sent is put in the address, and the page checks who is asking as it always does).
        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            if ($request->isMethod('POST') && preg_match('#^transactions/([0-9]{1,18})/attachments$#D', $request->path(), $match) === 1) {
                return redirect()->to(route('transactions.edit', ['transaction' => (int) $match[1], 'too_large' => 1]).'#files');
            }

            // Keep 0.6 (mockup documents-too-large): a document over 10 MB, the same way, back to
            // Taxes › Documents with the size the browser said it was sending (a number only).
            if ($request->isMethod('POST') && preg_match('#^taxes/documents(?:/([0-9]{1,18})/file)?$#D', $request->path(), $match) === 1) {
                $size = (int) $request->server('CONTENT_LENGTH', 0);
                $query = ['too_large' => max(1, min($size, PHP_INT_MAX))];

                return isset($match[1]) && $match[1] !== ''
                    ? redirect()->to(route('taxes.documents.show', ['document' => (int) $match[1]] + $query).'#file')
                    : redirect()->to(route('taxes.documents', $query).'#add');
            }

            return null;
        });
    })->create();
