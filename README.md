# Streaming Zips with Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/stechstudio/laravel-zipstream.svg?style=flat-square)](https://packagist.org/packages/stechstudio/laravel-zipstream)
[![Total Downloads](https://img.shields.io/packagist/dt/stechstudio/laravel-zipstream.svg?style=flat-square)](https://packagist.org/packages/stechstudio/laravel-zipstream)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)
[![Tests](https://github.com/stechstudio/laravel-zipstream/actions/workflows/tests.yml/badge.svg)](https://github.com/stechstudio/laravel-zipstream/actions/workflows/tests.yml)

A fast and simple streaming zip file downloader for Laravel. 

- Builds zip files from local or S3 file sources, or any other PSR7 stream.
- Provides a direct download stream to your user. The zip download begins immediately even though the zip is still being created. No need to save the zip to disk first.
- Calculates the zip filesize up front for the `Content-Length` header. The user gets an accurate download time estimate in their browser.

## Four ways to build the zip

Your code stays the same. Leave it as is, and PHP builds the zip in the request. Add `handoff()`, and the package passes the file list to a faster builder, which streams the zip to the customer instead:

```php
return Zip::create('photos.zip', $files)->handoff();
```

| | Where the zip is built | Best for | Why choose it |
|---|---|---|---|
| **PHP** (the default) | In the request, with [ZipStream-PHP](https://github.com/maennchen/ZipStream-PHP) | Any app, with nothing to set up | Simplicity. Nothing to install or run, and it works everywhere. |
| **Go on the app's server** | [zipstream-server](https://github.com/stechstudio/zipstream-server), next to the app, behind the site's nginx | Apps on your own servers, such as with Forge, Ploi or Vito | Less CPU and memory, and PHP is free in milliseconds. It runs beside the app, so there's nothing new to host. |
| **Cloudflare Worker** | [zipstream-worker](https://github.com/stechstudio/zipstream-worker), on Cloudflare | Laravel Cloud, or any app that would rather not run a server | Takes zip work off your web servers entirely. Cloudflare builds and sends every zip, and there's no server to run. A great fit when no zip will top 100 GB. |
| **Go as a service** | zipstream-server on a box of its own, serving any number of apps | Hosts where you can't change nginx, or many apps sharing one service | Takes zip work off your web servers too, where a Worker isn't a good fit: zips over 100 GB, caches or saves over 100 MiB, lists over 32 MiB, or no Cloudflare account. It's the answer for truly massive zips, and it can [back up a Worker](#use-a-worker-and-a-go-service-together) for them. |

### Why hand off

- **Free up PHP workers.** A PHP download holds a worker until the last byte. A 5 GB zip going to a customer at 2 MB/s holds one for about 40 minutes, while page requests wait on the rest of the pool. A handed-off download frees the worker in a few milliseconds.
- **Use less CPU.** On Linux, PHP used 4 to 6 CPU seconds per GB of zip, and Go used 2 to 2.5. The Worker uses about 2.4, on Cloudflare's machines rather than yours.
- **Use far less memory.** Each PHP download added about 6 MB, on top of a worker that took 85 MB in a bare Laravel app and takes more in a real one. Go added under 1 MB per download, and stayed under 50 MB in all with 40 downloads at once.
- **Finish zips of many files sooner.** Go and the Worker open the next file while the current one streams; PHP opens files one at a time. Over a home connection, a typical zip finished 2 to 3 times sooner, and a 2,000-file zip 14 times sooner. Inside AWS, where each request to S3 is quicker, the gap narrows.
- **Pay less.** Zip downloads stop deciding how big your PHP servers must be, since one small Go process serves them all. The Worker needs Cloudflare's Workers Paid plan, $5 a month, which covers about 12 TB of zips. Cloudflare doesn't charge for the Worker's bandwidth, and R2 charges no egress fees. Laravel Cloud's object storage is built on R2, so the Worker suits Laravel Cloud apps well.
- **Keep PHP as the fallback.** If the builder is down or can't be reached, the package logs a warning and PHP streams the zip. A zip the builder can't take, such as one with compression or a `then()` callback, throws an exception that says why, so you find out while testing.

The PHP and Go figures come from benchmarks of laravel-zipstream 5.11 against the Go prototype of zipstream-server, both reading real S3, on a 6-core Linux box. Handed-off zips are stored without compression, which suits photos, videos and archives, since they don't compress anyway. [Hand off the zip](#hand-off-the-zip) has the setup for each builder.

## Upgrading

Upgrading from version 4? Make sure to look at the release notes for version 5. There are some breaking changes.

https://github.com/stechstudio/laravel-zipstream/releases/tag/5.0

## Quickstart

#### 1. Install the package

```php
composer require stechstudio/laravel-zipstream
```
    
The service provider and facade will be automatically wired up.

#### 2. In a controller method call the `create` method on the `Zip` facade

```php
use STS\ZipStream\Facades\Zip;

class ZipController {

    public function build()
    {
        return Zip::create("package.zip", [
            "/path/to/Some File.pdf",
            "/path/to/Export.xlsx"       
        ]);
    }
}
```

That's it! A `StreamedResponse` will be returned and the zip contents built and streamed out. The user's browser will begin downloading a `package.zip` file immediately.

## Customize the internal zip path for a file

By default, any files you add will be stored in the root of the zip, with their original filenames. 

You can customize the filename and even create sub-folders within the zip by providing your files array with key/value pairs:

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

You can also provide your files one at a time:

```php
Zip::create("package.zip")
    ->add("/path/to/Some File.pdf")
    ->add("/path/to/data.xlsx", 'Export.xlsx')
    ->add("/path/to/log.txt", "log/details.txt");
```

## Add HTTP file sources

You can add HTTP URLs as the source filepath. Note that zip filesize can only be calculated up front if the HTTP source provides a `Content-Length` header, not all URLs do. 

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

You can add files from a storage disk. Use `addFromDisk` and provide the disk name or disk instance as the first argument:

```php
Zip::create("package.zip")
    ->addFromDisk("local", "file.txt", "My File.txt")
    ->addFromDisk(Storage::disk("tmp"), "important.txt")
```

## Support for S3

### Install AWS sdk and configure S3

You can stream files from S3 into your zip. 

1. Install the `aws/aws-sdk-php` package

2. Set up an AWS IAM user with `s3:GetObject` permission for the S3 bucket and objects you intend to zip up.

3. Store your credentials as `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, and `AWS_DEFAULT_REGION` in your .env file.

### Add S3 files to your zip

Provide `s3://` paths when creating the zip:

```php
Zip::create("package.zip")
    ->add("s3://bucket-name/path/to/object.pdf", "Something.pdf");
```

By default, this package will try to create an S3 client using the same .env file credentials that Laravel uses. If needed, you can wire up a custom S3 client to the `zipstream.s3client` container key. Or you can even pass in your own S3 client when adding a file to the zip. To do this, you'll need to create an `S3File` model instance yourself so that you can provide the client, like this:

```php
use STS\ZipStream\Models\S3File;

// Create your own client however necessary
$s3 = new Aws\S3\S3Client();

Zip::create("package.zip")->add(
    S3File::make("s3://bucket-name/path/to/object.pdf")->setS3Client($s3)
);
```

Instead of specifying an absolute `s3://` path, you can use `addFromDisk` and specify a disk that uses the `s3` driver:

```php
Zip::create("package.zip")
    ->addFromDisk("s3", "object.pdf", "Something.pdf");
```

In this case the S3 client from the storage disk will be used. 

## Specify your own filesizes

It can be expensive retrieving filesizes for some file sources such as S3 or HTTP. These require dedicated calls, and can add up to a lot of time if you are zipping up many files. If you store filesizes in your database and have them available, you can drastically improve performance by providing filesizes when you add files. You'll need to make your own File models instead of adding paths directly to the zip.

Let's say you have a collection of Eloquent `$files`, are looping through and building a zip. If you have a `filesize` attribute available, it would look something like this:

```php
use STS\ZipStream\Models\File;

// Retrieve file records from the database
$files = ...;

$zip = Zip::create("package.zip");

foreach($files AS $file) {
    $zip->add(
        File::make($file->path, $file->name)->setFilesize($file->size)
    );
}
```

Or if you are adding from an S3 disk:

```php
$zip->add(
    File::makeFromDisk('s3', $file->key, $file->name)->setFilesize($file->size)
);
````

## Zip size prediction

By default, this package attempts to predict the final zip size and sends a `Content-Length` header up front. This means users will see accurate progress on their download, even though the zip is being streamed out as it is created!

This only works if files are not compressed.

If you have issues with the zip size prediction you can disable it with `ZIPSTREAM_PREDICT_SIZE=false` in your .env file.

## Configure compression

By default, this package uses _no_ compression. Why?

1) This makes building the zips super fast, and is light on your CPU
2) This makes it possible to predict the final zip size as mentioned above.

If you want to compress your zip files set `ZIPSTREAM_COMPRESSION_METHOD=deflate` in your .env file. Just realize this will disable the `Content-Length` header.

## Configure conflict strategy

If two or more files are added to the zip with the same zip path, you can use `ZIPSTREAM_CONFLICT_STRATEGY` to configure how the conflict is handled:

- `ZIPSTREAM_CONFLICT_STRATEGY=skip`: Keep the initial file, skip adding the conflicting file (default)
- `ZIPSTREAM_CONFLICT_STRATEGY=replace`: Keep the latest file, overwrite previous files at the same path
- `ZIPSTREAM_CONFLICT_STRATEGY=rename`: Append a number to the conflicting file name, e.g. `file.txt` becomes `file_1.txt`

Note: filenames are compared case-insensitive. `FILE.txt` and `file.TXT` are considered conflicting. If you are working only on a case-sensitive filesystem you can set `ZIPSTREAM_CASE_INSENSITIVE_CONFLICTS=false`. Don't do this if you have Windows users opening your zips!

## Save Zip to disk

Even though the primary goal of this package is to enable zip downloads without saving to disk, there may be times you'd like to generate a zip on disk as well. And you might as well make use of this package to do so.

Use the `saveTo` method to write the entire zip to disk immediately. Note that this expects a folder path, the zip name will be appended.

```php
Zip::create("package.zip")
    // ... add files ...
    ->saveTo("/path/to/folder");
```

And yes, if you've properly setup and configured S3 you can even save to an S3 bucket/path.

```php
Zip::create("package.zip")
    // ... add files ...
    ->saveTo("s3://bucket-name/path/to/folder");
```

Or you can save to a disk:

```php
Zip::create("package.zip")
    // ... add files ...
    ->saveToDisk("s3", "folder");
```

> [!WARNING]  
> S3 has a limit of 5GB when objects are saved using a stream the way we are doing. Saving your zip to S3 will fail if it is over this limit. If this is an issue for your use-case, we recommend saving to local disk first and then separately using the S3 SDK to store the file using multipart.

## Caching zip while still streaming download

What if you have a lot of users requesting the same zip payload? It might be nice to stream out the zip while _also_ caching it to disk for the future.

Use the `cache` method to provide a cache path. Note this should be the entire path including filename.

```php
Zip::create("package.zip")
    // ... add files ...
    ->cache("/path/to/folder/some-unique-cache-name.zip");
```

Or you can cache to a disk:

```php
Zip::create("package.zip")
    // ... add files ...
    ->cacheToDisk("s3", "folder/some-unique-cache-name.zip");
```

You might use an internal DB id for your cache name, so that the next time a user requests a zip download you can determine if one is already built and just hand it back.

## Events

- `STS\ZipStream\Events\ZipStreaming`: Dispatched when a new zip stream begins processing
- `STS\ZipStream\Events\ZipStreamed`: Dispatched when a zip finishes streaming 

## Custom file types

This package supports local files, S3, and HTTP URLs out of the box. If you need to support additional file sources (FTP, SFTP, encrypted filesystems, etc.), you can register your own file type.

Create a class that extends `STS\ZipStream\Models\File` and implement the required methods:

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

Your custom type will be checked before the built-in types, so you can even override default behavior by matching the same source patterns.

<a name="hand-off-downloads-to-zipstream-server"></a>

## Hand off the zip

Call `handoff()`, and the package sends the zip's file list to one of three builders, as compared in [Four ways to build the zip](#four-ways-to-build-the-zip):

- [Go on the app's server](#set-up-go-on-the-apps-server): [zipstream-server](https://github.com/stechstudio/zipstream-server) runs next to the app, and nginx streams the zip from it. It reads S3, URL and local files directly.
- [Go as a service](#set-up-go-as-a-service): zipstream-server runs on a box of its own, and the app redirects the customer to it.
- [Cloudflare Worker](#set-up-the-cloudflare-worker): [zipstream-worker](https://github.com/stechstudio/zipstream-worker) runs on Cloudflare, and the app redirects the customer to it.

```php
return Zip::create('photos.zip', $files)
    ->setMeta(['order_id' => $order->id])
    ->handoff();
```

The zip holds the same files, names and comments as one PHP would build. If the server is down, the package logs a warning and streams the zip with PHP as before.

### Set up Go on the app's server

1. Install the server. This downloads the right build for the machine, checks it against the release's checksums, and prints the next two steps:

    ```bash
    php artisan zipstream:install
    ```

2. Run the server as a daemon, as the site user, from the site's folder. In Ploi or Forge, add a daemon with this command:

    ```bash
    php artisan zipstream:serve
    ```

    For systemd, use the unit in zipstream-server's [`deploy/zipstream.service`](https://github.com/stechstudio/zipstream-server/blob/main/deploy/zipstream.service).

3. Add the nginx block that `zipstream:install` printed to the site's `server { }` block, then reload nginx. It looks like this, with your socket path:

    ```nginx
    location /_zipstream/ {
        internal;
        proxy_pass http://unix:/home/ploi/example.com/storage/zipstream/server.sock:/zips/;
        proxy_buffering off;
        proxy_read_timeout 1h;
    }
    ```

4. Check the whole path, from PHP to the server through nginx:

    ```bash
    php artisan zipstream:handoff-check
    ```

    Run this after setup. If nginx can't open the socket, customers get a 502 rather than a PHP download, and the check says which permission is in the way.

The app and the server share a secret, derived from `APP_KEY`, so there's nothing to set. To use your own, set `ZIPSTREAM_HANDOFF_SECRET`.

Everything lives in `storage/zipstream`: the server binaries, its `config.json` (written from your Laravel config), the socket, and download lists waiting to start. The `handoff` section of `config/zipstream.php` holds the rest: timeouts, how long presigned S3 URLs last, and `allowed_roots`, the folders local files may come from. The default, `/`, lets the server read any file the site user can, as PHP does; list narrower folders to limit it. Set `ZIPSTREAM_HANDOFF_ENABLED=false` to stream every zip with PHP. Set `ZIPSTREAM_HANDOFF_CALLBACK_URL` when the server can't reach the app at its public URL, for example behind a load balancer.

### Deploys and upgrades

Add `zipstream:install` to the deploy script, after `config:cache`:

```bash
php artisan config:cache
php artisan zipstream:install
```

Each package release pins the server version it was tested with. On a deploy, `zipstream:install` does nothing unless something changed. When the pinned version or the server's config changed (a new `APP_KEY`, say), it installs the new build and reloads the running server.

A reload doesn't drop anything. The server starts a new worker on the same socket, sends new downloads to it, and lets the old worker finish the downloads it is streaming, for up to 30 minutes. If the new worker fails to start, the old one keeps serving and `zipstream:install` prints a warning without failing the deploy. The next deploy tries again.

- `php artisan zipstream:status` shows the installed, pinned and running versions, and how many downloads are in progress.
- `php artisan zipstream:reload` reloads by hand, for example after changing `.env` without a deploy.
- A reload applies a new `ZIPSTREAM_HANDOFF_SOCKET_MODE`. A new `ZIPSTREAM_HANDOFF_SOCKET` path takes a restart: the server stops, and the daemon starts it on the new path.
- Set `ZIPSTREAM_SERVER_VERSION` to pin a different server version.

Stopping or restarting the daemon doesn't cut off downloads either. The server stops taking new ones at once, and the downloads in progress run to the end. So a deploy that restarts every daemon on the site, as Forge and Vito can, is safe. The old server's last log lines go missing, because the daemon manager stops reading its output, but its downloads and callbacks finish. `zipstream:status` counts the downloads older servers are still finishing.

<a name="run-the-server-on-its-own-box"></a>

### Set up Go as a service

The setup above needs the server on the app's box and a block in the site's nginx config. Where you can't change nginx, as on Laravel Cloud, run the server on a box of its own and use the service driver. The app redirects the customer to the service, and the service streams the zip.

1. Set up the service box with zipstream-server's [service mode guide](https://github.com/stechstudio/zipstream-server#service-mode). One service can serve many apps. Give each app its own key and secret in the service's `config.json`.

2. Set these in the app's environment:

    ```bash
    ZIPSTREAM_HANDOFF_DRIVER=service
    ZIPSTREAM_HANDOFF_URL=https://zips.example.com   # https in production; http is for local tests
    ZIPSTREAM_HANDOFF_KEY=myapp      # this app's key in the service's config.json
    ZIPSTREAM_HANDOFF_SECRET=...     # this app's secret there
    ```

    The service driver doesn't derive a secret from `APP_KEY`, so set one.

3. Check the whole path:

    ```bash
    php artisan zipstream:handoff-check
    ```

    It checks that the service answers, that the app redirects to it, and that the service sends the zip. If the app sits behind a proxy or load balancer, trust it (`$middleware->trustProxies(at: '*')` in `bootstrap/app.php`), or the check's signed URL fails with a 403.

The service holds no S3 keys and can't read the app's files. It gets presigned URLs, so every file must be on S3 or another URL. A local file, or a cache or save to a local path, throws a `HandoffNotSupportedException`. The service won't fetch from loopback or private addresses, so a URL in a zip can't reach the service's own network.

Start a download with a link, a form or `window.location`. The app redirects the browser to the service, on another site, so a download made with `fetch` or XHR can't follow it.

If the app runs on more than one instance, use a shared cache store, such as Redis or the database. The callback that reports a finished download can reach any instance, and it reads the zip's snapshot from the cache.

If the service is down, or the nginx in front of it answers 502, 503 or 504, the package logs a warning and PHP streams the zip. `saveTo()` falls back the same way, except on a 504 or a connection lost after the app sent the list: the service may still be writing, so it throws a `HandoffSaveFailedException`. A DNS or certificate error also goes to your exception handler, since it won't fix itself. `zipstream:install`, `serve`, `reload` and `status` are for the local driver and don't run with the service driver.

<a name="run-the-service-on-a-cloudflare-worker"></a>

### Set up the Cloudflare Worker

[zipstream-worker](https://github.com/stechstudio/zipstream-worker) speaks the same protocol as the service, so you can deploy it to Cloudflare instead of running a box. It reads files from S3, R2 or any URL, and writes caches and saves to S3 or R2.

1. Deploy it with its [README](https://github.com/stechstudio/zipstream-worker#deploy).
2. Add the app to the Worker. This prints the lines for the app's environment:

    ```bash
    npm run add-app myapp
    ```

3. Set those lines in the app's environment:

    ```bash
    ZIPSTREAM_HANDOFF_DRIVER=service
    ZIPSTREAM_HANDOFF_URL=https://zipstream-worker.example.workers.dev
    ZIPSTREAM_HANDOFF_KEY=myapp
    ZIPSTREAM_HANDOFF_SECRET=...
    ```

4. Check the whole path with `php artisan zipstream:handoff-check`.

Everything in [Set up Go as a service](#set-up-go-as-a-service) applies. A Worker also has limits of its own:

- It builds zips up to about 100 GB, and less for many files: each 10,000 files use as much CPU as about 13 GB. Cloudflare stops a download after 5 minutes of CPU, so the Worker refuses a bigger zip. A [fallback service](#use-a-worker-and-a-go-service-together) builds it if you have one, and PHP streams it if you don't.
- It uploads at most 100 MiB. A bigger cache is skipped and the download goes on. A bigger save comes back to the app, and PHP saves the zip.
- It gives a cache at most 15 seconds to finish after the customer disconnects. A cache that takes longer fails, and `ZipHandoffComplete` reports it.
- It takes a list of at most 32 MiB, or about 20,000 to 50,000 files.
- Each file without a size costs the Worker a lookup. The package lists sizes for S3 files that share a folder, which needs `s3:ListBucket` on the bucket. Without it, the Worker looks each size up. Set sizes yourself when you have them, as in [Specify your own filesizes](#specify-your-own-filesizes).

### Use a Worker and a Go service together

Let the Worker build most zips and send the ones past its limits to Go as a service:

```env
ZIPSTREAM_HANDOFF_URL=https://zipstream-worker.example.workers.dev
ZIPSTREAM_HANDOFF_FALLBACK_URL=https://zips.example.com
```

Give the Go service the same app key and secret as the Worker. Every zip goes to the Worker first. The Go service builds the ones the Worker refuses or can't fully handle:

- zips over about 100 GB, or fewer GB with many files;
- lists over 32 MiB;
- saves over 100 MiB;
- caches over 100 MiB. The Worker says up front that it would skip one, from zipstream-worker 1.3.0. If the Go service can't take the zip, the Worker sends it without the cache.

Any other refusal, such as a bad signature, goes to PHP, and so does a zip the Go service can't take. `php artisan zipstream:handoff-check` checks both services: it checks that the Go service is up and accepts a list signed with your key and secret.

### Build the zip near your files

Whatever builds the zip reads every file from your bucket, one request per file. Run it in the bucket's region, and each request is a short hop. Run it far away, and a zip of many files spends most of its time waiting on round trips.

- **Go on the app's server:** the server reads from wherever the app runs. Keep the app in the bucket's region.
- **Go as a service:** put the service box in the bucket's region.
- **Cloudflare Worker:** Cloudflare runs a Worker near the visitor unless told otherwise. For files in S3, add a placement hint with the bucket's region, as in [Run it near your files](https://github.com/stechstudio/zipstream-worker#run-it-near-your-files). In our tests that halved the time for zips of many files, and naming the wrong region made them about three times slower than no hint, in one run.

If your files are in more than one region, run a service or Worker in each, and point each app at the one near its files.

### Cache and save

`cache()`, `cacheToDisk()`, `saveTo()` and `saveToDisk()` work with `handoff()`. The server writes the zip to the local file or S3 object itself.

```php
// Stream to the customer and write a copy to S3 at the same time.
return Zip::create('photos.zip', $files)
    ->cacheToDisk('s3', "zips/{$order->id}.zip")
    ->handoff();

// Have the server write the zip, and get its size back.
$size = Zip::create('photos.zip', $files)->handoff()->saveToDisk('s3', 'exports');
```

- A cache finishes even if the customer disconnects, so the next request can use it. If writing the cache fails, the download carries on, the package logs a warning, and `ZipHandoffComplete` reports it.
- `saveTo()` waits until the server has written the zip, with no time limit. Set `save_timeout` in the `handoff` config to cap the wait. PHP's own time limit still applies to a web request, so run a large save in a queue job. If the server can't be reached, PHP saves the zip itself. If the server took the zip and then failed or ran out of time, `saveTo()` throws a `HandoffSaveFailedException` rather than write the file a second time.
- Local files must be inside `allowed_roots`, and the service driver can't write them at all. The server writes to a temporary file next to the target and renames it when done, so no one reads half a zip.

### What can't be handed off

`handoff()` throws a `HandoffNotSupportedException` that lists every problem, when the zip uses any of these:

- `cache()`, `cacheToDisk()`, `saveTo()` or `saveToDisk()` to a stream, to S3 without credentials to sign the upload, or to a custom file type that doesn't implement `STS\ZipStream\Contracts\HandoffTarget`
- a `then()` callback
- deflate compression, in config or on a file
- a custom file type that doesn't implement `STS\ZipStream\Contracts\HandoffSource`
- more than 1 MB of raw data from `addRaw()`
- with the service driver, a local file, or a cache or save to a local path

A custom file type opts in by returning its source from `toHandoffSource()`: one of `['url' => ...]`, `['path' => ...]` or `['data' => ...]`. To cache or save to it, it returns its target from `toHandoffTarget()`: `['path' => ...]`, or `['url' => ..., 'headers' => [...], 'max_size' => ...]` for an HTTP PUT.

### Events

A handed-off zip fires two events instead of `ZipStreaming` and `ZipStreamed`:

- `ZipHandedOff($builder, $id, $size)` when the server accepts the zip.
- `ZipHandoffComplete($builder, $id, $status, $bytes, $error, $cacheStatus, $cacheError)` when the download ends. `$status` is `completed`, `failed` or `cancelled`, when the customer disconnects. `$cacheStatus` is `completed` or `failed` when the zip has a cache, and null otherwise.

A handed-off `saveTo()` fires both events before it returns.

In `ZipHandoffComplete`, the Builder is rebuilt from a snapshot in your cache. Its name, meta, fingerprint and file list match the original, but its files can't be read again.

### Limits

- A presigned S3 URL stops working when the credentials that signed it expire. EC2 instance-role credentials can expire in under an hour, so a very long download can fail partway.
- The server needs a size for every file, and looks up any the list doesn't give. With the service driver, the package first fills in sizes for S3 files that share a folder, with one listing per 1,000 files and at most 10 seconds in all. If a URL gives no length, the zip streams with PHP.
- S3 takes at most 5 GB in one upload, as it does from PHP. A bigger zip isn't cached, though the download goes on, and a bigger save throws a `HandoffSaveFailedException`.
- S3 drops an upload that sends nothing for about 20 seconds. A cache is written only as fast as the customer downloads, so a customer who pauses can make an S3 cache fail. A local cache doesn't have this problem.

## Filename sanitization

By default, this package will try to translate any non-ascii character in filename or folder's name to ascii. For example, if your filename is `中文_にほんご_Ч_Ɯ_☺_someascii.txt`. It will become `__C___someascii.txt` using Laravel's `Str::ascii($path)`.

If you need to preserve non-ascii characters, you can disable this feature with an `.env` setting:

```env
ZIPSTREAM_ASCII_FILENAMES=false
```

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
