<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use STS\ZipStream\Exceptions\HandoffSaveFailedException;
use STS\ZipStream\Exceptions\HandoffUnavailableException;
use STS\ZipStream\Handoff\LocalDriver;
use STS\ZipStream\Handoff\ServiceDriver;
use STS\ZipStream\Handoff\Ticket;
use STS\ZipStream\ZipStreamServiceProvider;

class ServiceDriverTest extends TestCase
{
    protected array $history = [];

    protected MockHandler $mock;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://zips.test']);

        // Several tests fail the service twice in a row. ServicePauseTest covers pausing.
        config(['zipstream.handoff.retry_after' => 0]);

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));
    }

    protected function driver(): ServiceDriver
    {
        return $this->app->make(HandoffDriver::class);
    }

    protected function created(): Response
    {
        return new Response(201, [], json_encode(['id' => 'abc', 'size' => 999, 'sizes' => [5]]));
    }

    protected function connectError(string $message): ConnectException
    {
        return new ConnectException($message, new Request('POST', 'https://zips.test/zips'));
    }

    public function test_provider_resolves_the_service_driver()
    {
        $this->assertInstanceOf(ServiceDriver::class, $this->app->make(HandoffDriver::class));

        config(['zipstream.handoff.driver' => 'local']);
        $this->assertInstanceOf(LocalDriver::class, $this->app->make(HandoffDriver::class));
    }

    public function test_unknown_driver_message_lists_both_drivers()
    {
        config(['zipstream.handoff.driver' => 'rust']);

        try {
            $this->app->make(HandoffDriver::class);
            $this->fail('no exception');
        } catch (HandoffNotConfiguredException $e) {
            $this->assertStringContainsString("'local'", $e->getMessage());
            $this->assertStringContainsString("'service'", $e->getMessage());
        }
    }

    public function test_create_posts_to_the_service_and_returns_a_ticket()
    {
        $this->mock->append($this->created());

        $ticket = $this->driver()->create('{"v":1}', ['X-Zipstream-Signature' => 'sig']);

        $this->assertInstanceOf(Ticket::class, $ticket);
        $this->assertSame('abc', $ticket->id);
        $this->assertSame(999, $ticket->size);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://zips.test/zips', (string) $request->getUri());
        $this->assertSame('{"v":1}', (string) $request->getBody());
        $this->assertSame('sig', $request->getHeaderLine('X-Zipstream-Signature'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame(2, $this->history[0]['options']['connect_timeout']);
        $this->assertSame(30, $this->history[0]['options']['timeout']);
    }

    public function test_constructor_url_overrides_config()
    {
        $this->mock->append($this->created());

        (new ServiceDriver($this->app->make('zipstream.handoff.http'), 'https://big.test/'))->create('{"v":1}', []);

        $this->assertSame('https://big.test/zips', (string) $this->history[0]['request']->getUri());
    }

    public function test_trailing_slash_on_the_url_is_handled()
    {
        config(['zipstream.handoff.service.url' => 'https://zips.test/']);
        $this->mock->append($this->created());

        $this->driver()->create('{}', []);

        $this->assertSame('https://zips.test/zips', (string) $this->history[0]['request']->getUri());
    }

    public function test_save_has_no_reply_timeout_by_default()
    {
        $this->mock->append($this->created());

        $this->driver()->save('{}', []);

        $this->assertSame(0, $this->history[0]['options']['timeout']);
    }

    public function test_health_gets_the_service()
    {
        $this->mock->append(new Response(200, [], json_encode(['versions' => [1], 'build' => '1.2.0'])));

        $this->assertSame(['versions' => [1], 'build' => '1.2.0'], $this->driver()->health());
        $this->assertSame('GET', $this->history[0]['request']->getMethod());
        $this->assertSame('https://zips.test/health', (string) $this->history[0]['request']->getUri());
        $this->assertSame(5, $this->history[0]['options']['timeout']);
    }

    public function test_respond_redirects_to_the_service()
    {
        config(['zipstream.handoff.service.url' => 'https://zips.test/']);

        $response = $this->driver()->respond(new Ticket('abc', 999, [5]), new Builder());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://zips.test/zips/abc', $response->headers->get('Location'));
        ob_start();
        $response->sendContent();
        $this->assertSame('', ob_get_clean());
    }

    public function test_502_and_503_without_json_are_unavailable()
    {
        foreach ([502, 503] as $status) {
            foreach (['create', 'save'] as $method) {
                $this->mock->append(new Response($status, ['Content-Type' => 'text/html'], '<html>Bad Gateway</html>'));

                try {
                    $this->driver()->{$method}('{}', []);
                    $this->fail("no exception for {$status} on {$method}");
                } catch (HandoffUnavailableException $e) {
                    $this->assertFalse($e->misconfigured);
                    $this->assertStringContainsString((string) $status, $e->getMessage());
                    $this->assertStringContainsString('https://zips.test', $e->getMessage());
                }
            }
        }
    }

    public function test_504_is_unavailable_on_create_and_save_failed_on_save()
    {
        $this->mock->append(new Response(504, [], 'Gateway Time-out'), new Response(504, [], 'Gateway Time-out'));

        try {
            $this->driver()->create('{}', []);
            $this->fail('no exception on create');
        } catch (HandoffUnavailableException $e) {
            $this->assertFalse($e->misconfigured);
        }

        $this->expectException(HandoffSaveFailedException::class);
        $this->driver()->save('{}', []);
    }

    public function test_json_error_body_is_a_refusal()
    {
        $this->mock->append(new Response(502, [], json_encode(['error' => 'x', 'message' => 'y'])));

        try {
            $this->driver()->create('{}', []);
            $this->fail('no exception');
        } catch (HandoffRefusedException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('x', $e->errorCode);
        }
    }

    public function test_an_error_in_another_format_is_a_refusal()
    {
        $body = json_encode(['error' => ['code' => 503], 'message' => ['busy']]);
        $this->mock->append(new Response(503, [], $body));

        try {
            $this->driver()->create('{}', []);
            $this->fail('no exception');
        } catch (HandoffRefusedException $e) {
            $this->assertNull($e->errorCode);
            $this->assertStringContainsString($body, $e->getMessage());
        }
    }

    public function test_other_statuses_are_refusals()
    {
        $this->mock->append(new Response(401, [], json_encode(['error' => 'bad_signature', 'message' => 'nope'])), new Response(500, [], 'boom'));

        foreach (['bad_signature', null] as $code) {
            try {
                $this->driver()->create('{}', []);
                $this->fail('no exception');
            } catch (HandoffRefusedException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
    }

    public function test_dns_and_tls_failures_are_misconfigured()
    {
        $this->mock->append(
            $this->connectError('cURL error 6: Could not resolve host: zips.test (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)'),
            // Guzzle 7 raises a RequestException, not a ConnectException, for a bad certificate.
            new RequestException('cURL error 60: SSL certificate problem: unable to get local issuer certificate', new Request('POST', 'https://zips.test/zips')),
        );

        foreach (['6', '60'] as $errno) {
            try {
                $this->driver()->create('{}', []);
                $this->fail("no exception for errno {$errno}");
            } catch (HandoffUnavailableException $e) {
                $this->assertTrue($e->misconfigured);
                $this->assertStringContainsString("cURL error {$errno}", $e->getMessage());
                $this->assertStringContainsString('https://zips.test', $e->getMessage());
            }
        }
    }

    public function test_connect_failure_names_the_service()
    {
        $this->mock->append($this->connectError('cURL error 7: Failed to connect to zips.test port 443'));

        try {
            $this->driver()->create('{}', []);
            $this->fail('no exception');
        } catch (ConnectException $e) {
            $this->assertStringStartsWith("Can't connect to the hand-off service at https://zips.test: cURL error 7", $e->getMessage());
        }
    }
    public function test_a_redirect_is_a_refusal_that_names_the_target()
    {
        $this->mock->append(new Response(301, ['Location' => 'https://zips.test/zips']));

        try {
            $this->driver()->create('{}', []);
            $this->fail('no exception');
        } catch (HandoffRefusedException $e) {
            $this->assertSame(301, $e->status);
            $this->assertStringContainsString('redirected to https://zips.test/zips', $e->getMessage());
            $this->assertStringContainsString('ZIPSTREAM_HANDOFF_URL', $e->getMessage());
        }
        $this->assertCount(1, $this->history);
        $this->assertFalse($this->history[0]['options']['allow_redirects']);
    }

    public function test_health_that_is_not_the_server_is_unavailable()
    {
        $this->mock->append(new Response(502, [], '<html>Bad Gateway</html>'), new Response(200, [], '<html>Welcome</html>'));

        foreach (['502', '200'] as $status) {
            try {
                $this->driver()->health();
                $this->fail("no exception for {$status}");
            } catch (HandoffUnavailableException $e) {
                $this->assertFalse($e->misconfigured);
                $this->assertStringContainsString("https://zips.test answered {$status}", $e->getMessage());
            }
        }
    }

    // Handoff::save reads size_upload to tell a lost reply from a failed connect, so PHP never writes the file twice.
    public function test_connect_failure_after_sending_keeps_its_context()
    {
        if (!method_exists(ConnectException::class, 'getHandlerContext')) {
            $this->markTestSkipped('Guzzle 8 raises a NetworkException after sending instead.');
        }
        $this->mock->append(new ConnectException('cURL error 28: Operation timed out', new Request('POST', 'https://zips.test/zips'), null, ['errno' => 28, 'size_upload' => 512.0]));

        try {
            $this->driver()->save('{}', []);
            $this->fail('no exception');
        } catch (ConnectException $e) {
            $this->assertSame(512.0, $e->getHandlerContext()['size_upload']);
        }
    }
}
