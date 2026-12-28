<?php

namespace App\Services;

use RuntimeException;

class PrivateStorageMutationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Private file storage is temporarily unavailable.');
    }
}
