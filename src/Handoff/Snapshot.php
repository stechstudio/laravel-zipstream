<?php

namespace STS\ZipStream\Handoff;

use Illuminate\Support\Facades\Cache;
use STS\ZipStream\Builder;

class Snapshot
{
    public static function key(string $id): string
    {
        return "zipstream:handoff:{$id}";
    }

    /**
     * Save what a listener needs to rebuild the Builder when the callback arrives.
     * Holds no presigned URLs or secrets.
     */
    public static function store(string $id, Builder $zip, array $sizes): void
    {
        $snapshot = [
            'name' => $zip->getOutputName(),
            'comment' => $zip->getComment(),
            'meta' => $zip->getMeta()->all(),
            'directories' => $zip->getDirectories(),
            'files' => $zip->getFiles()->values()->map(fn ($file, $i) => [
                'class' => get_class($file),
                'source' => $file->getSource(),
                'zipPath' => $file->getZipPath(),
                'size' => $sizes[$i],
                'comment' => $file->getComment(),
                'options' => $file->getOptions(),
            ])->all(),
        ];

        // Fail loudly here, with PHP's own message, rather than inside the cache store.
        serialize($snapshot['meta']);

        Cache::put(self::key($id), $snapshot, (int) config('zipstream.handoff.url_lifetime') + 3600);
    }

    /**
     * Take the snapshot out of the cache and rebuild a read-only Builder from it.
     * Every size comes from the snapshot, so nothing here touches S3, disks or URLs.
     */
    public static function pull(string $id): ?Builder
    {
        $snapshot = Cache::pull(self::key($id));

        if (!is_array($snapshot)) {
            return null;
        }

        $zip = (new Builder())
            ->setName($snapshot['name'])
            ->setComment($snapshot['comment'])
            ->setMeta($snapshot['meta']);

        foreach ($snapshot['directories'] as $directory) {
            $zip->addDirectory($directory);
        }

        foreach ($snapshot['files'] as $entry) {
            $file = (new $entry['class']($entry['source'], $entry['zipPath']))
                ->setFilesize($entry['size'])
                ->setComment($entry['comment']);

            foreach ($entry['options'] as $name => $value) {
                $file->setOption($name, $value);
            }

            $zip->add($file);
        }

        return $zip;
    }
}
