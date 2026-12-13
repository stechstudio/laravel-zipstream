<?php

namespace STS\ZipStream\Handoff;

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

    /** Files a page must size for the next page to be worth fetching. */
    public const FILES_PER_PAGE = 100;

    /** Seconds one listing request may take. */
    public const TIMEOUT = 5;

    protected float $deadline;

    /**
     * @param  float  $seconds  how long all the listings may take; files not sized by then are left
     */
    public function __construct(float $seconds = 10.0)
    {
        $this->deadline = microtime(true) + $seconds;
    }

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
                if ($this->pastDeadline()) {
                    return;
                }
                // A failed listing leaves its files for the server, whatever went wrong.
                yield Coroutine::of(fn () => $this->list(...$group))
                    ->otherwise(function ($e) use (&$failed) {
                        $failed ??= $e;
                    });
            }
        })();

        Each::ofLimit($listings, self::CONCURRENCY)->wait();

        if ($failed) {
            $error = $failed instanceof \Throwable ? $failed->getMessage() : (string) json_encode($failed);
            Log::info("zipstream: couldn't list S3 file sizes, the hand-off server will look them up", ['error' => $error]);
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

            $groups[$id] ??= [$client, $bucket, $folder, []];
            $groups[$id][3][$key][] = $file;
        }

        return array_values(array_filter($groups, fn ($group) => count($group[3]) > 1 || count(reset($group[3])) > 1));
    }

    /**
     * Only an S3File that reads the object as it is, so the listed size is the size it sends.
     */
    protected function sizable(mixed $file): bool
    {
        if (!$file instanceof S3File || $file->hasKnownFilesize() || $file->getSource() === '') {
            return false;
        }
        foreach ([...ListBuilder::READ_METHODS, 'toHandoffSource', 'presign', 'bucketAndKey'] as $method) {
            if (is_subclass_of((new \ReflectionMethod($file, $method))->getDeclaringClass()->getName(), S3File::class)) {
                return false;
            }
        }

        return true;
    }

    /**
     * List the folder in key order, from the group's first key to just past its last,
     * and stop early once a page sizes too few files to be worth the next.
     *
     * @param  array<string, S3File[]>  $wanted
     */
    protected function list(S3Client $client, string $bucket, string $folder, array $wanted): \Generator
    {
        $keys = array_map('strval', array_keys($wanted));
        sort($keys, SORT_STRING);
        $last = end($keys);

        // Starts at the first key: StartAfter is that key less its last character,
        // cut between characters so it stays valid UTF-8. Encoded keys survive XML,
        // which would turn a CR in a key into a LF.
        $params = [
            'Bucket' => $bucket,
            'Prefix' => $folder,
            'MaxKeys' => min(1000, max(self::FILES_PER_PAGE, 4 * count($keys))),
            'EncodingType' => 'url',
            '@http' => ['timeout' => self::TIMEOUT, 'connect_timeout' => self::TIMEOUT],
        ];
        if (strlen($keys[0]) > strlen($folder)) {
            $params['StartAfter'] = mb_substr($keys[0], 0, -1, 'UTF-8');
        }

        while (true) {
            $result = yield $client->listObjectsV2Async($params);
            $seen = null;
            $sized = 0;

            foreach ($result['Contents'] ?? [] as $object) {
                // Decoded as the SDK decodes ListObjects keys: S3 encodes a space as +.
                $seen = urldecode((string) $object['Key']);
                foreach ($wanted[$seen] ?? [] as $file) {
                    $file->setFilesize((int) $object['Size']);
                    $sized++;
                }
            }

            $token = $result['NextContinuationToken'] ?? null;
            if (!$result['IsTruncated'] || $seen === null || strcmp($seen, $last) >= 0 || $sized < self::FILES_PER_PAGE
                || !$token || $token === ($params['ContinuationToken'] ?? null) || $this->pastDeadline()) {
                return;
            }
            $params['ContinuationToken'] = $token;
        }
    }

    protected function pastDeadline(): bool
    {
        return microtime(true) >= $this->deadline;
    }
}
