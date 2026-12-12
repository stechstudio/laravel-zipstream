<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use STS\ZipStream\Builder;
use STS\ZipStream\Handoff\ListBuilder;
use STS\ZipStream\Handoff\LocalDriver;
use STS\ZipStream\Handoff\Signature;
use STS\ZipStream\OutputStream;
use STS\ZipStream\ZipStreamServiceProvider;
use ZipArchive;

/**
 * Builds each zip with PHP and with the real zipstream-local binary, and checks they hold
 * the same entries. Set ZIPSTREAM_SERVER_BIN to the binary to run it, and
 * ZIPSTREAM_TEST_ZIP64=1 to add a 4 GB entry (about 9 GB of temp disk, a minute or so).
 */
class RealServerTest extends TestCase
{
    protected static $process;

    protected static string $dir;

    protected static string $socket;

    protected static $web;

    protected static string $webBase;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    public static function setUpBeforeClass(): void
    {
        $bin = getenv('ZIPSTREAM_SERVER_BIN');

        if (!$bin) {
            return;
        }

        // macOS caps socket paths at 104 bytes, so stay short and resolve /tmp's symlink.
        self::$dir = realpath(sys_get_temp_dir()).'/zs'.bin2hex(random_bytes(4));
        mkdir(self::$dir.'/files', 0700, true);
        self::$socket = '/tmp/zs'.bin2hex(random_bytes(4)).'.sock';

        file_put_contents(self::$dir.'/config.json', json_encode([
            'socket' => self::$socket,
            'socket_mode' => '0600',
            'apps' => [['key' => 'test', 'secret' => 'test-secret', 'allowed_roots' => [self::$dir.'/files']]],
        ]));

        self::$process = proc_open(
            [$bin, '-config', self::$dir.'/config.json'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', self::$dir.'/server.log', 'a'], 2 => ['file', self::$dir.'/server.log', 'a']],
            $pipes
        );

        // A plain web server for url sources. Both PHP and the server fetch from it.
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::$webBase = "http://127.0.0.1:{$port}";
        self::$web = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', self::$dir.'/files'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );

        $client = new Client();
        for ($i = 0; $i < 100; $i++) {
            if (!@fsockopen('127.0.0.1', $port)) {
                usleep(50_000);
                continue;
            }
            break;
        }
        for ($i = 0; $i < 100; $i++) {
            try {
                $client->get('http://localhost/health', ['curl' => [CURLOPT_UNIX_SOCKET_PATH => self::$socket]]);

                return;
            } catch (\Throwable) {
                usleep(50_000);
            }
        }

        throw new \RuntimeException('zipstream-local did not start: '.file_get_contents(self::$dir.'/server.log'));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$web) {
            proc_terminate(self::$web);
            proc_close(self::$web);
            self::$web = null;
        }

        if (self::$process) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
            exec('rm -rf '.escapeshellarg(self::$dir));
            @unlink(self::$socket);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::$process) {
            $this->markTestSkipped('Set ZIPSTREAM_SERVER_BIN to the zipstream-local binary to run this.');
        }

        config(['zipstream.handoff.local.socket' => self::$socket]);
    }

    protected static function file(string $name, string $contents): string
    {
        $path = self::$dir.'/files/'.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    public static function cases(): array
    {
        return [
            'empty' => [fn () => new Builder(), []],
            'one file' => [fn () => (new Builder())->add(self::file('one.txt', 'hello world'), 'one.txt'), []],
            '50 files' => [function () {
                $zip = new Builder();
                for ($i = 0; $i < 50; $i++) {
                    $zip->add(self::file("f{$i}.bin", str_repeat(md5((string) $i), 30 + $i)), "files/f{$i}.bin");
                }

                return $zip->addRaw(str_repeat('raw ', 500), 'raw.txt');
            }, []],
            'nested paths' => [fn () => (new Builder())
                ->add(self::file('n1.txt', 'one'), 'a/b/c/deep.txt')
                ->add(self::file('n2.txt', 'two'), '/leading/slash.txt')
                ->addRaw('three', 'a//double/slash.txt'), []],
            'comments' => [fn () => (new Builder())
                ->setComment('the zip comment')
                ->add(\STS\ZipStream\Models\File::make(self::file('c1.txt', 'c1'), 'c1.txt')->setComment('first file'))
                ->addRaw('c2', 'c2.txt'), []],
            'directory' => [fn () => (new Builder())->addRaw('x', 'x.txt')->addDirectory('empty')->addDirectory('also/empty/'), []],
            'non-ascii, ascii on' => [fn () => (new Builder())->add(self::file('u1.txt', 'ü'), 'Föö/bär ñ.txt'), ['zipstream.ascii_filenames' => true]],
            'non-ascii, ascii off' => [fn () => (new Builder())->add(self::file('u2.txt', 'ü'), 'Föö/bär ñ.txt'), ['zipstream.ascii_filenames' => false]],
            'renamed conflict' => [fn () => (new Builder())
                ->add(self::file('d1.txt', 'first'), 'dup.txt')
                ->add(self::file('d2.txt', 'second'), 'dup.txt')
                ->addRaw('third', 'DUP.txt'), ['zipstream.conflict_strategy' => 'rename']],
            'every special character' => [fn () => (new Builder())
                ->addRaw('q', 'what: is this?.txt')
                ->addRaw('r', 'a\\b:c*d?e"f<g>h|i.txt')
                ->add(self::file('sp.txt', 'special'), 'dir|one/<two>/"three".txt')
                ->addDirectory('x*y'), []],
            // 65535 entries need the Zip64 end record, without a 4 GB file.
            '65535 entries' => [function () {
                // zipstream-php holds every entry in memory, about 240 MB here.
                ini_set('memory_limit', '1G');
                $zip = new Builder();
                for ($i = 0; $i < 65535; $i++) {
                    $zip->addRaw((string) $i, "f/{$i}.txt");
                }

                return $zip;
            }, []],
            'url source' => [fn () => (new Builder())
                ->add(self::$webBase.'/'.basename(self::file('web.txt', str_repeat('from the web ', 1000))), 'web.txt')
                ->addRaw('local', 'local.txt'), []],
        ];
    }

    #[DataProvider('cases')]
    public function test_server_zip_matches_php_zip(\Closure $make, array $config)
    {
        config($config);

        $this->assertSameZips($make);
    }

    public function test_zip64_entry_matches_php_zip()
    {
        if (!getenv('ZIPSTREAM_TEST_ZIP64')) {
            $this->markTestSkipped('Set ZIPSTREAM_TEST_ZIP64=1 to build two 4 GB zips.');
        }

        $path = self::$dir.'/files/big.bin';
        $handle = fopen($path, 'w');
        ftruncate($handle, 4 * 1024 ** 3 + 1024);
        fclose($handle);

        $this->assertSameZips(fn () => (new Builder())->addRaw('before', 'before.txt')->add($path, 'big.bin')->addRaw('after', 'after.txt'));
    }

    // PHP must see the lock a draining Go worker holds, or status would count nothing.
    public function test_status_counts_a_download_a_draining_worker_is_finishing()
    {
        $path = self::file('drain.bin', random_bytes(32 * 1024 ** 2));
        $body = json_encode(ListBuilder::build((new Builder())->add($path, 'drain.bin'), 'test', 'http://127.0.0.1:9/cb'), JSON_UNESCAPED_SLASHES);
        $ticket = (new LocalDriver(new Client()))->create($body, Signature::headers('test-secret', $body));

        $conn = stream_socket_client('unix://'.self::$socket);
        fwrite($conn, "GET /zips/{$ticket->id} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        fread($conn, 65536);

        posix_kill(proc_get_status(self::$process)['pid'], SIGHUP);
        $server = app(\STS\ZipStream\Handoff\Server::class);
        for ($i = 0; $i < 100 && $server->drainingDownloads() !== 1; $i++) {
            usleep(50_000);
        }
        $this->assertSame(1, $server->drainingDownloads());

        while (!feof($conn)) {
            fread($conn, 1024 ** 2);
        }
        fclose($conn);
        for ($i = 0; $i < 100 && $server->drainingDownloads() !== 0; $i++) {
            usleep(50_000);
        }
        $this->assertSame(0, $server->drainingDownloads());
    }

    protected function assertSameZips(\Closure $make): void
    {
        $phpPath = self::$dir.'/php.zip';
        $make()->saveTo(new OutputStream(fopen($phpPath, 'w')));

        $body = json_encode(ListBuilder::build($make(), 'test', 'http://127.0.0.1:9/cb'), JSON_UNESCAPED_SLASHES);
        $ticket = (new LocalDriver(new Client()))->create($body, Signature::headers('test-secret', $body));

        $serverPath = self::$dir.'/server.zip';
        $response = (new Client())->get('http://localhost/zips/'.$ticket->id, [
            'curl' => [CURLOPT_UNIX_SOCKET_PATH => self::$socket],
            'sink' => $serverPath,
        ]);

        $this->assertSame(filesize($serverPath), (int) $response->getHeaderLine('Content-Length'));
        $this->assertSame($ticket->size, filesize($serverPath));

        foreach (['php' => $phpPath, 'server' => $serverPath] as $label => $path) {
            $this->assertZipToolsAccept($label, $path);
        }

        // Some libzip versions reject zipstream-php's own Zip64 zips under CHECKCONS, but the server's must pass.
        $server = new ZipArchive();
        $this->assertTrue($server->open($serverPath, ZipArchive::CHECKCONS), 'libzip '.ZipArchive::LIBZIP_VERSION.' rejects the server zip under CHECKCONS');
        $php = new ZipArchive();
        if ($php->open($phpPath, ZipArchive::CHECKCONS) !== true) {
            $this->assertTrue($php->open($phpPath));
        }

        $this->assertSame($php->numFiles, $server->numFiles);
        $this->assertSame($php->getArchiveComment(), $server->getArchiveComment());

        for ($i = 0; $i < $php->numFiles; $i++) {
            $p = $php->statIndex($i);
            $s = $server->statIndex($i);
            $this->assertSame($p['name'], $s['name']);
            $this->assertSame($p['crc'], $s['crc'], $p['name']);
            $this->assertSame($p['size'], $s['size'], $p['name']);
            $this->assertSame($php->getCommentIndex($i), $server->getCommentIndex($i), $p['name']);
            if ($p['size'] < 64 * 1024 ** 2) {
                $this->assertSame($php->getFromIndex($i), $server->getFromIndex($i), $p['name']);
            }
        }

        $server->close();
        $php->close();
    }

    /**
     * Info-ZIP's unzip and Python's zipfile each check the zip their own way, when they're installed.
     */
    protected function assertZipToolsAccept(string $label, string $path): void
    {
        $checks = [
            'unzip' => ['unzip', '-tqq', $path],
            'python3' => ['python3', '-m', 'zipfile', '-t', $path],
        ];

        foreach ($checks as $tool => $command) {
            if (trim((string) shell_exec('command -v '.$tool)) === '') {
                continue;
            }

            $output = [];
            exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $status);

            // unzip warns (exit 1) on any zip with no entries.
            if ($tool === 'unzip' && $status === 1 && str_contains(implode("\n", $output), 'zipfile is empty')) {
                continue;
            }

            $this->assertSame(0, $status, "{$tool} rejects the {$label} zip: ".implode("\n", $output));
        }
    }
}
