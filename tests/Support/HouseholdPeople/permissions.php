<?php

/*
 * The permissions matrix (KEEP_0.7_PLAN.md, section B, "The permissions
 * matrix"; order step 2): every route of Keep, the shared platform and the UI
 * package, as the router lists them, and what each of five people gets there.
 *
 * - "rules" hold the plan's rules, each a row of outcomes for the five roles,
 *   with the plan's words for it. "routes" give every route its rule, keyed
 *   "METHOD /uri" as the router has it (GET stands for GET and HEAD; ANY for
 *   the not-found fallback, which answers every method).
 * - tests/Feature/PermissionsMatrixFileTest.php (always run) fails when a
 *   route has no row, a row has no route, a rule is unknown, or a row breaks a
 *   rule the routes themselves show (a "can:" gate is owner-only, a Keep
 *   change refuses a viewer, a page behind "auth" sends the signed out to
 *   sign in). So a route added later must be placed here.
 * - tests/Feature/PermissionsMatrixTest.php walks it: one request per route
 *   per role, all five with the suite since order step 3.
 *
 * The roles are the fixture's people (people.json): the owner (Dana), a
 * member (Luis), a viewer (Sam), a viewer turned off (Elena; the test signs in
 * as her with a session that still exists, the one Keep's middleware must
 * refuse), and nobody signed in.
 *
 * An address with a part in braces is asked for with a row that does not
 * exist (see PermissionsMatrixTest::uriFor), so an "open" row may answer 404;
 * a "refused" row must answer 403 even then (a viewer learns nothing about
 * which rows exist, and nothing is looked up for them).
 */

return [
    'roles' => ['owner', 'member', 'viewer', 'turned_off', 'signed_out'],

    'outcomes' => [
        'open' => 'Let through: any answer but 401, 403, 405, 419, a server error or a redirect to the sign-in page (a 404 for a row that does not exist, and a redirect back from a form with errors, count as let through).',
        'refused' => '403: for Keep\'s pages the page "Viewers can look but not change" (HM13) or the owner-only page; for the platform\'s, its gates.',
        'sign-in' => 'Redirected to the sign-in page.',
        'home' => 'Redirected to Home: the sign-in page is for people who are not signed in.',
        'sign-in-form' => 'Treated as not signed in: the sign-in page itself (200), or its form sent back with its errors.',
        'not-found' => '404, for everyone.',
    ],

    'rules' => [
        'read' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'open', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'A Keep page that only shows (a GET that is not a form or a confirm page): "Read" for a viewer. A turned-off person is signed out within one request.',
        ],
        'change' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'refused', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'A Keep change (POST, PUT or DELETE), or a GET that only leads to one (a form, a confirm page, a step of an import): "for a viewer every request that is not a GET, and every GET that only leads to a change, answers 403".',
        ],
        'vault' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'refused', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'Opens a vault file (H5): an attachment, a tax document, "download all", "check the files". Viewers never; owner and members, and with the passphrase on only while their vault is unlocked (order step 5, not in this matrix). Unlocking it, setting a new passphrase with the recovery key and locking it are for the same people.',
        ],
        'package' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'open', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'Taxes › Package, making it: "Yes, without documents" for a viewer (the matrix\'s own row; it changes nothing). With documents ticked it is a vault read and a viewer is refused; the walk asks without documents.',
        ],
        'owner-keep' => [
            'owner' => 'open', 'member' => 'refused', 'viewer' => 'refused', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'Keep\'s owner-only routes: the sample household ("removing it deletes every account"); later People, What they did and the documents passphrase.',
        ],
        'owner-platform' => [
            'owner' => 'open', 'member' => 'refused', 'viewer' => 'refused', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'The platform\'s owner-only pages: Appearance for everyone, General, Security, Household (branding), Export, Backups, Updates: "403 (gates, unchanged)".',
        ],
        'everyone' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'open', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'The platform\'s and the UI package\'s pages for anyone signed in: the app lock, About, Appearance for oneself (a viewer "changes nothing but their own password and appearance").',
        ],
        'first-sign-in' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'open', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'Order step 3: choosing a first password in place of a one-time code, one\'s own ("their own password", which a viewer may change too). Someone with no code waiting is sent to Home; its form then changes nothing.',
        ],
        'sign-out' => [
            'owner' => 'sign-in', 'member' => 'sign-in', 'viewer' => 'sign-in', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'Signing out (the platform\'s): anyone signed in may, and it ends on the sign-in page; the turned off and the signed out are sent there first.',
        ],
        'sign-in-page' => [
            'owner' => 'home', 'member' => 'home', 'viewer' => 'home', 'turned_off' => 'sign-in-form', 'signed_out' => 'sign-in-form',
            'plan' => 'The sign-in page and its form: "Sign-in only" for the turned off and the signed out (a turned-off person\'s session is refused first, so they see the page; signing in then fails).',
        ],
        'setup' => [
            'owner' => 'sign-in', 'member' => 'sign-in', 'viewer' => 'sign-in', 'turned_off' => 'sign-in', 'signed_out' => 'sign-in',
            'plan' => 'Setup, the platform\'s and Keep\'s currency step: "Setup only". Once installed, every setup address goes to the sign-in page, for everyone.',
        ],
        'public' => [
            'owner' => 'open', 'member' => 'open', 'viewer' => 'open', 'turned_off' => 'open', 'signed_out' => 'open',
            'plan' => 'No sign-in: the health check, the icons, the manifest, the logo and the stylesheets the sign-in page uses. They hold nothing of the household.',
        ],
        'signed-url' => [
            'owner' => 'refused', 'member' => 'refused', 'viewer' => 'refused', 'turned_off' => 'refused', 'signed_out' => 'refused',
            'plan' => 'Not in the plan\'s count: Laravel\'s own routes for the private disk ("serve" in config/filesystems.php), which answer only an address Keep has signed. Keep signs none, so they refuse everyone (403; 404 in production).',
        ],
        'not-found' => [
            'owner' => 'not-found', 'member' => 'not-found', 'viewer' => 'not-found', 'turned_off' => 'not-found', 'signed_out' => 'not-found',
            'plan' => 'The not-found fallback, for every address that matches nothing.',
        ],
    ],

    // Routes whose allowed request would do outside work (run a backup, prepare an update, write an export,
    // load the sample household): the walk swaps their action for an empty answer, so only what stands in
    // front of the action (the middleware: gates, roles, sign-in) decides the outcome.
    'stub' => [
        'POST /sample',
        'POST /settings/backups',
        'POST /settings/backups/download',
        'POST /settings/backups/key',
        'POST /settings/backups/key/copy',
        'POST /settings/backups/key/saved',
        'POST /settings/export',
        'POST /settings/updates',
        'POST /settings/updates/discard',
        'POST /settings/updates/install',
    ],

    'routes' => [
        // ---------- Keep: Home (HomeController) ----------
        'GET /' => 'read',

        // ---------- Keep: Spending list, bulk categorize (SpendingController) ----------
        'GET /spending' => 'read',
        'POST /spending/categorize' => 'change',

        // ---------- Keep: Accounts, their methods and statement balance ----------
        'GET /accounts' => 'read',
        'POST /accounts' => 'change',
        'GET /accounts/new' => 'change',
        'GET /accounts/{account}' => 'read',
        'PUT /accounts/{account}' => 'change',
        'DELETE /accounts/{account}' => 'change',
        'POST /accounts/{account}/archive' => 'change',
        'GET /accounts/{account}/edit' => 'change',
        'POST /accounts/{account}/forget-ids' => 'change',
        'PUT /accounts/{account}/methods' => 'change',
        'POST /accounts/{account}/restore' => 'change',
        'GET /accounts/{account}/statement-balance' => 'change',
        'POST /accounts/{account}/statement-balance' => 'change',

        // ---------- Keep: Reconciling (ReconciliationController) ----------
        'GET /reconcile' => 'change',
        'POST /reconcile' => 'change',
        'GET /reconciliations/{reconciliation}' => 'read',
        'POST /reconciliations/{reconciliation}/finish' => 'change',
        'POST /reconciliations/{reconciliation}/missing' => 'change',
        'POST /reconciliations/{reconciliation}/reopen' => 'change',
        'POST /reconciliations/{reconciliation}/restart' => 'change',
        'POST /reconciliations/{reconciliation}/statement' => 'change',
        'POST /reconciliations/{reconciliation}/ticks' => 'change',

        // ---------- Keep: CSV export of a view (ExportController) ----------
        'GET /spending/export' => 'read',
        'GET /spending/export/file' => 'read',

        // ---------- Keep: Reports (ReportController) ----------
        'GET /spending/reports' => 'read',
        'GET /spending/reports/in-and-out' => 'read',
        'GET /spending/reports/net-worth' => 'read',

        // ---------- Keep: Transactions, splits, transfers ----------
        'POST /transactions' => 'change',
        'GET /transactions/new' => 'change',
        // The transaction's own page: today it is also its form; a viewer reads it (it lists its attachments).
        'GET /transactions/{transaction}' => 'read',
        'PUT /transactions/{transaction}' => 'change',
        'DELETE /transactions/{transaction}' => 'change',
        'GET /transactions/{transaction}/delete' => 'change',
        'GET /transactions/{transaction}/rebalance' => 'change',
        'POST /transactions/{transaction}/rebalance' => 'change',
        'GET /transactions/{transaction}/split' => 'change',
        'GET /transactions/{transaction}/transfer' => 'change',
        'POST /transactions/{transaction}/transfer' => 'change',
        'POST /transactions/{transaction}/unlink' => 'change',
        'POST /transactions/{transaction}/unsplit' => 'change',
        'POST /transfers' => 'change',
        'GET /transfers/new' => 'change',

        // ---------- Keep: Attachments (AttachmentController; H5) ----------
        'POST /transactions/{transaction}/attachments' => 'change',
        'GET /transactions/{transaction}/attachments/{attachment}' => 'vault',
        'DELETE /transactions/{transaction}/attachments/{attachment}' => 'change',
        'GET /transactions/{transaction}/attachments/{attachment}/remove' => 'change',

        // ---------- Keep: Categories, a category's tax tag ----------
        'GET /categories' => 'read',
        'POST /categories' => 'change',
        'PUT /categories/{category}' => 'change',
        'DELETE /categories/{category}' => 'change',
        'POST /categories/{category}/restore' => 'change',
        'POST /categories/{category}/retire' => 'change',
        'GET /categories/{category}/tax-tag' => 'change',
        'PUT /categories/{category}/tax-tag' => 'change',
        'POST /categories/{category}/tax-tag/past' => 'change',

        // ---------- Keep: Imports (ImportController); a viewer reads the list and a past import ----------
        'GET /imports' => 'read',
        'POST /imports' => 'change',
        'GET /imports/new' => 'change',
        'POST /imports/pending/{token}' => 'change',
        'DELETE /imports/pending/{token}' => 'change',
        'GET /imports/pending/{token}/accounts' => 'change',
        'POST /imports/pending/{token}/accounts' => 'change',
        'GET /imports/pending/{token}/categories' => 'change',
        'POST /imports/pending/{token}/categories' => 'change',
        'GET /imports/pending/{token}/columns' => 'change',
        'POST /imports/pending/{token}/columns' => 'change',
        'GET /imports/pending/{token}/review' => 'change',
        'GET /imports/{import}' => 'read',
        'POST /imports/{import}/rows/{row}/keep' => 'change',
        'GET /imports/{import}/undo' => 'change',
        'POST /imports/{import}/undo' => 'change',

        // ---------- Keep: Rules, subscriptions ----------
        'GET /spending/rules' => 'read',
        'POST /spending/rules' => 'change',
        'GET /spending/rules/apply' => 'change',
        'POST /spending/rules/apply' => 'change',
        'GET /spending/rules/new' => 'change',
        'PUT /spending/rules/{rule}' => 'change',
        'DELETE /spending/rules/{rule}' => 'change',
        'GET /spending/rules/{rule}/edit' => 'change',
        'POST /spending/rules/{rule}/move' => 'change',
        'POST /spending/rules/{rule}/toggle' => 'change',
        'GET /spending/subscriptions' => 'read',

        // ---------- Keep: Budget, bills, one-time items, repeats ----------
        'GET /budget' => 'read',
        'GET /budget/bills' => 'read',
        'POST /budget/bills' => 'change',
        'GET /budget/bills/new' => 'change',
        'POST /budget/bills/once' => 'change',
        'GET /budget/bills/once/new' => 'change',
        'PUT /budget/bills/once/{planned}' => 'change',
        'DELETE /budget/bills/once/{planned}' => 'change',
        'GET /budget/bills/once/{planned}/edit' => 'change',
        'GET /budget/bills/once/{planned}/link' => 'change',
        'POST /budget/bills/once/{planned}/link' => 'change',
        'GET /budget/bills/repeats' => 'read',
        'POST /budget/bills/repeats/confirm' => 'change',
        'POST /budget/bills/repeats/dismiss' => 'change',
        'PUT /budget/bills/{item}' => 'change',
        'DELETE /budget/bills/{item}' => 'change',
        'POST /budget/bills/{item}/cancel' => 'change',
        'GET /budget/bills/{item}/edit' => 'change',
        'POST /budget/bills/{item}/review' => 'change',
        'POST /budget/bills/{item}/skip' => 'change',
        'POST /budget/bills/{item}/unskip' => 'change',
        'GET /budget/categories/{category}' => 'read',
        'POST /budget/categories/{category}/rollover' => 'change',
        'POST /budget/moves' => 'change',
        'GET /budget/setup' => 'change',
        'POST /budget/setup' => 'change',

        // ---------- Keep: the sample household (SampleDataController): owner only ----------
        'POST /sample' => 'owner-keep',
        'DELETE /sample' => 'owner-keep',
        'GET /sample/remove' => 'owner-keep',

        // ---------- Keep: Plan: goals, the gauge, debt, cash flow ----------
        'GET /plan' => 'read',
        'GET /plan/cash-flow' => 'read',
        'GET /plan/cash-flow/accounts' => 'change',
        'POST /plan/cash-flow/accounts' => 'change',
        'POST /plan/cash-flow/accounts/{account}' => 'change',
        'GET /plan/cash-flow/overdue/{item}' => 'change',
        'POST /plan/cash-flow/overdue/{item}' => 'change',
        'GET /plan/debt' => 'read',
        'GET /plan/debt/new' => 'change',
        'POST /plan/debt/plans' => 'change',
        'GET /plan/debt/plans/{plan}' => 'read',
        'GET /plan/debt/schedule' => 'read',
        'GET /plan/debt/terms/{account}' => 'change',
        'PUT /plan/debt/terms/{account}' => 'change',
        'GET /plan/emergency-fund' => 'read',
        'POST /plan/emergency-fund' => 'change',
        'GET /plan/emergency-fund/essential' => 'change',
        'POST /plan/emergency-fund/essential' => 'change',
        'POST /plan/goals' => 'change',
        'GET /plan/goals/new' => 'change',
        'GET /plan/goals/{goal}' => 'read',
        'PUT /plan/goals/{goal}' => 'change',
        'DELETE /plan/goals/{goal}' => 'change',
        'GET /plan/goals/{goal}/edit' => 'change',
        'POST /plan/goals/{goal}/entries' => 'change',
        'DELETE /plan/goals/{goal}/entries/{entry}' => 'change',
        'POST /plan/goals/{goal}/status' => 'change',

        // ---------- Keep: Investments: holdings, gains, activity, its imports, securities, prices ----------
        'GET /plan/investments' => 'read',
        'GET /plan/investments/activity' => 'read',
        'GET /plan/investments/activity/import' => 'change',
        'POST /plan/investments/activity/import' => 'change',
        'POST /plan/investments/activity/import/{token}' => 'change',
        'DELETE /plan/investments/activity/import/{token}' => 'change',
        'GET /plan/investments/activity/import/{token}/map' => 'change',
        'POST /plan/investments/activity/import/{token}/map' => 'change',
        'GET /plan/investments/activity/import/{token}/review' => 'change',
        'POST /plan/investments/activity/import/{token}/review' => 'change',
        'GET /plan/investments/activity/imports' => 'read',
        'GET /plan/investments/activity/imports/{import}/undo' => 'change',
        'POST /plan/investments/activity/imports/{import}/undo' => 'change',
        'GET /plan/investments/activity/new' => 'change',
        'GET /plan/investments/activity/new/{kind}' => 'change',
        'POST /plan/investments/activity/new/{kind}' => 'change',
        'PUT /plan/investments/activity/{activity}' => 'change',
        'DELETE /plan/investments/activity/{activity}' => 'change',
        'GET /plan/investments/activity/{activity}/delete' => 'change',
        'GET /plan/investments/activity/{activity}/edit' => 'change',
        'GET /plan/investments/activity/{activity}/lots' => 'change',
        'POST /plan/investments/activity/{activity}/lots' => 'change',
        'GET /plan/investments/gains' => 'read',
        'GET /plan/investments/gains/export' => 'read',
        'GET /plan/investments/gains/how' => 'read',
        'GET /plan/investments/gains/received' => 'read',
        'GET /plan/investments/gains/summary' => 'read',
        'GET /plan/investments/gains/unrealized' => 'read',
        'GET /plan/investments/holdings/{account}/{security}' => 'read',
        'GET /plan/investments/prices' => 'read',
        'POST /plan/investments/prices' => 'change',
        'GET /plan/investments/prices/import' => 'change',
        'POST /plan/investments/prices/import' => 'change',
        'POST /plan/investments/prices/import/{token}' => 'change',
        'DELETE /plan/investments/prices/import/{token}' => 'change',
        'GET /plan/investments/prices/import/{token}/columns' => 'change',
        'POST /plan/investments/prices/import/{token}/columns' => 'change',
        'GET /plan/investments/prices/import/{token}/preview' => 'change',
        'PUT /plan/investments/prices/{price}' => 'change',
        'DELETE /plan/investments/prices/{price}' => 'change',
        'GET /plan/investments/prices/{price}/edit' => 'change',
        'GET /plan/investments/securities' => 'read',
        'POST /plan/investments/securities' => 'change',
        'GET /plan/investments/securities/new' => 'change',
        'PUT /plan/investments/securities/{security}' => 'change',
        'DELETE /plan/investments/securities/{security}' => 'change',
        'GET /plan/investments/securities/{security}/delete' => 'change',
        'GET /plan/investments/securities/{security}/edit' => 'change',
        'POST /plan/investments/securities/{security}/retire' => 'change',
        'POST /plan/investments/securities/{security}/unretire' => 'change',

        // ---------- Keep: Taxes: tags, payments, lists, gifts ----------
        'GET /taxes' => 'read',
        'GET /taxes/charitable' => 'read',
        'POST /taxes/charitable/gifts' => 'change',
        'GET /taxes/charitable/gifts/new' => 'change',
        'PUT /taxes/charitable/gifts/{item}' => 'change',
        'DELETE /taxes/charitable/gifts/{item}' => 'change',
        'GET /taxes/charitable/gifts/{item}/edit' => 'change',
        'GET /taxes/gains' => 'read',
        'GET /taxes/income' => 'read',
        'GET /taxes/medical' => 'read',
        'GET /taxes/payments' => 'read',
        'POST /taxes/payments' => 'change',
        'POST /taxes/payments/copy' => 'change',
        'GET /taxes/payments/new' => 'change',
        'GET /taxes/payments/paychecks' => 'read',
        'GET /taxes/payments/target' => 'change',
        'POST /taxes/payments/target' => 'change',
        'DELETE /taxes/payments/target/{target}' => 'change',
        'PUT /taxes/payments/{payment}' => 'change',
        'DELETE /taxes/payments/{payment}' => 'change',
        'GET /taxes/payments/{payment}/edit' => 'change',
        'GET /taxes/tags' => 'read',
        'POST /taxes/tags' => 'change',
        'POST /taxes/tags/not-now' => 'change',
        'POST /taxes/tags/starters' => 'change',
        'GET /taxes/tags/{tag}' => 'read',
        'PUT /taxes/tags/{tag}' => 'change',
        'DELETE /taxes/tags/{tag}' => 'change',
        'GET /taxes/tags/{tag}/edit' => 'change',
        'POST /taxes/tags/{tag}/move' => 'change',
        'POST /taxes/tags/{tag}/restore' => 'change',
        'POST /taxes/tags/{tag}/retire' => 'change',

        // ---------- Keep: Taxes › Documents (TaxDocumentController); a viewer sees the list and titles only ----------
        'GET /taxes/documents' => 'read',
        'POST /taxes/documents' => 'change',
        // Added since the plan's count (5c1156b): "Check the files" opens every stored file.
        'POST /taxes/documents/check' => 'vault',
        'POST /taxes/documents/unlock' => 'vault',
        'GET /taxes/documents/recover' => 'vault',
        'POST /taxes/documents/recover' => 'vault',
        'POST /taxes/documents/lock' => 'vault',
        'POST /taxes/documents/copy' => 'change',
        'GET /taxes/documents/download' => 'vault',
        'GET /taxes/documents/{document}' => 'read',
        'PUT /taxes/documents/{document}' => 'change',
        'DELETE /taxes/documents/{document}' => 'change',
        'GET /taxes/documents/{document}/delete' => 'change',
        'POST /taxes/documents/{document}/file' => 'change',
        'PUT /taxes/documents/{document}/links' => 'change',
        'GET /taxes/documents/{document}/open' => 'vault',
        'POST /taxes/documents/{document}/remove' => 'change',
        'POST /taxes/documents/{document}/restore' => 'change',

        // ---------- Keep: Taxes › Package (TaxPackageController) ----------
        'GET /taxes/package' => 'read',
        'POST /taxes/package' => 'package',
        'GET /taxes/package/changes' => 'read',

        // ---------- Keep: its Settings page and tidy payee names (SettingsController) ----------
        'GET /settings' => 'read',
        'POST /settings/payees' => 'change',
        'POST /settings/payees/tidy' => 'change',

        // ---------- Keep: setup's currency step (CurrencyController) ----------
        'GET /install/currency' => 'setup',
        'POST /install/currency' => 'setup',

        // ---------- Platform: sign-in, sign-out, the app lock ----------
        'GET /login' => 'sign-in-page',
        'POST /login' => 'sign-in-page',
        'POST /logout' => 'sign-out',
        'GET /lock' => 'everyone',
        'POST /lock' => 'everyone',
        'POST /lock/now' => 'everyone',
        'GET /lock/status' => 'everyone',

        // ---------- Platform: About; UI package: Appearance for oneself ----------
        'GET /settings/about' => 'everyone',
        'GET /settings/about/license' => 'everyone',
        'GET /settings/about/notices' => 'everyone',
        'GET /settings/appearance' => 'everyone',
        'POST /settings/appearance' => 'everyone',
        'GET /settings/appearance/preview' => 'everyone',
        'POST /settings/appearance/use-everyone' => 'everyone',

        // ---------- UI package: Appearance for everyone (its controller asks the platform's gate) ----------
        'POST /settings/appearance/everyone' => 'owner-platform',

        // ---------- Platform: General, Security, Household (branding), Export, Backups, Updates: owner only ----------
        'GET /settings/general' => 'owner-platform',
        'POST /settings/general' => 'owner-platform',
        'GET /settings/security' => 'owner-platform',
        'POST /settings/security' => 'owner-platform',
        'GET /settings/branding' => 'owner-platform',
        'POST /settings/branding/accent' => 'owner-platform',
        'POST /settings/branding/business' => 'owner-platform',
        'POST /settings/branding/logo' => 'owner-platform',
        'DELETE /settings/branding/logo' => 'owner-platform',
        'GET /settings/export' => 'owner-platform',
        'POST /settings/export' => 'owner-platform',
        'GET /settings/backups' => 'owner-platform',
        'POST /settings/backups' => 'owner-platform',
        'POST /settings/backups/download' => 'owner-platform',
        'POST /settings/backups/key' => 'owner-platform',
        'POST /settings/backups/key/copy' => 'owner-platform',
        'POST /settings/backups/key/saved' => 'owner-platform',
        'GET /settings/updates' => 'owner-platform',
        'POST /settings/updates' => 'owner-platform',
        'POST /settings/updates/discard' => 'owner-platform',
        'POST /settings/updates/install' => 'owner-platform',

        // ---------- Platform: setup ----------
        'GET /install' => 'setup',
        'POST /install/unlock' => 'setup',
        'GET /install/database' => 'setup',
        'POST /install/database' => 'setup',
        'POST /install/database/test' => 'setup',
        'GET /install/owner' => 'setup',
        'POST /install/owner' => 'setup',
        'GET /install/import' => 'setup',
        'POST /install/import' => 'setup',
        'GET /install/restore' => 'setup',
        'POST /install/restore' => 'setup',
        'GET /install/business' => 'setup',
        'POST /install/business' => 'setup',
        'GET /install/done' => 'setup',
        'POST /install/done' => 'setup',

        // ---------- Keep: Settings › People and What they did (PeopleController): owner only ----------
        'GET /settings/people' => 'owner-keep',
        'POST /settings/people' => 'owner-keep',
        'GET /settings/people/new' => 'owner-keep',
        'GET /settings/people/{person}' => 'owner-keep',
        'PUT /settings/people/{person}' => 'owner-keep',
        'DELETE /settings/people/{person}' => 'owner-keep',
        'POST /settings/people/{person}/code' => 'owner-keep',
        'POST /settings/people/{person}/turn-on' => 'owner-keep',
        'POST /settings/people/{person}/turn-off' => 'owner-keep',
        'GET /settings/people/{person}/history' => 'owner-keep',
        'GET /settings/documents-passphrase' => 'owner-keep',
        'GET /settings/documents-passphrase/set' => 'owner-keep',
        'POST /settings/documents-passphrase/set' => 'owner-keep',
        'GET /settings/documents-passphrase/recovery-key' => 'owner-keep',
        'POST /settings/documents-passphrase/recovery-key' => 'owner-keep',
        'GET /settings/documents-passphrase/recovery-key/print' => 'owner-keep',
        'POST /settings/documents-passphrase/recovery-key/print' => 'owner-keep',
        'POST /settings/documents-passphrase/recovery-key/file' => 'owner-keep',
        'GET /settings/documents-passphrase/change' => 'owner-keep',
        'POST /settings/documents-passphrase/change' => 'owner-keep',
        'GET /settings/documents-passphrase/new-recovery-key' => 'owner-keep',
        'POST /settings/documents-passphrase/new-recovery-key' => 'owner-keep',
        'GET /settings/documents-passphrase/off' => 'owner-keep',
        'POST /settings/documents-passphrase/off' => 'owner-keep',
        'GET /settings/documents-passphrase/older-backups' => 'owner-keep',
        'DELETE /settings/documents-passphrase/older-backups' => 'owner-keep',

        // ---------- Keep: the first sign-in (FirstSignInController) ----------
        'GET /first-sign-in' => 'first-sign-in',
        'POST /first-sign-in' => 'first-sign-in',
        // "This code has run out": signed out by then, and it names no one but to the person just signed out.
        'GET /first-sign-in/code-ran-out' => 'public',

        // ---------- Platform and UI package: no sign-in ----------
        'GET /up' => 'public',
        'GET /favicon.ico' => 'public',
        'GET /manifest.webmanifest' => 'public',
        'GET /icons/{file}' => 'public',
        'GET /branding/logo' => 'public',
        'GET /appearance/custom.css' => 'public',
        'GET /appearance/everyone.css' => 'public',
        'GET /appearance/omarchy.css' => 'public',
        'GET /appearance/omarchy.json' => 'public',

        // ---------- Platform: the not-found fallback ----------
        'ANY /{fallbackPlaceholder}' => 'not-found',

        // ---------- Laravel: the private disk's signed addresses (not in the plan's count) ----------
        'GET /storage/{path}' => 'signed-url',
        'PUT /storage/{path}' => 'signed-url',
    ],
];
