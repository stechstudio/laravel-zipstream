<?php

namespace STS\ZipStream\Handoff;

class Ticket
{
    public function __construct(public string $id, public int $size, public array $sizes)
    {
    }
}
