<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Handoff\Server;
use STS\ZipStream\ZipStreamServiceProvider;

class ServerTest extends TestCase
{
    protected string $tmp;

    protected array $history = [];

    protected MockHandler $mock;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = realpath(sys_get_temp_dir()).'/zs-server-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
        config([
            'zipstream.handoff.local.path' => $this->tmp.'/zipstream',
            'zipstream.handoff.key' => 'app1',
            'zipstream.handoff.secret' => 'secret1',
        ]);

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->tmp);

        parent::tearDown();
    }

    protected function server(): Server
    {
        return app(Server::class);
    }

    public function test_default_path_is_in_storage()
    {
        $config = require __DIR__.'/../../config/zipstream.php';

        $this->assertSame(storage_path('zipstream'), $config['handoff']['local']['path']);
        $this->assertNull($config['handoff']['local']['socket']);
        $this->assertSame(['/'], $config['handoff']['local']['allowed_roots']);
    }

    public function test_draining_downloads_counts_only_files_a_worker_still_locks()
    {
        $server = $this->server();
        $server->prepare();
        file_put_contents($server->socket().'.draining.101', "         2\n");
        file_put_contents($server->socket().'.draining.102', "         5\n"); // a killed worker's: nobody holds its lock
        file_put_contents($server->socket().'x.draining.103', "         7\n"); // another socket's
        $held = fopen($server->socket().'.draining.101', 'r');
        flock($held, LOCK_EX);

        $this->assertSame(2, $server->drainingDownloads());

        fclose($held);
        $this->assertSame(0, $server->drainingDownloads());
    }

    public function test_by_default_the_server_may_read_any_local_path()
    {
        config(['zipstream.handoff.local.allowed_roots' => (require __DIR__.'/../../config/zipstream.php')['handoff']['local']['allowed_roots']]);

        $this->assertSame(['/'], json_decode($this->server()->configContents(), true)['apps'][0]['allowed_roots']);
    }

    public function test_paths_resolve_through_a_symlinked_storage_folder()
    {
        mkdir($this->tmp.'/shared/storage/app', 0755, true);
        mkdir($this->tmp.'/releases/7', 0755, true);
        symlink($this->tmp.'/shared/storage', $this->tmp.'/releases/7/storage');
        config([
            'zipstream.handoff.local.path' => $this->tmp.'/releases/7/storage/zipstream',
            'zipstream.handoff.local.allowed_roots' => [$this->tmp.'/releases/7/storage/app'],
        ]);

        $this->server()->writeConfig();

        $shared = $this->tmp.'/shared/storage/zipstream';
        $this->assertSame($shared.'/server.sock', $this->server()->socket());
        $this->assertSame($shared.'/config.json', $this->server()->configPath());
        $this->assertSame($shared.'/bin/current', $this->server()->currentLink());

        $config = json_decode(file_get_contents($shared.'/config.json'), true);
        $this->assertSame($shared.'/server.sock', $config['socket']);
        $this->assertSame($shared.'/pending', $config['pending_dir']);
        $this->assertSame([$this->tmp.'/shared/storage/app'], $config['apps'][0]['allowed_roots']);
    }

    public function test_socket_can_be_set_and_does_not_create_the_folder()
    {
        $this->assertSame($this->tmp.'/zipstream/server.sock', $this->server()->socket());
        $this->assertDirectoryDoesNotExist($this->tmp.'/zipstream');

        config(['zipstream.handoff.local.socket' => '/run/z.sock']);
        $this->assertSame('/run/z.sock', $this->server()->socket());
    }

    public function test_config_contents()
    {
        mkdir($this->tmp.'/files');
        config([
            'zipstream.handoff.local.allowed_roots' => [$this->tmp.'/files', $this->tmp.'/missing'],
            'zipstream.handoff.local.socket_mode' => 0640, // an int, as a PHP config file might set it
        ]);

        $config = json_decode($this->server()->configContents(), true);

        $this->assertSame([
            'socket' => $this->tmp.'/zipstream/server.sock',
            'socket_mode' => '0640',
            'pending_dir' => $this->tmp.'/zipstream/pending',
            'apps' => [['key' => 'app1', 'secret' => 'secret1', 'allowed_roots' => [$this->tmp.'/files']]],
        ], $config);
    }

    public function test_socket_mode_defaults_to_0660()
    {
        $this->assertSame('0660', json_decode($this->server()->configContents(), true)['socket_mode']);
    }

    public function test_write_config_only_when_changed()
    {
        $this->assertTrue($this->server()->writeConfig());
        $path = $this->tmp.'/zipstream/config.json';
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $this->assertSame($this->server()->configContents(), file_get_contents($path));
        $this->assertSame(hash_file('sha256', $path), $this->server()->configHash());

        $this->assertFalse($this->server()->writeConfig());
        $this->assertTrue($this->server()->writeConfig(force: true));

        config(['zipstream.handoff.secret' => 'secret2']);
        $this->assertTrue($this->server()->writeConfig());
        $this->assertStringContainsString('secret2', file_get_contents($path));
        $this->assertSame([], glob($this->tmp.'/zipstream/.config*'));
    }

    public function test_config_holds_the_derived_secret_not_the_app_key()
    {
        config(['zipstream.handoff.secret' => null, 'app.key' => $key = 'base64:'.base64_encode(str_repeat('a', 32))]);

        $contents = $this->server()->configContents();

        $this->assertStringContainsString(hash_hmac('sha256', 'zipstream-handoff', $key), $contents);
        $this->assertStringNotContainsString($key, $contents);
    }

    public function test_config_hash_is_null_before_any_config()
    {
        $this->assertNull($this->server()->configHash());
    }

    public function test_installed_version_reads_the_link()
    {
        $this->assertNull($this->server()->installedVersion());

        mkdir($this->tmp.'/zipstream/bin', 0755, true);
        touch($this->tmp.'/zipstream/bin/zipstream-local-1.2.3');
        symlink('zipstream-local-1.2.3', $this->tmp.'/zipstream/bin/current');

        $this->assertSame('1.2.3', $this->server()->installedVersion());
    }

    public function test_version_is_pinned_and_config_overrides()
    {
        $this->assertSame(Server::VERSION, $this->server()->version());

        config(['zipstream.handoff.local.version' => 'v1.4.0']);
        $this->assertSame('1.4.0', $this->server()->version());
    }

    public function test_platform()
    {
        $this->assertSame(['linux', 'amd64'], $this->platformFor('Linux', 'x86_64'));
        $this->assertSame(['linux', 'arm64'], $this->platformFor('Linux', 'aarch64'));
        $this->assertSame(['darwin', 'arm64'], $this->platformFor('Darwin', 'arm64'));
        $this->assertSame(['linux', 'amd64'], $this->platformFor('Linux', 'amd64'));
    }

    public function test_unsupported_platform()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Linux and macOS');

        $this->platformFor('Windows', 'x86_64');
    }

    public function test_unsupported_arch()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('i686');

        $this->platformFor('Linux', 'i686');
    }

    protected function platformFor(string $os, string $machine): array
    {
        $server = new class extends Server {
            public string $os;

            public string $machine;

            protected function os(): string
            {
                return $this->os;
            }

            protected function machine(): string
            {
                return $this->machine;
            }
        };
        $server->os = $os;
        $server->machine = $machine;

        return $server->platform();
    }

    public function test_health()
    {
        $this->mock->append(new Response(200, [], json_encode(['versions' => [1], 'build' => 'v1.0.0', 'pid' => 9])));

        $this->assertSame('v1.0.0', $this->server()->health()['build']);
        $this->assertSame(
            $this->tmp.'/zipstream/server.sock',
            $this->history[0]['options']['curl'][CURLOPT_UNIX_SOCKET_PATH]
        );
    }

    public function test_health_is_null_when_nothing_answers()
    {
        $this->mock->append(new ConnectException('refused', new Request('GET', 'http://localhost/health')));
        $this->assertNull($this->server()->health());

        $this->mock->append(new Response(502, [], 'Bad Gateway'));
        $this->assertNull($this->server()->health());
    }

    public function test_driver_uses_the_resolved_socket()
    {
        $this->mock->append(new Response(201, [], json_encode(['id' => 'abc', 'size' => 1, 'sizes' => []])));

        app(HandoffDriver::class)->create('{}', []);

        $this->assertSame(
            $this->tmp.'/zipstream/server.sock',
            $this->history[0]['options']['curl'][CURLOPT_UNIX_SOCKET_PATH]
        );
    }

    /** A Go-style RFC3339Nano time in UTC. */
    protected function rfc3339(float $time): string
    {
        $fraction = sprintf('%09d', (int) round(($time - floor($time)) * 1e9));

        return gmdate('Y-m-d\TH:i:s', (int) floor($time)).'.'.$fraction.'Z';
    }

    protected function fakeWithCurrent(): FakeServer
    {
        $server = new FakeServer();
        $server->prepare();
        symlink('zipstream-local-1.0.0', $server->currentLink());

        return $server;
    }

    protected function worker(FakeServer $server, float $started, string $build = 'v1.0.0', ?string $hash = null): \Closure
    {
        return fn () => [
            'versions' => [1],
            'build' => $build,
            'started_at' => $this->rfc3339($started),
            'config_hash' => $hash ?? $server->configHash(),
        ];
    }

    public function test_reload_waits_for_a_new_worker()
    {
        $server = $this->fakeWithCurrent();
        $server->healthReplies = [
            $this->worker($server, microtime(true) - 3600),
            null, // the old worker is gone and the socket briefly quiet
            fn () => $this->worker($server, microtime(true) + 1)(),
        ];

        $this->assertTrue($server->reload());

        $this->assertSame(500, $server->slept);
        $this->assertNotNull($server->configHash());
    }

    public function test_reload_waits_for_the_right_build_and_config()
    {
        $server = $this->fakeWithCurrent();
        $later = microtime(true) + 1;
        $server->healthReplies = [
            $this->worker($server, $later, 'v0.9.0'),
            $this->worker($server, $later, 'v1.0.0', 'stale'),
            $this->worker($server, $later),
        ];

        $this->assertTrue($server->reload());
        $this->assertSame(500, $server->slept);
    }

    public function test_reload_accepts_offsets_and_short_fractions()
    {
        $server = $this->fakeWithCurrent();
        $started = (new \DateTimeImmutable('+1 hour', new \DateTimeZone('America/Chicago')))->format('Y-m-d\TH:i:s.5P');
        $server->healthReplies = [fn () => [
            'versions' => [1], 'build' => '1.0.0', 'started_at' => $started, 'config_hash' => $server->configHash(),
        ]];

        $this->assertTrue($server->reload());
    }

    public function test_reload_times_out()
    {
        $server = $this->fakeWithCurrent();
        $server->healthReplies = [$this->worker($server, microtime(true) - 3600)];

        $this->assertFalse($server->reload(2));
        $this->assertSame(2000, $server->slept);
    }

    public function test_prepare_keeps_the_folder_out_of_git()
    {
        // Laravel's .gitignore doesn't cover storage/zipstream, and
        // config.json holds the app secrets.
        $server = new FakeServer();
        $server->prepare();

        $this->assertSame("*\n", file_get_contents($server->path('.gitignore')));
    }

    public function test_config_is_private_before_the_secrets_go_in()
    {
        $server = new class extends FakeServer {
            public ?int $modeWhenFilled = null;

            protected function fill(string $file, string $contents): bool
            {
                $this->modeWhenFilled = fileperms($file) & 0777;

                return parent::fill($file, $contents);
            }
        };
        $server->prepare();
        $server->writeConfig(true);

        $this->assertSame(0600, $server->modeWhenFilled);
    }

    public function test_reload_deadline_counts_slow_health_checks()
    {
        $server = $this->fakeWithCurrent();
        $server->healthReplies = [function () use ($server) {
            $server->clock += 10; // a health check that hangs for 10 seconds

            return null;
        }];

        $this->assertFalse($server->reload(15));
        $this->assertSame(250, $server->slept); // checks at 0 s and 10.25 s, then the clock reads 20.25 s
    }

    public function test_reload_counts_a_worker_started_while_the_config_was_written()
    {
        // The new worker can start the instant config.json changes, so the
        // start time must be taken before writing, not after.
        $server = new class extends FakeServer {
            public float $written = 0;

            public function writeConfig(bool $force = false): bool
            {
                $result = parent::writeConfig($force);
                $this->written = microtime(true);
                usleep(2000);

                return $result;
            }
        };
        $server->prepare();
        symlink('zipstream-local-1.0.0', $server->currentLink());
        $server->healthReplies = [fn () => $this->worker($server, $server->written)()];

        $this->assertTrue($server->reload(1));
    }
}
