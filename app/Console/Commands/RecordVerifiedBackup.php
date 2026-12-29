<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationalSignals;
use Illuminate\Console\Command;

class RecordVerifiedBackup extends Command
{
    protected $signature = 'operations:record-verified-backup {--verified : Attest that the external backup completed and was verified}';

    protected $description = 'Record an operator-attested external backup verification heartbeat; does not execute or verify backups';

    public function handle(OperationalSignals $signals): int
    {
        if (! $this->option('verified') || config('operations.expect_backup') !== true || ! $signals->record('backup')) {
            $this->error('Backup verification heartbeat was not recorded.');

            return self::FAILURE;
        }

        $this->info('External backup verification heartbeat recorded.');

        return self::SUCCESS;
    }
}
