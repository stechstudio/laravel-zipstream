<?php

namespace STS\ZipStream;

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
        $package->name('zipstream')->hasConfigFile()->hasRoute('handoff')->hasCommands([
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

    public function provides(): array
    {
        return [Factory::class, 'zipstream.builder', 'zipstream.s3client'];
    }
}
