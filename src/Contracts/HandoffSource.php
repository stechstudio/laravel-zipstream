<?php

namespace STS\ZipStream\Contracts;

interface HandoffSource
{
    /**
     * Where the hand-off server reads this file from: exactly one of
     * ['url' => string], ['path' => string] or ['data' => string] (raw bytes).
     */
    public function toHandoffSource(): array;
}
