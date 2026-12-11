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
 * the same entries. Set ZIPSTREAM_SERVER_BIN to the binary to run it.
 */
class RealServerTest extends TestCase
{
    protected static $process;

    protected static string $dir;

    protected static string $socket;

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

        $client = new Client();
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
            'colon and question mark' => [fn () => (new Builder())->addRaw('q', 'what: is this?.txt'), []],
        ];
    }

    #[DataProvider('cases')]
    public function test_server_zip_matches_php_zip(\Closure $make, array $config)
    {
        config($config);

        $phpPath = self::$dir.'/php.zip';
        $make()->saveTo(new OutputStream(fopen($phpPath, 'w')));

        $body = json_encode(ListBuilder::build($make(), 'test', 'http://127.0.0.1:9/cb'), JSON_UNESCAPED_SLASHES);
        $ticket = (new LocalDriver(new Client()))->create($body, Signature::headers('test-secret', $body));

        $response = (new Client())->get('http://localhost/zips/'.$ticket->id, [
            'curl' => [CURLOPT_UNIX_SOCKET_PATH => self::$socket],
        ]);
        $serverPath = self::$dir.'/server.zip';
        file_put_contents($serverPath, (string) $response->getBody());

        $this->assertSame(filesize($serverPath), (int) $response->getHeaderLine('Content-Length'));
        $this->assertSame($ticket->size, filesize($serverPath));

        $server = new ZipArchive();
        $this->assertTrue($server->open($serverPath, ZipArchive::CHECKCONS), 'server zip fails CHECKCONS');
        $php = new ZipArchive();
        $this->assertTrue($php->open($phpPath));

        $this->assertSame($php->numFiles, $server->numFiles);
        $this->assertSame($php->getArchiveComment(), $server->getArchiveComment());

        for ($i = 0; $i < $php->numFiles; $i++) {
            $p = $php->statIndex($i);
            $s = $server->statIndex($i);
            $this->assertSame($p['name'], $s['name']);
            $this->assertSame($p['crc'], $s['crc'], $p['name']);
            $this->assertSame($p['size'], $s['size'], $p['name']);
            $this->assertSame($php->getCommentIndex($i), $server->getCommentIndex($i), $p['name']);
            $this->assertSame($php->getFromIndex($i), $server->getFromIndex($i), $p['name']);
        }

        $server->close();
        $php->close();
    }
}
