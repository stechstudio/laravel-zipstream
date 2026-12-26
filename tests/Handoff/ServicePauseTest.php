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
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use STS\ZipStream\Builder;
use STS\ZipStream\Events\HandoffPaused;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Exceptions\HandoffSaveFailedException;
use STS\ZipStream\Exceptions\HandoffUnavailableException;
use STS\ZipStream\Handoff\ServiceDriver;
use STS\ZipStream\ZipStreamServiceProvider;
use Throwable;

/** After the service fails, zips skip it for a while instead of each waiting for it. */
class ServicePauseTest extends TestCase
{
    protected array $history = [];

    protected MockHandler $mock;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('zipstream.handoff.enabled', true);
        $app['config']->set('zipstream.handoff.driver', 'service');
        $app['config']->set('zipstream.handoff.key', 'app1');
        $app['config']->set('zipstream.handoff.secret', 'test-secret');
        $app['config']->set('zipstream.handoff.service.url', 'https://zips.test');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));
        Event::fake([HandoffPaused::class]);
    }

    protected function badGateway(int $status = 502): Response
    {
        return new Response($status, ['Content-Type' => 'text/html'], '<html>Bad Gateway</html>');
    }

    protected function created(): Response
    {
        return new Response(201, [], json_encode(['id' => 'abc', 'size' => 999, 'sizes' => [5]]));
    }

    protected function driver(string $url = 'https://zips.test'): ServiceDriver
    {
        return new ServiceDriver($this->app->make('zipstream.handoff.http'), $url);
    }

    protected function attempt(string $method = 'create', string $url = 'https://zips.test'): ?Throwable
    {
        try {
            $this->driver($url)->{$method}('{}', []);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    protected function zip(): Builder
    {
        return (new Builder())->setName('photos.zip')->addRaw('hello', 'a.txt');
    }

    protected function handedOff(): bool
    {
        return $this->zip()->handoff()->response()->headers->has('Location');
    }

    public function test_after_a_failure_zips_skip_the_service_until_the_pause_ends()
    {
        $this->mock->append($this->badGateway(504), $this->created());

        $this->assertFalse($this->handedOff());
        $this->assertFalse($this->handedOff());
        $this->assertCount(1, $this->history);

        $this->travel(59)->seconds();
        $this->assertFalse($this->handedOff());
        $this->assertCount(1, $this->history);

        $this->travel(2)->seconds();
        $this->assertTrue($this->handedOff());
        $this->assertCount(2, $this->history);
    }

    public function test_a_failed_retry_pauses_again()
    {
        $this->mock->append($this->badGateway(), $this->badGateway());

        $this->attempt();
        $this->travel(61)->seconds();
        $this->attempt();
        $this->attempt();

        $this->assertCount(2, $this->history);
        Event::assertDispatchedTimes(HandoffPaused::class, 2);
    }

    public static function failures(): array
    {
        $request = new Request('POST', 'https://zips.test/zips');

        return [
            '502' => [new Response(502, [], '<html>')],
            '503' => [new Response(503, [], '<html>')],
            '504' => [new Response(504, [], '<html>')],
            'refused connection' => [new ConnectException('cURL error 7: Failed to connect', $request)],
            'reply timeout' => [new ConnectException('cURL error 28: Operation timed out', $request, null, ['size_upload' => 10])],
            'dropped connection' => [new RequestException('cURL error 52: Empty reply from server', $request)],
            'bad certificate' => [new RequestException('cURL error 60: SSL certificate problem', $request)],
        ];
    }

    /** @dataProvider failures */
    #[DataProvider('failures')]
    public function test_every_way_of_not_answering_pauses(mixed $failure)
    {
        $this->mock->append($failure);

        $this->assertNotNull($this->attempt());

        $skipped = $this->attempt();
        $this->assertInstanceOf(HandoffUnavailableException::class, $skipped);
        $this->assertFalse($skipped->misconfigured);
        $this->assertStringContainsString('https://zips.test failed less than 60 seconds ago', $skipped->getMessage());
        $this->assertCount(1, $this->history);
    }

    public static function answers(): array
    {
        return [
            'bad signature' => [401, ['error' => 'bad_signature', 'message' => 'nope']],
            'too large' => [413, ['error' => 'too_large', 'message' => 'too big']],
            'size unknown' => [502, ['error' => 'size_unknown', 'message' => 'no size']],
        ];
    }

    /** @dataProvider answers */
    #[DataProvider('answers')]
    public function test_refusing_one_zip_does_not_pause(int $status, array $reply)
    {
        $this->mock->append(new Response($status, [], json_encode($reply)), $this->created());

        $this->attempt();

        $this->assertNull($this->attempt());
        Event::assertNotDispatched(HandoffPaused::class);
    }

    public function test_the_event_fires_once_per_pause()
    {
        config(['zipstream.handoff.retry_after' => 90]);
        $this->mock->append($this->badGateway());

        $this->attempt();
        $this->attempt();

        Event::assertDispatchedTimes(HandoffPaused::class, 1);
        Event::assertDispatched(HandoffPaused::class, fn ($event) => $event->url === 'https://zips.test'
            && $event->seconds === 90
            && str_contains($event->error, '502'));
    }

    public function test_zero_turns_pausing_off()
    {
        config(['zipstream.handoff.retry_after' => 0]);
        $this->mock->append($this->badGateway(), $this->created());

        $this->attempt();

        $this->assertNull($this->attempt());
        Event::assertNotDispatched(HandoffPaused::class);
    }

    public function test_setting_zero_during_a_pause_ends_it()
    {
        $this->mock->append($this->badGateway(), $this->created());
        $this->attempt();

        config(['zipstream.handoff.retry_after' => 0]);

        $this->assertNull($this->attempt());
    }

    public function test_a_failing_listener_does_not_break_the_download()
    {
        // Undo the fake, so the listener runs.
        Event::swap(Event::getFacadeRoot()->dispatcher);
        Event::listen(HandoffPaused::class, fn () => throw new \RuntimeException('Slack is down'));
        $this->mock->append($this->badGateway());

        $this->assertFalse($this->handedOff());
        $this->assertFalse($this->handedOff());
        $this->assertCount(1, $this->history);
    }

    public function test_a_malformed_health_reply_leaves_the_pause_alone()
    {
        $this->mock->append($this->badGateway(), new Response(200, [], json_encode(['versions' => false])));
        $this->attempt();

        try {
            $this->driver()->health();
            $this->fail('no exception');
        } catch (HandoffUnavailableException) {
        }

        $this->assertInstanceOf(HandoffUnavailableException::class, $this->attempt());
        $this->assertCount(2, $this->history);
    }

    public function test_a_config_published_before_the_setting_existed_still_pauses()
    {
        $handoff = config('zipstream.handoff');
        unset($handoff['retry_after']);
        config(['zipstream.handoff' => $handoff]);
        $this->mock->append($this->badGateway());

        $this->attempt();
        $this->attempt();

        $this->assertCount(1, $this->history);
    }

    public function test_each_service_pauses_on_its_own()
    {
        $this->mock->append($this->badGateway(), $this->created());

        $this->attempt('create', 'https://big.test');

        $this->assertNull($this->attempt());
        $this->assertCount(2, $this->history);
    }

    public function test_a_paused_service_is_skipped_for_saves_too()
    {
        $this->mock->append($this->badGateway());

        $this->attempt();

        $this->assertInstanceOf(HandoffUnavailableException::class, $this->attempt('save'));
        $this->assertCount(1, $this->history);
    }

    /** A big zip can take longer to save than nginx or save_timeout allows, on a healthy service. */
    public function test_a_save_that_times_out_does_not_pause()
    {
        $request = new Request('POST', 'https://zips.test/zips');
        $this->mock->append(
            $this->badGateway(504),
            new ConnectException('cURL error 28: Operation timed out', $request, null, ['size_upload' => 10]),
            $this->created(),
        );

        $this->assertInstanceOf(HandoffSaveFailedException::class, $this->attempt('save'));
        $this->attempt('save');

        $this->assertNull($this->attempt());
        Event::assertNotDispatched(HandoffPaused::class);
    }

    public static function neverSent(): array
    {
        $request = new Request('POST', 'https://zips.test/zips');

        return [
            'refused' => [new ConnectException('cURL error 7: Failed to connect', $request, null, ['errno' => 7, 'size_upload' => 0.0])],
            'connect timeout' => [new ConnectException('cURL error 28: Connection timed out', $request, null, ['errno' => 28, 'size_upload' => 0.0])],
        ];
    }

    /** @dataProvider neverSent */
    #[DataProvider('neverSent')]
    public function test_a_save_that_cannot_connect_pauses(ConnectException $failure)
    {
        $this->mock->append($failure);

        $this->assertInstanceOf(ConnectException::class, $this->attempt('save'));
        $this->assertInstanceOf(HandoffUnavailableException::class, $this->attempt('save'));
        $this->assertInstanceOf(HandoffUnavailableException::class, $this->attempt());

        $this->assertCount(1, $this->history);
        Event::assertDispatchedTimes(HandoffPaused::class, 1);
    }

    public function test_a_service_without_version_1_stays_paused()
    {
        $this->mock->append($this->badGateway(), new Response(200, [], json_encode(['versions' => [2], 'build' => 'v9.0.0'])));
        $this->attempt();

        $this->driver()->health();

        $this->assertInstanceOf(HandoffUnavailableException::class, $this->attempt());
        $this->assertCount(2, $this->history);
    }

    public function test_a_healthy_check_ends_the_pause()
    {
        $this->mock->append(
            $this->badGateway(),
            $this->badGateway(),
            new Response(200, [], json_encode(['versions' => [1], 'build' => 'v1.2.2'])),
            $this->created(),
        );

        $this->attempt();

        // The check always asks the service, and a failed one leaves the pause alone.
        try {
            $this->driver()->health();
            $this->fail('no exception');
        } catch (HandoffUnavailableException) {
        }
        $this->assertNotNull($this->attempt());
        $this->assertCount(2, $this->history);

        $this->driver()->health();
        $this->assertNull($this->attempt());
    }

    public function test_an_unsupported_zip_still_throws_while_paused()
    {
        $this->mock->append($this->badGateway());
        $this->attempt();

        $this->expectException(HandoffNotSupportedException::class);
        $this->zip()->then(fn () => null)->handoff()->response();
    }
}
