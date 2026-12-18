<?php

namespace App\Console\Commands;

use App\Vault\AttachmentUpgrade;
use Illuminate\Console\Command;

/**
 * Keep 0.6 (plan section B, Z7): encrypt Keep 0.4's attachment files into the
 * vault, one at a time, each checked before its plain file is removed. Safe to
 * stop and run again: it carries on where it was. Runs by itself after
 * "php artisan migrate" and from the scheduler while anything is left.
 * Exit 0 when nothing is left in the clear, 1 when something is (a file that
 * was missing or could not be encrypted; the log says which kind of problem).
 */
class KeepVaultUpgradeCommand extends Command
{
    protected $signature = 'keep:vault:upgrade {--limit= : Encrypt at most this many files this run}';

    protected $description = 'Encrypt the attachment files kept before Keep 0.6 into the vault';

    public function handle(AttachmentUpgrade $upgrade): int
    {
        if (! AttachmentUpgrade::ready()) {
            $this->error('The vault\'s tables are not there yet. Run "php artisan migrate" first.');

            return self::FAILURE;
        }

        $before = $upgrade->pending();
        $this->line(sprintf('Attachment files to encrypt: %d (used by %d attachments).', $before['files'], $before['attachments']));

        $limit = $this->option('limit');
        $result = $upgrade->run(is_numeric($limit) ? max(1, (int) $limit) : null);

        if ($result['busy']) {
            $this->warn('Another run is encrypting them now. Nothing was done.');

            return self::SUCCESS;
        }

        $after = $upgrade->pending();
        $this->line(sprintf('Encrypted %d, removed %d plain files; %d missing or damaged, %d could not be encrypted.', $result['encrypted'], $result['removed'], $result['missing'], $result['failed']));
        $this->line(sprintf('Left to encrypt: %d. Plain files left in the attachments folder: %d.', $after['files'], $after['plain_left']));

        return $after['files'] === 0 && $after['plain_left'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
