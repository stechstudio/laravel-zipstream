<?php

namespace STS\ZipStream\Tests\Handoff;

use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Builder;
use STS\ZipStream\Events\HandoffPaused;
use STS\ZipStream\Events\ZipHandoffComplete;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Handoff\Signature;
use STS\ZipStream\Handoff\Snapshot;
use STS\ZipStream\Models\LocalFile;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\ZipStreamServiceProvider;

/** ->handoff('name') sends a zip to one of zipstream.handoff.servers. */
class NamedServerTest extends TestCase
{
    protected array $history = [];

    protected MockHandler $mock;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        // The driver stays local and there's no main service: a named server needs neither.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://app.test');
        $app['config']->set('zipstream.handoff.enabled', true);
        $app['config']->set('zipstream.handoff.key', 'main-key');
        $app['config']->set('zipstream.handoff.secret', 'main-secret');
        $app['config']->set('zipstream.handoff.servers', [
            'us.east' => ['url' => 'https://us.test/', 'key' => 'us-key', 'secret' => 'us-secret'],
            'eu' => ['url' => 'https://eu.test', 'key' => null, 'secret' => null],
            'ap' => ['url' => null],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));
    }

    protected function created(): Response
    {
        return new Response(201, [], json_encode(['id' => 'abc', 'size' => 999, 'sizes' => [5]]));
    }

    protected function zip(): Builder
    {
        return (new Builder())->setName('photos.zip')->addRaw('hello', 'a.txt');
    }

    protected function assertSentTo(string $url, string $key, string $secret, int $index = 0): void
    {
        $request = $this->history[$index]['request'];
        $body = (string) $request->getBody();

        $this->assertSame($url, (string) $request->getUri());
        $this->assertSame($key, json_decode($body, true)['key']);
        $this->assertTrue(Signature::verify(
            $secret,
            $request->getHeaderLine(Signature::TIMESTAMP_HEADER),
            $request->getHeaderLine(Signature::SIGNATURE_HEADER),
            $body
        ));
    }

    public function test_a_named_server_gets_the_zip_with_its_own_key_and_secret()
    {
        $this->mock->append($this->created());

        $response = $this->zip()->handoff('us.east')->response();

        $this->assertSame('https://us.test/zips/abc', $response->headers->get('Location'));
        $this->assertSentTo('https://us.test/zips', 'us-key', 'us-secret');
    }

    public function test_a_server_without_a_key_or_secret_uses_the_main_ones()
    {
        $this->mock->append($this->created());

        $this->zip()->handoff('eu')->response();

        $this->assertSentTo('https://eu.test/zips', 'main-key', 'main-secret');
    }

    public function test_no_name_uses_the_main_server()
    {
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://main.test']);
        $this->mock->append($this->created(), $this->created());

        $this->zip()->handoff()->response();
        $this->zip()->handoff(null)->response();

        $this->assertSentTo('https://main.test/zips', 'main-key', 'main-secret');
        $this->assertSentTo('https://main.test/zips', 'main-key', 'main-secret', 1);
    }

    public function test_save_to_uses_the_named_server()
    {
        $client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's']]);
        $this->mock->append($this->created());

        $size = $this->zip()->handoff('us.east')->saveTo((new S3File('s3://bucket/out.zip'))->setS3Client($client));

        $this->assertSame(999, $size);
        $this->assertSentTo('https://us.test/zips', 'us-key', 'us-secret');
    }

    public function test_php_builds_the_zip_for_a_server_with_no_url()
    {
        $this->assertNull($this->zip()->handoff('ap')->response()->headers->get('Location'));
        $this->assertCount(0, $this->history);
    }

    public function test_an_unknown_server_throws()
    {
        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('no hand-off server named [mars]');

        $this->zip()->handoff('mars')->response();
    }

    public function test_an_unknown_server_is_ignored_while_handoff_is_off()
    {
        config(['zipstream.handoff.enabled' => false]);

        $this->assertNull($this->zip()->handoff('mars')->response()->headers->get('Location'));
    }

    public function test_a_config_file_without_servers_still_works()
    {
        $handoff = config('zipstream.handoff');
        unset($handoff['servers']);
        config(['zipstream.handoff' => $handoff, 'zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://main.test']);
        $this->mock->append($this->created());

        $this->assertSame('https://main.test/zips/abc', $this->zip()->handoff()->response()->headers->get('Location'));
        $this->postCallback('main-secret')->assertNoContent();
    }

    public function test_a_server_needs_a_secret_that_was_set()
    {
        // The secret derived from APP_KEY is only for the local server.
        config(['zipstream.handoff.secret' => null]);

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('The [eu] hand-off server needs a secret');

        $this->zip()->handoff('eu')->response();
    }

    public function test_a_server_needs_a_full_url()
    {
        config(['zipstream.handoff.servers' => ['eu' => ['url' => 'eu.test']]]);

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage("The [eu] hand-off server's url must be a full URL");

        $this->zip()->handoff('eu')->response();
    }

    public function test_a_named_server_refuses_local_files()
    {
        $this->expectException(HandoffNotSupportedException::class);
        $this->expectExceptionMessage('is a local file');

        (new Builder())->setName('photos.zip')->add(new LocalFile(__FILE__, 'a.txt'))->handoff('eu')->response();
    }

    public function test_the_main_fallback_does_not_take_a_named_servers_zip()
    {
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.fallback_url' => 'https://big.test']);
        $this->mock->append(new Response(413, [], json_encode(['error' => 'too_large', 'message' => 'too large'])));

        $this->assertNull($this->zip()->handoff('us.east')->response()->headers->get('Location'));
        $this->assertCount(1, $this->history);
    }

    protected function location(?string $server): ?string
    {
        return $this->zip()->handoff($server)->response()->headers->get('Location');
    }

    protected function badGateway(): Response
    {
        return new Response(502, [], '<html>Bad Gateway</html>');
    }

    public function test_a_failed_server_is_paused_while_the_others_keep_working()
    {
        Event::fake([HandoffPaused::class]);
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://main.test']);
        $this->mock->append($this->badGateway(), $this->created(), $this->created(), $this->created());

        // The first zip finds it down, and the next skips it.
        $this->assertNull($this->location('us.east'));
        $this->assertNull($this->location('us.east'));
        $this->assertCount(1, $this->history);

        $this->assertSame('https://eu.test/zips/abc', $this->location('eu'));
        $this->assertSame('https://main.test/zips/abc', $this->location(null));

        $this->travel(61)->seconds();
        $this->assertSame('https://us.test/zips/abc', $this->location('us.east'));

        Event::assertDispatchedTimes(HandoffPaused::class, 1);
        Event::assertDispatched(HandoffPaused::class, fn ($e) => $e->server === 'us.east' && $e->url === 'https://us.test');
    }

    public function test_the_main_service_failing_does_not_pause_named_servers()
    {
        Event::fake([HandoffPaused::class]);
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://main.test']);
        $this->mock->append($this->badGateway(), $this->created());

        $this->assertNull($this->location(null));
        $this->assertSame('https://eu.test/zips/abc', $this->location('eu'));

        Event::assertDispatched(HandoffPaused::class, fn ($e) => $e->server === null && $e->url === 'https://main.test');
    }

    public function test_each_failed_server_is_paused_and_reported()
    {
        Event::fake([HandoffPaused::class]);
        $this->mock->append($this->badGateway(), $this->badGateway());

        foreach (['us.east', 'eu', 'us.east', 'eu'] as $server) {
            $this->assertNull($this->location($server));
        }

        $this->assertCount(2, $this->history);
        Event::assertDispatchedTimes(HandoffPaused::class, 2);
    }

    public function test_a_paused_server_is_skipped_for_saves_too()
    {
        $this->mock->append($this->badGateway());
        $this->location('us.east');
        $path = sys_get_temp_dir().'/zs-named-'.bin2hex(random_bytes(4)).'.zip';
        $client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's']]);

        try {
            $this->zip()->handoff('us.east')->saveTo($this->s3FileWrittenTo($path)->setS3Client($client));
            $this->assertFileExists($path);
        } finally {
            @unlink($path);
        }
        $this->assertCount(1, $this->history);
    }

    /** An S3 file to hand off, but written to $path when PHP saves it, so nothing leaves the test. */
    protected function s3FileWrittenTo(string $path): S3File
    {
        return new class('s3://bucket/out.zip', $path) extends S3File {
            public function __construct(string $source, protected string $path)
            {
                parent::__construct($source);
            }

            protected function buildWritableStream(): \STS\ZipStream\OutputStream
            {
                return new \STS\ZipStream\OutputStream(fopen($this->path, 'wb'));
            }

            public function toHandoffTarget(): array
            {
                return parent::toHandoffTarget();
            }
        };
    }

    public function test_a_save_that_cannot_connect_pauses_only_its_server()
    {
        Event::fake([HandoffPaused::class]);
        $this->mock->append(new ConnectException('cURL error 7: Failed to connect', new Request('POST', '/zips')), $this->created());
        $path = sys_get_temp_dir().'/zs-named-'.bin2hex(random_bytes(4));
        $client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's']]);

        try {
            $this->zip()->handoff('us.east')->saveTo($this->s3FileWrittenTo($path)->setS3Client($client));
            $this->assertFileExists($path);
        } finally {
            @unlink($path);
        }

        $this->assertNull($this->location('us.east'));
        $this->assertSame('https://eu.test/zips/abc', $this->location('eu'));
        Event::assertDispatchedTimes(HandoffPaused::class, 1);
        Event::assertDispatched(HandoffPaused::class, fn ($e) => $e->server === 'us.east');
    }

    public function test_checking_a_server_ends_only_its_own_pause()
    {
        $this->mock->append($this->badGateway(), $this->badGateway());
        $this->location('us.east');
        $this->location('eu');

        $this->serverPasses('https://us.test');
        $this->artisan('zipstream:handoff-check', ['--server' => 'us.east'])->assertExitCode(0);
        $sent = count($this->history);

        $this->assertNull($this->location('eu'));
        $this->assertCount($sent, $this->history);

        $this->mock->append($this->created());
        $this->assertSame('https://us.test/zips/abc', $this->location('us.east'));
    }

    protected function postCallback(string $secret)
    {
        $body = json_encode(['id' => 'abc', 'status' => 'completed', 'bytes' => 123]);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($secret, $body) as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/_zipstream-callback', [], [], [], $server, $body);
    }

    public function test_callbacks_signed_with_any_configured_secret_are_accepted()
    {
        Event::fake([ZipHandoffComplete::class]);

        foreach (['us-secret', 'main-secret'] as $secret) {
            Snapshot::store('abc', $this->zip(), [5]);
            $this->postCallback($secret)->assertNoContent();
        }

        Event::assertDispatchedTimes(ZipHandoffComplete::class, 2);
    }

    public function test_a_malformed_server_does_not_break_the_others()
    {
        config(['zipstream.handoff.servers' => [
            'bad' => 'https://bad.test',
            'worse' => ['url' => 'https://worse.test', 'secret' => ['nested']],
        ] + config('zipstream.handoff.servers')]);

        $this->postCallback('main-secret')->assertNoContent();
        $this->postCallback('us-secret')->assertNoContent();

        foreach (['bad', 'worse'] as $name) {
            try {
                $this->zip()->handoff($name)->response();
                $this->fail('no exception');
            } catch (HandoffNotConfiguredException $e) {
                $this->assertStringContainsString("The [{$name}] hand-off server in zipstream.handoff.servers must be", $e->getMessage());
            }
        }
    }

    public function test_zero_is_a_name_and_a_key_like_any_other()
    {
        config(['zipstream.handoff.servers' => [['url' => 'https://zero.test', 'key' => '0']]]);
        $this->mock->append($this->created());

        $this->zip()->handoff('0')->response();
        $this->assertSentTo('https://zero.test/zips', '0', 'main-secret');

        $this->serverPasses('https://zero.test');
        $this->artisan('zipstream:handoff-check', ['--server' => '0'])->assertExitCode(0);
        $this->assertStringContainsString('server=0', $this->history[2]['request']->getUri()->getQuery());
    }

    public function test_zero_is_a_secret_like_any_other()
    {
        config(['zipstream.handoff.secret' => '0']);
        $this->mock->append($this->created());

        $this->zip()->handoff('eu')->response();

        $this->assertSentTo('https://eu.test/zips', 'main-key', '0');
        $this->postCallback('0')->assertNoContent();
    }

    public function test_callbacks_signed_with_another_or_an_empty_secret_are_refused()
    {
        $this->postCallback('wrong')->assertUnauthorized();
        $this->postCallback('')->assertUnauthorized();

        config(['app.key' => '', 'zipstream.handoff.secret' => null, 'zipstream.handoff.servers' => ['eu' => ['secret' => '']]]);
        $this->postCallback('')->assertUnauthorized();
    }

    public function test_the_check_route_uses_the_server_in_its_signed_url()
    {
        $this->mock->append($this->created());
        $url = url()->temporarySignedRoute('zipstream.handoff.check', now()->addMinute(), ['server' => 'us.east']);

        $this->get($url)->assertRedirect('https://us.test/zips/abc');
        $this->get(str_replace('us.east', 'eu', $url))->assertForbidden();
    }

    protected function serverPasses(string $url): void
    {
        $this->mock->append(
            new Response(200, [], json_encode(['versions' => [1], 'build' => \STS\ZipStream\Handoff\Server::VERSION])),
            new Response(302, ['Location' => "{$url}/zips/abc"]),
            new Response(200, ['X-Zipstream-Server' => '1.3.0'], 'PK'),
        );
    }

    public function test_check_command_checks_a_named_server()
    {
        $this->serverPasses('https://us.test');

        $this->artisan('zipstream:handoff-check', ['--server' => 'us.east'])
            ->expectsOutputToContain('https://us.test, key [us-key]')
            ->assertExitCode(0);

        $this->assertSame('https://us.test/health', (string) $this->history[0]['request']->getUri());
        parse_str($this->history[1]['request']->getUri()->getQuery(), $query);
        $this->assertSame('us.east', $query['server']);
    }

    public function test_check_command_explains_a_server_it_cannot_check()
    {
        $this->artisan('zipstream:handoff-check', ['--server' => 'mars'])
            ->expectsOutputToContain('no hand-off server named [mars]')->assertExitCode(1);
        $this->artisan('zipstream:handoff-check', ['--server' => 'ap'])
            ->expectsOutputToContain('[ap] server has no url')->assertExitCode(1);

        $this->assertCount(0, $this->history);
    }

    public function test_check_command_names_the_servers_it_did_not_check()
    {
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://main.test']);
        $this->serverPasses('https://main.test');

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('--server: us.east, eu, ap.')
            ->assertExitCode(0);
    }
}
