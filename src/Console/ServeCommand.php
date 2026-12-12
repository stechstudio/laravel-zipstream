<?php

namespace STS\ZipStream\Console;

use Illuminate\Console\Command;
use RuntimeException;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Handoff\Server;

class ServeCommand extends Command
{
    use RunsLocalServer;

    protected $signature = 'zipstream:serve';

    protected $description = 'Run the hand-off server: point a daemon (supervisor, Ploi, systemd) at this command';

    public function handle(Server $server): int
    {
        if ($this->usesService()) {
            return self::FAILURE;
        }

        if (!config('zipstream.handoff.enabled')) {
            return $this->failed('Hand-off is disabled. Set ZIPSTREAM_HANDOFF_ENABLED=true.');
        }
        if (Handoff::secret() === '') {
            return $this->failed('Set APP_KEY (php artisan key:generate) or ZIPSTREAM_HANDOFF_SECRET first.');
        }
        if (!is_link($server->currentLink())) {
            return $this->failed('zipstream-server isn\'t installed. Run php artisan zipstream:install first.');
        }

        // sun_path holds 104 bytes on macOS and 108 on Linux, including the closing NUL.
        if (strlen($server->socket()) > (PHP_OS_FAMILY === 'Darwin' ? 103 : 107)) {
            return $this->failed("The socket path {$server->socket()} is too long for a Unix socket. Set ZIPSTREAM_HANDOFF_SOCKET to a shorter path.");
        }

        try {
            $server->writeConfig();
            // The link, not the file it points to: the server starts each new
            // worker from this path, so an upgrade swaps in the new binary.
            $server->exec($server->currentLink(), ['-config', $server->configPath()]);
        } catch (RuntimeException $e) {
            return $this->failed($e->getMessage());
        }

        return self::SUCCESS;
    }

    protected function failed(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
