<?php

namespace App\Console\Commands;

use App\Services\BackupConfiguration;
use Illuminate\Console\Command;
use Throwable;

class CheckBackupConfiguration extends Command
{
    protected $signature = 'backup:check
                            {--require-enabled : Fail if backups are disabled}';

    protected $description = 'Check backup configuration without accessing database contents or creating backups';

    public function handle(BackupConfiguration $configuration): int
    {
        try {
            $violations = $configuration->violations();

            if ($violations !== []) {
                $this->error('Backup configuration check failed.');

                foreach ($violations as $setting => $message) {
                    $this->line($setting.': '.$message);
                }

                return self::FAILURE;
            }

            if (! $configuration->enabled()) {
                if ($this->option('require-enabled')) {
                    $this->error('BACKUP_ENABLED: Enable backups explicitly for this preflight.');

                    return self::FAILURE;
                }

                $this->info('Backup is disabled.');

                return self::SUCCESS;
            }

            $this->info('Backup configuration check passed.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Backup configuration check could not be completed.');

            return self::FAILURE;
        }
    }
}
