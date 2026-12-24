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
use STS\ZipStream\ZipStreamServiceProvider;

class HandoffCheckTest extends TestCase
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
        $app['config']->set('app.url', 'https://app.test');
        $app['config']->set('zipstream.handoff.enabled', true);
        $app['config']->set('zipstream.handoff.secret', 'test-secret');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));
    }

    protected ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp) {
            (new Filesystem())->deleteDirectory($this->tmp);
        }

        parent::tearDown();
    }

    /** A short /tmp folder (not the per-user temp dir, which others can't enter) as the server's path. */
    protected function serverPath(): string
    {
        $this->tmp = realpath('/tmp').'/zs-check-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/zipstream/bin', 0755, true);
        chmod($this->tmp, 0755);
        config(['zipstream.handoff.local.path' => $this->tmp.'/zipstream']);

        return $this->tmp.'/zipstream';
    }

    /** A file standing in for the socket, with the given mode. */
    protected function socketFile(string $path, int $mode = 0660): string
    {
        touch($path);
        chmod($path, $mode);
        config(['zipstream.handoff.local.socket' => $path]);

        return $path;
    }

    protected function healthy(): Response
    {
        return new Response(200, [], json_encode(['versions' => [1], 'build' => 'v0.1.0']));
    }

    public function test_check_route_requires_signature()
    {
        $this->get('/_zipstream-check')->assertForbidden();
    }

    public function test_command_passes()
    {
        $this->mock->append($this->healthy(), new Response(200, ['X-Zipstream-Server' => 'v0.1.0'], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('v0.1.0')
            ->assertExitCode(0);

        $health = $this->history[0];
        $this->assertSame('/health', $health['request']->getUri()->getPath());
        $this->assertSame(storage_path('zipstream/server.sock'), $health['options']['curl'][CURLOPT_UNIX_SOCKET_PATH]);

        $check = $this->history[1]['request']->getUri();
        // Real artisan takes the host from APP_URL; testbench's fake request says localhost.
        $this->assertSame('/_zipstream-check', $check->getPath());
        $this->assertStringContainsString('signature=', $check->getQuery());
    }

    public function test_command_reports_missing_nginx_block()
    {
        $this->mock->append($this->healthy(), new Response(200, [], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('nginx')
            ->assertExitCode(1);
    }

    public function test_command_reports_socket_down()
    {
        config(['zipstream.handoff.local.socket' => '/run/zs/zipstream.sock']); // short, so the error box doesn't wrap it
        $this->mock->append(new ConnectException('No such file', new Request('GET', '/health')));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('/run/zs/zipstream.sock')
            ->assertExitCode(1);

        $this->assertCount(1, $this->history);
    }

    public function test_command_reports_wrong_version()
    {
        $this->mock->append(new Response(200, [], json_encode(['versions' => [2], 'build' => 'v9'])));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('version 1')
            ->assertExitCode(1);
    }

    public function test_command_reports_missing_secret()
    {
        config(['zipstream.handoff.secret' => null, 'app.key' => null]);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('APP_KEY')
            ->assertExitCode(1);

        $this->assertCount(0, $this->history);
    }

    public function test_command_reports_versions()
    {
        $path = $this->serverPath();
        symlink('zipstream-local-1.0.0', $path.'/bin/current');
        config(['zipstream.handoff.local.version' => '1.0.0']);
        $this->mock->append($this->healthy(), new Response(200, ['X-Zipstream-Server' => 'v0.1.0'], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('Version: installed 1.0.0, and this app wants 1.0.0.')
            ->assertExitCode(0);
    }

    public function test_command_warns_when_versions_differ()
    {
        $path = $this->serverPath();
        symlink('zipstream-local-1.0.0', $path.'/bin/current');
        config(['zipstream.handoff.local.version' => '1.1.0']);
        $this->mock->append($this->healthy(), new Response(200, ['X-Zipstream-Server' => 'v0.1.0'], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('installed 1.0.0, but this app wants 1.1.0. Run php artisan zipstream:install.')
            ->assertExitCode(0);
    }

    public function test_command_warns_when_nothing_is_installed()
    {
        $this->serverPath();
        $this->mock->append($this->healthy(), new Response(200, ['X-Zipstream-Server' => 'v0.1.0'], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('not installed. Run php artisan zipstream:install.')
            ->assertExitCode(0);
    }

    public function test_command_says_the_daemon_is_not_running()
    {
        $this->serverPath();
        $this->mock->append(new ConnectException('No such file', new Request('GET', '/health')));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("The server isn't running")
            ->expectsOutputToContain('php artisan zipstream:serve')
            ->assertExitCode(1);
    }

    public function test_bad_gateway_describes_the_socket()
    {
        $socket = $this->socketFile($this->serverPath().'/server.sock');
        $this->mock->append($this->healthy(), new Response(502));
        $owner = function_exists('posix_getpwuid') ? posix_getpwuid(fileowner($socket))['name'] : (string) fileowner($socket);
        $group = function_exists('posix_getgrgid') ? posix_getgrgid(filegroup($socket))['name'] : (string) filegroup($socket);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("nginx couldn't open the socket")
            ->expectsOutputToContain("owner {$owner}, group {$group}, mode 0660")
            ->expectsOutputToContain('set ZIPSTREAM_HANDOFF_SOCKET_MODE, then run php artisan zipstream:reload.')
            ->doesntExpectOutputToContain('enter')
            ->assertExitCode(1);
    }

    public function test_php_fallback_describes_the_socket()
    {
        $this->socketFile($this->serverPath().'/server.sock', 0600);
        $this->mock->append($this->healthy(), new Response(200, [], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('streamed from PHP')
            ->expectsOutputToContain('mode 0600')
            ->expectsOutputToContain('Check which user nginx runs as')
            ->assertExitCode(1);
    }

    public function test_bad_gateway_names_a_folder_nginx_cannot_enter()
    {
        $path = $this->serverPath();
        mkdir($path.'/locked', 0700);
        chmod($path.'/locked', 0700);
        $this->socketFile($path.'/locked/server.sock');
        $this->mock->append($this->healthy(), new Response(502));

        $owner = function_exists('posix_getpwuid') ? posix_getpwuid(fileowner($path))['name'] : (string) fileowner($path);
        $group = function_exists('posix_getgrgid') ? posix_getgrgid(filegroup($path))['name'] : (string) filegroup($path);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("nginx also has to enter {$path}/locked, which has owner {$owner}, group {$group}, mode 0700.")
            ->assertExitCode(1);
    }
    protected function useService(): void
    {
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://zips.test']);
    }

    protected function serviceHealthy(string $build = \STS\ZipStream\Handoff\Server::VERSION): Response
    {
        return new Response(200, [], json_encode(['versions' => [1], 'build' => $build]));
    }

    public function test_service_passes()
    {
        $this->useService();
        $this->mock->append(
            $this->serviceHealthy(),
            new Response(302, ['Location' => 'https://zips.test/zips/abc']),
            new Response(200, ['X-Zipstream-Server' => '1.3.0'], 'PK'),
        );

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('https://zips.test')
            ->doesntExpectOutputToContain('not installed')
            ->assertExitCode(0);

        $this->assertSame('https://zips.test/health', (string) $this->history[0]['request']->getUri());
        $this->assertSame('/_zipstream-check', $this->history[1]['request']->getUri()->getPath());
        $this->assertFalse($this->history[1]['options']['allow_redirects']);
        $this->assertSame('https://zips.test/zips/abc', (string) $this->history[2]['request']->getUri());
    }

    protected function primaryPasses(): void
    {
        $this->mock->append(
            $this->serviceHealthy(),
            new Response(302, ['Location' => 'https://zips.test/zips/abc']),
            new Response(200, ['X-Zipstream-Server' => '1.3.0'], 'PK'),
        );
    }

    public function test_service_checks_the_fallback()
    {
        $this->useService();
        config(['zipstream.handoff.service.fallback_url' => 'https://big.test', 'zipstream.handoff.key' => 'app1']);
        $this->primaryPasses();
        $this->mock->append($this->serviceHealthy(), new Response(201, [], json_encode(['id' => 'x', 'size' => 22, 'sizes' => []])));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('Fallback: https://big.test answered and accepted a signed list.')
            ->assertExitCode(0);

        $this->assertSame('https://big.test/health', (string) $this->history[3]['request']->getUri());
        $post = $this->history[4]['request'];
        $this->assertSame('POST', $post->getMethod());
        $this->assertSame('https://big.test/zips', (string) $post->getUri());
        $this->assertSame(['v' => 1, 'key' => 'app1', 'files' => []], json_decode((string) $post->getBody(), true));
        $this->assertNotSame('', $post->getHeaderLine('X-Zipstream-Signature'));
    }

    public function test_service_fallback_unreachable_fails()
    {
        $this->useService();
        config(['zipstream.handoff.service.fallback_url' => 'https://big.test']);
        $this->primaryPasses();
        $this->mock->append(new ConnectException('cURL error 7: Failed to connect', new Request('GET', '/health')));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("Fallback: can't reach https://big.test")
            ->assertExitCode(1);
    }

    public function test_service_fallback_with_wrong_secret_fails()
    {
        $this->useService();
        config(['zipstream.handoff.service.fallback_url' => 'https://big.test']);
        $this->primaryPasses();
        $this->mock->append($this->serviceHealthy(), new Response(401, [], json_encode(['error' => 'bad_signature', 'message' => 'bad signature'])));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('same key and secret')
            ->assertExitCode(1);
    }

    public function test_service_needs_a_url()
    {
        $this->useService();
        config(['zipstream.handoff.service.url' => null]);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("Config: the service driver isn't set up")
            ->expectsOutputToContain('ZIPSTREAM_HANDOFF_URL')
            ->assertExitCode(1);

        $this->assertCount(0, $this->history);
    }

    public function test_service_needs_an_explicit_secret()
    {
        $this->useService();
        config(['zipstream.handoff.secret' => null]);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('ZIPSTREAM_HANDOFF_SECRET')
            ->assertExitCode(1);
    }

    public function test_service_unreachable()
    {
        $this->useService();
        $this->mock->append(new ConnectException('cURL error 7: Failed to connect', new Request('GET', '/health')));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("Server: can't reach https://zips.test")
            ->assertExitCode(1);
    }

    public function test_service_misconfigured_tls()
    {
        $this->useService();
        $this->mock->append(new ConnectException('cURL error 60: SSL certificate problem', new Request('GET', '/health')));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("Server: can't reach https://zips.test")
            ->expectsOutputToContain('cURL error 60')
            ->assertExitCode(1);
    }

    public function test_service_without_version_1()
    {
        $this->useService();
        $this->mock->append(new Response(200, [], json_encode(['versions' => [2], 'build' => '9.0.0'])));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('version 1')
            ->assertExitCode(1);
    }

    public function test_service_build_mismatch_warns()
    {
        $this->useService();
        $this->mock->append(
            $this->serviceHealthy('0.9.0'),
            new Response(302, ['Location' => 'https://zips.test/zips/abc']),
            new Response(200, ['X-Zipstream-Server' => '0.9.0'], 'PK'),
        );

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('0.9.0')
            ->expectsOutputToContain(\STS\ZipStream\Handoff\Server::VERSION)
            ->assertExitCode(0);
    }

    public function test_service_newer_than_this_package_does_not_warn()
    {
        $this->useService();
        $this->mock->append(
            $this->serviceHealthy('v99.0.0'),
            new Response(302, ['Location' => 'https://zips.test/zips/abc']),
            new Response(200, ['X-Zipstream-Server' => '99.0.0'], 'PK'),
        );

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('99.0.0')
            ->doesntExpectOutputToContain('tested with build')
            ->assertExitCode(0);
    }

    public function test_service_on_a_cloudflare_worker_skips_the_build_check()
    {
        $this->useService();
        $this->mock->append(
            $this->serviceHealthy('worker-1.0.0'),
            new Response(302, ['Location' => 'https://zips.test/zips/abc']),
            new Response(200, ['X-Zipstream-Server' => 'worker-1.0.0'], 'PK'),
        );

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('worker-1.0.0')
            ->doesntExpectOutputToContain('tested with build')
            ->assertExitCode(0);
    }

    public function test_service_check_streamed_from_php()
    {
        $this->useService();
        $this->mock->append($this->serviceHealthy(), new Response(200, [], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('the zip streamed from PHP')
            ->expectsOutputToContain('answered 200 instead of redirecting')
            ->assertExitCode(1);
    }

    public function test_service_redirect_to_another_host()
    {
        $this->useService();
        $this->mock->append($this->serviceHealthy(), new Response(302, ['Location' => 'https://elsewhere.test/zips/abc']));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('elsewhere.test')
            ->assertExitCode(1);

        $this->assertCount(2, $this->history);
    }

    public function test_service_download_not_from_the_server()
    {
        $this->useService();
        $this->mock->append(
            $this->serviceHealthy(),
            new Response(302, ['Location' => 'https://zips.test/zips/abc']),
            new Response(404, [], 'not found'),
        );

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('404')
            ->assertExitCode(1);
    }
    public function test_service_url_without_a_scheme()
    {
        $this->useService();
        config(['zipstream.handoff.service.url' => 'zips.test']);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('must be a full URL')
            ->assertExitCode(1);

        $this->assertCount(0, $this->history);
    }

    public function test_service_daemon_down_behind_nginx()
    {
        $this->useService();
        $this->mock->append(new Response(502, [], '<html>Bad Gateway</html>'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain("Server: can't reach https://zips.test")
            ->expectsOutputToContain('answered 502')
            ->assertExitCode(1);
    }
}
