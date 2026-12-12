<?php

namespace STS\ZipStream\Exceptions;

use RuntimeException;

class HandoffRefusedException extends RuntimeException
{
    public function __construct(public int $status, public ?string $errorCode, string $message)
    {
        parent::__construct("Hand-off server refused the zip ({$status}".($errorCode ? " {$errorCode}" : '')."): {$message}");
    }
}
