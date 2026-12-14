<?php

namespace App\Console\Commands;

use App\Invest\Lots;
use App\Support\KeepException;
use Illuminate\Console\Command;

/**
 * Keep 0.5 (plan section D, decision Y15): the derived lots and sale pieces
 * checked against a replay of every stored activity. It changes nothing.
 * Exit 0 when the tables hold exactly what the replay works out, 1 otherwise
 * (each row that differs is listed), or when the stored activity can't be
 * replayed (the reason is given).
 */
class KeepLotsVerifyCommand extends Command
{
    protected $signature = 'keep:lots:verify';

    protected $description = 'Check the stored lots and sale pieces against a replay of the investment activity';

    /** The most rows of one kind listed when they differ. */
    private const SHOWN = 20;

    public function handle(Lots $lots): int
    {
        try {
            $check = $lots->verify();
        } catch (KeepException $e) {
            $this->error('The stored activity can\'t be replayed: '.$e->getMessage());
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        $same = true;

        foreach (['lots' => 'Lots', 'pieces' => 'Sale pieces'] as $key => $label) {
            $c = $check[$key];
            $differs = $c['missing'] !== [] || $c['extra'] !== [];
            $same = $same && ! $differs;
            $this->line(sprintf('%s: %d stored, %d worked out again; %s', $label, $c['stored'], $c['worked'], $differs ? 'they differ.' : 'the same.'));

            foreach (['missing' => 'Worked out but not stored', 'extra' => 'Stored but not worked out'] as $side => $words) {
                foreach (array_slice($c[$side], 0, self::SHOWN) as $row) {
                    $this->line("  {$words}: {$row}");
                }

                if (count($c[$side]) > self::SHOWN) {
                    $this->line(sprintf('  … and %d more.', count($c[$side]) - self::SHOWN));
                }
            }
        }

        $this->line($same ? 'The lots and sale pieces match the activity. Nothing was changed.' : 'The lots and sale pieces don\'t match the activity. Nothing was changed; adding, changing or removing an activity works them out again.');

        return $same ? self::SUCCESS : self::FAILURE;
    }
}
