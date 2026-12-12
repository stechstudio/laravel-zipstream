<?php

namespace STS\ZipStream\Contracts;

interface HandoffTarget
{
    /**
     * Where the hand-off server writes the zip: exactly one of
     * ['path' => string] or ['url' => string, 'headers' => array, 'max_size' => int],
     * where url takes an HTTP PUT. max_size is optional with path.
     */
    public function toHandoffTarget(): array;
}
