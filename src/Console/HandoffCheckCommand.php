<?php

namespace STS\ZipStream\Console;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use STS\ZipStream\Exceptions\HandoffUnavailableException;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Handoff\NamedServer;
use STS\ZipStream\Handoff\Server;
use STS\ZipStream\Handoff\Signature;

class HandoffCheckCommand extends Command
{
    protected $signature = 'zipstream:handoff-check
        {--server= : Check this server from zipstream.handoff.servers, instead of the main one}';

    protected $description = 'Check that zip downloads reach the hand-off server, end to end';

    public function handle(Server $server): int
    {
        if (($name = $this->option('server')) !== null) {
            return $this->checkNamed($server, $name);
        }

        $result = $this->checkMain($server);

        if ($names = array_keys(NamedServer::all())) {
            $this->line('  This checked the main server. Check each of the others with --server: '.implode(', ', $names).'.');
        }

        return $result;
    }

    protected function checkNamed(Server $server, string $name): int
    {
        if (!config('zipstream.handoff.enabled')) {
            return $this->failed('Config: hand-off is disabled. Set ZIPSTREAM_HANDOFF_ENABLED=true.');
        }

        try {
            $named = NamedServer::find($name);
        } catch (HandoffNotConfiguredException $e) {
            return $this->failed("Config: {$e->getMessage()}");
        }

        if ($named->url === '') {
            return $this->failed("Config: the [{$name}] server has no url, so PHP builds its zips.");
        }

        if ($problem = $named->problem()) {
            return $this->failed("Config: the [{$name}] server isn't set up.", [$problem]);
        }

        return $this->checkService($server, $named->driver(), $named->url, $named->key, $name);
    }

    protected function checkMain(Server $server): int
    {
        $service = config('zipstream.handoff.driver') === 'service';

        if (!$service) {
            $this->versions($server);
        }

        if (!config('zipstream.handoff.enabled')) {
            return $this->failed('Config: hand-off is disabled. Set ZIPSTREAM_HANDOFF_ENABLED=true.');
        }

        if ($service) {
            if ($problem = Handoff::serviceConfigProblem()) {
                return $this->failed('Config: the service driver isn\'t set up.', [
                    $problem,
                    'ZIPSTREAM_HANDOFF_SECRET is this app\'s secret in the service\'s config.json.',
                ]);
            }

            $result = $this->checkService(
                $server,
                app(HandoffDriver::class),
                rtrim((string) config('zipstream.handoff.service.url'), '/'),
                (string) config('zipstream.handoff.key'),
            );

            return $result === self::SUCCESS ? $this->checkFallback() : $result;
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

    /**
     * A service: it answers, the app redirects to it, and it sends the zip. $name is a named server's.
     */
    protected function checkService(Server $server, HandoffDriver $driver, string $url, string $key, ?string $name = null): int
    {
        $this->components->info("Config: enabled, service driver at {$url}, key [{$key}].");

        try {
            $health = $driver->health();
        } catch (GuzzleException|HandoffUnavailableException $e) {
            return $this->failed("Server: can't reach {$url}.", [
                $e->getMessage(),
                'Check that the service box is up, that its nginx passes requests to the server, and that its certificate is valid.',
            ]);
        }

        if (!in_array(1, $health['versions'] ?? [], true)) {
            return $this->failed('Server: it does not accept protocol version 1. Upgrade zipstream-server.');
        }

        $build = ltrim((string) ($health['build'] ?? 'unknown'), 'v');
        $wanted = $server->version();

        $this->components->info("Server: running build [{$build}] at {$url}.");

        // Older builds speak the same protocol, so one only warns.
        // zipstream-worker versions apart from zipstream-server, so its builds aren't compared.
        if (version_compare($build, $wanted, '<') && !str_starts_with($build, 'worker-')) {
            $this->components->warn("Server: this app was tested with build {$wanted}.");
            $this->line('  Upgrade the service to it when you can.');
        }

        $check = URL::temporarySignedRoute('zipstream.handoff.check', now()->addMinute(), $name === null ? [] : ['server' => $name]);
        $http = app('zipstream.handoff.http');

        try {
            $response = $http->request('GET', $check, ['http_errors' => false, 'timeout' => 30, 'allow_redirects' => false]);
        } catch (GuzzleException $e) {
            return $this->failed("Download: can't reach {$check}. Check APP_URL. ({$e->getMessage()})");
        }

        $status = $response->getStatusCode();

        if ($status === 200) {
            return $this->failed('Download: the zip streamed from PHP, not the service.', [
                "The app answered 200 instead of redirecting. Check the app's log for why hand-off fell back to PHP.",
            ]);
        }

        if ($status !== 302) {
            return $this->failed("Download: {$check} returned {$status}.");
        }

        $location = $response->getHeaderLine('Location');

        if (!str_starts_with($location, $url.'/zips/')) {
            return $this->failed('Download: the app redirected somewhere other than the service.', [
                "It sent the browser to {$location}, not to {$url}/zips/.",
            ]);
        }

        try {
            $download = $http->request('GET', $location, ['http_errors' => false, 'timeout' => 30]);
        } catch (GuzzleException $e) {
            return $this->failed("Download: can't download from {$url}.", [$e->getMessage()]);
        }

        if ($download->getStatusCode() !== 200) {
            return $this->failed("Download: the service answered {$download->getStatusCode()}.", ["For {$location}."]);
        }

        if (!$download->hasHeader('X-Zipstream-Server')) {
            return $this->failed('Download: the reply did not come from the zipstream server.', [
                "Check that nginx on the service box passes {$url} to the server.",
            ]);
        }

        $this->components->info('Download: the app redirected to the service, and the service sent the zip.');

        return self::SUCCESS;
    }

    /**
     * Check that the fallback service answers and takes a list signed with this app's key
     * and secret. The check route's tiny zip always goes to the primary, so nothing downloads.
     */
    protected function checkFallback(): int
    {
        if (!$fallback = Handoff::fallback()) {
            return self::SUCCESS;
        }

        $url = rtrim((string) config('zipstream.handoff.service.fallback_url'), '/');

        try {
            $health = $fallback->health();
        } catch (GuzzleException|HandoffUnavailableException $e) {
            return $this->failed("Fallback: can't reach {$url}.", [$e->getMessage()]);
        }

        if (!in_array(1, $health['versions'] ?? [], true)) {
            return $this->failed('Fallback: it does not accept protocol version 1. Upgrade zipstream-server.');
        }

        $body = json_encode(['v' => 1, 'key' => (string) config('zipstream.handoff.key'), 'files' => []], JSON_UNESCAPED_SLASHES);

        try {
            $fallback->create($body, Signature::headers(Handoff::secret(), $body));
        } catch (HandoffRefusedException $e) {
            return $this->failed("Fallback: {$url} refused a signed list.", [
                $e->getMessage(),
                'Give the fallback service the same key and secret as this app uses for the primary.',
            ]);
        } catch (GuzzleException|HandoffUnavailableException $e) {
            return $this->failed("Fallback: can't reach {$url}.", [$e->getMessage()]);
        }

        $this->components->info("Fallback: {$url} answered and accepted a signed list.");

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
