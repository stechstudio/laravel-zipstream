<?php

namespace STS\ZipStream\Handoff;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;
use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Events\ZipHandedOff;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Handoff
{
    /**
     * Pass the download to the hand-off server, or return null to stream it with PHP.
     */
    public static function respond(Builder $zip): ?StreamedResponse
    {
        if (!config('zipstream.handoff.enabled')) {
            return null;
        }

        $secret = (string) config('zipstream.handoff.secret');

        if ($secret === '') {
            throw new HandoffNotConfiguredException('Set ZIPSTREAM_HANDOFF_SECRET to use handoff(), or set ZIPSTREAM_HANDOFF_ENABLED=false.');
        }

        $files = ListBuilder::files($zip);

        if ($problems = ListBuilder::problems($zip, $files)) {
            throw new HandoffNotSupportedException($problems);
        }

        $list = ListBuilder::build($zip, (string) config('zipstream.handoff.key'), self::callbackUrl(), $files);

        if ($reason = ListBuilder::unsendable($list)) {
            Log::warning('zipstream: zip cannot be handed off, streaming with PHP', ['reason' => $reason]);

            return null;
        }

        $driver = app(HandoffDriver::class);

        $body = json_encode($list, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            $ticket = $driver->create($body, Signature::headers($secret, $body));
        } catch (ConnectException $e) {
            Log::warning('zipstream: hand-off server unreachable, streaming with PHP', ['error' => $e->getMessage()]);

            return null;
        } catch (HandoffRefusedException $e) {
            if ($e->errorCode === 'size_unknown') {
                Log::warning('zipstream: hand-off server could not find a file size, streaming with PHP', ['error' => $e->getMessage()]);
            } else {
                report($e);
            }

            return null;
        } catch (GuzzleException $e) {
            report($e);

            return null;
        }

        Snapshot::store($ticket->id, $zip, $ticket->sizes);

        event(new ZipHandedOff($zip, $ticket->id, $ticket->size));

        return $driver->respond($ticket, $zip);
    }

    protected static function callbackUrl(): string
    {
        return config('zipstream.handoff.callback_url') ?? route('zipstream.handoff.callback');
    }
}
