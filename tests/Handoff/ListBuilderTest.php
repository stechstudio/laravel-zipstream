<?php

namespace STS\ZipStream\Tests\Handoff;

use Aws\S3\S3Client;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Builder;
use STS\ZipStream\Exceptions\HandoffNotSupportedException;
use STS\ZipStream\Handoff\ListBuilder;
use STS\ZipStream\Models\File;
use STS\ZipStream\Models\LocalFile;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\OutputStream;
use STS\ZipStream\ZipStreamServiceProvider;
use Psr\Http\Message\StreamInterface;
use ZipStream\CompressionMethod;

class ListBuilderTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function zip(): Builder
    {
        return (new Builder())->setName('photos')->addRaw('x', 'x.txt')->handoff();
    }

    public function test_handoff_marks_the_builder()
    {
        $zip = new Builder();
        $this->assertFalse($zip->isHandedOff());
        $this->assertSame($zip, $zip->handoff());
        $this->assertTrue($zip->isHandedOff());
    }

    public function test_no_problems_for_a_plain_zip()
    {
        $this->assertSame([], ListBuilder::problems($this->zip()));
    }

    public function test_problem_cache_set()
    {
        $zip = $this->zip()->cache(new \GuzzleHttp\Psr7\Stream(fopen('php://memory', 'w+')));

        $this->assertTrue($zip->hasCache());
        $this->assertCount(1, ListBuilder::problems($zip));
        $this->assertStringContainsString('cache', ListBuilder::problems($zip)[0]);
    }

    public function test_cache_to_local_adds_cache_target()
    {
        $zip = $this->zip()->cache('/tmp/zs-x/out.zip');

        $this->assertSame([], ListBuilder::problems($zip));
        $this->assertSame(['path' => '/tmp/zs-x/out.zip'], ListBuilder::build($zip, 'k', 'https://app/cb')['cache']);
        $this->assertFileDoesNotExist('/tmp/zs-x/out.zip');
    }

    public function test_cache_to_stream_is_a_problem()
    {
        $problems = ListBuilder::problems($this->zip()->cache(new \GuzzleHttp\Psr7\Stream(fopen('php://memory', 'w+'))));

        $this->assertSame(["cache() to a stream can't be handed off; pass a file path or disk"], $problems);
    }

    public function test_cache_to_anonymous_s3_is_a_problem()
    {
        config(['zipstream.aws_anonymous_client' => true]);

        $problems = ListBuilder::problems($this->zip()->cache('s3://bucket/out.zip'));

        $this->assertSame(['cache() to s3://bucket/out.zip needs S3 credentials to presign the upload'], $problems);
    }

    public function test_save_to_stream_is_a_problem()
    {
        $problems = ListBuilder::problems($this->zip(), null, new OutputStream(fopen('php://memory', 'w+')));

        $this->assertSame(["saveTo() to a stream can't be handed off; pass a file path or disk"], $problems);
    }

    public function test_save_to_custom_writable_without_target_is_a_problem()
    {
        $problems = ListBuilder::problems($this->zip(), null, new PlainWritable('/tmp/out.zip'));

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('does not implement HandoffTarget', $problems[0]);
    }

    public function test_target_overriding_write_method_is_a_problem()
    {
        $problems = ListBuilder::problems($this->zip(), null, new EncryptingLocalFile('/tmp/out.zip'));

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('overrides buildWritableStream() but not toHandoffTarget()', $problems[0]);
    }

    public function test_build_has_targets_only_when_set()
    {
        $list = ListBuilder::build($this->zip(), 'k', 'https://app/cb');
        $this->assertArrayNotHasKey('cache', $list);
        $this->assertArrayNotHasKey('save', $list);

        $list = ListBuilder::build($this->zip(), 'k', 'https://app/cb', null, new LocalFile('/tmp/o.zip'));
        $this->assertSame(['path' => '/tmp/o.zip'], $list['save']);
    }

    public function test_problem_then_set()
    {
        $zip = $this->zip()->then(fn () => null);

        $this->assertTrue($zip->hasAfterProcessing());
        $this->assertCount(1, ListBuilder::problems($zip));
        $this->assertStringContainsString('then()', ListBuilder::problems($zip)[0]);
    }

    public function test_problem_deflate_config()
    {
        config(['zipstream.compression_method' => 'deflate']);

        $problems = ListBuilder::problems($this->zip());
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('deflate', $problems[0]);
    }

    public function test_problem_deflate_file_option()
    {
        $file = File::make('data', 'deflated.txt')->setOption('compressionMethod', CompressionMethod::DEFLATE);
        $zip = $this->zip()->add($file);

        $problems = ListBuilder::problems($zip);
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('deflated.txt', $problems[0]);
        $this->assertStringContainsString('deflate', $problems[0]);
    }

    public function test_problem_file_not_a_handoff_source()
    {
        $zip = $this->zip()->add(new PlainFile('/tmp/plain.txt', 'plain.txt'));

        $problems = ListBuilder::problems($zip);
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('plain.txt', $problems[0]);
        $this->assertStringContainsString('HandoffSource', $problems[0]);
    }

    public function test_problem_data_over_limit()
    {
        $zip = $this->zip()->addRaw(str_repeat('a', 1048576), 'big.txt');

        $problems = ListBuilder::problems($zip);
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('1048577', $problems[0]);

        $this->assertSame([], ListBuilder::problems((new Builder())->addRaw(str_repeat('a', 1048576), 'ok.txt')));
    }

    public function test_all_problems_reported_together()
    {
        config(['zipstream.compression_method' => 'deflate']);
        $zip = $this->zip()->then(fn () => null);

        $e = new HandoffNotSupportedException(ListBuilder::problems($zip));

        $this->assertCount(2, $e->problems);
        $this->assertSame(implode('; ', $e->problems), $e->getMessage());
    }

    protected function s3Client(): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
        ]);
    }

    public function test_service_refuses_local_files()
    {
        config(['zipstream.handoff.driver' => 'service']);
        $zip = $this->zip()->add(new LocalFile('/var/www/storage/a.txt', 'a.txt'));

        $this->assertSame(
            ["a.txt is a local file, which the service driver can't read; store it on S3 or another URL source"],
            ListBuilder::problems($zip)
        );
    }

    public function test_service_refuses_local_cache_and_save()
    {
        config(['zipstream.handoff.driver' => 'service']);

        $problems = ListBuilder::problems($this->zip()->cache('/tmp/x.zip'), null, new LocalFile('/tmp/out/photos.zip'));

        $this->assertSame([
            "cache() to /tmp/x.zip is a local file, which the service driver can't write; use an S3 disk",
            "saveTo() to /tmp/out/photos.zip is a local file, which the service driver can't write; use an S3 disk",
        ], $problems);
    }

    public function test_service_allows_s3_url_and_raw()
    {
        config(['zipstream.handoff.driver' => 'service']);
        $client = $this->s3Client();
        $zip = $this->zip()
            ->add((new S3File('s3://my-bucket/a.jpg', 'a.jpg'))->setS3Client($client))
            ->add('https://files.example.com/b.jpg', 'b.jpg')
            ->cache((new S3File('s3://my-bucket/cache.zip'))->setS3Client($client));

        $this->assertSame([], ListBuilder::problems($zip, null, (new S3File('s3://my-bucket/out.zip'))->setS3Client($client)));
    }

    public function test_local_driver_still_allows_local_files()
    {
        $zip = $this->zip()->add(new LocalFile('/var/www/storage/a.txt', 'a.txt'))->cache('/tmp/x.zip');

        $this->assertSame([], ListBuilder::problems($zip, null, new LocalFile('/tmp/out/photos.zip')));
    }

    public function test_list_shape()
    {
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
        ]);

        $zip = (new Builder())
            ->setName('photos')
            ->setComment('zip comment')
            ->add((new S3File('s3://my-bucket/a/1.jpg', 'a/1.jpg'))->setS3Client($client)->setFilesize(2048)->setComment('first'))
            ->add(new LocalFile('/var/www/storage/c.txt', 'c.txt'))
            ->addRaw('hello', 'd.csv')
            ->addDirectory('empty')
            ->handoff();

        $list = ListBuilder::build($zip, 'app1', 'https://app.test/_zipstream-callback');

        $url = $list['files'][0]['url'];
        $this->assertStringStartsWith('https://my-bucket.s3.amazonaws.com/a/1.jpg?', $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);

        $this->assertSame([
            'v' => 1,
            'key' => 'app1',
            'name' => 'photos.zip',
            'comment' => 'zip comment',
            'files' => [
                ['name' => 'a/1.jpg', 'size' => 2048, 'url' => $url, 'comment' => 'first'],
                ['name' => 'c.txt', 'path' => '/var/www/storage/c.txt'],
                ['name' => 'd.csv', 'data' => base64_encode('hello')],
            ],
            'directories' => ['empty/'],
            'callback' => 'https://app.test/_zipstream-callback',
        ], $list);
    }

    public function test_names_filtered_like_zipstream_php()
    {
        $zip = (new Builder())
            ->addRaw('1', 'a:b?.txt')
            ->addRaw('2', '/lead.txt')
            ->addRaw('3', 'w\\x*y"z<>|.txt')
            ->addDirectory('/dir:one');

        $list = ListBuilder::build($zip, 'k', 'https://cb');

        $this->assertSame(['a_b_.txt', 'lead.txt', 'w_x_y_z___.txt'], array_column($list['files'], 'name'));
        $this->assertSame(['dir_one/'], $list['directories']);
    }

    public function test_ascii_filenames_applied_before_filter()
    {
        config(['zipstream.ascii_filenames' => true]);
        $list = ListBuilder::build((new Builder())->addRaw('1', 'Föö.txt'), 'k', 'https://cb');
        $this->assertSame('Foo.txt', $list['files'][0]['name']);

        config(['zipstream.ascii_filenames' => false]);
        $list = ListBuilder::build((new Builder())->addRaw('1', 'Föö.txt'), 'k', 'https://cb');
        $this->assertSame('Föö.txt', $list['files'][0]['name']);
    }

    public function test_problem_subclass_changes_how_a_file_is_read()
    {
        $zip = $this->zip()
            ->add(new ReversingFile('/tmp/r.txt', 'reversed.txt'))
            ->add(new SizedFile('/tmp/s.txt', 'sized.txt'))
            ->add(new SelfServingFile('/tmp/t.txt', 'own.txt'));

        $problems = ListBuilder::problems($zip);
        $this->assertCount(2, $problems);
        $this->assertStringContainsString('reversed.txt', $problems[0]);
        $this->assertStringContainsString(ReversingFile::class, $problems[0]);
        $this->assertStringContainsString('sized.txt', $problems[1]);
    }

    public function test_builtin_types_pass_the_read_override_check()
    {
        $client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret']]);

        $zip = (new Builder())
            ->add((new S3File('s3://my-bucket/a.jpg', 'a.jpg'))->setS3Client($client)->setFilesize(1))
            ->add(new \STS\ZipStream\Models\HttpFile('https://example.com/b.txt', 'b.txt'))
            ->add(new LocalFile('/tmp/c.txt', 'c.txt'))
            ->addRaw('d', 'd.txt');

        $this->assertSame([], ListBuilder::problems($zip));
    }

    public function test_duplicate_directories_sent_once()
    {
        $list = ListBuilder::build((new Builder())->addDirectory('d')->addDirectory('d/')->addDirectory('e'), 'k', 'https://cb');

        $this->assertSame(['d/', 'e/'], $list['directories']);
    }
}

class PlainFile extends File
{
    public function canPredictZipDataSize(): bool
    {
        return true;
    }

    protected function calculateFilesize(): int
    {
        return 0;
    }

    protected function buildReadableStream(): StreamInterface
    {
        return \GuzzleHttp\Psr7\Utils::streamFor('');
    }

    protected function buildWritableStream(): OutputStream
    {
        throw new \RuntimeException('not writable');
    }
}

class ReversingFile extends LocalFile
{
    protected function buildReadableStream(): StreamInterface
    {
        return \GuzzleHttp\Psr7\Utils::streamFor(strrev((string) parent::buildReadableStream()));
    }
}

class SizedFile extends LocalFile
{
    public function calculateFilesize(): int
    {
        return 1;
    }
}

class SelfServingFile extends LocalFile
{
    protected function buildReadableStream(): StreamInterface
    {
        return \GuzzleHttp\Psr7\Utils::streamFor('own');
    }

    public function toHandoffSource(): array
    {
        return ['data' => 'own'];
    }
}

class PlainWritable extends File
{
    public static function supports(string $source): bool { return false; }
    public static function supportsWriting(): bool { return true; }
    protected function buildReadableStream(): StreamInterface { throw new \LogicException(); }
    protected function buildWritableStream(): OutputStream { return new OutputStream(fopen('php://memory', 'w')); }
    public function canPredictZipDataSize(): bool { return true; }
    protected function calculateFilesize(): int { return 0; }
}

class EncryptingLocalFile extends LocalFile
{
    protected function buildWritableStream(): OutputStream { return parent::buildWritableStream(); }
}
