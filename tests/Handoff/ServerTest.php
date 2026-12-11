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
        $this->assertSame([storage_path('app')], $config['handoff']['local']['allowed_roots']);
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
}
