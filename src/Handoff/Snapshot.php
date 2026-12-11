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
}
