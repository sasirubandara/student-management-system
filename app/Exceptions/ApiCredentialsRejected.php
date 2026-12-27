<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * Distinguish credential rejection from unrelated validation errors during token creation.
 */
final class ApiCredentialsRejected extends ValidationException {}
