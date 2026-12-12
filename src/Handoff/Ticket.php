<?php

namespace STS\ZipStream\Handoff;

class Ticket
{
    /** $cache is the server's ['status', 'error'] for a save that also cached. */
    public function __construct(public string $id, public int $size, public array $sizes, public ?array $cache = null)
    {
    }
}
