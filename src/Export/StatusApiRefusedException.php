<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Export;

use RuntimeException;

/** HubSpot refused a v4 status endpoint (HTTP 401 or 403, batch or single-contact read); the exporter moves to the next reader. */
final class StatusApiRefusedException extends RuntimeException
{
    public function __construct(public readonly int $statusCode)
    {
        parent::__construct("HubSpot refused the v4 subscription status API (HTTP {$statusCode}).");
    }
}
