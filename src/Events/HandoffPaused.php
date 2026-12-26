<?php

namespace STS\ZipStream\Events;

/**
 * The hand-off service at $url couldn't be reached, so PHP builds its zips for the next $seconds.
 * $server is its name in zipstream.handoff.servers, or null for the main service and its fallback.
 */
class HandoffPaused
{
    public function __construct(public string $url, public int $seconds, public string $error, public ?string $server = null)
    {
    }
}
