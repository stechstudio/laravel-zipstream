<?php
use ZipStream\CompressionMethod;

return [
    // Try to predict the zip size up front and send a Content-Length header
    'predict_size' => env('ZIPSTREAM_PREDICT_SIZE', true),

    // Compression method used only if we don't (or can't) predict the zip size
    'compression_method' => env('ZIPSTREAM_COMPRESSION_METHOD', 'store'),

    // Remove all non-ascii characters from filenames
    'ascii_filenames' => env('ZIPSTREAM_ASCII_FILENAMES', true),

    // What to do when a file with the same zip path is added twice. Options are 'skip', 'replace', 'rename'
    'conflict_strategy' => env('ZIPSTREAM_CONFLICT_STRATEGY', 'skip'),

    // Don't allow 'Text.txt' and 'text.TXT' by default
    'case_insensitive_conflicts' => env('ZIPSTREAM_CASE_INSENSITIVE_CONFLICTS', true),

    // AWS configs for S3 files
    'aws'     => [
        'credentials'             => [
            'key'    => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY')
        ],
        'version'                 => 'latest',
        'endpoint'                => env('AWS_ENDPOINT'),
        'use_path_style_endpoint' => env('ZIPSTREAM_AWS_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
        'region'                  => env('ZIPSTREAM_AWS_REGION', env('AWS_DEFAULT_REGION', 'us-east-1'))
    ],

    // https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_anonymous.html
    'aws_anonymous_client' => env('AWS_ANONYMOUS', false),

    // Buckets the hand-off server reads through CloudFront instead of S3, to avoid S3's charge for
    // traffic that leaves AWS. PHP still reads them from S3.
    'cloudfront' => [
        'key_pair_id' => env('CLOUDFRONT_KEY_PAIR_ID'),
        'private_key' => env('CLOUDFRONT_PRIVATE_KEY'), // the PEM key itself, or the full path to it
        'buckets'     => [
            // 'my-bucket' => 'https://d1234.cloudfront.net',
        ],
    ],

    // Hand a download off to a zipstream server, freeing the PHP worker. See ->handoff().
    'handoff' => [
        // Off by default: ->handoff() streams through PHP.
        'enabled'       => env('ZIPSTREAM_HANDOFF_ENABLED', false),
        'driver'        => env('ZIPSTREAM_HANDOFF_DRIVER', 'local'),
        'key'           => env('ZIPSTREAM_HANDOFF_KEY', env('APP_NAME')),
        'secret'        => env('ZIPSTREAM_HANDOFF_SECRET'), // default: derived from APP_KEY
        'timeout'       => 2,           // seconds to connect before falling back
        'reply_timeout' => 30,          // seconds to wait for the reply, which may include size lookups
        'retry_after'   => 60,          // seconds to skip a service that failed, before trying it again; 0 always tries it
        'save_timeout'  => null,        // seconds saveTo() waits for the server to write the zip; null waits as long as it takes
        'url_lifetime'  => 6 * 3600,    // presigned URL lifetime, seconds
        'callback_url'  => env('ZIPSTREAM_HANDOFF_CALLBACK_URL'), // default: the package route
        'local'         => [
            // The server's folder: binaries, config, socket and pending downloads.
            'path'          => env('ZIPSTREAM_HANDOFF_PATH', storage_path('zipstream')),
            'socket'        => env('ZIPSTREAM_HANDOFF_SOCKET'),           // default: server.sock in the path
            'socket_mode'   => env('ZIPSTREAM_HANDOFF_SOCKET_MODE', '0660'),
            'allowed_roots' => ['/'],                                     // folders local files may come from; '/' allows any path the site user can read
            'version'       => env('ZIPSTREAM_SERVER_VERSION'),           // default: the version this package was tested with
            'internal_path' => '/_zipstream',
        ],
        'service'       => [
            // The hand-off service's address, such as https://zips.example.com. Needs ZIPSTREAM_HANDOFF_SECRET too.
            'url' => env('ZIPSTREAM_HANDOFF_URL'),
            // A second service for zips the first refuses for its limits, such as a Go service behind a Cloudflare Worker. Same key and secret.
            'fallback_url' => env('ZIPSTREAM_HANDOFF_FALLBACK_URL'),
        ],
        // More hand-off services, such as one in each region you store files in. Pick one with ->handoff('eu-west-1').
        // A server without its own key or secret uses the ones above. PHP builds the zips of one without a url.
        'servers'       => [
            // 'eu-west-1' => ['url' => env('ZIPS_EU_URL'), 'key' => env('ZIPS_EU_KEY'), 'secret' => env('ZIPS_EU_SECRET')],
        ],
    ],
];
