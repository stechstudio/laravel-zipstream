<?php

namespace STS\ZipStream\Handoff;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LocalDriver implements HandoffDriver
{
    public function __construct(protected ClientInterface $http)
    {
    }

    public function create(string $body, array $headers): Ticket
    {
        return $this->post($body, $headers, $this->options());
    }

    public function save(string $body, array $headers): Ticket
    {
        return $this->post($body, $headers, ['timeout' => config('zipstream.handoff.save_timeout') ?? 0] + $this->options());
    }

    protected function post(string $body, array $headers, array $options): Ticket
    {
        try {
            $response = $this->http->request('POST', 'http://localhost/zips', $options + [
                'body' => $body,
                'headers' => $headers + ['Content-Type' => 'application/json'],
            ]);
        } catch (ConnectException $e) {
            // curl names "localhost port 80" even over a Unix socket, so say which socket.
            $socket = app(Server::class)->socket();
            throw new ConnectException("Can't connect to the hand-off server at {$socket}: {$e->getMessage()}", $e->getRequest(), $e, method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : []);
        }

        $status = $response->getStatusCode();
        $reply = json_decode((string) $response->getBody(), true);

        if ($status !== 201 || !is_array($reply) || !isset($reply['id'], $reply['size'], $reply['sizes'])) {
            throw new HandoffRefusedException(
                $status,
                is_array($reply) ? ($reply['error'] ?? null) : null,
                is_array($reply) ? ($reply['message'] ?? '') : substr((string) $response->getBody(), 0, 200)
            );
        }

        return new Ticket($reply['id'], $reply['size'], $reply['sizes'], $reply['cache'] ?? null);
    }

    public function health(): array
    {
        // /health answers at once, so a slow reply means a hung server.
        $response = $this->http->request('GET', 'http://localhost/health', ['timeout' => 5] + $this->options());

        return (array) json_decode((string) $response->getBody(), true);
    }

    public function respond(Ticket $ticket, Builder $zip): StreamedResponse
    {
        return new StreamedResponse(fn () => null, 200, [
            'X-Accel-Redirect' => rtrim(config('zipstream.handoff.local.internal_path'), '/').'/'.$ticket->id,
        ]);
    }

    protected function options(): array
    {
        return [
            'curl' => [CURLOPT_UNIX_SOCKET_PATH => app(Server::class)->socket()],
            'connect_timeout' => config('zipstream.handoff.timeout'),
            'timeout' => config('zipstream.handoff.reply_timeout'),
            'http_errors' => false,
        ];
    }
}
