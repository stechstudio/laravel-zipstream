<?php

namespace STS\ZipStream\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use STS\ZipStream\Handoff\Server;

class StatusCommand extends Command
{
    use RunsLocalServer;

    protected $signature = 'zipstream:status';

    protected $description = 'Show the hand-off server\'s installed and running versions';

    public function handle(Server $server): int
    {
        if ($this->usesService()) {
            return self::FAILURE;
        }

        $health = $server->health();
        $started = $server->parseTime((string) ($health['started_at'] ?? ''));

        $this->components->twoColumnDetail('Installed', $server->installedVersion() ?? 'none');
        $this->components->twoColumnDetail('Pinned by this app', $server->version());
        $this->components->twoColumnDetail('Socket', $server->socket());

        if ($health === null) {
            $this->error("zipstream-server isn't running. Start it with php artisan zipstream:serve.");

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Running', (string) ($health['build'] ?? 'unknown'));
        $this->components->twoColumnDetail('Started', $started ? Carbon::createFromTimestamp($started)->diffForHumans() : 'unknown');
        $draining = $server->drainingDownloads();
        $active = isset($health['active']) ? (string) ($health['active'] + $draining) : 'unknown';
        $this->components->twoColumnDetail('Downloads in progress', $draining
            ? "{$active} ({$draining} finishing on servers from before a reload or restart)"
            : $active);

        return self::SUCCESS;
    }
}
