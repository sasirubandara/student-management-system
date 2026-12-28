<?php

namespace App\Console\Commands;

use App\Services\DeploymentArtifactValidator;
use App\Services\ProductionConfigurationValidator;
use Illuminate\Console\Command;
use Throwable;

class VerifyProductionDeployment extends Command
{
    protected $signature = 'security:verify-deployment';

    protected $description = 'Verify production configuration and release artifacts without modifying them';

    public function handle(ProductionConfigurationValidator $configuration, DeploymentArtifactValidator $artifacts): int
    {
        if (! $configuration->isProduction()) {
            $this->error('APP_ENV: Configure the production environment for deployment verification.');

            return self::FAILURE;
        }

        try {
            $violations = $configuration->violations();
        } catch (Throwable) {
            $violations = ['PRODUCTION_CONFIGURATION' => 'Unable to complete the production configuration check.'];
        }

        try {
            $violations = [...$violations, ...$artifacts->violations()];
        } catch (Throwable) {
            $violations['DEPLOYMENT_ARTIFACTS'] = 'Unable to complete release artifact verification.';
        }

        if ($violations !== []) {
            $this->error('Deployment verification failed.');

            foreach ($violations as $label => $message) {
                $this->line($label.': '.$message);
            }

            return self::FAILURE;
        }

        $this->info('Deployment verification passed.');

        return self::SUCCESS;
    }
}
