<?php

namespace Tests\Feature\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shape of the workflows under .github: what runs when, and what a release
 * build holds. CI costs minutes, so a push to main runs the checks job only (it
 * runs the tests on SQLite with the newest PHP); the other test legs run on a
 * pull request (once), by hand, nightly when main changed, and before every
 * release build. The browser test's sample runs on a pull request and by hand;
 * the whole browser matrix, in ten parallel parts, only by hand when asked for
 * and before every release build, never nightly; both keep the server's logs when something
 * failed. The release build holds the two formats the
 * first public release offers (the Windows installer and the Linux tarball) and
 * the update packages they take; the other formats stay in the tree and in the
 * desktop trial. The files are read as text: there is no YAML reader here.
 */
class WorkflowShapeTest extends TestCase
{
    private function file(string $relative): string
    {
        $text = file_get_contents(base_path($relative));
        $this->assertIsString($text, $relative);

        return str_replace("\r\n", "\n", $text);
    }

    /** The lines of one top-level section ("on", "jobs") or one job, up to the next line indented as little or less. */
    private function block(string $text, string $key, int $indent): string
    {
        $lines = explode("\n", $text);
        $start = null;
        $out = [];

        foreach ($lines as $number => $line) {
            if ($start === null) {
                if ($line === str_repeat(' ', $indent).$key.':' || str_starts_with($line, str_repeat(' ', $indent).$key.': ')) {
                    $start = $number;
                    $out[] = $line;
                }

                continue;
            }

            $trimmed = ltrim($line);

            if ($trimmed !== '' && ! str_starts_with($trimmed, '#') && strlen($line) - strlen($trimmed) <= $indent) {
                break;
            }

            $out[] = $line;
        }

        $this->assertNotNull($start, "No \"{$key}:\" at indent {$indent}.");

        return implode("\n", $out);
    }

    private function ci(): string
    {
        return $this->file('.github/workflows/ci.yml');
    }

    private function release(): string
    {
        return $this->file('.github/workflows/release.yml');
    }

    public function test_ci_runs_on_a_push_to_main_only_on_pull_requests_by_hand_nightly_and_when_a_release_calls_it(): void
    {
        $on = $this->block($this->ci(), 'on', 0);

        $this->assertMatchesRegularExpression('/\n  push:\n    branches: \[main\]\n/', $on);
        $this->assertStringContainsString("\n  pull_request:", $on);
        $this->assertStringContainsString("\n  workflow_dispatch:", $on);
        $this->assertStringContainsString("\n  workflow_call:", $on);
        $this->assertMatchesRegularExpression("/\n  schedule:\n    - cron: '[0-9]+ [0-9]+ \* \* \*'/", $on);
    }

    public function test_nightly_runs_only_when_main_changed_that_day(): void
    {
        $changes = $this->block($this->ci(), 'changes', 2);

        $this->assertStringContainsString("if: github.event_name == 'schedule'", $changes);
        $this->assertStringContainsString('changed:', $changes);

        foreach (['checks', 'tests'] as $job) {
            $block = $this->block($this->ci(), $job, 2);
            $this->assertStringContainsString('needs: changes', $block, $job);
            $this->assertStringContainsString("needs.changes.outputs.changed == 'true'", $block, $job);
        }
    }

    public function test_nightly_runs_no_browser_test(): void
    {
        // The whole matrix ran out its 120 minutes unfinished in the nightly of November 17, 2026.
        $this->assertStringContainsString("github.event_name != 'schedule'", $this->block($this->ci(), 'browser', 2));

        foreach (['browser-whole', 'browser-whole-result'] as $job) {
            $block = $this->block($this->ci(), $job, 2);
            $this->assertStringContainsString('if: ${{ !cancelled() && inputs.whole_browser_matrix }}', $block, $job);
            $this->assertStringNotContainsString('schedule', $block, $job);
        }
    }

    public function test_a_push_runs_the_checks_job_only_and_the_other_legs_wait_for_a_fuller_run(): void
    {
        $checks = $this->block($this->ci(), 'checks', 2);
        $this->assertStringNotContainsString("github.event_name != 'push'", $checks);
        $this->assertStringContainsString('ANVIL_TEST_DB: sqlite', $checks);
        $this->assertStringContainsString("php-version: '8.4'", $checks);

        foreach (['tests', 'browser'] as $job) {
            $this->assertStringContainsString("github.event_name != 'push'", $this->block($this->ci(), $job, 2), $job);
        }

        // The checks job already runs the suite on SQLite with PHP 8.4, so the matrix leaves that leg out.
        $tests = $this->block($this->ci(), 'tests', 2);
        $this->assertMatchesRegularExpression("/exclude:\n\s+- php: '8\.4'\n\s+database: sqlite/", $tests);
    }

    public function test_the_whole_browser_matrix_is_asked_for_by_hand_or_by_a_release_and_is_off_by_default(): void
    {
        $on = $this->block($this->ci(), 'on', 0);

        foreach (['workflow_dispatch', 'workflow_call'] as $event) {
            $block = $this->block($on, $event, 2);
            $this->assertStringContainsString("inputs:\n      whole_browser_matrix:\n", $block, $event);
            $this->assertStringContainsString("description: 'Also run the whole browser matrix (slow; normally run locally and before a release)'", $block, $event);
            $this->assertStringContainsString('type: boolean', $block, $event);
            $this->assertStringContainsString('default: false', $block, $event);
        }

        $this->assertStringContainsString("with:\n      whole_browser_matrix: true", $this->block($this->release(), 'ci', 2));
    }

    public function test_the_browser_sample_runs_on_pull_requests_and_by_hand_when_the_whole_matrix_is_not_asked_for(): void
    {
        $browser = $this->block($this->ci(), 'browser', 2);

        $this->assertStringContainsString("if: \${{ !cancelled() && github.event_name != 'push' && github.event_name != 'schedule' && !inputs.whole_browser_matrix }}", $browser);
        $this->assertStringContainsString('npm run test:browser -- --sample', $browser);
        $this->assertStringNotContainsString('npm run test:browser -- --shard', $browser);
    }

    public function test_the_whole_browser_matrix_runs_in_ten_parts_and_one_job_checks_they_add_up(): void
    {
        $whole = $this->block($this->ci(), 'browser-whole', 2);

        $this->assertStringContainsString("fail-fast: false\n      matrix:\n        shard: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]", $whole);
        $this->assertStringContainsString('npm run test:browser -- --shard="$SHARD/10"', $whole);
        $this->assertStringContainsString('SHARD: ${{ matrix.shard }}', $whole);
        $this->assertStringContainsString('name: browser-report-whole-${{ matrix.shard }}-of-10', $whole);
        $this->assertStringNotContainsString('--sample', $whole);

        $result = $this->block($this->ci(), 'browser-whole-result', 2);
        $this->assertStringContainsString('needs: browser-whole', $result);
        $this->assertStringContainsString('pattern: browser-report-whole-*', $result);
        $this->assertStringContainsString('node tests/browser/shards.cjs "$RUNNER_TEMP/browser-reports" --of=10', $result);
    }

    public function test_the_browser_jobs_keep_the_server_logs_when_something_failed(): void
    {
        // tests/browser/server-logs.cjs copies them only when a page answered 500 or more, a server
        // stopped by itself, or the run failed or was stopped; a clean run leaves no folder.
        $step = "      - name: Keep the server logs (when something failed)\n"
            ."        if: always()\n"
            ."        uses: actions/upload-artifact@v7\n"
            ."        with:\n"
            ."          name: %s\n"
            ."          path: \${{ runner.temp }}/browser-server-logs\n"
            ."          if-no-files-found: ignore\n"
            ."          retention-days: 7\n";

        $browser = $this->block($this->ci(), 'browser', 2);
        $this->assertStringContainsString('run: node tests/browser/server-logs-check.cjs', $browser);
        $this->assertStringContainsString('npm run test:browser -- --sample --out="$RUNNER_TEMP/browser-report" --logs="$RUNNER_TEMP/browser-server-logs"', $browser);
        $this->assertStringContainsString(sprintf($step, 'browser-server-logs'), $browser);

        $whole = $this->block($this->ci(), 'browser-whole', 2);
        $this->assertStringContainsString('npm run test:browser -- --shard="$SHARD/10" --out="$RUNNER_TEMP/browser-report" --logs="$RUNNER_TEMP/browser-server-logs"', $whole);
        // Not browser-report-whole-*: the job that checks the ten parts downloads that pattern.
        $this->assertStringContainsString(sprintf($step, 'browser-server-logs-whole-${{ matrix.shard }}-of-10'), $whole);
    }

    public function test_a_superseded_run_of_the_same_ref_is_cancelled(): void
    {
        foreach (['ci' => $this->ci(), 'release' => $this->release()] as $name => $text) {
            $concurrency = $this->block($text, 'concurrency', 0);
            $this->assertStringContainsString('${{ github.ref }}', $concurrency, $name);
            $this->assertStringContainsString('cancel-in-progress: true', $concurrency, $name);
        }

        // A called workflow sees its caller's name, so the two groups must not be able to meet.
        $this->assertStringContainsString('group: ci-', $this->block($this->ci(), 'concurrency', 0));
        $this->assertStringContainsString('group: release-', $this->block($this->release(), 'concurrency', 0));
    }

    public function test_pull_requests_check_every_commit_is_signed_off(): void
    {
        $signoff = $this->block($this->ci(), 'signoff', 2);

        $this->assertStringContainsString("if: github.event_name == 'pull_request'", $signoff);
        $this->assertStringContainsString('fetch-depth: 0', $signoff);
        $this->assertStringContainsString('php scripts/check-signoff.php "$BASE_SHA" "$HEAD_SHA"', $signoff);
    }

    public function test_the_checks_job_runs_the_docs_check(): void
    {
        $this->assertStringContainsString('run: php scripts/check-docs.php', $this->block($this->ci(), 'checks', 2));
    }

    public function test_the_actions_check_stays_in_report_mode(): void
    {
        $this->assertStringContainsString('php scripts/check-actions.php --report', $this->ci());
    }

    public function test_a_release_build_waits_for_the_whole_ci(): void
    {
        $release = $this->release();

        $ci = $this->block($release, 'ci', 2);
        $this->assertStringContainsString('uses: ./.github/workflows/ci.yml', $ci);

        $this->assertStringContainsString('needs: ci', $this->block($release, 'build', 2));
    }

    public function test_a_release_build_holds_the_installer_the_tarball_and_their_update_packages_only(): void
    {
        $release = $this->release();

        $this->assertDoesNotMatchRegularExpression('/^  aur:/m', $release);
        $this->assertStringNotContainsString('build/docker/build-image.sh', $release);
        $this->assertStringNotContainsString('aur.sh', $release);
        $this->assertStringNotContainsString('docker_base_image', $release);

        $collect = $this->block($release, 'collect', 2);
        $this->assertStringContainsString('needs: [ci, build, installer]', $collect);
        $this->assertStringContainsString('cp parts/build-output/* parts/windows-installer/* release/', $collect);
        $this->assertStringNotContainsString('aur-package', $collect);
    }

    public function test_a_public_release_build_fails_while_the_contact_placeholder_is_there(): void
    {
        $build = $this->block($this->release(), 'build', 2);

        $this->assertStringContainsString('php scripts/check-docs.php --public-release', $build);
    }

    public function test_keeps_checks_job_checks_the_shared_packages_the_clock_and_the_notices(): void
    {
        $checks = $this->block($this->ci(), 'checks', 2);

        $this->assertStringContainsString('run: bash scripts/sync-shared.sh --check', $checks);
        $this->assertStringContainsString('run: php scripts/check-clock.php', $checks);
        $this->assertStringContainsString('run: php scripts/bill-of-materials.php check-notices', $checks);
        $this->assertStringContainsString('php artisan anvil:schema:fingerprint --check', $checks);
    }

    public function test_the_browser_sample_has_120_minutes_and_each_part_of_the_whole_matrix_120(): void
    {
        $this->assertStringContainsString("\n    timeout-minutes: 120\n", $this->block($this->ci(), 'browser', 2));
        $this->assertStringContainsString("\n    timeout-minutes: 120\n", $this->block($this->ci(), 'browser-whole', 2));
        $this->assertStringContainsString("\n    timeout-minutes: 5\n", $this->block($this->ci(), 'browser-whole-result', 2));
    }

    public function test_every_workflow_uses_the_node_24_versions_of_githubs_own_actions(): void
    {
        foreach (glob(base_path('.github/workflows/*.yml')) as $path) {
            $text = $this->file('.github/workflows/'.basename($path));

            preg_match_all('#uses: (actions/[a-z-]+)@(\S+)#', $text, $uses, PREG_SET_ORDER);

            foreach ($uses as [, $action, $version]) {
                $expected = ['actions/checkout' => 'v7', 'actions/setup-node' => 'v7', 'actions/upload-artifact' => 'v7', 'actions/download-artifact' => 'v8'][$action] ?? null;
                $this->assertSame($expected, $version, basename($path).": {$action}");
            }
        }
    }

    /** @return array<string, array{0: string}> */
    public static function ecosystems(): array
    {
        return ['composer' => ['composer'], 'npm' => ['npm'], 'github-actions' => ['github-actions']];
    }

    #[DataProvider('ecosystems')]
    public function test_dependabot_opens_one_grouped_pull_request_a_month_per_ecosystem(string $ecosystem): void
    {
        $text = $this->file('.github/dependabot.yml');

        $this->assertSame(3, substr_count($text, '- package-ecosystem:'));

        $start = strpos($text, '- package-ecosystem: '.$ecosystem."\n");
        $this->assertNotFalse($start, $ecosystem);
        $next = strpos($text, '- package-ecosystem:', $start + 1);
        $entry = $next === false ? substr($text, $start) : substr($text, $start, $next - $start);

        $this->assertStringContainsString('interval: monthly', $entry);
        $this->assertMatchesRegularExpression('/open-pull-requests-limit: [12]\n/', $entry);
        $this->assertMatchesRegularExpression("/groups:\n\s+[a-z-]+:\n\s+patterns:\n\s+- '\*'/", $entry);
        // Security updates are a repository setting, kept on; a version update group must not swallow them.
        $this->assertStringNotContainsString('applies-to: security-updates', $entry);
    }
}
