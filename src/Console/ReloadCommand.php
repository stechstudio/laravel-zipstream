<?php

namespace STS\ZipStream\Console;

use Illuminate\Console\Command;
use STS\ZipStream\Handoff\Server;

class ReloadCommand extends Command
{
    use RunsLocalServer;

    protected $signature = 'zipstream:reload';

    protected $description = 'Switch the running hand-off server to the installed version and current config, without dropping downloads';

    public function handle(Server $server): int
    {
        if ($this->usesService()) {
            return self::FAILURE;
        }

        if (($health = $server->health()) === null) {
            $this->error("zipstream-server isn't running. Start it with php artisan zipstream:serve.");

            return self::FAILURE;
        }

        if (!$server->reload()) {
            $this->warn("zipstream-server didn't reload within 15 seconds; {$health['build']} is still serving. Check the daemon's log.");

            return self::FAILURE;
        }

        $this->info("Reloaded zipstream-server to {$server->installedVersion()}.");

        return self::SUCCESS;
    }
}
