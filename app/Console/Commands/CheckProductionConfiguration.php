<?php

namespace App\Console\Commands;

use App\Services\ProductionConfigurationValidator;
use Illuminate\Console\Command;

class CheckProductionConfiguration extends Command
{
    protected $signature = 'security:check-production
                            {--require-production : Fail if the configured environment is not production}';

    protected $description = 'Check production configuration without exposing secrets';

    public function handle(ProductionConfigurationValidator $validator): int
    {
        if (! $validator->isProduction()) {
            if ($this->option('require-production')) {
                $this->error('APP_ENV: Configure the production environment for deployment verification.');

                return self::FAILURE;
            }

            $this->info('Production configuration checks skipped outside production.');

            return self::SUCCESS;
        }

        $violations = $validator->violations();

        if ($violations !== []) {
            $this->error('Production configuration check failed.');

            foreach ($violations as $setting => $message) {
                $this->line($setting.': '.$message);
            }

            return self::FAILURE;
        }

        $this->info('Production configuration check passed.');

        return self::SUCCESS;
    }
}
