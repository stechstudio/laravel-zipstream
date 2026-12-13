<?php

namespace STS\ZipStream\Exceptions;

use RuntimeException;

class HandoffRefusedException extends RuntimeException
{
    /** $size is the zip's size, which a target_too_large reply may give. */
    public function __construct(public int $status, public ?string $errorCode, string $message, public ?int $size = null)
    {
        parent::__construct("Hand-off server refused the zip ({$status}".($errorCode ? " {$errorCode}" : '')."): {$message}");
    }
}
