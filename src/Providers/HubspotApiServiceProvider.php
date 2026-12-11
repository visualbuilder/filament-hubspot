<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use HubSpot\Config;
use HubSpot\Delay;
use HubSpot\Discovery\Discovery;
use HubSpot\Factory;
use HubSpot\RetryMiddlewareFactory;
use Illuminate\Support\ServiceProvider;
use Visualbuilder\FilamentHubspot\Contracts\MarketingExportSource;
use Visualbuilder\FilamentHubspot\Export\SdkMarketingExportSource;

class HubspotApiServiceProvider extends ServiceProvider
{
    /** Container key for the Guzzle client (with retry middleware) behind the Discovery singleton. */
    public const HTTP_CLIENT = 'filament-hubspot.http-client';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/filament-hubspot.php', 'hubspot');

        $this->app->singleton(self::HTTP_CLIENT, fn () => $this->createHttpClient());
        $this->app->singleton(Config::class, fn () => $this->createHubspotConfig());
        $this->app->singleton(Discovery::class, fn ($app) => Factory::create($app->make(self::HTTP_CLIENT), $app->make(Config::class)));

        // Resolved lazily, so binding a fake in tests never needs credentials.
        $this->app->bind(MarketingExportSource::class, fn ($app) => new SdkMarketingExportSource(
            $app->make(Discovery::class),
            $app->make(self::HTTP_CLIENT),
            $app->make(Config::class),
        ));
    }

    protected function createHttpClient(): Client
    {
        $handlerStack = HandlerStack::create();

        $retryConfig = config('hubspot.retry');

        if ($retryConfig['constant_delay']) {
            $handlerStack->push(
                RetryMiddlewareFactory::createRateLimitMiddleware(
                    Delay::getConstantDelayFunction()
                )
            );
        }

        if ($retryConfig['exponential_delay']) {
            $handlerStack->push(
                RetryMiddlewareFactory::createRateLimitMiddleware(
                    Delay::getExponentialDelayFunction((int) $retryConfig['exponential_delay'])
                )
            );
        }

        return new Client(array_merge(
            config('hubspot.client_options'),
            ['handler' => $handlerStack]
        ));
    }

    protected function createHubspotConfig(): Config
    {
        $privateAppToken = config('hubspot.private_app_token');
        $accessToken = config('hubspot.access_token');

        $token = $privateAppToken ?: $accessToken;

        if (! $token) {
            throw new \RuntimeException('HubSpot API credentials missing.');
        }

        $config = new Config;
        $config->setAccessToken($token);

        return $config;
    }
}
