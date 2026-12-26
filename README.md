# Streaming Zips with Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/stechstudio/laravel-zipstream.svg?style=flat-square)](https://packagist.org/packages/stechstudio/laravel-zipstream)
[![Total Downloads](https://img.shields.io/packagist/dt/stechstudio/laravel-zipstream.svg?style=flat-square)](https://packagist.org/packages/stechstudio/laravel-zipstream)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)
[![Tests](https://github.com/stechstudio/laravel-zipstream/actions/workflows/tests.yml/badge.svg)](https://github.com/stechstudio/laravel-zipstream/actions/workflows/tests.yml)

A fast and simple streaming zip file downloader for Laravel.

- Builds zip files from local files, S3 objects, HTTP URLs, raw strings, or any PSR-7 stream.
- Streams the download directly to your user. The download starts immediately while the zip is still being built, with no need to save it to disk first.
- Calculates the final zip size up front for the `Content-Length` header, so the browser can show an accurate download progress bar.
- Optionally [hands off](#hand-off-the-zip) zip building to a companion Go server or Cloudflare Worker so large downloads don't tie up your PHP workers.

## Quickstart

### 1. Install the package

```bash
composer require stechstudio/laravel-zipstream
```

The service provider and facade will be automatically wired up.

### 2. Return a zip from a controller

```php
use STS\ZipStream\Facades\Zip;

class ZipController
{
    public function build()
    {
        return Zip::create("package.zip", [
            "/path/to/Some File.pdf",
            "/path/to/Export.xlsx"
        ]);
    }
}
```

That's it! A `StreamedResponse` is returned and the zip contents are built and streamed out on the fly. Your user's browser will begin downloading `package.zip` immediately.

> [!NOTE]
> Upgrading from version 4? Check the [version 5 release notes](https://github.com/stechstudio/laravel-zipstream/releases/tag/5.0) first, as there are some breaking changes.

## Triggering downloads

Always start zip downloads with a normal browser navigation: a standard `<a href="...">` link, a regular HTML `<form>`, or `window.location`.

Don't trigger downloads with `fetch`, XHR/Axios, Inertia links, or by returning a zip directly from a Livewire action:

- With `fetch` or XHR, JavaScript has to buffer the entire response in browser memory before it can save the file, which breaks streaming and fails on large zips. If you use `handoff()` with a remote service or Cloudflare Worker, the cross-origin redirect will fail outright.
- Returning `Zip::create(...)` from a Livewire method may look like it works for small zips, but Livewire buffers the entire zip in memory before sending it back. That defeats streaming and will quickly exhaust memory on larger downloads. Instead, point a normal link at a standard Laravel controller route, or redirect the browser to that route from Livewire.

## Customize the internal zip path for a file

By default, any files you add will be stored in the root of the zip with their original filenames.

You can customize the filename and create subfolders within the zip by passing key/value pairs:

```php
Zip::create("package.zip", [

    // Will be stored as `Some File.pdf` in the zip
    "/path/to/Some File.pdf",

    // Will be stored as `Export.xlsx` in the zip
    "/path/to/data.xlsx" => 'Export.xlsx',

    // Will create a `log` subfolder in the zip and be stored as `log/details.txt`
    "/path/to/log.txt" => "log/details.txt"

]);
```

## Fluent usage

You can also add files one at a time:

```php
Zip::create("package.zip")
    ->add("/path/to/Some File.pdf")
    ->add("/path/to/data.xlsx", 'Export.xlsx')
    ->add("/path/to/log.txt", "log/details.txt");
```

## Add HTTP file sources

You can pass HTTP URLs as source filepaths. Note that zip filesize can only be calculated up front if the HTTP source returns a `Content-Length` header, and not all URLs do.

```php
Zip::create("package.zip")
    ->add("https://...", "myfile.pdf");
```

## Add raw file data

You can provide raw data instead of a filepath:

```php
Zip::create("package.zip")
    ->addRaw("...file contents...", "hello.txt");
```

## Add from storage disk

You can add files from a Laravel storage disk using `addFromDisk`, passing either the disk name or a disk instance as the first argument:

```php
Zip::create("package.zip")
    ->addFromDisk("local", "file.txt", "My File.txt")
    ->addFromDisk(Storage::disk("tmp"), "important.txt");
```

## Support for S3

### Install AWS SDK and configure S3

You can stream files directly from S3 into your zip:

1. Install the `aws/aws-sdk-php` package.
2. Set up an AWS IAM user with `s3:GetObject` permission for the S3 bucket and objects you want to zip.
3. Store your credentials as `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, and `AWS_DEFAULT_REGION` in your `.env` file.

### Add S3 files to your zip

Provide `s3://` paths when creating the zip:

```php
Zip::create("package.zip")
    ->add("s3://bucket-name/path/to/object.pdf", "Something.pdf");
```

By default, this package creates an S3 client using the same `.env` credentials Laravel uses. If needed, you can bind a custom S3 client to the `zipstream.s3client` container key, or pass your own client directly when adding a file by creating an `S3File` instance:

```php
use STS\ZipStream\Models\S3File;

// Create your own client however necessary
$s3 = new Aws\S3\S3Client();

Zip::create("package.zip")->add(
    S3File::make("s3://bucket-name/path/to/object.pdf")->setS3Client($s3)
);
```

Instead of writing an absolute `s3://` path, you can also use `addFromDisk` with a disk that uses the `s3` driver:

```php
Zip::create("package.zip")
    ->addFromDisk("s3", "object.pdf", "Something.pdf");
```

In this case, the S3 client from the storage disk will be used automatically.

## Specify your own filesizes

Looking up filesizes from remote sources like S3 or HTTP requires a separate request per file, which can add up quickly when you're zipping lots of files. If you already store filesizes in your database, you can speed things up significantly by passing them in yourself as `size`, in bytes.

Say you have a collection of Eloquent `$files` with a `size` attribute:

```php
// Retrieve file records from the database
$files = ...;

$zip = Zip::create("package.zip");

foreach ($files as $file) {
    $zip->add($file->path, $file->name, size: $file->size);
}
```

Or if you are adding from an S3 disk:

```php
$zip->addFromDisk('s3', $file->key, $file->name, size: $file->size);
```

If you build `File` models yourself, call `setFilesize()` on them instead.

## Configuration options

### Zip size prediction

By default, this package predicts the final zip size and sends a `Content-Length` header up front. That way users see accurate download progress even while the zip is being streamed as it's built.

This only works when files are not compressed.

If you run into issues with size prediction, you can turn it off in your `.env` file:

```env
ZIPSTREAM_PREDICT_SIZE=false
```

### Compression

By default, this package uses *no* compression. Two reasons for this:

1. Building zips is much faster and lighter on your CPU.
2. It makes it possible to predict the final zip size as mentioned above.

If you want to compress your zips, set `ZIPSTREAM_COMPRESSION_METHOD=deflate` in your `.env` file. Just keep in mind this disables the `Content-Length` header.

### Conflict strategy

If two or more files are added with the same path inside the zip, you can control what happens with `ZIPSTREAM_CONFLICT_STRATEGY`:

- `ZIPSTREAM_CONFLICT_STRATEGY=skip`: Keep the first file and skip the duplicate (default).
- `ZIPSTREAM_CONFLICT_STRATEGY=replace`: Keep the latest file and overwrite previous ones at that path.
- `ZIPSTREAM_CONFLICT_STRATEGY=rename`: Append a number to the conflicting filename, e.g. `file.txt` becomes `file_1.txt`.

Filenames are compared case-insensitively, so `FILE.txt` and `file.TXT` are treated as a conflict. If you only work on case-sensitive filesystems, you can set `ZIPSTREAM_CASE_INSENSITIVE_CONFLICTS=false`. Don't do this if you have Windows users opening your zips!

### Filename sanitization

By default, this package converts non-ASCII characters in file and folder names to ASCII using Laravel's `Str::ascii($path)`. For example, `中文_にほんご_Ч_Ɯ_☺_someascii.txt` becomes `__C___someascii.txt`.

If you want to preserve non-ASCII characters, disable this in your `.env` file:

```env
ZIPSTREAM_ASCII_FILENAMES=false
```

## Save zip to disk

Even though the main point of this package is streaming downloads without touching disk, there are times when you'll want to write a zip to disk instead.

Use `saveTo` to write the zip immediately. Note that it expects a folder path, and the zip filename will be appended to it:

```php
Zip::create("package.zip")
    // ... add files ...
    ->saveTo("/path/to/folder");
```

And yes, if you've properly set up and configured S3, you can save directly to an S3 bucket/path:

```php
Zip::create("package.zip")
    // ... add files ...
    ->saveTo("s3://bucket-name/path/to/folder");
```

Or save to a Laravel storage disk:

```php
Zip::create("package.zip")
    // ... add files ...
    ->saveToDisk("s3", "folder");
```

> [!WARNING]
> S3 has a 5 GB limit when objects are uploaded via a single stream like this. Saving a zip over 5 GB to S3 will fail. If you need larger zips on S3, save to local disk first and upload it with the S3 SDK's multipart uploader.

## Caching a zip while streaming the download

What if lots of users request the same zip? You can stream the zip to the user while *also* saving a cached copy for future requests.

Use `cache` with the full target path, including the filename:

```php
Zip::create("package.zip")
    // ... add files ...
    ->cache("/path/to/folder/some-unique-cache-name.zip");
```

Or cache to a storage disk:

```php
Zip::create("package.zip")
    // ... add files ...
    ->cacheToDisk("s3", "folder/some-unique-cache-name.zip");
```

For example, you might use an internal DB ID for the cache filename, so the next time someone requests that zip you can check whether it already exists and serve it directly.

## Events

When streaming through PHP, the package dispatches two events:

- `STS\ZipStream\Events\ZipStreaming`: Dispatched when a zip stream begins.
- `STS\ZipStream\Events\ZipStreamed`: Dispatched when a zip finishes streaming.

If you're using `handoff()`, see [Handoff events](#handoff-events) for the events fired instead.

## Custom file types

This package supports local files, S3, and HTTP URLs out of the box. If you need another file source (FTP, SFTP, encrypted filesystems, etc.), you can register your own file type.

Create a class extending `STS\ZipStream\Models\File` and implement the required methods:

```php
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\FilesystemAdapter;
use Psr\Http\Message\StreamInterface;
use STS\ZipStream\Models\File;
use STS\ZipStream\OutputStream;

class FtpFile extends File
{
    public static function supports(string $source): bool
    {
        return str_starts_with($source, 'ftp://') || str_starts_with($source, 'ftps://');
    }

    public static function supportsDisk(FilesystemAdapter $disk): bool
    {
        // Return true if this type can handle the given disk adapter
        return $disk->getAdapter() instanceof \League\Flysystem\Ftp\FtpAdapter;
    }

    protected function buildReadableStream(): StreamInterface
    {
        return Utils::streamFor(fopen($this->source, 'rb'));
    }

    protected function buildWritableStream(): OutputStream
    {
        return new OutputStream(fopen($this->source, 'wb'));
    }

    public function calculateFilesize(): int
    {
        return filesize($this->source);
    }

    public function canPredictZipDataSize(): bool
    {
        return true;
    }
}
```

Then register it in a service provider:

```php
use STS\ZipStream\Facades\Zip;

public function boot()
{
    Zip::extend(FtpFile::class);
}
```

Your custom type is checked before the built-in types, so you can also override default behavior by matching the same source patterns.

<a name="hand-off-downloads-to-zipstream-server"></a>

## Hand off the zip

By default, PHP builds and streams the zip inside your web request. That works great for small and medium downloads, and requires zero extra setup.

If you serve large zips or heavy download traffic, you can add `->handoff()` to pass the file list off to a dedicated Go server or Cloudflare Worker instead. Your controller code stays almost identical:

```php
return Zip::create('photos.zip', $files)
    ->setMeta(['order_id' => $order->id])
    ->handoff();
```

The resulting zip has the same files, filenames, and comments as one built by PHP. If the external builder is down or unreachable, the package logs a warning and falls back to streaming with PHP automatically.

Handoff is off until you turn it on with `ZIPSTREAM_HANDOFF_ENABLED=true` in `.env`. If you cache config, rebuild the cache afterward with `php artisan optimize`. While it's off, `->handoff()` streams with PHP. You can also set `zipstream.handoff.enabled` at runtime, such as for one tenant. The package adds two routes: `POST /_zipstream-callback`, which accepts only requests signed with your handoff secret, and `GET /_zipstream-check`, which needs a Laravel signed URL.

> Upgrading from 5.15 or earlier? Handoff used to be on by default. If you use `->handoff()`, add `ZIPSTREAM_HANDOFF_ENABLED=true` to `.env`, or your zips quietly go back to streaming with PHP.

### Four ways to build the zip

| Option | How it works | Best for | Trade-offs |
|---|---|---|---|
| **PHP (default)** | Built inside the request with [ZipStream-PHP](https://github.com/maennchen/ZipStream-PHP) | Most apps; zero extra setup | Holds a PHP worker open until the download finishes. |
| **Go on your app server** | [zipstream-server](https://github.com/stechstudio/zipstream-server) runs beside your app behind nginx | Self-managed servers (Forge, Ploi, Vito) | Uses far less CPU and memory, frees PHP in milliseconds, and needs no separate server. |
| **Cloudflare Worker** | [zipstream-worker](https://github.com/stechstudio/zipstream-worker) runs on Cloudflare | Laravel Cloud, or apps that don't want to manage a server | Takes zip work completely off your servers. Best when zips stay under 100 GB. |
| **Go as a service** | `zipstream-server` on a dedicated server serving one or more apps | Hosts where you can't edit nginx, multi-app setups, or huge zips | Offloads zip work without Cloudflare's size/upload limits. Can also [back up a Worker](#use-a-worker-and-a-go-service-together). |

### Why use handoff?

- A PHP download holds a worker open until the last byte is sent. A 5 GB zip downloading at 2 MB/s ties up a worker for about 40 minutes while normal page requests wait on the rest of the pool. With `handoff()`, PHP is free again in a few milliseconds.
- In benchmarks (comparing `laravel-zipstream` 5.11 against `zipstream-server` reading from S3 on a 6-core Linux server), PHP used 4 to 6 CPU seconds per GB of zip, Go used 2 to 2.5, and the Cloudflare Worker used about 2.4 (running on Cloudflare's hardware rather than yours). Memory savings are even bigger: each PHP download added about 6 MB on top of an 85 MB worker in a bare Laravel app (and more in a real one), while Go added under 1 MB per download and stayed under 50 MB total with 40 downloads running at once.
- Go and the Worker start opening the next file while the current one is still streaming, whereas PHP opens files one at a time. Over a home connection, typical zips finished 2 to 3 times faster, and a 2,000-file zip finished 14 times faster. Inside AWS, where S3 latency is lower, the gap is smaller.
- You don't have to size your PHP servers around zip downloads when one small Go process can handle them all. For the Cloudflare Worker, Cloudflare's $5/month Workers Paid plan covers roughly 12 TB of zips with no bandwidth charges. Since R2 has no egress fees (and Laravel Cloud's object storage runs on R2), the Worker fits Laravel Cloud especially well.
- If the external builder is down or unreachable, the package logs a warning and falls back to PHP. If a zip uses something the builder doesn't support (like compression or a `then()` callback), `handoff()` throws an exception explaining why so you catch it during testing.
- Raw data from `addRaw()` travels inside the request to the builder, so it's capped at 8 MB per zip. The package logs a warning and streams bigger ones with PHP. With the service driver, a lower request limit in front of the service, such as nginx's `client_max_body_size`, does the same. Files on S3 or at a URL have no such cap.

Handed-off zips are always stored without compression. That's usually what you want for photos, videos, and archives anyway, since they don't compress well.

### Set up Go on the app's server

This mode runs [zipstream-server](https://github.com/stechstudio/zipstream-server) next to your Laravel app and streams through nginx. It can read S3, HTTP URLs, and local files directly.

1. Turn on handoff in `.env`:

    ```env
    ZIPSTREAM_HANDOFF_ENABLED=true
    ```

2. Install the server binary. This downloads the right build for your machine, verifies its checksum against the release, and prints the next two steps:

    ```bash
    php artisan zipstream:install
    ```

3. Run the server as a daemon under your site user from the site directory. In Ploi or Forge, add a daemon with:

    ```bash
    php artisan zipstream:serve
    ```

    If you're using systemd directly, you can use [`deploy/zipstream.service`](https://github.com/stechstudio/zipstream-server/blob/main/deploy/zipstream.service) from the `zipstream-server` repo.

4. Add the nginx block printed by `zipstream:install` inside your site's `server { }` block, then reload nginx. It will look like this (using your socket path):

    ```nginx
    location /_zipstream/ {
        internal;
        proxy_pass http://unix:/home/ploi/example.com/storage/zipstream/server.sock:/zips/;
        proxy_buffering off;
        proxy_read_timeout 1h;
    }
    ```

5. Test the full path from PHP to the Go server through nginx:

    ```bash
    php artisan zipstream:handoff-check
    ```

    Make sure to run this after setup. If nginx doesn't have permission to open the socket, users will get a 502 error instead of falling back to PHP. The check command will tell you which permission needs fixing.

#### Local driver configuration

The app and server automatically share a secret derived from `APP_KEY`, so you don't need to configure one manually. All runtime files (server binaries, generated `config.json`, unix socket, and queued download lists) live inside `storage/zipstream`.

Additional settings live under the `handoff` key in `config/zipstream.php` (including timeouts, presigned S3 URL lifetime, and `allowed_roots`). By default, `allowed_roots` is `/`, which lets the server read any local file the site user can access, just like PHP. You can restrict it to specific folders if you want tighter boundaries.

Useful `.env` overrides:

- `ZIPSTREAM_HANDOFF_SECRET`: Set a custom shared secret instead of deriving one from `APP_KEY`.
- `ZIPSTREAM_HANDOFF_ENABLED=false`: Turn handoff off and stream every zip through PHP. This is the default.
- `ZIPSTREAM_HANDOFF_CALLBACK_URL`: Set this if the Go server can't reach your app at its public URL (for example, behind a load balancer).
- `ZIPSTREAM_HANDOFF_SOCKET` / `ZIPSTREAM_HANDOFF_SOCKET_MODE`: Customize the unix socket path or permissions.
- `ZIPSTREAM_SERVER_VERSION`: Pin a different `zipstream-server` version than the package default.

### Deploys and upgrades

Add `zipstream:install` to your deploy script after `config:cache`:

```bash
php artisan config:cache
php artisan zipstream:install
```

Each release of `laravel-zipstream` pins the `zipstream-server` version it was tested with. During a deploy, `zipstream:install` does nothing unless the pinned version or server config changed (for example, after rotating `APP_KEY`). When something has changed, it installs the updated binary and reloads the running server.

Reloads don't interrupt active downloads. The server starts a new worker on the same socket for incoming downloads while the old worker finishes existing ones (for up to 30 minutes). If the new worker fails to start, the old one keeps serving and `zipstream:install` prints a warning without failing your deploy, so the next deploy can retry.

Restarting or stopping the daemon is also safe for active downloads, which means Forge or Vito deploys that restart every daemon won't cut anyone off. The server stops accepting new downloads right away and lets in-progress downloads and their callbacks finish. (You may miss the old server's final log lines because the daemon manager stops reading its output, but the downloads themselves complete normally.)

Helpful commands:

- `php artisan zipstream:status`: Shows installed, pinned, and running versions, plus how many downloads are in progress (including ones finishing on older draining servers).
- `php artisan zipstream:reload`: Manually reloads the server, useful after editing `.env` without a full deploy. Changing `ZIPSTREAM_HANDOFF_SOCKET_MODE` takes effect on reload; changing `ZIPSTREAM_HANDOFF_SOCKET` requires a restart so the daemon brings it back up on the new path.

<a name="run-the-server-on-its-own-box"></a>

### Set up Go as a service

If you can't edit nginx (such as on Laravel Cloud), or you want several apps to share a single zip builder, you can run `zipstream-server` on its own server and use the `service` driver. Instead of proxying through nginx, your app redirects the browser to the service, and the service streams the zip.

1. Set up the server using the `zipstream-server` [service mode guide](https://github.com/stechstudio/zipstream-server#service-mode). One service can handle multiple apps, each with its own key and secret in `config.json`.

2. Add these variables to your app's `.env`:

    ```env
    ZIPSTREAM_HANDOFF_ENABLED=true
    ZIPSTREAM_HANDOFF_DRIVER=service
    ZIPSTREAM_HANDOFF_URL=https://zips.example.com   # https in production; http is for local tests
    ZIPSTREAM_HANDOFF_KEY=myapp                      # this app's key in the service's config.json
    ZIPSTREAM_HANDOFF_SECRET=...                     # this app's secret in config.json
    ```

    Unlike the local driver, the service driver does not derive a secret from `APP_KEY`, so you must set `ZIPSTREAM_HANDOFF_SECRET`.

3. Verify the full flow (service health, redirect, and zip download):

    ```bash
    php artisan zipstream:handoff-check
    ```

    If your app runs behind a proxy or load balancer, make sure you trust proxies (`$middleware->trustProxies(at: '*')` in `bootstrap/app.php`), otherwise the check's signed URL will fail with a 403.

A few things to keep in mind with the service driver:

- The service doesn't have your S3 keys or access to your app's filesystem. It fetches files using presigned URLs, so every file must live on S3 or an accessible URL. Adding a local file, or caching/saving to a local path, throws a `HandoffNotSupportedException`. The service also blocks loopback and private IP addresses so URLs in a zip can't reach its internal network.
- Because the app redirects the browser to another origin, make sure downloads start from a normal link, form, or `window.location` (see [Triggering downloads](#triggering-downloads)).
- If your app runs on more than one instance, use a shared cache store (such as Redis or database). The callback reporting a finished download can hit any instance and reads the zip snapshot from cache. Instances also use it to tell each other when the service is down.
- If the service is down or its nginx returns 502, 503, or 504, the package logs a warning and falls back to PHP. `saveTo()` behaves the same way, except on a 504 or a dropped connection after the file list was already sent; in that case the service might still be writing, so it throws a `HandoffSaveFailedException` instead of writing a second time. DNS and certificate errors also go to your exception handler since they won't recover on their own.
- After a failure like that, the package skips the service for 60 seconds and builds every zip with PHP, so an outage doesn't make each user wait for a timeout. The next zip after that tries the service again. Change the wait with `retry_after` in `config/zipstream.php` under `handoff`, or set it to `0` to always try. A refusal of a single zip, or a save that times out, doesn't pause the service. To end a pause early, run `php artisan zipstream:handoff-check`: it clears the pause as soon as the service answers.
- `zipstream:install`, `zipstream:serve`, `zipstream:reload`, and `zipstream:status` are only for the local driver and don't apply here.

<a name="run-the-service-on-a-cloudflare-worker"></a>

### Set up the Cloudflare Worker

[zipstream-worker](https://github.com/stechstudio/zipstream-worker) uses the same protocol as `zipstream-server` in service mode, so you can deploy it on Cloudflare instead of managing a server. It reads files from S3, R2, or any URL, and can write caches and saves to S3 or R2.

1. Deploy the worker using its [README](https://github.com/stechstudio/zipstream-worker#deploy).
2. Register your app with the Worker, which prints the environment variables you'll need:

    ```bash
    npm run add-app myapp
    ```

3. Add those lines to your app's `.env`, plus `ZIPSTREAM_HANDOFF_ENABLED=true`:

    ```env
    ZIPSTREAM_HANDOFF_ENABLED=true
    ZIPSTREAM_HANDOFF_DRIVER=service
    ZIPSTREAM_HANDOFF_URL=https://zipstream-worker.example.workers.dev
    ZIPSTREAM_HANDOFF_KEY=myapp
    ZIPSTREAM_HANDOFF_SECRET=...
    ```

4. Verify everything with `php artisan zipstream:handoff-check`.

Everything from [Set up Go as a service](#set-up-go-as-a-service) applies here as well, plus a few Cloudflare Worker limits:

- Raw data from `addRaw()` is capped at 1 MB per zip.
- Zips can be up to about 100 GB, and less when there are lots of files (every 10,000 files uses roughly as much CPU as 13 GB). Cloudflare cuts off requests after 5 minutes of CPU time, so the Worker rejects zips that would exceed it. If you've configured a [fallback Go service](#use-a-worker-and-a-go-service-together), it takes over; otherwise PHP streams the zip.
- Uploads (caches and saves) max out at 100 MiB. Caches over 100 MiB are skipped while the download continues, and saves over 100 MiB fall back to PHP.
- If a user disconnects mid-download, the Worker has at most 15 seconds to finish writing the cache. If it takes longer, the cache fails and `ZipHandoffComplete` reports it.
- File lists can be up to 32 MiB (roughly 20,000 to 50,000 files).
- Every file missing a size costs the Worker an extra lookup. The package batch-lists S3 files sharing a folder to fill in sizes, which requires `s3:ListBucket` permission on the bucket. Without that permission, the Worker looks up each file individually. Whenever you already have filesizes in your database, pass them in yourself (see [Specify your own filesizes](#specify-your-own-filesizes)).

### Use a Worker and a Go service together

You can let a Cloudflare Worker handle most zips and automatically route the ones that exceed its limits to a Go service:

```env
ZIPSTREAM_HANDOFF_URL=https://zipstream-worker.example.workers.dev
ZIPSTREAM_HANDOFF_FALLBACK_URL=https://zips.example.com
```

Give the Go service the same app key and secret as the Worker. Every zip goes to the Worker first, and the Go service handles any zip the Worker rejects or can't fully support:

- Zips over ~100 GB (or smaller zips with very high file counts)
- File lists over 32 MiB
- Saves over 100 MiB
- Caches over 100 MiB (supported from `zipstream-worker` 1.3.0, where the Worker reports up front that it would skip the cache; if the Go service can't take the zip either, the Worker still streams it without caching)

Any other refusal (such as a bad signature), or a zip the Go service also can't accept, falls back to PHP. Running `php artisan zipstream:handoff-check` tests both services and confirms the Go service is reachable and accepts a list signed with your key and secret.

### Use a server in each region

If your app stores files in more than one region, run a zip server near each bucket and pick one for each zip.

1. List the servers in `config/zipstream.php`. If you published this file from an earlier version, add `servers` under `handoff`:

    ```php
    'handoff' => [
        // ...
        'servers' => [
            'us-east-1' => ['url' => env('ZIPS_US_URL'), 'key' => env('ZIPS_US_KEY'), 'secret' => env('ZIPS_US_SECRET')],
            'eu-west-1' => ['url' => env('ZIPS_EU_URL'), 'key' => env('ZIPS_EU_KEY'), 'secret' => env('ZIPS_EU_SECRET')],
        ],
    ],
    ```

    Leave out `key` or `secret` to use `ZIPSTREAM_HANDOFF_KEY` or `ZIPSTREAM_HANDOFF_SECRET`.

2. Pass the server's name to `handoff()`:

    ```php
    return Zip::create('photos.zip', $files)->handoff($bucket->region);
    ```

3. Check each server:

    ```bash
    php artisan zipstream:handoff-check --server=eu-west-1
    ```

- A named server can be a Go service or a Worker, and it works whatever `ZIPSTREAM_HANDOFF_DRIVER` is set to. `ZIPSTREAM_HANDOFF_ENABLED` turns them all on or off.
- `handoff()` or `handoff(null)` uses the main server from `.env`.
- PHP builds the zip if the server is listed with an empty `url`, so you can set up one region at a time. A name that isn't listed throws a `HandoffNotConfiguredException`.
- If one server is down, PHP builds its zips for 60 seconds before trying it again, as with the main service. The other servers aren't affected. `handoff-check --server=` ends that server's pause early. `ZIPSTREAM_HANDOFF_FALLBACK_URL` backs up the main server, not these.
- S3 links are signed for the region of the disk or S3 client you add each file with, so give each bucket its own.

### Read S3 files through CloudFront

AWS charges for S3 traffic that leaves its network, and that includes every file a Cloudflare Worker reads from S3. Traffic from S3 to CloudFront is free, and CloudFront's own rates and plans can cost far less. You can have the builder read your files through CloudFront instead, without changing any of your zip code.

1. Create a CloudFront distribution with your bucket as the origin:
    - Keep the bucket private, and give CloudFront access with origin access control.
    - Use the `CachingDisabled` cache policy, so a file you replace in S3 is never served from an old copy.
    - Create a key pair, add the public key to a CloudFront key group, and restrict viewer access to that key group.
2. Add the key pair to `.env`. The private key can be the PEM text itself, in double quotes, or the full path to a file:

    ```env
    CLOUDFRONT_KEY_PAIR_ID=K2JCJMDEHXQW5F
    CLOUDFRONT_PRIVATE_KEY=/home/forge/cloudfront.pem
    ```

    `CLOUDFRONT_KEY_PAIR_ID` is the ID CloudFront gives your **public key**, not the ID of the key group.

3. List the bucket in `config/zipstream.php`. If you published this file from an earlier version, add the whole `cloudfront` section:

    ```php
    'cloudfront' => [
        'key_pair_id' => env('CLOUDFRONT_KEY_PAIR_ID'),
        'private_key' => env('CLOUDFRONT_PRIVATE_KEY'),
        'buckets' => [
            'my-bucket' => 'https://d1234.cloudfront.net',
        ],
    ],
    ```

`handoff()` then signs a CloudFront URL for every file in that bucket, whether you add it with `addFromDisk()` or an `s3://` path. Other buckets still use presigned S3 URLs. PHP reads from S3 as before, and so do caches and saves when they write to S3.

Leave this off if your builder is a Go server in the same AWS region as the bucket. S3 traffic within a region is already free.

If you keep the private key somewhere else, such as a secrets manager, bind your own `Aws\CloudFront\UrlSigner` to the `zipstream.cloudfront` container key.

### Build the zip near your files

Whichever builder you use has to fetch every file from your bucket with a separate request. Keeping the builder in the same region as your bucket makes a big difference for zips with lots of files, since you avoid paying round-trip latency on every single file:

- If you run Go on your app's server, keep the app in the same region as your bucket.
- If you run Go as a service, put the service server in your bucket's region.
- If you use the Cloudflare Worker, Cloudflare runs Workers near the visitor by default. For files in S3, add a placement hint matching your bucket's region (see [Run it near your files](https://github.com/stechstudio/zipstream-worker#run-it-near-your-files)). In testing, setting the right region cut multi-file zip times in half, while picking the wrong region made them around three times slower than using no hint at all.

If your files live in multiple regions, run a service or Worker in each region and point each app to the one closest to its files.

### Cache and save with handoff

`cache()`, `cacheToDisk()`, `saveTo()`, and `saveToDisk()` all work with `handoff()`. The external builder writes the zip directly to local disk or S3.

```php
// Stream to the user and write a copy to S3 at the same time.
return Zip::create('photos.zip', $files)
    ->cacheToDisk('s3', "zips/{$order->id}.zip")
    ->handoff();

// Have the server write the zip and return its size.
$size = Zip::create('photos.zip', $files)->handoff()->saveToDisk('s3', 'exports');
```

- A cache finishes writing even if the user disconnects, so the next request can reuse it. If writing the cache fails, the download still continues, a warning is logged, and `ZipHandoffComplete` reports the cache failure.
- `saveTo()` waits until the server finishes writing, with no timeout by default (set `save_timeout` in `config/zipstream.php` under `handoff` to cap it). PHP's normal request time limit still applies to web requests, so run large saves inside a queued job. If the server can't be reached, PHP saves the zip itself. If the server accepted the zip and then failed or timed out, `saveTo()` throws a `HandoffSaveFailedException` rather than writing the file a second time.
- Local target paths must stay inside `allowed_roots`, and the service driver can't write local files at all. The server writes to a temporary file next to the target and renames it once done, so nothing can read a half-written zip.

### What can't be handed off

`handoff()` throws a `HandoffNotSupportedException` listing every unsupported feature if your zip uses any of these:

- `cache()`, `cacheToDisk()`, `saveTo()`, or `saveToDisk()` writing to a stream, to S3 without credentials to sign the upload, or to a custom file type that doesn't implement `STS\ZipStream\Contracts\HandoffTarget`
- A `then()` callback
- Deflate compression (in config or on an individual file)
- A custom file type that doesn't implement `STS\ZipStream\Contracts\HandoffSource`
- Local files, or caching/saving to a local path, when using the service driver

Custom file types can opt into handoff by implementing `toHandoffSource()` and returning `['url' => ...]`, `['path' => ...]`, or `['data' => ...]`. To support caching or saving to a custom type, implement `toHandoffTarget()` and return `['path' => ...]`, or `['url' => ..., 'headers' => [...], 'max_size' => ...]` for an HTTP PUT.

### Handoff events

A handed-off zip dispatches two events instead of `ZipStreaming` and `ZipStreamed`:

- `ZipHandedOff($builder, $id, $size)` when the builder accepts the zip.
- `ZipHandoffComplete($builder, $id, $status, $bytes, $error, $cacheStatus, $cacheError)` when the download ends. `$status` is `completed`, `failed`, or `cancelled` (when the user disconnects). `$cacheStatus` is `completed` or `failed` when the zip has a cache, and `null` otherwise.

A handed-off `saveTo()` fires both events before returning.

With the service driver, `HandoffPaused($url, $seconds, $error, $server)` fires when the service fails and the package stops using it for a while. It fires once per pause, so you can listen for it to send yourself an alert. `$server` is the name of a [named server](#use-a-server-in-each-region), or `null` for the main service. It only notices an outage when someone downloads a zip, so monitor the service's `/health` address too.

In `ZipHandoffComplete`, the `$builder` instance is rebuilt from a snapshot in your cache. Its name, meta, fingerprint, and file list match the original, though its files can't be read again.

### Limits and caveats

- A presigned S3 URL stops working once the credentials that signed it expire. EC2 instance-role credentials can expire in under an hour, which can cause very long downloads to fail partway through.
- The builder needs a filesize for every file and looks up any you didn't provide. With the service driver, the package first fills in sizes for S3 files sharing a folder (one listing request per 1,000 files, capped at 10 seconds total). If an HTTP URL doesn't provide a `Content-Length`, the zip falls back to PHP.
- Just like PHP, S3 accepts at most 5 GB in a single-stream upload. Larger zips skip caching (while the download continues), and larger saves throw a `HandoffSaveFailedException`.
- S3 drops an upload if no data is sent for about 20 seconds. Because a cache streams at the user's download speed, a user pausing their download can cause an S3 cache to fail. Local caches don't have this problem.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
