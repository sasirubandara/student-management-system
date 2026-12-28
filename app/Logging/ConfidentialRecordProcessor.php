<?php

namespace App\Logging;

use Illuminate\Contracts\Config\Repository;
use Monolog\LogRecord;

final class ConfidentialRecordProcessor
{
    public function __construct(private readonly Repository $config) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        if ($this->config->get('app.env') !== 'production') {
            return $record;
        }

        [$message, $context] = ProductionDiagnostic::sanitize($record->message, $record->context);

        // A fresh record drops processor-added extra and formatted data.
        return $record->with(channel: 'production', message: $message, context: $context, extra: []);
    }
}
