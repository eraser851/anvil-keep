<?php

namespace App\Console\Commands;

use App\Database\SchemaFingerprint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Shows, checks or writes the schema fingerprint (see SchemaFingerprint).
 *
 *   php artisan keep:schema:fingerprint           the live database's fingerprint
 *   php artisan keep:schema:fingerprint --check   compare it with database/schema-fingerprint.json
 *   php artisan keep:schema:fingerprint --write   rewrite that file from a fresh migrate
 *                                                 on a scratch SQLite database in memory
 */
class SchemaFingerprintCommand extends Command
{
    protected $signature = 'keep:schema:fingerprint
        {--check : Compare the live database with the expected file; exit 1 and list the differences when they differ}
        {--write : Rewrite the expected file from a fresh migrate on a scratch SQLite database in memory}
        {--file= : Another expected file instead of database/schema-fingerprint.json}';

    protected $description = 'Show, check or write the schema fingerprint';

    public function handle(): int
    {
        $file = is_string($this->option('file')) && $this->option('file') !== '' ? $this->option('file') : SchemaFingerprint::path();

        if ($this->option('check') && $this->option('write')) {
            $this->error('Use --check or --write, not both.');

            return self::FAILURE;
        }

        if ($this->option('write')) {
            return $this->write($file);
        }

        $live = SchemaFingerprint::describe(DB::connection());
        $hash = SchemaFingerprint::hash($live);

        if (! $this->option('check')) {
            $this->line($hash);

            return self::SUCCESS;
        }

        if (! is_file($file)) {
            $this->error("{$file} does not exist. Write it with: php artisan keep:schema:fingerprint --write");

            return self::FAILURE;
        }

        try {
            $expected = SchemaFingerprint::readFile((string) file_get_contents($file));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $engine = DB::connection()->getDriverName();

        if ($expected['fingerprint'] === $hash) {
            $this->info("The {$engine} database matches the expected schema: {$hash}");

            return self::SUCCESS;
        }

        $this->error("The {$engine} database does not match the expected schema.");
        $this->line("  expected {$expected['fingerprint']}");
        $this->line("  live     {$hash}");

        foreach (SchemaFingerprint::differences($expected['description'], $live) as $line) {
            $this->line('  '.$line);
        }

        $this->line('  If the change is meant, rewrite the file with: php artisan keep:schema:fingerprint --write');

        return self::FAILURE;
    }

    private function write(string $file): int
    {
        $name = 'keep_fingerprint_scratch';
        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        try {
            $log = new BufferedOutput;

            if (Artisan::call('migrate', ['--database' => $name, '--force' => true], $log) !== 0) {
                $this->error('The migrations failed on the scratch database:');
                $this->line($log->fetch());

                return self::FAILURE;
            }

            $description = SchemaFingerprint::describe(DB::connection($name));
        } catch (Throwable $e) {
            $this->error('The fingerprint could not be made: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            DB::purge($name);
            config(["database.connections.{$name}" => null]);
        }

        file_put_contents($file, SchemaFingerprint::fileText($description));
        $this->info(sprintf('Wrote %s: %s (%d tables).', $file, SchemaFingerprint::hash($description), count($description['tables'])));

        return self::SUCCESS;
    }
}
