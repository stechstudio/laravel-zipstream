<?php

namespace STS\ZipStream\Events;

use STS\ZipStream\Builder;

class ZipHandoffComplete
{
    /**
     * The Builder is rebuilt from the hand-off snapshot. Read its name, meta, fingerprint
     * and file list; its files can't be read again.
     */
    public function __construct(
        public Builder $builder,
        public string $id,
        public string $status,
        public int $bytes,
        public ?string $error = null,
    ) {
    }
}
