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
use Visualbuilder\FilamentHubspot\Http\RetryDelay;

class HubspotApiServiceProvider extends ServiceProvider
{
    /** Container key for the Guzzle client (with retry middleware) behind the Discovery singleton. */
    public const HTTP_CLIENT = 'filament-hubspot.http-client';

    /** Longest wait in seconds before one 429 retry when the config sets no positive max_delay (missing, empty, zero or negative). */
    public const DEFAULT_MAX_RETRY_DELAY = 60;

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
        return new Client(array_merge(
            config('hubspot.client_options'),
            ['handler' => self::retryHandlerStack(config('hubspot.retry'))]
        ));
    }

    /**
     * Build the handler stack with HubSpot's 429 retry middleware.
     *
     * @param  array{constant_delay?: mixed, exponential_delay?: mixed, max_delay?: mixed}  $retryConfig
     * @param  callable|null  $handler  Base handler; null picks Guzzle's default.
     */
    public static function retryHandlerStack(array $retryConfig, ?callable $handler = null): HandlerStack
    {
        $handlerStack = HandlerStack::create($handler);

        if ($retryConfig['constant_delay'] ?? false) {
            $handlerStack->push(
                RetryMiddlewareFactory::createRateLimitMiddleware(
                    Delay::getConstantDelayFunction()
                )
            );
        }

        if ($retryConfig['exponential_delay'] ?? false) {
            // An empty or zero cap would turn the wait off, so it falls back to the default.
            $max = (int) ($retryConfig['max_delay'] ?? 0);

            $handlerStack->push(
                RetryMiddlewareFactory::createRateLimitMiddleware(
                    new RetryDelay(
                        (int) $retryConfig['exponential_delay'],
                        $max > 0 ? $max : self::DEFAULT_MAX_RETRY_DELAY,
                    )
                )
            );
        }

        return $handlerStack;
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
