<?php

namespace App\Exceptions\ThunderBot;

use Exception;

/**
 * UddoktaPay transport / API errors.
 *
 * The message is safe to surface to clients and to write to logs —
 * it never contains the API key.
 */
class UddoktaPayException extends Exception {}
