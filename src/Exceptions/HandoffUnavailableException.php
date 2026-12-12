<?php

namespace STS\ZipStream\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The hand-off service didn't take the zip, so PHP does the work. $misconfigured means
 * a DNS or TLS failure: retrying won't help, so it's reported, not just logged.
 */
class HandoffUnavailableException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $misconfigured = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
