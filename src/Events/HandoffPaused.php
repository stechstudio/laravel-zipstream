<?php

namespace STS\ZipStream\Events;

/**
 * The hand-off service at $url couldn't be reached, so PHP builds every zip for the next $seconds.
 */
class HandoffPaused
{
    public function __construct(public string $url, public int $seconds, public string $error)
    {
    }
}
