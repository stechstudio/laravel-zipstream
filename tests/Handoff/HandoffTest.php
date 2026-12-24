<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Builder;
use STS\ZipStream\Events\ZipHandedOff;
use STS\ZipStream\Events\ZipHandoffComplete;
use STS\ZipStream\Exceptions\HandoffSaveFailedException;
use STS\ZipStream\Exceptions\HandoffUnavailableException;
use STS\ZipStream\OutputStream;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Handoff\ListBuilder;
use STS\ZipStream\Handoff\Signature;
use STS\ZipStream\Models\LocalFile;
use STS\ZipStream\ZipStreamServiceProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class HandoffTest extends TestCase
{
    protected array $history = [];

    protected MockHandler $mock;

    protected $handler;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zipstream.handoff.enabled' => true,
            'zipstream.handoff.key' => 'app1',
            'zipstream.handoff.secret' => 'test-secret',
            'zipstream.handoff.callback_url' => 'https://app.test/_zipstream-callback',
        ]);

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));

        $this->handler = new class($this->app) extends Handler {
            public array $reported = [];

            public function report(Throwable $e)
            {
                $this->reported[] = $e;
            }
        };
        $this->app->instance(ExceptionHandler::class, $this->handler);

        Event::fake([ZipHandedOff::class]);
        Log::spy();
    }

    protected function zip(): Builder
    {
        return (new Builder())->setName('photos')->addRaw('hello', 'a.txt')->setMeta(['order' => 7])->handoff();
    }

    protected function created(): Response
    {
        return new Response(201, [], json_encode(['id' => 'abc', 'size' => 999, 'sizes' => [5]]));
    }

    protected function assertStreamsWithPhp(StreamedResponse $response): void
    {
        $this->assertFalse($response->headers->has('X-Accel-Redirect'));
    }

    public function test_handoff_returns_accel_redirect()
    {
        $this->mock->append($this->created());

        $response = $this->zip()->response();

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('/_zipstream/abc', $response->headers->get('X-Accel-Redirect'));

        ob_start();
        $response->sendContent();
        $this->assertSame('', ob_get_clean());

        Event::assertDispatched(ZipHandedOff::class, fn ($e) => $e->id === 'abc' && $e->size === 999 && $e->builder->getOutputName() === 'photos.zip');

        $snapshot = Cache::get('zipstream:handoff:abc');
        $this->assertSame('photos.zip', $snapshot['name']);
        $this->assertSame(['order' => 7], $snapshot['meta']);
        $this->assertSame(5, $snapshot['files'][0]['size']);
        $this->assertSame('a.txt', $snapshot['files'][0]['zipPath']);
    }

    public function test_cache_is_sent_in_the_list()
    {
        $this->mock->append($this->created());
        $path = sys_get_temp_dir().'/zs-'.uniqid().'/cache.zip';

        $response = $this->zip()->cache($path)->response();

        $this->assertSame('/_zipstream/abc', $response->headers->get('X-Accel-Redirect'));
        $list = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame(['path' => $path], $list['cache']);
        $this->assertFileDoesNotExist($path);
    }

    public function test_unknown_field_refusal_falls_back_and_caches_with_php()
    {
        $this->mock->append(new Response(422, [], json_encode(['error' => 'unknown_field', 'message' => 'json: unknown field "cache"'])));
        $path = sys_get_temp_dir().'/zs-'.uniqid().'/cache.zip';

        $response = $this->zip()->cache($path)->response();
        $this->assertStreamsWithPhp($response);

        // zipstream-php flushes one buffer level as it goes, so catch it in a second.
        ob_start();
        ob_start();
        $response->sendContent();
        ob_end_clean();
        ob_end_clean();

        $cache = new \ZipArchive();
        $this->assertTrue($cache->open($path));
        $this->assertSame('hello', $cache->getFromName('a.txt'));
    }

    public function test_request_is_signed()
    {
        $this->mock->append($this->created());

        $this->zip()->response();

        $this->assertCount(1, $this->history);
        /** @var Request $request */
        $request = $this->history[0]['request'];
        $body = (string) $request->getBody();

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/zips', $request->getUri()->getPath());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertTrue(Signature::verify(
            'test-secret',
            $request->getHeaderLine('X-Zipstream-Timestamp'),
            $request->getHeaderLine('X-Zipstream-Signature'),
            $body
        ));
        $this->assertSame(
            ListBuilder::build($this->zip(), 'app1', 'https://app.test/_zipstream-callback'),
            json_decode($body, true)
        );
        $this->assertSame(storage_path('zipstream/server.sock'), $this->history[0]['options']['curl'][CURLOPT_UNIX_SOCKET_PATH]);
        $this->assertSame(2, $this->history[0]['options']['connect_timeout']);
        $this->assertSame(30, $this->history[0]['options']['timeout']);
    }

    public function test_health_check_gives_up_in_seconds()
    {
        // /health answers at once. A deploy waiting on a hung server must not
        // sit out the 30 second reply timeout on every poll.
        $this->mock->append(new Response(200, [], '{"versions":[1]}'));

        app(HandoffDriver::class)->health();

        $this->assertSame(5, $this->history[0]['options']['timeout']);
    }

    public function test_connect_failure_warning_names_the_socket()
    {
        config(['zipstream.handoff.local.socket' => '/run/zs/test.sock']);
        $this->mock->append(new ConnectException('cURL error 7: Failed to connect to localhost port 80', new Request('POST', '/zips')));

        $this->assertStreamsWithPhp($this->zip()->response());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_starts_with($context['error'], "Can't connect to the hand-off server at /run/zs/test.sock: cURL error 7"));
    }

    public function test_connect_failure_falls_back_with_warning()
    {
        $this->mock->append(new ConnectException('refused', new Request('POST', '/zips')));

        $this->assertStreamsWithPhp($this->zip()->response());

        Log::shouldHaveReceived('warning')->once();
        $this->assertCount(0, $this->handler->reported);
        Event::assertNotDispatched(ZipHandedOff::class);
        $this->assertNull(Cache::get('zipstream:handoff:abc'));
    }

    public function test_size_unknown_falls_back_with_warning()
    {
        $this->mock->append(new Response(422, [], json_encode(['error' => 'size_unknown', 'message' => 'no length'])));

        $this->assertStreamsWithPhp($this->zip()->response());

        Log::shouldHaveReceived('warning')->once();
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_other_refusal_is_reported_and_falls_back()
    {
        $this->mock->append(new Response(401, [], json_encode(['error' => 'bad_signature', 'message' => 'nope'])));

        $this->assertStreamsWithPhp($this->zip()->response());

        $this->assertCount(1, $this->handler->reported);
        $e = $this->handler->reported[0];
        $this->assertInstanceOf(HandoffRefusedException::class, $e);
        $this->assertSame('bad_signature', $e->errorCode);
        $this->assertSame(401, $e->status);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_server_error_is_reported_and_falls_back()
    {
        $this->mock->append(new Response(500, [], 'boom'));

        $this->assertStreamsWithPhp($this->zip()->response());

        $this->assertCount(1, $this->handler->reported);
        $this->assertSame(500, $this->handler->reported[0]->status);
        $this->assertNull($this->handler->reported[0]->errorCode);
    }

    public function test_disabled_streams_with_php_silently()
    {
        config(['zipstream.handoff.enabled' => false, 'zipstream.handoff.secret' => null]);

        $this->assertStreamsWithPhp($this->zip()->response());

        $this->assertCount(0, $this->history);
        Log::shouldNotHaveReceived('warning');
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_secret_defaults_to_one_derived_from_the_app_key()
    {
        config(['zipstream.handoff.secret' => null, 'app.key' => $key = 'base64:'.base64_encode(str_repeat('a', 32))]);

        $this->assertSame(hash_hmac('sha256', 'zipstream-handoff', $key), Handoff::secret());
    }

    public function test_a_set_secret_wins_over_the_app_key()
    {
        $this->assertSame('test-secret', Handoff::secret());
    }

    public function test_missing_secret_and_app_key_throws()
    {
        config(['zipstream.handoff.secret' => null, 'app.key' => null]);

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('APP_KEY');

        $this->zip()->response();
    }

    public function test_missing_callback_route_throws()
    {
        // As with routes cached by a release that only added them while handoff was on.
        config(['zipstream.handoff.callback_url' => null]);
        Route::setRoutes(new RouteCollection());

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('php artisan optimize');

        $this->zip()->response();
    }

    protected function useService(): void
    {
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://zips.test']);
    }

    public function test_service_redirects_to_the_service()
    {
        $this->useService();
        $this->mock->append($this->created());

        $response = $this->zip()->response();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://zips.test/zips/abc', $response->headers->get('Location'));
        $this->assertSame('photos.zip', Cache::get('zipstream:handoff:abc')['name']);
        Event::assertDispatched(ZipHandedOff::class);
    }

    protected function useFallback(): void
    {
        $this->useService();
        config(['zipstream.handoff.service.fallback_url' => 'https://big.test/']);
    }

    protected function tooLarge(): Response
    {
        return new Response(422, [], json_encode(['error' => 'too_large', 'message' => "zip is 9 bytes in 1 files; a Cloudflare Worker can't build it within its CPU limit"]));
    }

    /** A target on another box, as the service driver needs. $max is its max_size. */
    protected function remoteTarget(string $path, ?int $max = null): LocalFile
    {
        return new class($path, $max) extends LocalFile {
            public function __construct(string $path, protected ?int $max)
            {
                parent::__construct($path);
            }

            public function toHandoffTarget(): array
            {
                return ['url' => 'https://bucket.test/out.zip'] + ($this->max === null ? [] : ['max_size' => $this->max]);
            }
        };
    }

    protected function skippedCache(int $size = 200): Response
    {
        return new Response(201, [], json_encode(['id' => 'abc', 'size' => $size, 'sizes' => [5], 'cache' => ['status' => 'failed', 'error' => 'a Cloudflare Worker can upload at most 104857600']]));
    }

    protected function fallbackCreated(): Response
    {
        return new Response(201, [], json_encode(['id' => 'big1', 'size' => 999, 'sizes' => [5]]));
    }

    public function test_too_large_goes_to_the_fallback()
    {
        $this->useFallback();
        $this->mock->append($this->tooLarge(), $this->fallbackCreated());

        $response = $this->zip()->response();

        $this->assertSame('https://big.test/zips/big1', $response->headers->get('Location'));
        $this->assertSame('https://big.test/zips', (string) $this->history[1]['request']->getUri());
        $this->assertSame((string) $this->history[0]['request']->getBody(), (string) $this->history[1]['request']->getBody());
        $this->assertSame($this->history[0]['request']->getHeaderLine('X-Zipstream-Signature'), $this->history[1]['request']->getHeaderLine('X-Zipstream-Signature'));
        $this->assertCount(0, $this->handler->reported);
        $this->assertSame('photos.zip', Cache::get('zipstream:handoff:big1')['name']);
    }

    public function test_other_refusals_skip_the_fallback()
    {
        $this->useFallback();
        $this->mock->append(new Response(401, [], json_encode(['error' => 'bad_signature', 'message' => 'nope'])));

        $this->assertStreamsWithPhp($this->zip()->response());

        $this->assertCount(1, $this->history);
        $this->assertCount(1, $this->handler->reported);
    }

    public function test_fallback_unreachable_streams_with_php()
    {
        $this->useFallback();
        $this->mock->append($this->tooLarge(), new ConnectException('Connection refused', new Request('POST', '/zips')));

        $response = $this->zip()->response();

        $this->assertFalse($response->headers->has('Location'));
        $this->assertCount(2, $this->history);
        $this->assertCount(0, $this->handler->reported);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_fallback_refusal_streams_with_php()
    {
        $this->useFallback();
        $this->mock->append($this->tooLarge(), $this->tooLarge());

        $response = $this->zip()->response();

        $this->assertFalse($response->headers->has('Location'));
        $this->assertCount(2, $this->history);
        $this->assertCount(0, $this->handler->reported);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_too_large_without_fallback_warns()
    {
        $this->useService();
        $this->mock->append($this->tooLarge());

        $response = $this->zip()->response();

        $this->assertFalse($response->headers->has('Location'));
        $this->assertCount(0, $this->handler->reported);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($context['error'], 'CPU limit'));
    }

    public function test_skipped_cache_goes_to_the_fallback()
    {
        $this->useFallback();
        $this->mock->append($this->skippedCache(), $this->fallbackCreated());

        $response = $this->zip()->cache($this->remoteTarget($this->saveDir().'/c.zip'))->response();

        $this->assertSame('https://big.test/zips/big1', $response->headers->get('Location'));
    }

    public function test_skipped_cache_over_target_max_uses_primary()
    {
        $this->useFallback();
        $this->mock->append($this->skippedCache(200));

        $response = $this->zip()->cache($this->remoteTarget($this->saveDir().'/c.zip', 100))->response();

        $this->assertSame('https://zips.test/zips/abc', $response->headers->get('Location'));
        $this->assertCount(1, $this->history);
    }

    public function test_skipped_cache_keeps_primary_ticket_when_fallback_fails()
    {
        $this->useFallback();
        $this->mock->append($this->skippedCache(), new ConnectException('Connection refused', new Request('POST', '/zips')));

        $response = $this->zip()->cache($this->remoteTarget($this->saveDir().'/c.zip'))->response();

        $this->assertSame('https://zips.test/zips/abc', $response->headers->get('Location'));
        $this->assertSame('photos.zip', Cache::get('zipstream:handoff:abc')['name']);
        $this->assertCount(0, $this->handler->reported);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_save_over_worker_limit_goes_to_the_fallback()
    {
        $this->useFallback();
        $this->mock->append(
            new Response(422, [], json_encode(['error' => 'target_too_large', 'message' => 'a Cloudflare Worker can upload at most 104857600', 'size' => 209715200])),
            new Response(201, [], json_encode(['id' => 'big1', 'size' => 209715200, 'sizes' => [5]])),
        );
        $dir = $this->saveDir();

        $this->assertSame(209715200, $this->zip()->saveTo($this->remoteTarget($dir.'/photos.zip')));

        $this->assertSame('https://big.test/zips', (string) $this->history[1]['request']->getUri());
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    public function test_save_refused_by_both_saves_with_php()
    {
        $this->useFallback();
        $refusal = fn () => new Response(422, [], json_encode(['error' => 'target_too_large', 'message' => 'at most 5', 'size' => 6]));
        $this->mock->append($refusal(), $refusal());
        $dir = $this->saveDir();

        $this->zip()->saveTo($this->remoteTarget($dir.'/photos.zip'));

        $this->assertCount(2, $this->history);
        $this->assertSavedWithPhp($dir);
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_fallback_save_failure_throws()
    {
        $this->useFallback();
        $this->mock->append(
            new Response(422, [], json_encode(['error' => 'target_too_large', 'message' => 'at most 5', 'size' => 6])),
            new Response(502, [], json_encode(['error' => 'save_failed', 'message' => 'open b: 404'])),
        );
        $dir = $this->saveDir();

        try {
            $this->zip()->saveTo($this->remoteTarget($dir.'/photos.zip'));
            $this->fail('no exception');
        } catch (HandoffSaveFailedException $e) {
            $this->assertStringContainsString('open b: 404', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    public function test_bad_fallback_url_is_a_config_error()
    {
        $this->useFallback();

        foreach (['https://zips.example.com:80443', 'zips.example.com'] as $url) {
            config(['zipstream.handoff.service.fallback_url' => $url]);

            try {
                $this->zip()->response();
                $this->fail("no exception for {$url}");
            } catch (HandoffNotConfiguredException $e) {
                $this->assertStringContainsString('ZIPSTREAM_HANDOFF_FALLBACK_URL', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->history);
    }

    public function test_skipped_cache_reports_a_fallback_with_the_wrong_secret()
    {
        $this->useFallback();
        $this->mock->append($this->skippedCache(), new Response(401, [], json_encode(['error' => 'bad_signature', 'message' => 'nope'])));

        $response = $this->zip()->cache($this->remoteTarget($this->saveDir().'/c.zip'))->response();

        $this->assertSame('https://zips.test/zips/abc', $response->headers->get('Location'));
        $this->assertCount(1, $this->handler->reported);
        $this->assertSame('bad_signature', $this->handler->reported[0]->errorCode);
    }

    public function test_skipped_cache_reports_a_fallback_tls_failure()
    {
        $this->useFallback();
        $this->mock->append($this->skippedCache(), new ConnectException('cURL error 60: SSL certificate problem', new Request('POST', '/zips')));

        $response = $this->zip()->cache($this->remoteTarget($this->saveDir().'/c.zip'))->response();

        $this->assertSame('https://zips.test/zips/abc', $response->headers->get('Location'));
        $this->assertCount(1, $this->handler->reported);
        $this->assertStringContainsString('cURL error 60', $this->handler->reported[0]->getMessage());
    }

    public function test_local_driver_ignores_fallback_url()
    {
        config(['zipstream.handoff.service.fallback_url' => 'https://big.test']);

        $this->assertNull(Handoff::fallback());

        $this->useFallback();
        $this->assertNotNull(Handoff::fallback());
    }

    public function test_service_unavailable_warns_and_streams_with_php()
    {
        $this->useService();
        $this->mock->append(new Response(502, [], '<html>Bad Gateway</html>'));

        $this->assertStreamsWithPhp($this->zip()->response());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($context['error'], '502'));
        $this->assertCount(0, $this->handler->reported);
        Event::assertNotDispatched(ZipHandedOff::class);
    }

    public function test_service_misconfigured_reports_and_streams_with_php()
    {
        $this->useService();
        $this->mock->append(new ConnectException('cURL error 6: Could not resolve host: zips.test', new Request('POST', '/zips')));

        $this->assertStreamsWithPhp($this->zip()->response());

        $this->assertCount(1, $this->handler->reported);
        $this->assertStringContainsString('cURL error 6', $this->handler->reported[0]->getMessage());
        Log::shouldNotHaveReceived('warning');
    }

    // The service driver refuses local targets, so a fake driver stands in to reach the catch.
    protected function driverThrowing(Throwable $e): void
    {
        $this->app->instance(HandoffDriver::class, new class($e) extends \STS\ZipStream\Handoff\LocalDriver {
            public function __construct(protected Throwable $e)
            {
            }

            public function save(string $body, array $headers): \STS\ZipStream\Handoff\Ticket
            {
                throw $this->e;
            }
        });
    }

    public function test_service_save_unavailable_saves_with_php()
    {
        $this->driverThrowing(new HandoffUnavailableException('The hand-off service at https://zips.test answered 503'));
        $dir = $this->saveDir();

        $this->zip()->saveTo($dir);

        $this->assertSavedWithPhp($dir);
        Log::shouldHaveReceived('warning')->once();
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_service_save_misconfigured_reports_and_saves_with_php()
    {
        $this->driverThrowing(new HandoffUnavailableException('cURL error 60: SSL certificate problem', true));
        $dir = $this->saveDir();

        $this->zip()->saveTo($dir);

        $this->assertSavedWithPhp($dir);
        $this->assertCount(1, $this->handler->reported);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_service_needs_an_explicit_secret()
    {
        $this->useService();
        config(['zipstream.handoff.secret' => null, 'app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('ZIPSTREAM_HANDOFF_SECRET');

        $this->zip()->response();
    }

    public function test_service_url_needs_a_scheme_and_host()
    {
        $this->useService();

        foreach (['zips.example.com', 'ftp://zips.example.com', 'https://'] as $url) {
            config(['zipstream.handoff.service.url' => $url]);

            try {
                $this->zip()->response();
                $this->fail("{$url} was accepted");
            } catch (HandoffNotConfiguredException $e) {
                $this->assertStringContainsString('must be a full URL', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->history);
    }

    public function test_service_needs_a_url()
    {
        $this->useService();
        config(['zipstream.handoff.service.url' => null]);

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('ZIPSTREAM_HANDOFF_URL');

        $this->zip()->response();
    }

    public function test_unknown_driver_throws()
    {
        config(['zipstream.handoff.driver' => 'rust']);

        $this->expectException(HandoffNotConfiguredException::class);

        $this->zip()->response();
    }

    public function test_unsupported_throws_before_any_request()
    {
        try {
            $this->zip()->then(fn () => null)->response();
            $this->fail('Expected HandoffNotSupportedException');
        } catch (HandoffNotSupportedException $e) {
            $this->assertCount(1, $e->problems);
        }

        $this->assertCount(0, $this->history);
    }

    public function test_names_colliding_after_filter_stream_with_php()
    {
        $zip = (new Builder())->addRaw('1', 'a:b.txt')->addRaw('2', 'a_b.txt')->handoff();

        $this->assertStreamsWithPhp($zip->response());

        $this->assertCount(0, $this->history);
        Log::shouldHaveReceived('warning')->once();
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_raw_data_over_the_limit_streams_with_php()
    {
        $this->useService();
        $this->mock->append($this->created());
        $data = str_repeat('a', ListBuilder::MAX_DATA);

        $this->assertTrue((new Builder())->addRaw($data, 'a.txt')->handoff()->response()->headers->has('Location'));
        $this->assertFalse((new Builder())->addRaw($data, 'a.txt')->addRaw('b', 'b.txt')->handoff()->response()->headers->has('Location'));

        $this->assertCount(1, $this->history);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($context['reason'], (string) (ListBuilder::MAX_DATA + 1)));
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_a_proxy_refusing_a_big_request_streams_with_php()
    {
        $this->useService();
        $this->mock->append(new Response(413, [], '<h1>413 Request Entity Too Large</h1>'));

        $this->assertFalse($this->zip()->response()->headers->has('Location'));

        Log::shouldHaveReceived('warning')->once();
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_name_not_utf8_streams_with_php()
    {
        config(['zipstream.ascii_filenames' => false]);
        $zip = (new Builder())->addRaw('1', "caf\xe9.txt")->handoff();

        $this->assertStreamsWithPhp($zip->response());

        $this->assertCount(0, $this->history);
        Log::shouldHaveReceived('warning')->once();
        $this->assertCount(0, $this->handler->reported);
    }

    public function test_source_path_not_utf8_streams_with_php()
    {
        $zip = (new Builder())->add(new \STS\ZipStream\Models\LocalFile("/tmp/caf\xe9.txt", 'cafe.txt'))->handoff();

        $this->assertStreamsWithPhp($zip->response());

        $this->assertCount(0, $this->history);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_each_source_is_resolved_once()
    {
        $this->mock->append($this->created());
        CountingFile::$calls = 0;

        (new Builder())->add(new CountingFile('/tmp/a', 'a.txt'))->handoff()->response();

        $this->assertSame(1, CountingFile::$calls, 'presigning twice doubles the hand-off time');
    }

    public function test_unserializable_meta_throws()
    {
        $this->mock->append($this->created());

        $this->expectException(\Exception::class);

        $this->zip()->setMeta(['fn' => fn () => 1])->response();
    }

    protected function saveDir(): string
    {
        return sys_get_temp_dir().'/zs-save-'.uniqid();
    }

    protected function saved(array $extra = []): Response
    {
        return new Response(201, [], json_encode(['id' => 'abc', 'size' => 123, 'sizes' => [5]] + $extra));
    }

    protected function assertSavedWithPhp(string $dir): void
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir.'/photos.zip'), 'PHP did not save the zip');
        $this->assertSame('hello', $zip->getFromName('a.txt'));
        $zip->close();
    }

    public function test_save_returns_size_and_fires_both_events()
    {
        Event::fake([ZipHandedOff::class, ZipHandoffComplete::class]);
        $this->mock->append($this->saved());
        $dir = $this->saveDir();

        $this->assertSame(123, $this->zip()->saveTo($dir));

        $list = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame(['path' => $dir.'/photos.zip'], $list['save']);
        $this->assertArrayNotHasKey('cache', $list);
        Event::assertDispatched(ZipHandedOff::class, fn ($e) => $e->id === 'abc' && $e->size === 123);
        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->id === 'abc' && $e->status === 'completed' && $e->bytes === 123 && $e->cacheStatus === null);
        $this->assertNull(Cache::get('zipstream:handoff:abc'));
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    public function test_save_has_no_reply_timeout_by_default()
    {
        $this->mock->append($this->saved());

        $this->zip()->saveTo($this->saveDir());

        $this->assertSame(0, $this->history[0]['options']['timeout']);
        $this->assertSame(2, $this->history[0]['options']['connect_timeout']);
    }

    public function test_save_timeout_setting_caps_the_wait()
    {
        config(['zipstream.handoff.save_timeout' => 600]);
        $this->mock->append($this->saved());

        $this->zip()->saveTo($this->saveDir());

        $this->assertSame(600, $this->history[0]['options']['timeout']);
    }

    public function test_save_connect_failure_falls_back_to_php()
    {
        $this->mock->append($this->notSent('cURL error 7: refused', 7));
        $dir = $this->saveDir();

        $this->zip()->saveTo($dir);

        $this->assertSavedWithPhp($dir);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_save_timeout_after_connecting_throws()
    {
        $this->mock->append($this->afterSending('cURL error 28: Operation timed out', 28));
        $dir = $this->saveDir();

        try {
            $this->zip()->saveTo($dir);
            $this->fail('no exception');
        } catch (HandoffSaveFailedException $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    // curl reports a timeout before the request was sent as errno 28 too.
    public function test_save_connect_timeout_falls_back_to_php()
    {
        $this->mock->append($this->notSent('cURL error 28: Connection timed out', 28));
        $dir = $this->saveDir();

        $this->zip()->saveTo($dir);

        $this->assertSavedWithPhp($dir);
    }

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

    public function test_save_dropped_connection_throws()
    {
        $this->mock->append($this->afterSending('cURL error 52: Empty reply from server', 52));
        $dir = $this->saveDir();

        $this->expectException(HandoffSaveFailedException::class);
        $this->zip()->saveTo($dir);
    }

    public function test_save_too_large_for_the_server_but_not_the_target_falls_back_to_php()
    {
        $this->mock->append(new Response(422, [], json_encode(['error' => 'target_too_large', 'message' => 'zip is 6 bytes; a Cloudflare Worker can upload at most 5', 'size' => 6])));
        $dir = $this->saveDir();

        $this->zip()->saveTo($dir);

        $this->assertSavedWithPhp($dir);
        $this->assertCount(0, $this->handler->reported);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($context['error'], 'at most 5'));
    }

    public function test_save_too_large_for_the_target_throws()
    {
        $this->mock->append(new Response(422, [], json_encode(['error' => 'target_too_large', 'message' => 'zip is 6 bytes; the target allows 5', 'size' => 6])));
        $dir = $this->saveDir();
        $target = new class($dir.'/photos.zip') extends LocalFile {
            public function toHandoffTarget(): array
            {
                return parent::toHandoffTarget() + ['max_size' => 5];
            }
        };

        try {
            $this->zip()->saveTo($target);
            $this->fail('no exception');
        } catch (HandoffSaveFailedException $e) {
            $this->assertStringContainsString('the target allows 5', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    /** zipstream-server gives no size, so PHP can't tell whose limit it is. */
    public function test_save_target_too_large_throws()
    {
        $this->mock->append(new Response(422, [], json_encode(['error' => 'target_too_large', 'message' => 'zip is 6 bytes; the target allows 5'])));
        $dir = $this->saveDir();

        try {
            $this->zip()->saveTo($dir);
            $this->fail('no exception');
        } catch (HandoffSaveFailedException $e) {
            $this->assertStringContainsString('zip is 6 bytes; the target allows 5', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    public function test_save_failed_throws()
    {
        $this->mock->append(new Response(502, [], json_encode(['error' => 'save_failed', 'message' => 'open b: 404'])));
        $dir = $this->saveDir();

        try {
            $this->zip()->saveTo($dir);
            $this->fail('no exception');
        } catch (HandoffSaveFailedException $e) {
            $this->assertStringContainsString('open b: 404', $e->getMessage());
        }
        $this->assertFileDoesNotExist($dir.'/photos.zip');
    }

    public function test_save_unknown_field_falls_back_to_php()
    {
        $this->mock->append(new Response(422, [], json_encode(['error' => 'unknown_field', 'message' => 'json: unknown field "save"'])));
        $dir = $this->saveDir();

        $this->zip()->saveTo($dir);

        $this->assertSavedWithPhp($dir);
        $this->assertCount(1, $this->handler->reported);
    }

    public function test_save_to_stream_throws_not_supported()
    {
        $this->expectException(HandoffNotSupportedException::class);
        $this->expectExceptionMessage("saveTo() to a stream can't be handed off");

        $this->zip()->saveTo(new OutputStream(fopen('php://memory', 'w+')));
    }

    public function test_save_with_failed_cache_logs_warning()
    {
        $this->mock->append($this->saved(['cache' => ['status' => 'failed', 'error' => 'disk full']]));

        $this->zip()->cache($this->saveDir().'/cache.zip')->saveTo($this->saveDir());

        Log::shouldHaveReceived('warning')->with('zipstream: hand-off cache failed', ['id' => 'abc', 'error' => 'disk full']);
    }
}

class CountingFile extends \STS\ZipStream\Models\LocalFile
{
    public static int $calls = 0;

    public function toHandoffSource(): array
    {
        self::$calls++;

        return parent::toHandoffSource();
    }
}
