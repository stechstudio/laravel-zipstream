<?php

namespace STS\ZipStream\Events;

use STS\ZipStream\Builder;

class ZipHandedOff
{
    public function __construct(public Builder $builder, public string $id, public int $size)
    {
    }
}
