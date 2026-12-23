<?php

use Anvil\Platform\Http\Middleware\LockWhenIdle;
use Anvil\Platform\Wiring;
use App\Http\LockedPage;
use App\Http\Middleware\AdmitsHouseholdPeople;
use App\Http\Middleware\LocksTheVault;
use App\Http\Middleware\NamesDamagedStoredFiles;
use App\Http\Middleware\RefusesByRole;
use App\Http\RefusalPage;
use App\Http\SecretFields;
use App\People\RefusedByRole;
use App\Support\TurnMissed;
use App\Vault\VaultLocked;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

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

        // Keep 0.7: a documents passphrase or a recovery key is used exactly as it was typed, and is never
        // kept in the session when a form is sent back (below).
        $middleware->trimStrings(except: SecretFields::NAMES);

        // Keep 0.6: on Settings › Backups and Export, what a damaged stored file belongs to, with a link
        // (the platform's message names only its checksum). Every other page passes through untouched.
        $middleware->appendToGroup('web', NamesDamagedStoredFiles::class);

        // Keep 0.7 (plan section B): who may use Keep, and what each role may ask for, on every page with a
        // session, the shared packages' too. In this order, after "auth" and before any row an address names
        // is looked up: is the person still let in; does their session's unlock of the vault still hold (before
        // the app lock, so that the vault locks at the request the app does); the app lock (the platform's,
        // which otherwise runs after the look-up); may their role ask for this. A route's own mark is
        // "people:change", "people:files" or "people:owner".
        $middleware->appendToGroup('web', [AdmitsHouseholdPeople::class, LocksTheVault::class, RefusesByRole::class]);
        $middleware->alias(['people' => RefusesByRole::class]);

        foreach ([AdmitsHouseholdPeople::class, LocksTheVault::class, LockWhenIdle::class, RefusesByRole::class] as $first) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $first);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Wiring::exceptions($exceptions);
        $exceptions->dontFlash(SecretFields::NAMES);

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

        // Keep 0.7 (mockup viewer-refused): what a person's role doesn't let them do is said in words,
        // on a page with the way back. Still 403, and the platform's own gates keep the plain page.
        $exceptions->render(static fn (RefusedByRole $exception, Request $request) => $request->expectsJson() ? null : RefusalPage::for($exception, $request));

        // Keep 0.7 (plan section C; mockup documents-locked): a vault file asked for while the vault is locked.
        // A person is led to the page that unlocks it, whichever page they came from; a script gets 423.
        $exceptions->render(static fn (VaultLocked $exception, Request $request) => LockedPage::for($exception, $request));

        // Keep 0.6: on MySQL and MariaDB, a save stopped because of another one at the same
        // moment (App\Support\TurnMissed) says so, in place of the plain 500 page. 409, a
        // conflict: nothing is broken or down, and there is no Retry-After, so nothing sends the
        // form again but the person. It is logged as an error all the same.
        $exceptions->render(function (PDOException $exception, Request $request) {
            if (! TurnMissed::is($exception, $request)) {
                return null;
            }

            $message = 'Another save was under way at the same moment, so this one was stopped. Nothing was saved. Go back and do it again.';

            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : response()->view('errors.another-save', ['message' => $message], 409);
        });
    })->create();
