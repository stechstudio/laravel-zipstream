<?php

namespace STS\ZipStream\Console;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;
use STS\ZipStream\Contracts\HandoffDriver;

class HandoffCheckCommand extends Command
{
    protected $signature = 'zipstream:handoff-check';

    protected $description = 'Check that zip downloads reach the hand-off server, end to end';

    public function handle(): int
    {
        if (!config('zipstream.handoff.enabled')) {
            return $this->failed('Config: hand-off is disabled. Set ZIPSTREAM_HANDOFF_ENABLED=true.');
        }

        if (!config('zipstream.handoff.secret')) {
            return $this->failed('Config: set ZIPSTREAM_HANDOFF_SECRET to the secret in the server\'s config.json.');
        }

        $this->components->info('Config: enabled, key ['.config('zipstream.handoff.key').'], secret set.');

        $socket = app(\STS\ZipStream\Handoff\Server::class)->socket();

        try {
            $health = app(HandoffDriver::class)->health();
        } catch (GuzzleException $e) {
            return $this->failed("Server: can't reach the hand-off server at {$socket}. Is it running, and can PHP's user open the socket? ({$e->getMessage()})");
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

        if ($response->getStatusCode() !== 200) {
            return $this->failed("Download: {$url} returned {$response->getStatusCode()}.");
        }

        if (!$response->hasHeader('X-Zipstream-Server')) {
            return $this->failed('Download: the zip streamed from PHP, not the hand-off server. Check the nginx block and socket permissions.');
        }

        $this->components->info('Download: served by the hand-off server through nginx.');

        return self::SUCCESS;
    }

    protected function failed(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }
}
