<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Export;

use RuntimeException;

/** HubSpot refused the v4 subscription status endpoint (HTTP 401 or 403); the exporter falls back to v3. */
final class StatusApiRefusedException extends RuntimeException
{
    public function __construct(public readonly int $statusCode)
    {
        parent::__construct("HubSpot refused the v4 subscription status API (HTTP {$statusCode}).");
    }
}
