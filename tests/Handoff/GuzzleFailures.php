<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;

/** Guzzle 7 and 8 raise different exceptions for the same failed request. */
trait GuzzleFailures
{
    /**
     * What the installed Guzzle raises when curl fails before the request goes out.
     */
    protected function notSent(string $message, int $errno): ConnectException
    {
        if ($errno === 28 && class_exists(ConnectTimeoutException::class)) {
            return new ConnectTimeoutException($message, new Request('POST', '/zips'));
        }

        return new ConnectException($message, new Request('POST', '/zips'), null, ['errno' => $errno, 'size_upload' => 0.0]);
    }

    /**
     * What the installed Guzzle raises when curl fails after the request went out. Guzzle 7
     * raises a ConnectException that says so only in its curl details.
     */
    protected function afterSending(string $message, int $errno): TransferException
    {
        if (class_exists(NetworkException::class)) {
            return $errno === 28
                ? new NetworkTimeoutException($message, new Request('POST', '/zips'))
                : new NetworkException($message, new Request('POST', '/zips'));
        }

        return new ConnectException($message, new Request('POST', '/zips'), null, ['errno' => $errno, 'size_upload' => 512.0]);
    }
}
