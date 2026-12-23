<?php

use GuzzleHttp\Psr7\BufferStream;
use Illuminate\Support\Str;
use STS\ZipStream\Builder;
use STS\ZipStream\Models\File;
use STS\ZipStream\Models\LocalFile;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Facades\Zip;
use STS\ZipStream\ZipStreamServiceProvider;

class ZipTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function getPackageAliases($app)
    {
        return [
            'Zip' => Zip::class
        ];
    }

    /**
     * flush() sends the web response's headers, so a save during a request must not
     * call it: the app's own response would then go out empty.
     */
    public function testSavingDoesNotFlushOutput()
    {
        $flushes = [];
        \Illuminate\Support\Facades\Event::listen(\STS\ZipStream\Events\ZipStreaming::class, function ($e) use (&$flushes) {
            $flushes[] = (new ReflectionProperty($e->zip, 'flushOutput'))->getValue($e->zip);
        });

        Zip::create('a.zip')->addRaw('hi', 'hi.txt')->saveTo(new BufferStream());
        ob_start();
        Zip::create('b.zip')->addRaw('hi', 'hi.txt')->response()->sendContent();
        ob_end_clean();

        $this->assertSame([false, true], $flushes);
    }

    public function testSaveZipOutput()
    {
        $testrun = microtime();
        file_put_contents("/tmp/test1.txt", "this is the first test file for test run $testrun");
        file_put_contents("/tmp/test2.txt", "this is the second test file for test run $testrun");

        /** @var Builder $zip */
        $zip = Zip::create("test.zip", ["/tmp/test1.txt", "/tmp/test2.txt"]);

        // Create a random folder path that doesn't exist, so we know it was created
        $dir = "/tmp/" . Str::random();
        $zip->saveTo($dir);

        $this->assertTrue(file_exists("$dir/test.zip"));

		$z = new ZipArchive();
        $z->open("$dir/test.zip");
        $this->assertEquals("this is the first test file for test run $testrun", $z->getFromIndex(0));

        unlink("$dir/test.zip");
    }

    public function testSaveZipOutputWithCaching()
    {
        $testrun = microtime();
        file_put_contents("/tmp/test1.txt", "this is the first test file for test run $testrun");
        file_put_contents("/tmp/test2.txt", "this is the second test file for test run $testrun");

        /** @var Builder $zip */
        $zip = Zip::create("test.zip", ["/tmp/test1.txt", "/tmp/test2.txt"]);

        // Create a random folder path that doesn't exist, so we know it was created
        $dir = "/tmp/" . Str::random();

        // This time we're going to CACHE the file to disk while setting the primary output elsewhere
        $zip->cache("$dir/test.zip");

        // We'll save it to a memory buffer as the primary output
        $size = $zip->saveTo($stream = new BufferStream());

        $this->assertTrue(file_exists("$dir/test.zip"));

        // We should now have a matching buffer size and cached zip file on disk
        $this->assertEquals($size, $stream->getSize());
        $this->assertEquals($size, filesize("$dir/test.zip"));

        unlink("$dir/test.zip");
    }

    public function testAfterProcessingCallback()
    {
        $testrun = microtime();
        file_put_contents("/tmp/test1.txt", "this is the first test file for test run $testrun");
        file_put_contents("/tmp/test2.txt", "this is the second test file for test run $testrun");

        /** @var Builder $zip */
        $zip = Zip::create("test.zip", ["/tmp/test1.txt", "/tmp/test2.txt"]);
        $result = null;
        $zip->then(function($builder, $zip, $size) use(&$result) {
            $result = "Zip finished streaming with a total of $size bytes";
        });

        $this->assertNull($result);

        $dir = "/tmp/" . Str::random();
        $zip->saveTo($dir);

        $this->assertEquals("Zip finished streaming with a total of " . filesize("$dir/test.zip") . " bytes", $result);
        unlink("$dir/test.zip");
    }

    public function testZipHas()
    {
        $testrun = microtime();
        file_put_contents("/tmp/test1.txt", "this is the first test file for test run $testrun");
        file_put_contents("/tmp/test2.txt", "this is the second test file for test run $testrun");

        /** @var Builder $zip */
        $zip = Zip::create("test.zip", [
            "/tmp/test1.txt",
            "/tmp/test2.txt" => "/subfolder/test2.txt"
        ]);

        $this->assertTrue($zip->has("test1.txt"));
        $this->assertTrue($zip->has("/test1.txt"));
        $this->assertFalse($zip->has("test2.txt"));
        $this->assertTrue($zip->has("subfolder/test2.txt"));
        $this->assertTrue($zip->has("/subfolder/test2.txt"));
    }

    public function testSaveToDisk()
    {
        config([
            'filesystems.disks.tmp' => [
                'driver' => 'local',
                'root' => '/tmp',
                'prefix' => 'my-prefix',
            ],
        ]);

        $testrun = microtime();
        file_put_contents("/tmp/test1.txt", "this is the first test file for test run $testrun");
        file_put_contents("/tmp/test2.txt", "this is the second test file for test run $testrun");

        /** @var Builder $zip */
        $zip = Zip::create("test.zip", ["/tmp/test1.txt", "/tmp/test2.txt"]);

        $folder = Str::random();
        $zip->saveToDisk('tmp', $folder);

        $this->assertTrue(file_exists("/tmp/my-prefix/$folder/test.zip"));
        unlink("/tmp/my-prefix/$folder/test.zip");
    }

    public function testEmptyDirectory()
    {
        $testrun = microtime();
        file_put_contents("/tmp/test1.txt", "this is the first test file for test run $testrun");

        /** @var Builder $zip */
        $zip = Zip::create("test.zip", ["/tmp/test1.txt"])->addDirectory($directory = Str::random());

        // Create a random folder path that doesn't exist, so we know it was created
        $dir = "/tmp/" . Str::random();
        $zip->saveTo($dir);

        $this->assertTrue(file_exists("$dir/test.zip"));

		$z = new ZipArchive();
        $z->open("$dir/test.zip");
        $this->assertEquals(2, $z->numFiles);
        $this->assertNotFalse($z->getFromName($directory . "/"));

        $z->extractTo($dir . "/extracted");
        $this->assertTrue(file_exists("$dir/extracted/$directory/"));
        $this->assertTrue(is_dir("$dir/extracted/$directory/"));

        rmdir("$dir/extracted/$directory/");
        unlink("$dir/extracted/test1.txt");
        unlink("$dir/test.zip");
    }

    public function test_cache_to_file_is_not_opened_until_streamed()
    {
        $path = sys_get_temp_dir().'/zs-cache-'.uniqid().'.zip';
        file_put_contents($path, 'old');

        $zip = (new Builder())->addRaw('hello', 'a.txt')->cache($path);
        $this->assertSame('old', file_get_contents($path));

        $zip->saveTo(new \STS\ZipStream\OutputStream(fopen('php://memory', 'w+')));

        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($path));
        $this->assertSame('hello', $archive->getFromName('a.txt'));
        $archive->close();
        unlink($path);
    }

    public function testAddWithSize()
    {
        $zip = Zip::create('my.zip')
            ->add('https://example.com/a.jpg', 'a.jpg', size: 123)
            ->add(new LocalFile('/tmp/b.jpg'), size: 0)
            ->add('/tmp/c.jpg');

        [$a, $b, $c] = $zip->getFiles()->all();

        $this->assertSame(123, $a->getFilesize());
        $this->assertTrue($b->hasKnownFilesize());
        $this->assertSame(0, $b->getFilesize());
        $this->assertFalse($c->hasKnownFilesize());
    }

    public function testAddFromDiskWithSizeAndDefaultName()
    {
        config(['filesystems.disks.tmp' => ['driver' => 'local', 'root' => '/tmp']]);

        $zip = Zip::create('my.zip')
            ->addFromDisk('tmp', 'folder/a.jpg')
            ->addFromDisk('tmp', 'b.jpg', 'Photo.jpg', size: 456);

        [$a, $b] = $zip->getFiles()->all();

        $this->assertSame('a.jpg', $a->getZipPath());
        $this->assertFalse($a->hasKnownFilesize());
        $this->assertSame('Photo.jpg', $b->getZipPath());
        $this->assertSame(456, $b->getFilesize());
    }
}
