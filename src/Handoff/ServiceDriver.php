<?php

namespace STS\ZipStream\Handoff;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\ResponseInterface;
use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Events\HandoffPaused;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use STS\ZipStream\Exceptions\HandoffSaveFailedException;
use STS\ZipStream\Exceptions\HandoffUnavailableException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A zipstream server on another box, reached over HTTPS. The visitor is redirected to it.
 */
class ServiceDriver implements HandoffDriver
{
    use ParsesReplies;

    /**
     * curl errors that mean DNS or TLS is wrong: a setup problem worth reporting, not a blip.
     * 6 can't resolve host, 35 TLS handshake, 51/60/83/90/91 certificate checks,
     * 58 client certificate, 77 CA bundle.
     */
    protected const MISCONFIGURED = [6, 35, 51, 58, 60, 77, 83, 90, 91];

    /** $baseUrl is the service's address; null means ZIPSTREAM_HANDOFF_URL. $name is a named server's. */
    public function __construct(protected ClientInterface $http, protected ?string $baseUrl = null, protected ?string $name = null)
    {
    }

    public function create(string $body, array $headers): Ticket
    {
        return $this->post($body, $headers, $this->options(), false);
    }

    public function save(string $body, array $headers): Ticket
    {
        return $this->post($body, $headers, ['timeout' => config('zipstream.handoff.save_timeout') ?? 0] + $this->options(), true);
    }

    protected function post(string $body, array $headers, array $options, bool $saving): Ticket
    {
        if ($this->retryAfter() > 0 && Cache::has($this->pauseKey())) {
            throw new HandoffUnavailableException("The hand-off service at {$this->url()} failed less than {$this->retryAfter()} seconds ago, so this zip skipped it.");
        }

        try {
            $response = $this->http->request('POST', $this->url().'/zips', $options + [
                'body' => $body,
                'headers' => $headers + ['Content-Type' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            $failure = $this->classify($e);

            // A big save can time out on a healthy service, so only one that never got the list pauses it.
            if (!$saving || $failure instanceof HandoffUnavailableException || $this->neverSent($failure)) {
                $this->pause($failure);
            }

            throw $failure;
        }

        // Following a redirect would replay the signed list, or turn the POST into a GET.
        if ($this->redirected($response)) {
            throw new HandoffRefusedException($response->getStatusCode(), null, "the service URL redirected to {$response->getHeaderLine('Location')}; set ".($this->baseUrl === null ? 'ZIPSTREAM_HANDOFF_URL' : 'its URL in your config').' to that');
        }

        if ($this->fromProxy($response)) {
            $status = $response->getStatusCode();

            // A 504 on save means nginx gave up waiting, but the server may still be writing.
            if ($saving && $status === 504) {
                throw new HandoffSaveFailedException("The hand-off service at {$this->url()} timed out (504) while saving the zip. It may still be writing it.");
            }

            $this->pause($failure = new HandoffUnavailableException("The hand-off service at {$this->url()} answered {$status}."));

            throw $failure;
        }

        return $this->ticket($response);
    }

    public function health(): array
    {
        try {
            $response = $this->http->request('GET', $this->url().'/health', ['timeout' => 5] + $this->options());
        } catch (GuzzleException $e) {
            throw $this->classify($e);
        }

        $status = $response->getStatusCode();
        $health = json_decode((string) $response->getBody(), true);

        if ($status !== 200 || !is_array($health) || !is_array($health['versions'] ?? null)) {
            $where = $this->redirected($response) ? " (a redirect to {$response->getHeaderLine('Location')})" : '';

            throw new HandoffUnavailableException("The hand-off service at {$this->url()} answered {$status}{$where}, not a zipstream server's health reply.");
        }

        // One that doesn't speak this package's protocol can't take zips yet.
        if (in_array(ListBuilder::VERSION, $health['versions'], true)) {
            Cache::forget($this->pauseKey());
        }

        return $health;
    }

    /**
     * Whether the connection failed before any of the list was sent. Guzzle 7 also raises a
     * ConnectException for a timeout or dropped connection after sending.
     */
    protected function neverSent(\Throwable $e): bool
    {
        return $e instanceof ConnectException
            && (!method_exists($e, 'getHandlerContext') || ($e->getHandlerContext()['size_upload'] ?? 0) == 0);
    }

    /**
     * Skip this service for a while, so an outage doesn't make every visitor wait for it.
     * The event fires once per pause: add() is false when another request got here first.
     */
    protected function pause(\Throwable $failure): void
    {
        if (Cache::add($this->pauseKey(), true, $this->retryAfter())) {
            // A listener that can't send its alert mustn't cost the visitor their download.
            rescue(fn () => event(new HandoffPaused($this->url(), $this->retryAfter(), $failure->getMessage(), $this->name)));
        }
    }

    protected function pauseKey(): string
    {
        return 'zipstream:handoff:paused:'.sha1($this->url());
    }

    protected function retryAfter(): int
    {
        // A config file published before this setting existed doesn't have it.
        return (int) config('zipstream.handoff.retry_after', 60);
    }

    public function respond(Ticket $ticket, Builder $zip): StreamedResponse
    {
        return new StreamedResponse(fn () => null, 302, [
            'Location' => $this->url().'/zips/'.$ticket->id,
        ]);
    }

    protected function redirected(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
    }

    /**
     * A 502, 503 or 504 that the server itself didn't write: nginx couldn't reach it.
     */
    protected function fromProxy(ResponseInterface $response): bool
    {
        if (!in_array($response->getStatusCode(), [502, 503, 504], true)) {
            return false;
        }
        $reply = json_decode((string) $response->getBody(), true);

        return !is_array($reply) || !isset($reply['error']);
    }

    /**
     * Read the curl error number from the message, which both Guzzle 7 and 8 include.
     */
    protected function classify(GuzzleException $e): \Throwable
    {
        if (preg_match('/cURL error (\d+):/', $e->getMessage(), $m) && in_array((int) $m[1], self::MISCONFIGURED, true)) {
            return new HandoffUnavailableException("Can't reach the hand-off service at {$this->url()}: {$e->getMessage()}", true, $e);
        }

        if ($e instanceof ConnectException) {
            return new ConnectException("Can't connect to the hand-off service at {$this->url()}: {$e->getMessage()}", $e->getRequest(), $e, method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : []);
        }

        return $e;
    }

    protected function url(): string
    {
        return rtrim((string) ($this->baseUrl ?? config('zipstream.handoff.service.url')), '/');
    }

    protected function options(): array
    {
        return [
            'connect_timeout' => config('zipstream.handoff.timeout'),
            'timeout' => config('zipstream.handoff.reply_timeout'),
            'http_errors' => false,
            'allow_redirects' => false,
        ];
    }
}
