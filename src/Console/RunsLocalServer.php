<?php

namespace STS\ZipStream\Console;

/**
 * For the commands that install and run the server on this box, which the service driver doesn't use.
 */
trait RunsLocalServer
{
    /** Print why the command doesn't apply, and return true, when the service driver is set. */
    protected function usesService(): bool
    {
        if (config('zipstream.handoff.driver') !== 'service') {
            return false;
        }

        $this->components->error("{$this->getName()} runs the hand-off server on this box, but the service driver uses a server on another box.");
        $this->line('  Run php artisan zipstream:handoff-check to check the service instead.');

        return true;
    }
}
