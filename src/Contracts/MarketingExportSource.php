<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Contracts;

use RuntimeException;
use Visualbuilder\FilamentHubspot\Export\StatusApiRefusedException;

/**
 * Read-only access to the HubSpot marketing data the exporter writes out.
 *
 * Every method returns plain arrays so the exporter can be tested with an
 * in-memory fake and never needs the SDK or credentials.
 */
interface MarketingExportSource
{
    /** `error` for a batch input the v4 response did not answer. */
    public const ERROR_INVALID_RESPONSE = 'invalid_response';

    /**
     * @return list<array{id: string, name: string, description: ?string, purpose: ?string, communication_method: ?string, is_active: bool, is_internal: bool}>
     */
    public function subscriptionDefinitions(): array;

    /**
     * Contact lists only (object type 0-1).
     *
     * @return iterable<array{list_id: string, name: string, object_type_id: string, processing_type: ?string, created_at: ?string, updated_at: ?string}>
     */
    public function contactLists(): iterable;

    /**
     * @return iterable<array{list_id: string, record_id: string, membership_timestamp: ?string}>
     */
    public function listMemberships(string $listId): iterable;

    /**
     * Non-archived contacts with the requested properties.
     *
     * @param  list<string>  $properties
     * @return iterable<array{id: string, archived: bool, created_at: ?string, updated_at: ?string, properties: array<string, ?string>}>
     */
    public function contacts(array $properties): iterable;

    /**
     * v3: one API call per address, with no per-preference dates (`source`
     * and `timestamp` are always null). A failed call is reported in `error`
     * (the HTTP status code as a string) with an empty status list.
     *
     * `status` is always `SUBSCRIBED` or `NOT_SUBSCRIBED`, for both APIs.
     *
     * @return array{statuses: list<array{id: string, name: ?string, status: string, legal_basis: ?string, legal_basis_explanation: ?string, source_of_status: ?string, source: ?string, timestamp: ?string}>, error: ?string}
     */
    public function subscriptionStatuses(string $email): array;

    /**
     * v4 batch read (channel EMAIL). Keys are the inputs lower-cased and trimmed.
     * An input missing from `results` (for example one listed only under
     * `errors`) gets an empty status list and the error
     * `ERROR_INVALID_RESPONSE`, so a reader treats its preferences as unknown.
     * An HTTP 4xx or 5xx response other than 401 or 403 gives every input the
     * status code as `error`;
     * a transport error (no response) is rethrown.
     *
     * v4 `UNSUBSCRIBED` is returned as `NOT_SUBSCRIBED`, and `NOT_SPECIFIED`
     * rows are dropped, so both APIs write the same row shape.
     *
     * @param  list<string>  $emails
     * @return array<string, array{statuses: list<array{id: string, name: ?string, status: string, legal_basis: ?string, legal_basis_explanation: ?string, source_of_status: ?string, source: ?string, timestamp: ?string}>, error: ?string}>
     *
     * @throws StatusApiRefusedException when HubSpot refuses the endpoint (HTTP 401 or 403)
     * @throws RuntimeException when a non-empty response matches none of the inputs
     */
    public function subscriptionStatusesBatch(array $emails): array;

    /**
     * v4 single-contact read (`GET /communication-preferences/v4/statuses/{email}`,
     * channel EMAIL), in the same row shape as the batch read. A contact with no
     * recorded choice gets an empty status list and no error. An HTTP 4xx or 5xx
     * response other than 401 or 403 is reported in `error` (the status code as a
     * string); a transport error (no response) is rethrown.
     *
     * @return array{statuses: list<array{id: string, name: ?string, status: string, legal_basis: ?string, legal_basis_explanation: ?string, source_of_status: ?string, source: ?string, timestamp: ?string}>, error: ?string}
     *
     * @throws StatusApiRefusedException when HubSpot refuses the endpoint (HTTP 401 or 403)
     */
    public function subscriptionStatusesSingle(string $email): array;

    /**
     * v4 single-contact reads for several addresses at once, up to
     * `filament-hubspot.export.status_concurrency` in flight. Keys are the
     * inputs lower-cased and trimmed; each value is what
     * `subscriptionStatusesSingle()` returns for that address.
     *
     * @param  list<string>  $emails
     * @return array<string, array{statuses: list<array{id: string, name: ?string, status: string, legal_basis: ?string, legal_basis_explanation: ?string, source_of_status: ?string, source: ?string, timestamp: ?string}>, error: ?string}>
     *
     * @throws StatusApiRefusedException when HubSpot refuses the endpoint (HTTP 401 or 403)
     */
    public function subscriptionStatusesSingleMany(array $emails): array;

    /**
     * Raw SPAMREPORT email events. Null means the endpoint is unavailable
     * for this account, which the exporter records in the manifest.
     *
     * @return iterable<array<string, mixed>>|null
     */
    public function spamReportEvents(): ?iterable;
}
