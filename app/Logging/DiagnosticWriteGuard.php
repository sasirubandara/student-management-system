<?php

namespace App\Logging;

final class DiagnosticWriteGuard
{
    private bool $active = false;

    public function enter(): bool
    {
        if ($this->active) {
            return false;
        }

        return $this->active = true;
    }

    public function leave(): void
    {
        $this->active = false;
    }
}
