<?php

namespace Tests\Support;

use Anvil\Core\Clock;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * A second writer that is a process of its own (tests/Support/second-writer.php),
 * for what one PHP process cannot show: a second save that waits for the
 * first, and then goes on once the first is finished.
 *
 * The pattern: the test begins a save (App\Support\Saving::begin(), as every
 * save of Keep's begins), writes through Keep's services, and calls
 * answerAfterCommitting() with what the second writer should do. That starts
 * the second process, waits until it says READY, keeps the first save open a
 * while longer so the second reaches its wait, commits, and returns the
 * second's answer.
 */
trait StartsASecondWriter
{
    /** How long the first save stays open after the second writer is ready. */
    private const HELD_MS = 1500;

    /** The least the second must have waited to count as having waited for the first. */
    private const WAITED_MS = 1000;

    /** @var list<Process> */
    private array $secondWriters = [];

    /** Laravel calls this after each test, because of the trait's name. */
    protected function tearDownStartsASecondWriter(): void
    {
        foreach ($this->secondWriters as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }

        $this->secondWriters = [];

        // A test that failed half way: nothing stays locked for the next one.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    /**
     * Start the second writer; it says READY when its application is up.
     *
     * @param  array<string, mixed>  $order  "do" and what the action needs (see second-writer.php)
     */
    protected function startTheSecondWriter(array $order): Process
    {
        $order += ['now' => Clock::utc()->format('Y-m-d H:i:s'), 'user' => auth()->id()];

        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/second-writer.php'), (string) json_encode($order)],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'ANVIL_DATA_DIR' => $this->dataDirectory(),
                'DB_CONNECTION' => (string) config('database.default'),
            ],
        );
        $process->setTimeout(120);
        $process->start();
        $this->secondWriters[] = $process;

        $deadline = microtime(true) + 60;

        while (! str_contains($process->getOutput(), "READY\n")) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $this->fail("The second writer did not start:\n".$process->getOutput().$process->getErrorOutput());
            }

            usleep(20_000);
        }

        return $process;
    }

    /**
     * Wait for the second writer to finish and return its answer.
     *
     * @return array{ok: bool, result?: array<string, mixed>, refused?: string, error?: array<string, mixed>, waited_ms: int, transaction_level: int}
     */
    protected function theSecondWritersAnswer(Process $process): array
    {
        $process->wait();
        $lines = array_values(array_filter(array_map('trim', explode("\n", $process->getOutput())), static fn (string $line): bool => $line !== '' && $line !== 'READY'));
        $answer = json_decode((string) end($lines), true);

        if ($process->getExitCode() !== 0 || ! is_array($answer) || ! array_key_exists('ok', $answer)) {
            $this->fail("The second writer gave no answer (exit {$process->getExitCode()}):\n".$process->getOutput().$process->getErrorOutput());
        }

        return $answer;
    }

    /**
     * With this process's save open (the first writer): start the second
     * writer, let it reach its wait, commit, and return its answer.
     *
     * @param  array<string, mixed>  $order
     * @return array{ok: bool, result?: array<string, mixed>, refused?: string, error?: array<string, mixed>, waited_ms: int, transaction_level: int}
     */
    protected function answerAfterCommitting(array $order): array
    {
        $this->assertSame(1, DB::transactionLevel(), 'the first writer holds one open transaction');

        $process = $this->startTheSecondWriter($order);
        usleep(self::HELD_MS * 1000);
        $this->assertTrue($process->isRunning(), "The second writer did not wait for the first:\n".$process->getOutput().$process->getErrorOutput());
        DB::commit();

        return $this->theSecondWritersAnswer($process);
    }

    /**
     * The second writer waited for the first and then went through.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed> what it wrote
     */
    protected function assertTheSecondWriterWentThrough(array $answer): array
    {
        $this->assertTrue($answer['ok'], 'The second writer, having waited, must go through. It answered: '.json_encode($answer));
        $this->assertItWaitedAndLeftNothingOpen($answer);

        return $answer['result'];
    }

    /**
     * The second writer waited for the first and was then refused by Keep's own check, in these words.
     *
     * @param  array<string, mixed>  $answer
     */
    protected function assertTheSecondWriterWasRefused(string $words, array $answer): void
    {
        $this->assertSame($words, $answer['refused'] ?? null, 'The second writer, having waited, must be refused in Keep\'s words. It answered: '.json_encode($answer));
        $this->assertItWaitedAndLeftNothingOpen($answer);
    }

    /** @param  array<string, mixed>  $answer */
    private function assertItWaitedAndLeftNothingOpen(array $answer): void
    {
        $this->assertGreaterThanOrEqual(self::WAITED_MS, $answer['waited_ms'], 'the second writer waited for the first');
        $this->assertSame(0, $answer['transaction_level'], 'nothing left open');
    }
}
