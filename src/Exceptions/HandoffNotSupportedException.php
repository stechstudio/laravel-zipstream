<?php

namespace STS\ZipStream\Exceptions;

use RuntimeException;

class HandoffNotSupportedException extends RuntimeException
{
    public function __construct(public array $problems)
    {
        parent::__construct(implode('; ', $problems));
    }
}
