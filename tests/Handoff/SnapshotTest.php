<?php

namespace STS\ZipStream\Tests\Handoff;

use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use STS\ZipStream\Builder;
use STS\ZipStream\Facades\Zip;
use STS\ZipStream\Handoff\Snapshot;
use STS\ZipStream\Models\File;
use STS\ZipStream\Models\LocalFile;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\OutputStream;
use STS\ZipStream\ZipStreamServiceProvider;

class SnapshotTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Any S3 request fails the test: the rebuilt Builder must do no I/O.
        $this->app->instance('zipstream.s3client', new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
            'http_handler' => function () {
                throw new RuntimeException('S3 was called');
            },
        ]));
    }

    protected function original(string $localPath): Builder
    {
        return (new Builder())
            ->setName('photos')
            ->setComment('zip comment')
            ->setMeta(['order' => 7, 'user' => 'ann'])
            ->add((new S3File('s3://bucket/a/1.jpg', 'a/1.jpg'))->setFilesize(2048)->setComment('first'))
            ->add(new LocalFile($localPath, 'local.txt'))
            ->addRaw('hello', 'raw/d.csv')
            ->addDirectory('empty');
    }

    public function test_rebuilt_fingerprint_matches()
    {
        $path = tempnam(sys_get_temp_dir(), 'zs');
        file_put_contents($path, 'local!');
        $zip = $this->original($path);

        Snapshot::store('abc', $zip, [2048, 6, 5]);
        $rebuilt = Snapshot::pull('abc');

        $this->assertSame($zip->getFingerprint(), $rebuilt->getFingerprint());
        $this->assertSame('photos.zip', $rebuilt->getOutputName());
        $this->assertSame('zip comment', $rebuilt->getComment());
        $this->assertSame(['order' => 7, 'user' => 'ann'], $rebuilt->getMeta()->all());
        $this->assertSame(['empty'], $rebuilt->getDirectories());
        $this->assertSame([2048, 6, 5], $rebuilt->getFiles()->map->getFilesize()->all());
        $this->assertSame(['first', '', ''], $rebuilt->getFiles()->map->getComment()->all());
        $this->assertNull(Snapshot::pull('abc'), 'pull removes the snapshot');

        unlink($path);
    }

    public function test_rebuild_does_no_io()
    {
        $path = tempnam(sys_get_temp_dir(), 'zs');
        $zip = $this->original($path);
        Snapshot::store('abc', $zip, [2048, 0, 5]);
        unlink($path);

        $rebuilt = Snapshot::pull('abc');

        $this->assertSame([2048, 0, 5], $rebuilt->getFiles()->map->getFilesize()->all());
        $this->assertIsString($rebuilt->getFingerprint());
    }

    public function test_options_restored()
    {
        $zip = (new Builder())->add(File::make('data', 'x.txt')->setOption('custom', ['a' => 1]));
        Snapshot::store('abc', $zip, [4]);

        $this->assertSame(['a' => 1], Snapshot::pull('abc')->getFiles()->first()->getOption('custom'));
    }

    public function test_custom_factory_type_restored()
    {
        Zip::extend(CustomFile::class);
        $zip = (new Builder())->add('custom://thing', 'thing.txt');
        $this->assertInstanceOf(CustomFile::class, $zip->getFiles()->first());

        Snapshot::store('abc', $zip, [3]);
        $file = Snapshot::pull('abc')->getFiles()->first();

        $this->assertInstanceOf(CustomFile::class, $file);
        $this->assertSame('custom://thing', $file->getSource());
        $this->assertSame(3, $file->getFilesize());
    }

    public function test_missing_snapshot_is_null()
    {
        $this->assertNull(Snapshot::pull('nope'));
    }
}

class CustomFile extends File
{
    public static function supports(string $source): bool
    {
        return str_starts_with($source, 'custom://');
    }

    public function canPredictZipDataSize(): bool
    {
        return true;
    }

    protected function calculateFilesize(): int
    {
        throw new RuntimeException('size looked up');
    }

    protected function buildReadableStream(): StreamInterface
    {
        return Utils::streamFor('');
    }

    protected function buildWritableStream(): OutputStream
    {
        throw new RuntimeException('not writable');
    }
}
