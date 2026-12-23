<?php

namespace Tests\Feature\Vault;

use Anvil\Platform\Backup\KdfParams;
use App\Vault\DerivationTurn;
use App\Vault\UnlockRefused;
use App\Vault\VaultCrypto;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * KEEP_0.7_PLAN.md section E, proof 1: what one passphrase costs, and that an
 * install never works on two at once. The other request is a PHP process of
 * its own (tests/Support/second-writer.php), as a second person's is.
 */
class Proof1OneDerivationAtATimeTest extends TestCase
{
    use StartsASecondWriter;

    private const ORDER = ['do' => 'take_a_derivation_turn', 'user' => null];

    public function test_proof_1_the_moderate_cost_is_measured(): void
    {
        $cost = KdfParams::profile(DerivationTurn::PROFILE);
        $this->assertSame([3, 256 * 1024 * 1024], [$cost->opslimit, $cost->memlimit]);
        $took = [];

        for ($i = 0; $i < 5; $i++) {
            $started = hrtime(true);
            VaultCrypto::passphraseKey('a synthetic passphrase', random_bytes(16), $cost->opslimit, $cost->memlimit);
            $took[] = intdiv(hrtime(true) - $started, 1_000_000);
        }

        sort($took);
        // ANVIL_SHOW_TIMING=1 prints them.
        if (getenv('ANVIL_SHOW_TIMING') === '1') {
            fwrite(STDERR, "\nArgon2id moderate, five runs, ms: ".implode(', ', $took).'; median '.$took[2]."\n");
        }
        // Far above what any computer Keep runs on should need: past this, a request would time out.
        $this->assertLessThan(15_000, $took[2]);
    }

    public function test_proof_1_a_second_attempt_waits_for_the_first(): void
    {
        $second = null;
        app(DerivationTurn::class)->run(function () use (&$second): void {
            $second = $this->startTheSecondWriter(self::ORDER);
            usleep(1_500_000);
            $this->assertTrue($second->isRunning(), 'the second waits');
        });

        $answer = $this->theSecondWritersAnswer($second);
        $this->assertTrue($answer['ok'], (string) json_encode($answer));
        $this->assertGreaterThanOrEqual(1000, $answer['waited_ms']);
    }

    public function test_proof_1_of_two_attempts_at_once_one_derives_after_the_other(): void
    {
        $processes = [$this->startTheSecondWriter(self::ORDER), $this->startTheSecondWriter(self::ORDER)];
        // And this process, against both.
        [$begun, $ended] = app(DerivationTurn::class)->run(static function (): array {
            $begun = microtime(true);
            app(DerivationTurn::class)->derive('a synthetic passphrase', random_bytes(16), KdfParams::profile(DerivationTurn::PROFILE));

            return [$begun, microtime(true)];
        });
        $turns = [['begun' => $begun, 'ended' => $ended]];

        foreach ($processes as $process) {
            $answer = $this->theSecondWritersAnswer($process);
            $this->assertTrue($answer['ok'], (string) json_encode($answer));
            $turns[] = $answer['result'];
        }

        usort($turns, static fn (array $a, array $b): int => $a['begun'] <=> $b['begun']);
        $this->assertCount(3, $turns);

        foreach ([1, 2] as $i) {
            $this->assertGreaterThanOrEqual($turns[$i - 1]['ended'], $turns[$i]['begun'], 'no two at the same time');
        }
    }

    public function test_proof_1_a_second_attempt_is_told_to_try_again_and_never_waits_without_end(): void
    {
        app(DerivationTurn::class)->run(function (): void {
            $answer = $this->theSecondWritersAnswer($this->startTheSecondWriter(self::ORDER));
            $this->assertSame(UnlockRefused::busy()->getMessage(), $answer['refused'] ?? null, (string) json_encode($answer));
            $this->assertGreaterThanOrEqual(DerivationTurn::WAIT_SECONDS * 1000 - 100, $answer['waited_ms']);
            $this->assertLessThan(DerivationTurn::WAIT_SECONDS * 1000 + 5000, $answer['waited_ms']);
        });
    }

    public function test_proof_1_a_process_that_is_stopped_leaves_no_lock_behind(): void
    {
        $holder = $this->startTheSecondWriter(['do' => 'keep_the_derivation_turn', 'user' => null]);
        $deadline = microtime(true) + 20;
        while (! str_contains($holder->getOutput(), 'HOLDING') && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertStringContainsString('HOLDING', $holder->getOutput());
        $holder->stop(0);

        $started = hrtime(true);
        $this->assertSame('mine', app(DerivationTurn::class)->run(static fn (): string => 'mine'));
        $this->assertLessThan(5000, intdiv(hrtime(true) - $started, 1_000_000));
    }
}
