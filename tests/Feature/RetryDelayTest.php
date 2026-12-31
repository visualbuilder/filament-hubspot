<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Visualbuilder\FilamentHubspot\Http\RetryDelay;
use Visualbuilder\FilamentHubspot\Providers\HubspotApiServiceProvider;

/**
 * Send one GET through the retry stack and record the delay option of every attempt.
 *
 * @param  array<string, mixed>  $retryConfig
 * @param  list<Response>  $responses
 * @return array{delays: list<int|null>, status: int}
 */
function hsrSend(array $retryConfig, array $responses): array
{
    $delays = [];
    $handler = function (RequestInterface $request, array $options) use (&$delays, &$responses) {
        $delays[] = $options['delay'] ?? null;

        return Create::promiseFor(array_shift($responses));
    };

    $client = new Client([
        'handler' => HubspotApiServiceProvider::retryHandlerStack($retryConfig, $handler),
        'http_errors' => false,
    ]);

    $status = $client->get('https://api.hubapi.com/crm/v3/objects/contacts')->getStatusCode();

    return ['delays' => $delays, 'status' => $status];
}

it('waits 1, 2, 4, 8 and 16 seconds between 429 retries with base 2', function () {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => 2, 'max_delay' => 60],
        array_fill(0, 6, new Response(429)),
    );

    expect($result['delays'])->toBe([null, 1000, 2000, 4000, 8000, 16000])
        ->and($result['status'])->toBe(429);
});

it('caps every retry wait at max_delay when the base is the old 2000 default', function () {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => 2000, 'max_delay' => 60],
        array_fill(0, 6, new Response(429)),
    );

    expect($result['delays'])->toBe([null, 1000, 60000, 60000, 60000, 60000]);
});

it('uses the 60 second cap when max_delay is empty or zero', function (mixed $maxDelay) {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => 2000, 'max_delay' => $maxDelay],
        array_fill(0, 6, new Response(429)),
    );

    expect($result['delays'])->toBe([null, 1000, 60000, 60000, 60000, 60000]);
})->with(['empty string' => [''], 'zero' => [0]]);

it('waits for the Retry-After seconds HubSpot sends', function () {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => 2, 'max_delay' => 60],
        [new Response(429, ['Retry-After' => '3']), new Response(200)],
    );

    expect($result['delays'])->toBe([null, 3000])
        ->and($result['status'])->toBe(200);
});

it('caps a long Retry-After at max_delay', function () {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => 2, 'max_delay' => 60],
        [new Response(429, ['Retry-After' => '86400']), new Response(200)],
    );

    expect($result['delays'])->toBe([null, 60000]);
});

it('sends no retry when exponential_delay is false', function () {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => false, 'max_delay' => 60],
        [new Response(429)],
    );

    expect($result['delays'])->toBe([null])
        ->and($result['status'])->toBe(429);
});

it('reads an HTTP-date Retry-After and caps it', function () {
    $future = gmdate('D, d M Y H:i:s \G\M\T', time() + 3600);
    $past = gmdate('D, d M Y H:i:s \G\M\T', time() - 3600);

    expect((new RetryDelay(2, 60))(1, new Response(429, ['Retry-After' => $future])))->toBe(60000)
        ->and((new RetryDelay(2, 60))(1, new Response(429, ['Retry-After' => $past])))->toBe(0);
});

it('falls back to the exponential wait when Retry-After is not a number or a date', function () {
    expect((new RetryDelay(2, 60))(3, new Response(429, ['Retry-After' => 'soon'])))->toBe(4000)
        ->and((new RetryDelay(2, 60))(3, null))->toBe(4000);
});

it('never returns more than the cap or less than zero', function (int $base, int $retries, ?string $retryAfter) {
    $response = $retryAfter === null ? new Response(429) : new Response(429, ['Retry-After' => $retryAfter]);

    $delay = (new RetryDelay($base, 60))($retries, $response);

    expect($delay)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(60000);
})
    ->with([-2, 2, 10, 2000, PHP_INT_MAX])
    ->with(range(1, 10))
    ->with([null, '0', '59', '86400', fn () => gmdate('D, d M Y H:i:s \G\M\T', time() + 86400)]);

it('builds the shared HubSpot client from the package config with the capped back-off', function () {
    expect(config('hubspot.retry'))->toBe(['constant_delay' => false, 'exponential_delay' => 2, 'max_delay' => 60])
        ->and(app(HubspotApiServiceProvider::HTTP_CLIENT))->toBeInstanceOf(Client::class);
});

it('waits a constant 10 seconds per 429 retry when only constant_delay is on', function () {
    $result = hsrSend(
        ['constant_delay' => true, 'exponential_delay' => false, 'max_delay' => 60],
        [new Response(429), new Response(429), new Response(200)],
    );

    expect($result['delays'])->toBe([null, 10000, 10000])
        ->and($result['status'])->toBe(200);
});

it('adds no retry middleware when the retry config has no keys', function () {
    $result = hsrSend([], [new Response(429)]);

    expect($result['delays'])->toBe([null])
        ->and($result['status'])->toBe(429);
});

it('uses the 60 second cap when max_delay is missing from the config', function () {
    $result = hsrSend(
        ['exponential_delay' => 2000],
        array_fill(0, 6, new Response(429)),
    );

    expect($result['delays'])->toBe([null, 1000, 60000, 60000, 60000, 60000]);
});

it('does not retry a response that is not a 429', function () {
    $result = hsrSend(
        ['constant_delay' => false, 'exponential_delay' => 2, 'max_delay' => 60],
        [new Response(500), new Response(200)],
    );

    expect($result['delays'])->toBe([null])
        ->and($result['status'])->toBe(500);
});

it('retries at once when Retry-After is 0 and ignores a blank or negative value', function () {
    expect((new RetryDelay(2, 60))(3, new Response(429, ['Retry-After' => '0'])))->toBe(0)
        ->and((new RetryDelay(2, 60))(3, new Response(429, ['Retry-After' => '  '])))->toBe(4000)
        ->and((new RetryDelay(2, 60))(3, new Response(429, ['Retry-After' => '-5'])))->toBe(4000);
});
