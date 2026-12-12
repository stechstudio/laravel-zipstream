<?php

namespace STS\ZipStream\Contracts;

use STS\ZipStream\Builder;
use STS\ZipStream\Handoff\Ticket;
use Symfony\Component\HttpFoundation\StreamedResponse;

interface HandoffDriver
{
    /**
     * Send the signed list to the hand-off server.
     *
     * @throws \GuzzleHttp\Exception\ConnectException when the server can't be reached
     * @throws \STS\ZipStream\Exceptions\HandoffRefusedException when it answers with an error
     * @throws \STS\ZipStream\Exceptions\HandoffUnavailableException when a remote service is down or misconfigured
     */
    public function create(string $body, array $headers): Ticket;

    /**
     * Send a list with a save target. The server replies once the zip is written,
     * so this waits with no reply timeout unless save_timeout is set.
     *
     * @throws \GuzzleHttp\Exception\GuzzleException when the server can't be reached or the reply is lost
     * @throws \STS\ZipStream\Exceptions\HandoffRefusedException when it answers with an error
     * @throws \STS\ZipStream\Exceptions\HandoffUnavailableException when a remote service is down or misconfigured
     * @throws \STS\ZipStream\Exceptions\HandoffSaveFailedException when a remote service times out mid-save
     */
    public function save(string $body, array $headers): Ticket;

    /**
     * The server's GET /health reply: ['versions' => int[], 'build' => string].
     *
     * @throws \GuzzleHttp\Exception\GuzzleException when the server can't be reached
     */
    public function health(): array;

    /**
     * The response that passes the download to the server.
     */
    public function respond(Ticket $ticket, Builder $zip): StreamedResponse;
}
