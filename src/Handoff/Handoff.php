<?php

namespace STS\ZipStream\Handoff;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Psr\Http\Message\StreamInterface;
use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\FileContract;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Events\ZipHandedOff;
use STS\ZipStream\Events\ZipHandoffComplete;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use STS\ZipStream\Exceptions\HandoffSaveFailedException;
use STS\ZipStream\Exceptions\HandoffUnavailableException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Handoff
{
    /**
     * The secret shared with the server: ZIPSTREAM_HANDOFF_SECRET, or else a
     * key derived from APP_KEY. Derived, so the server's config.json never
     * holds the key that decrypts sessions and cookies. Empty if neither is set.
     */
    public static function secret(): string
    {
        if (($secret = (string) config('zipstream.handoff.secret')) !== '') {
            return $secret;
        }
        $key = (string) config('app.key');

        return $key === '' ? '' : hash_hmac('sha256', 'zipstream-handoff', $key);
    }

    /**
     * Every secret a server may sign a callback with: the main one, and each named server's own.
     */
    public static function secrets(): array
    {
        return array_values(array_unique(array_filter([
            self::secret(),
            // Skips a malformed server, which mustn't break the others' callbacks.
            ...array_map(fn ($server) => NamedServer::valid($server) ? (string) ($server['secret'] ?? '') : '', array_values(NamedServer::all())),
        ], fn (string $secret) => $secret !== '')));
    }

    /**
     * What's wrong with the service driver's settings, or null.
     */
    public static function serviceConfigProblem(): ?string
    {
        $url = (string) config('zipstream.handoff.service.url');

        // A secret derived from APP_KEY would differ per app, and the service needs to know it.
        if ($url === '' || (string) config('zipstream.handoff.secret') === '') {
            return 'The service hand-off driver needs ZIPSTREAM_HANDOFF_URL and ZIPSTREAM_HANDOFF_SECRET.';
        }

        $fallback = (string) config('zipstream.handoff.service.fallback_url');

        return self::urlProblem($url, 'ZIPSTREAM_HANDOFF_URL')
            ?? ($fallback === '' ? null : self::urlProblem($fallback, 'ZIPSTREAM_HANDOFF_FALLBACK_URL'));
    }

    public static function urlProblem(string $url, string $setting): ?string
    {
        $parts = parse_url($url) ?: [];

        if (!in_array($parts['scheme'] ?? null, ['http', 'https'], true) || empty($parts['host'])) {
            return "{$setting} must be a full URL such as https://zips.example.com, not {$url}.";
        }

        return null;
    }

    /**
     * The second service, for zips the first refuses for its own limits, or null.
     * Only the service driver has one.
     */
    public static function fallback(): ?ServiceDriver
    {
        $url = (string) config('zipstream.handoff.service.fallback_url');

        return config('zipstream.handoff.driver') === 'service' && $url !== ''
            ? new ServiceDriver(app('zipstream.handoff.http'), $url)
            : null;
    }

    /**
     * The driver for the server this zip asked for, and the fallback for zips it refuses.
     * A named server has no fallback: ZIPSTREAM_HANDOFF_FALLBACK_URL backs up the main one.
     *
     * @return array{HandoffDriver, ?HandoffDriver}
     */
    protected static function drivers(Builder $zip): array
    {
        return ($name = $zip->getHandoffServer()) === null
            ? [app(HandoffDriver::class), self::fallback()]
            : [NamedServer::find($name)->driver(), null];
    }

    /**
     * Pass the download to the hand-off server, or return null to stream it with PHP.
     */
    public static function respond(Builder $zip): ?StreamedResponse
    {
        if (!$request = self::prepare($zip, null, 'streaming')) {
            return null;
        }

        [$driver, $fallback] = self::drivers($zip);

        if (!$sent = self::create($driver, $request, $fallback)) {
            return null;
        }

        [$driver, $ticket] = $sent;

        Snapshot::store($ticket->id, $zip, $ticket->sizes);

        event(new ZipHandedOff($zip, $ticket->id, $ticket->size));

        return $driver->respond($ticket, $zip);
    }

    /**
     * The driver that took the download and its ticket, or null to stream with PHP.
     * A zip $driver refuses for its limits, or whose cache it would skip, goes to $fallback.
     */
    protected static function create(HandoffDriver $driver, array $request, ?HandoffDriver $fallback): ?array
    {
        try {
            $ticket = $driver->create(...$request);
        } catch (ConnectException $e) {
            Log::warning('zipstream: hand-off server unreachable, streaming with PHP', ['error' => $e->getMessage()]);

            return null;
        } catch (HandoffRefusedException $e) {
            if ($fallback && self::overLimit($e, $request[0])) {
                Log::info('zipstream: zip is over the hand-off server\'s limits, sending it to the fallback service', ['error' => $e->getMessage()]);

                return self::create($fallback, $request, null);
            }
            self::refused($e, 'streaming');

            return null;
        } catch (HandoffUnavailableException $e) {
            self::unavailable($e, 'streaming');

            return null;
        } catch (GuzzleException $e) {
            report($e);

            return null;
        }

        if ($fallback && self::cacheSkipped($ticket, $request[0])) {
            try {
                return [$fallback, $fallback->create(...$request)];
            } catch (GuzzleException|HandoffRefusedException|HandoffUnavailableException $e) {
                // A setup problem gets reported, as it would on any other path; a blip only logs.
                $blip = $e instanceof ConnectException
                    || ($e instanceof HandoffUnavailableException && !$e->misconfigured)
                    || ($e instanceof HandoffRefusedException && in_array($e->errorCode, ['too_large', 'target_too_large', 'size_unknown'], true));
                $blip
                    ? Log::warning('zipstream: the fallback service could not take the zip, downloading it without a cache', ['error' => $e->getMessage()])
                    : report($e);
            }
        }

        return [$driver, $ticket];
    }

    /**
     * Have the hand-off server write the zip to $output and return its size, or return
     * null to save it with PHP. Once the server has the request, a failure throws:
     * it may already be writing, so PHP mustn't write the same file.
     */
    public static function save(Builder $zip, FileContract|StreamInterface $output): ?int
    {
        if (!$request = self::prepare($zip, $output, 'saving')) {
            return null;
        }

        [$driver, $fallback] = self::drivers($zip);

        if (!$ticket = self::saveWith($driver, $request, $fallback)) {
            return null;
        }

        event(new ZipHandedOff($zip, $ticket->id, $ticket->size));

        self::complete($zip, $ticket->id, 'completed', $ticket->size, null, $ticket->cache);

        return $ticket->size;
    }

    /**
     * The ticket for a zip $driver saved, or null to save it with PHP. A zip $driver
     * refuses for its limits goes to $fallback.
     */
    protected static function saveWith(HandoffDriver $driver, array $request, ?HandoffDriver $fallback): ?Ticket
    {
        try {
            return $driver->save(...$request);
        } catch (ConnectException $e) {
            // Once the server has the list, it may be writing. Guzzle 7 reports a timeout or a
            // dropped connection after sending as a ConnectException too; Guzzle 8 raises a
            // NetworkException for those, which the last catch handles.
            if (method_exists($e, 'getHandlerContext') && ($e->getHandlerContext()['size_upload'] ?? 0) > 0) {
                throw new HandoffSaveFailedException("The hand-off server didn't finish saving the zip: {$e->getMessage()}", 0, $e);
            }
            Log::warning('zipstream: hand-off server unreachable, saving with PHP', ['error' => $e->getMessage()]);

            return null;
        } catch (HandoffRefusedException $e) {
            if ($fallback && self::overLimit($e, $request[0])) {
                Log::info('zipstream: zip is over the hand-off server\'s limits, sending it to the fallback service', ['error' => $e->getMessage()]);

                return self::saveWith($fallback, $request, null);
            }
            if (self::fitsTarget($e, $request[0])) {
                Log::warning('zipstream: zip is too large for the hand-off server to save, saving with PHP', ['error' => $e->getMessage()]);

                return null;
            }
            if (in_array($e->errorCode, ['target_too_large', 'save_failed'], true)) {
                throw new HandoffSaveFailedException($e->getMessage(), 0, $e);
            }
            self::refused($e, 'saving');

            return null;
        } catch (HandoffUnavailableException $e) {
            self::unavailable($e, 'saving');

            return null;
        } catch (GuzzleException $e) {
            throw new HandoffSaveFailedException("Lost the hand-off server while it saved the zip: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Whether $e refused the zip for the server's own limits, which another server may not have.
     */
    protected static function overLimit(HandoffRefusedException $e, string $body): bool
    {
        return $e->errorCode === 'too_large' || self::fitsTarget($e, $body);
    }

    /**
     * Whether the server took the download but said it would skip the cache for its own
     * upload limit, such as a Cloudflare Worker's 100 MiB, rather than the target's.
     */
    protected static function cacheSkipped(Ticket $ticket, string $body): bool
    {
        $cache = json_decode($body, true)['cache'] ?? null;

        if (($ticket->cache['status'] ?? null) !== 'failed' || !is_array($cache)) {
            return false;
        }

        return !isset($cache['max_size']) || $ticket->size <= $cache['max_size'];
    }

    /**
     * Whether a target_too_large refusal was the server's own upload limit, such as a
     * Cloudflare Worker's 100 MiB, rather than the target's. The server then wrote nothing,
     * and PHP can save the zip. Without a size in the reply, we can't tell.
     */
    protected static function fitsTarget(HandoffRefusedException $e, string $body): bool
    {
        if ($e->errorCode !== 'target_too_large' || $e->size === null) {
            return false;
        }
        $max = json_decode($body, true)['save']['max_size'] ?? null;

        return $max === null || $e->size <= $max;
    }

    /**
     * The signed request body and headers, or null when PHP should do the work.
     */
    protected static function prepare(Builder $zip, FileContract|StreamInterface|null $save, string $doing): ?array
    {
        if (!config('zipstream.handoff.enabled')) {
            return null;
        }

        $server = $zip->getHandoffServer() === null ? null : NamedServer::find($zip->getHandoffServer());

        // Listed but with no address: this server isn't set up yet, so PHP does its zips.
        if ($server?->url === '') {
            return null;
        }

        $problem = match (true) {
            $server !== null => $server->problem(),
            config('zipstream.handoff.driver') === 'service' => self::serviceConfigProblem(),
            default => null,
        };

        if ($problem) {
            throw new HandoffNotConfiguredException("{$problem} Or set ZIPSTREAM_HANDOFF_ENABLED=false.");
        }

        $secret = $server ? $server->secret : self::secret();

        if ($secret === '') {
            throw new HandoffNotConfiguredException('Set APP_KEY or ZIPSTREAM_HANDOFF_SECRET to use handoff(), or set ZIPSTREAM_HANDOFF_ENABLED=false.');
        }

        if ($reason = ListBuilder::oversized($zip)) {
            return self::unsendable($reason, $doing);
        }

        $files = ListBuilder::files($zip);

        if ($problems = ListBuilder::problems($zip, $files, $save)) {
            throw new HandoffNotSupportedException($problems);
        }

        // problems() has ruled out a save output that isn't a HandoffTarget.
        $list = ListBuilder::build($zip, $server ? $server->key : (string) config('zipstream.handoff.key'), self::callbackUrl(), $files, $save);

        if ($reason = ListBuilder::unsendable($list)) {
            return self::unsendable($reason, $doing);
        }

        $body = json_encode($list, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [$body, Signature::headers($secret, $body)];
    }

    protected static function unsendable(string $reason, string $doing): ?array
    {
        Log::warning("zipstream: zip cannot be handed off, {$doing} with PHP", ['reason' => $reason]);

        return null;
    }

    protected static function unavailable(HandoffUnavailableException $e, string $doing): void
    {
        if ($e->misconfigured) {
            report($e);
        } else {
            Log::warning("zipstream: hand-off service unavailable, {$doing} with PHP", ['error' => $e->getMessage()]);
        }
    }

    protected static function refused(HandoffRefusedException $e, string $doing): void
    {
        if ($e->errorCode === 'size_unknown') {
            Log::warning("zipstream: hand-off server could not find a file size, {$doing} with PHP", ['error' => $e->getMessage()]);
        } elseif ($e->errorCode === 'too_large') {
            Log::warning("zipstream: zip is over the hand-off server's limits, {$doing} with PHP", ['error' => $e->getMessage()]);
        } else {
            report($e);
        }
    }

    /**
     * Report how a handed-off zip ended. $cache is the server's ['status', 'error'] when the zip had one.
     */
    public static function complete(Builder $zip, string $id, string $status, int $bytes, ?string $error = null, ?array $cache = null): void
    {
        if (($cache['status'] ?? null) === 'failed') {
            Log::warning('zipstream: hand-off cache failed', ['id' => $id, 'error' => $cache['error'] ?? null]);
        }

        event(new ZipHandoffComplete($zip, $id, $status, $bytes, $error, $cache['status'] ?? null, $cache['error'] ?? null));
    }

    protected static function callbackUrl(): string
    {
        if ($url = config('zipstream.handoff.callback_url')) {
            return $url;
        }

        // Routes cached by a release that only added it while handoff was on don't have it.
        if (!Route::has('zipstream.handoff.callback')) {
            throw new HandoffNotConfiguredException('Handoff is on, but its callback route is missing. Rebuild the route cache with php artisan optimize.');
        }

        return route('zipstream.handoff.callback');
    }
}
