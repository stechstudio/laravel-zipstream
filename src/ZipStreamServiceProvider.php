<?php

namespace STS\ZipStream;

use Aws\CloudFront\UrlSigner;
use GuzzleHttp\Client;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use STS\ZipStream\Console\HandoffCheckCommand;
use STS\ZipStream\Console\InstallCommand;
use STS\ZipStream\Console\ReloadCommand;
use STS\ZipStream\Console\ServeCommand;
use STS\ZipStream\Console\StatusCommand;
use STS\ZipStream\Contracts\HandoffDriver;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Handoff\LocalDriver;
use STS\ZipStream\Handoff\ServiceDriver;
use STS\ZipStream\Handoff\Server;

class ZipStreamServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('zipstream')->hasConfigFile()->hasCommands([
            HandoffCheckCommand::class,
            InstallCommand::class,
            ReloadCommand::class,
            ServeCommand::class,
            StatusCommand::class,
        ]);

        $this->app->singleton(Factory::class);

        $this->app->singleton('zipstream.builder', Builder::class);

        $this->app->singleton('zipstream.s3client', function($app) {
            $config = $app['config']->get('zipstream.aws');

            if(!count(array_filter($config['credentials']))) {
                unset($config['credentials']);
            }

            if($app['config']->get('zipstream.aws_anonymous_client')) {
                $config['credentials'] = false;
            }

            return new \Aws\S3\S3Client($config);
        });

        // Scoped, so a queue worker or Octane picks up another tenant's key for its next job or request.
        $this->app->scoped('zipstream.cloudfront', function ($app) {
            $keyPairId = (string) $app['config']->get('zipstream.cloudfront.key_pair_id');
            $privateKey = (string) $app['config']->get('zipstream.cloudfront.private_key');

            if ($keyPairId === '' || $privateKey === '') {
                throw new HandoffNotConfiguredException('Signing CloudFront URLs needs CLOUDFRONT_KEY_PAIR_ID and CLOUDFRONT_PRIVATE_KEY.');
            }

            // Keep the key out of error messages. UrlSigner quotes a key it can't read, so check it first.
            // PHP's own warnings quote a path, so never open a PEM as one, and silence a value that isn't either.
            $readable = str_contains($privateKey, '-----BEGIN')
                ? openssl_pkey_get_private($privateKey)
                : @openssl_pkey_get_private("file://{$privateKey}");

            if (!$readable) {
                throw new HandoffNotConfiguredException('CLOUDFRONT_PRIVATE_KEY must be a PEM private key, or the full path to one this app can read.');
            }

            return new UrlSigner($keyPairId, $privateKey);
        });

        $this->app->singleton('zipstream.handoff.http', fn () => new Client());
        $this->app->singleton(Server::class);

        $this->app->bind(HandoffDriver::class, fn ($app) => match ($app['config']->get('zipstream.handoff.driver')) {
            'local' => new LocalDriver($app->make('zipstream.handoff.http')),
            'service' => new ServiceDriver($app->make('zipstream.handoff.http')),
            default => throw new HandoffNotConfiguredException(
                "Unknown zipstream hand-off driver [{$app['config']->get('zipstream.handoff.driver')}]. Use 'local' or 'service'."
            ),
        });
    }

    public function packageBooted(): void
    {
        // Apps that don't use handoff() get no public callback or check routes.
        if ($this->app['config']->get('zipstream.handoff.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/handoff.php');
        }
    }

    public function provides(): array
    {
        return [Factory::class, 'zipstream.builder', 'zipstream.s3client', 'zipstream.cloudfront'];
    }
}
