<?php

namespace STS\ZipStream\Handoff;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Coroutine;
use GuzzleHttp\Promise\Each;
use Illuminate\Support\Facades\Log;
use STS\ZipStream\Models\S3File;

/**
 * Fills in missing S3 file sizes with a few bulk listings, so the hand-off server
 * doesn't look each one up. One ListObjectsV2 page sizes up to 1,000 files.
 *
 * A size only saves the server a lookup, so this never makes things worse: a file
 * the listings don't return, or can't reach, is left for the server to look up.
 */
class S3Sizes
{
    /** Listings running at once. */
    public const CONCURRENCY = 8;

    /** Files one page must be able to size, on average, to be worth another page. */
    public const FILES_PER_PAGE = 100;

    /**
     * @param  iterable<mixed>  $files  any files; only unsized S3Files are touched
     */
    public function fill(iterable $files): void
    {
        $groups = $this->groups($files);

        if (!$groups) {
            return;
        }

        $failed = null;
        $listings = (function () use ($groups, &$failed) {
            foreach ($groups as $group) {
                yield Coroutine::of(fn () => $this->list(...$group))
                    ->otherwise(function ($e) use (&$failed) {
                        if (!$e instanceof AwsException) {
                            throw $e;
                        }
                        $failed ??= $e;
                    });
            }
        })();

        Each::ofLimit($listings, self::CONCURRENCY)->wait();

        if ($failed) {
            Log::info("zipstream: couldn't list S3 file sizes, the hand-off server will look them up", ['error' => $failed->getMessage()]);
        }
    }

    /**
     * Unsized S3 files by client, bucket, and folder, as [client, bucket, files by key].
     * A folder with one file is left out: a lookup costs the server no more than a listing.
     */
    protected function groups(iterable $files): array
    {
        $groups = [];

        foreach ($files as $file) {
            if (!$this->sizable($file)) {
                continue;
            }
            [$bucket, $key] = explode('/', substr($file->getSource(), strlen('s3://')), 2) + [1 => ''];
            $client = $file->getS3Client();
            $folder = ($slash = strrpos($key, '/')) === false ? '' : substr($key, 0, $slash + 1);
            $id = spl_object_id($client)."\0{$bucket}\0{$folder}";

            $groups[$id] ??= [$client, $bucket, []];
            $groups[$id][2][$key][] = $file;
        }

        return array_values(array_filter($groups, fn ($group) => count($group[2]) > 1 || count(reset($group[2])) > 1));
    }

    /**
     * Only an S3File that reads the object as it is, so the listed size is the size it sends.
     */
    protected function sizable(mixed $file): bool
    {
        if (!$file instanceof S3File || $file->hasKnownFilesize() || $file->getSource() === '') {
            return false;
        }
        foreach ([...ListBuilder::READ_METHODS, 'toHandoffSource'] as $method) {
            if (is_subclass_of((new \ReflectionMethod($file, $method))->getDeclaringClass()->getName(), S3File::class)) {
                return false;
            }
        }

        return true;
    }

    /**
     * List the group's keys in order, from its first key to just past its last.
     *
     * @param  array<string, S3File[]>  $wanted
     */
    protected function list(S3Client $client, string $bucket, array $wanted): \Generator
    {
        $keys = array_map('strval', array_keys($wanted));
        sort($keys, SORT_STRING);
        $first = $keys[0];
        $last = end($keys);
        $prefix = $this->commonPrefix($first, $last);

        $params = ['Bucket' => $bucket, 'Prefix' => $prefix];
        if (strlen($first) > strlen($prefix)) {
            // Lists from $first itself: every key after its prefix.
            $params['StartAfter'] = substr($first, 0, -1);
        }

        // The first page often starts short of a full one, so allow one more.
        $pages = 1 + (int) ceil(count($keys) / self::FILES_PER_PAGE);

        for ($page = 0; $page < $pages; $page++) {
            $result = yield $client->listObjectsV2Async($params);
            $seen = null;

            foreach ($result['Contents'] ?? [] as $object) {
                $seen = (string) $object['Key'];
                foreach ($wanted[$seen] ?? [] as $file) {
                    $file->setFilesize((int) $object['Size']);
                }
            }

            if (!$result['IsTruncated'] || $seen === null || strcmp($seen, $last) >= 0) {
                return;
            }
            $params['ContinuationToken'] = $result['NextContinuationToken'];
        }
    }

    protected function commonPrefix(string $a, string $b): string
    {
        $n = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }

        return substr($a, 0, $i);
    }
}
