<?php

namespace STS\ZipStream\Console;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Handoff\Server;

class HandoffCheckCommand extends Command
{
    protected $signature = 'zipstream:handoff-check';

    protected $description = 'Check that zip downloads reach the hand-off server, end to end';

    public function handle(Server $server): int
    {
        $this->versions($server);

        if (!config('zipstream.handoff.enabled')) {
            return $this->failed('Config: hand-off is disabled. Set ZIPSTREAM_HANDOFF_ENABLED=true.');
        }

        if (Handoff::secret() === '') {
            return $this->failed('Config: set APP_KEY or ZIPSTREAM_HANDOFF_SECRET.');
        }

        $this->components->info('Config: enabled, key ['.config('zipstream.handoff.key').'], secret '
            .(config('zipstream.handoff.secret') ? 'set.' : 'derived from APP_KEY.'));

        $socket = $server->socket();

        try {
            $health = app(HandoffDriver::class)->health();
        } catch (GuzzleException $e) {
            return file_exists($socket)
                ? $this->failed("Server: PHP can't connect to {$socket}.", [
                    $e->getMessage(),
                    'Check that the daemon running php artisan zipstream:serve is up, and that PHP\'s user can open the socket.',
                    ...$this->describeSocket($socket),
                ])
                : $this->failed("Server: The server isn't running: there's no socket at {$socket}.", [
                    'Start it with php artisan zipstream:serve under a daemon (a Ploi daemon, supervisor or systemd).',
                ]);
        }

        if (!in_array(1, $health['versions'] ?? [], true)) {
            return $this->failed('Server: it does not accept protocol version 1. Upgrade zipstream-server.');
        }

        $this->components->info('Server: running build ['.($health['build'] ?? 'unknown')."] at {$socket}.");

        $url = URL::temporarySignedRoute('zipstream.handoff.check', now()->addMinute());

        try {
            $response = app('zipstream.handoff.http')->request('GET', $url, [
                'http_errors' => false,
                'timeout' => 30,
            ]);
        } catch (GuzzleException $e) {
            return $this->failed("Download: can't reach {$url}. Check APP_URL. ({$e->getMessage()})");
        }

        // PHP reached the server, so a 502 means nginx couldn't: almost always socket permissions.
        if ($response->getStatusCode() === 502) {
            return $this->failed("Download: nginx couldn't open the socket, so customers get a 502.", $this->describeSocket($socket));
        }

        if ($response->getStatusCode() !== 200) {
            return $this->failed("Download: {$url} returned {$response->getStatusCode()}.");
        }

        if (!$response->hasHeader('X-Zipstream-Server')) {
            return $this->failed('Download: the zip streamed from PHP, not the hand-off server.', [
                "Check that the site's nginx config has the location block from php artisan zipstream:install.",
                ...$this->describeSocket($socket),
            ]);
        }

        $this->components->info('Download: served by the hand-off server through nginx.');

        return self::SUCCESS;
    }

    protected function versions(Server $server): void
    {
        $installed = $server->installedVersion();
        $wanted = $server->version();

        match (true) {
            $installed === null => $this->components->warn("Version: zipstream-server is not installed. Run php artisan zipstream:install."),
            $installed !== $wanted => $this->components->warn("Version: installed {$installed}, but this app wants {$wanted}. Run php artisan zipstream:install."),
            default => $this->components->info("Version: installed {$installed}, and this app wants {$wanted}."),
        };
    }

    /** Why nginx might not open the socket: its owner, group and mode, and any folder on the way nginx can't enter. */
    protected function describeSocket(string $socket): array
    {
        if (!file_exists($socket)) {
            return ["There's no socket at {$socket}."];
        }

        $lines = [
            sprintf('The socket %s has %s.', $socket, $this->ownership($socket)),
            'Check which user nginx runs as: it has to be the owner, or in the group with the mode allowing it (0660), or set ZIPSTREAM_HANDOFF_SOCKET_MODE, then run php artisan zipstream:reload.',
        ];

        if ($folder = $this->closedFolder(dirname($socket))) {
            $lines[] = sprintf('nginx also has to enter %s, which has %s. Other users can\'t enter it.', $folder, $this->ownership($folder));
        }

        return $lines;
    }

    /** The first folder from / down to $dir that other users can't pass through. */
    protected function closedFolder(string $dir): ?string
    {
        $path = '';

        foreach (array_filter(explode('/', realpath($dir) ?: $dir), 'strlen') as $part) {
            $path .= '/'.$part;

            if ((fileperms($path) & 0001) === 0) {
                return $path;
            }
        }

        return null;
    }

    protected function ownership(string $path): string
    {
        $owner = fileowner($path);
        $group = filegroup($path);

        return sprintf(
            'owner %s, group %s, mode %04o',
            function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? $owner) : $owner,
            function_exists('posix_getgrgid') ? (posix_getgrgid($group)['name'] ?? $group) : $group,
            fileperms($path) & 07777,
        );
    }

    /** The error in a box, then the details as plain lines, which the box would wrap. */
    protected function failed(string $message, array $details = []): int
    {
        $this->components->error($message);

        foreach ($details as $line) {
            $this->line('  '.$line);
        }

        return self::FAILURE;
    }
}
