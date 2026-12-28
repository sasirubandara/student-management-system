<?php

namespace App\Console\Commands;

use App\Services\BackupRecoveryDrill;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class BackupDrillCommand extends Command
{
    protected $signature = 'backup:drill {fixture : Canonical disposable synthetic fixture directory}
        {action : create, scheduled-create, verify, preview, prune, interrupted-preview or interrupted-cleanup}
        {--id= : Managed recovery set identifier}
        {--keep=1 : Verified sets to retain (minimum one)}
        {--confirm=* : Exact identifiers from the current preview}';

    protected $description = 'Run an isolated testing-only backup and recovery drill; never a production backup or restore';

    public function handle(BackupRecoveryDrill $drill): int
    {
        try {
            $fixture = (string) $this->argument('fixture');
            $keep = (string) $this->option('keep');

            if (preg_match('/\A(?:[1-9]|[12][0-9]|3[0-2])\z/', $keep) !== 1) {
                throw new RuntimeException;
            }

            switch ($this->argument('action')) {
                case 'create':
                    $this->line($drill->create($fixture));
                    break;
                case 'scheduled-create':
                    $this->line($drill->scheduledCreate($fixture) ?? 'No fixture recovery set is due.');
                    break;
                case 'verify':
                    $drill->withRestored($fixture, (string) $this->option('id'), static fn (): bool => true);
                    $this->info('Isolated recovery set verified.');
                    break;
                case 'preview':
                    $this->displayIdentifiers($drill->retentionPreview($fixture, (int) $keep));
                    break;
                case 'prune':
                    $this->displayIdentifiers($drill->prune($fixture, (int) $keep, $this->option('confirm')));
                    break;
                case 'interrupted-preview':
                    $this->displayIdentifiers($drill->interruptedPreview($fixture));
                    break;
                case 'interrupted-cleanup':
                    $this->displayIdentifiers($drill->recoverInterrupted($fixture, $this->option('confirm')));
                    break;
                default:
                    throw new RuntimeException;
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Isolated recovery operation rejected.');

            return self::FAILURE;
        }
    }

    private function displayIdentifiers(array $identifiers): void
    {
        if ($identifiers === []) {
            $this->line('No eligible recovery sets.');

            return;
        }

        foreach ($identifiers as $identifier) {
            $this->line($identifier);
        }
    }
}
