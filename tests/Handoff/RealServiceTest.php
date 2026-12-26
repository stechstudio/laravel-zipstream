<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Events\ZipHandedOff;
use STS\ZipStream\Events\ZipHandoffComplete;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Exceptions\HandoffRefusedException;
use STS\ZipStream\Handoff\ListBuilder;
use STS\ZipStream\Handoff\Signature;
use STS\ZipStream\Models\LocalFile;
use STS\ZipStream\ZipStreamServiceProvider;

/**
 * The service driver against the real binary listening on TCP, as it runs on its own box.
 * Set ZIPSTREAM_SERVER_BIN to the binary to run it, and ZIPSTREAM_TEST_S3_ENDPOINT
 * (as for RealServerTest) to test S3 targets.
 */
class RealServiceTest extends TestCase
{
    use ComparesZips;

    protected static $process;

    protected static string $dir;

    protected static string $url;

    protected static $web;

    protected static string $webBase;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    public static function setUpBeforeClass(): void
    {
        if (!getenv('ZIPSTREAM_SERVER_BIN')) {
            return;
        }

        self::$dir = realpath(sys_get_temp_dir()).'/zss'.bin2hex(random_bytes(4));
        mkdir(self::$dir.'/files', 0700, true);

        // The test's own servers are on 127.0.0.1, which service mode blocks unless told otherwise.
        [self::$process, self::$url] = self::startService(['allow_private_addresses' => true, 'pending_dir' => self::$dir.'/pending'], 'server');

        $port = self::freePort();
        self::$webBase = "http://127.0.0.1:{$port}";
        self::$web = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', self::$dir.'/files'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$web, self::$process] as $process) {
            if ($process) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        if (self::$process) {
            exec('rm -rf '.escapeshellarg(self::$dir));
        }

        self::$web = self::$process = null;
    }

    /**
     * Start the binary in service mode and return the process and its URL.
     */
    protected static function startService(array $config, string $name): array
    {
        $port = self::freePort();
        $log = self::$dir."/{$name}.log";

        file_put_contents(self::$dir."/{$name}.json", json_encode($config + [
            'listen' => "127.0.0.1:{$port}",
            'apps' => [['key' => 'test', 'secret' => 'test-secret']],
        ]));

        $process = proc_open(
            [getenv('ZIPSTREAM_SERVER_BIN'), '-config', self::$dir."/{$name}.json"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes
        );

        $url = "http://127.0.0.1:{$port}";
        $client = new Client();
        for ($i = 0; $i < 100; $i++) {
            try {
                $client->get("{$url}/health");

                return [$process, $url];
            } catch (\Throwable) {
                usleep(50_000);
            }
        }

        throw new \RuntimeException('zipstream-local did not start: '.file_get_contents($log));
    }

    protected static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        return $port;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::$process) {
            $this->markTestSkipped('Set ZIPSTREAM_SERVER_BIN to the zipstream-local binary to run this.');
        }

        config([
            'zipstream.handoff.enabled' => true,
            'zipstream.handoff.driver' => 'service',
            'zipstream.handoff.service.url' => self::$url,
            'zipstream.handoff.key' => 'test',
            'zipstream.handoff.secret' => 'test-secret',
            'zipstream.handoff.callback_url' => 'http://127.0.0.1:9/cb',
        ]);
        Event::fake([ZipHandedOff::class]);
    }

    protected function serverLog(): string
    {
        return self::$dir.'/server.log';
    }

    /** A file on the test's web server, and its URL. */
    protected static function webFile(string $name, string $contents): string
    {
        file_put_contents(self::$dir.'/files/'.$name, $contents);

        return self::$webBase.'/'.$name;
    }

    /**
     * Follow the app's redirect to the service and return the file the zip went to.
     */
    protected function download(Builder $zip): string
    {
        $response = $zip->handoff()->response();

        $this->assertSame(302, $response->getStatusCode());
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith(self::$url.'/zips/', $location);

        $path = self::$dir.'/service.zip';
        (new Client())->get($location, ['sink' => $path]);

        return $path;
    }

    public function test_a_named_server_with_its_own_key_and_secret()
    {
        config([
            'zipstream.handoff.driver' => 'local',
            'zipstream.handoff.service.url' => null,
            'zipstream.handoff.callback_url' => self::$webBase.'/callback.php',
            'zipstream.handoff.key' => 'main',
            'zipstream.handoff.secret' => 'main-secret',
            'zipstream.handoff.servers' => [
                'eu' => ['url' => self::$url, 'key' => 'test', 'secret' => 'test-secret'],
                'down' => ['url' => 'http://127.0.0.1:1'],
            ],
        ]);

        // Keeps the server's callback, so the test can pass it on to the app.
        self::webFile('callback.php', '<?php file_put_contents(__DIR__."/callback.tmp", json_encode([file_get_contents("php://input"), $_SERVER])); rename(__DIR__."/callback.tmp", __DIR__."/callback.json");');
        Event::fake([ZipHandedOff::class, ZipHandoffComplete::class]);

        // One server being down must not stop the other.
        $down = (new Builder())->setName('photos.zip')->addRaw('hello', 'a.txt')->handoff('down')->response();
        $this->assertNull($down->headers->get('Location'));

        $response = (new Builder())->setName('photos.zip')->addRaw('hello', 'a.txt')->handoff('eu')->response();
        $path = self::$dir.'/named.zip';
        (new Client())->get($response->headers->get('Location'), ['sink' => $path]);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertSame('hello', $zip->getFromName('a.txt'));

        $saved = self::$dir.'/files/callback.json';
        for ($i = 0; $i < 100 && !file_exists($saved); $i++) {
            usleep(50_000);
        }
        [$body, $server] = json_decode(file_get_contents($saved), true);
        $headers = array_filter($server, fn ($name) => str_starts_with($name, 'HTTP_X_ZIPSTREAM'), ARRAY_FILTER_USE_KEY);
        $this->call('POST', '/_zipstream-callback', [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $body)->assertNoContent();
        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->status === 'completed' && $e->builder->getOutputName() === 'photos.zip');
    }

    protected function sign(Builder $zip): array
    {
        $body = json_encode(ListBuilder::build($zip, 'test', 'http://127.0.0.1:9/cb'), JSON_UNESCAPED_SLASHES);

        return [$body, Signature::headers('test-secret', $body)];
    }

    public function test_redirected_download_matches_php_zip()
    {
        // Written once: the closure runs again to build PHP's copy.
        $a = self::webFile('a.txt', str_repeat('from the web ', 1000));
        $b = self::webFile('b.bin', random_bytes(300_000));
        $make = fn () => (new Builder())->add($a, 'a.txt')->add($b, 'dir/b.bin')->addRaw('raw', 'raw.txt');

        $this->assertMatchesPhpZip($make, $this->download($make()));
        Event::assertDispatched(ZipHandedOff::class);
    }

    public function test_a_second_get_of_the_same_id_is_gone()
    {
        $response = (new Builder())->addRaw('once', 'once.txt')->handoff()->response();
        $client = new Client(['http_errors' => false]);

        $this->assertSame(405, $client->head($response->headers->get('Location'))->getStatusCode());
        $this->assertSame(200, $client->get($response->headers->get('Location'))->getStatusCode());
        $this->assertSame(404, $client->get($response->headers->get('Location'))->getStatusCode());
    }

    public function test_local_file_is_refused_before_reaching_the_service()
    {
        file_put_contents($path = self::$dir.'/files/local.txt', 'local');

        $this->expectException(HandoffNotSupportedException::class);
        $this->expectExceptionMessage('local.txt is a local file');

        (new Builder())->add($path, 'local.txt')->handoff()->response();
    }

    public function test_server_refuses_path_even_if_php_sent_one()
    {
        file_put_contents($path = self::$dir.'/files/sneaky.txt', 'sneaky');

        try {
            app(HandoffDriver::class)->create(...$this->sign((new Builder())->add(new LocalFile($path, 'sneaky.txt'))));
            $this->fail('the service took a local path');
        } catch (HandoffRefusedException $e) {
            $this->assertSame('bad_path', $e->errorCode);
        }
    }

    public function test_health_is_minimal()
    {
        $health = app(HandoffDriver::class)->health();

        $keys = array_keys($health);
        sort($keys);
        $this->assertSame(['build', 'versions'], $keys);
        $this->assertContains(1, $health['versions']);
    }

    public function test_blocked_address_without_opt_in()
    {
        [$process, $url] = self::startService([], 'strict');

        try {
            config(['zipstream.handoff.service.url' => $url]);
            $list = (new Builder())->add(self::webFile('blocked.txt', 'blocked'), 'blocked.txt');

            app(HandoffDriver::class)->create(...$this->sign($list));
            $this->fail('the service fetched from 127.0.0.1');
        } catch (HandoffRefusedException $e) {
            $this->assertSame('blocked_address', $e->errorCode);
            $this->assertSame(422, $e->status);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function test_s3_save_and_cache_via_service()
    {
        if (!$endpoint = getenv('ZIPSTREAM_TEST_S3_ENDPOINT')) {
            $this->markTestSkipped('Set ZIPSTREAM_TEST_S3_ENDPOINT to an S3-compatible server to test S3 targets.');
        }

        config(['filesystems.disks.s3test' => [
            'driver' => 's3', 'key' => getenv('ZIPSTREAM_TEST_S3_KEY') ?: 'zstest',
            'secret' => getenv('ZIPSTREAM_TEST_S3_SECRET') ?: 'zstest-secret', 'region' => 'us-east-1',
            'bucket' => 'zipstream-test', 'endpoint' => $endpoint, 'use_path_style_endpoint' => true,
        ]]);
        $disk = Storage::disk('s3test');
        if (!$disk->getClient()->doesBucketExist('zipstream-test')) {
            $disk->getClient()->createBucket(['Bucket' => 'zipstream-test']);
        }
        $prefix = 'service-'.bin2hex(random_bytes(3));
        $make = fn () => (new Builder())->setName('s3')
            ->add(self::webFile('s3.txt', str_repeat('to s3 ', 50000)), 's3.txt')
            ->addRaw('raw', 'raw.txt');

        $size = $make()->handoff()->saveToDisk('s3test', $prefix);

        Event::assertDispatched(ZipHandedOff::class);
        $saved = self::$dir.'/s3-saved.zip';
        file_put_contents($saved, $disk->get("{$prefix}/s3.zip"));
        $this->assertSame($size, filesize($saved));
        $this->assertMatchesPhpZip($make, $saved);

        $download = $this->download($make()->cacheToDisk('s3test', "{$prefix}/cache.zip"));

        $this->waitFor(fn () => $disk->exists("{$prefix}/cache.zip"), 'the S3 cache object');
        $cached = self::$dir.'/s3-cached.zip';
        file_put_contents($cached, $disk->get("{$prefix}/cache.zip"));
        $this->assertSame(md5_file($download), md5_file($cached));
        $this->assertMatchesPhpZip($make, $cached);
    }
}
