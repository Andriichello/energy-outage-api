<?php

namespace App\Providers;

use App\Models\UpdatedInformation;
use App\Observers\UpdatedInformationObserver;
use Aws\CommandInterface;
use Aws\Middleware;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        UpdatedInformation::observe(UpdatedInformationObserver::class);

        $this->registerGcsDisk();
    }

    /**
     * Register the `gcs` filesystem driver: the s3 one (Google Cloud Storage
     * through its S3 API) that never sends ACLs.
     *
     * Flysystem sends an ACL with every upload (`private` by default), and GCS
     * rejects any ACL on buckets with uniform bucket-level access, where access
     * is set on the bucket alone.
     */
    protected function registerGcsDisk(): void
    {
        Storage::extend('gcs', function ($app, array $config) {
            /** @var FilesystemManager $manager */
            $manager = $app['filesystem'];

            /** @var \Illuminate\Filesystem\AwsS3V3Adapter $disk */
            $disk = $manager->createS3Driver($config);

            $disk->getClient()->getHandlerList()->appendInit(
                Middleware::mapCommand(function (CommandInterface $command) {
                    unset($command['ACL']);

                    return $command;
                }),
                'gcs-strip-acl'
            );

            return $disk;
        });
    }
}
