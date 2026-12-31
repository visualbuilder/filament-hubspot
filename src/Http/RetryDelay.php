<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;

/**
 * Delay function for Guzzle's retry middleware on HubSpot 429 responses.
 *
 * Retry n waits base^(n-1) seconds (base 2: 1, 2, 4, 8, 16), or the
 * Retry-After header when HubSpot sends one, never longer than $maxSeconds
 * and never negative.
 */
final readonly class RetryDelay
{
    /** IMF-fixdate, the HTTP-date form of Retry-After. DATE_RFC7231 is deprecated in PHP 8.5. */
    private const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    public function __construct(
        private int $base,
        private int $maxSeconds,
    ) {}

    /**
     * @param  int  $retries  Retry number, 1 for the first retry (Guzzle pre-increments it).
     * @return int Milliseconds to wait before the retry.
     */
    public function __invoke(int $retries, ?ResponseInterface $response = null): int
    {
        // A large base overflows to float (possibly INF); min() then returns the cap.
        $seconds = $this->retryAfterSeconds($response) ?? $this->base ** max(0, $retries - 1);

        return (int) (max(0, min($seconds, $this->maxSeconds)) * 1000);
    }

    /**
     * Seconds from the Retry-After header, or null when it is absent or unreadable.
     */
    private function retryAfterSeconds(?ResponseInterface $response): ?int
    {
        $value = trim($response?->getHeaderLine('Retry-After') ?? '');

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE_FORMAT, $value, new DateTimeZone('UTC'));

        if ($date === false) {
            return null;
        }

        return max(0, $date->getTimestamp() - time());
    }
}
