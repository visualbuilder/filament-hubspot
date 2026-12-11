<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Tests\Fixtures;

use RuntimeException;
use Visualbuilder\FilamentHubspot\Contracts\MarketingExportSource;
use Visualbuilder\FilamentHubspot\Export\StatusApiRefusedException;

/**
 * In-memory export source with fake data only (@example.test addresses).
 */
class FakeMarketingExportSource implements MarketingExportSource
{
    public bool $eventsUnavailable = false;

    public bool $statusesThrow = false;

    /** @var list<string> */
    public array $requestedProperties = [];

    /** @var list<list<string>> */
    public array $batchCalls = [];

    public ?int $batchRefusedWith = null;

    /** @var list<string> addresses the batch read leaves out of its result */
    public array $batchOmits = [];

    /** @var list<list<string>> */
    public array $singleCalls = [];

    public ?int $singleRefusedWith = null;

    /** @var array<string, int> lower-cased address => HTTP code the single read fails with */
    public array $singleErrors = [];

    /** @var list<string> addresses with no recorded choice */
    public array $singleNoChoice = [];

    public function subscriptionDefinitions(): array
    {
        return [
            ['id' => '1001', 'name' => 'Marketing Information', 'description' => 'News and offers', 'purpose' => 'Marketing', 'communication_method' => 'Email', 'is_active' => true, 'is_internal' => false],
            ['id' => '1002', 'name' => 'One to One', 'description' => null, 'purpose' => 'Sales', 'communication_method' => 'Email', 'is_active' => true, 'is_internal' => false],
        ];
    }

    public function contactLists(): iterable
    {
        yield ['list_id' => '11', 'name' => 'Newsletter', 'object_type_id' => '0-1', 'processing_type' => 'MANUAL', 'created_at' => '2024-01-01T00:00:00+00:00', 'updated_at' => null];
        yield ['list_id' => '12', 'name' => 'Old Webinar', 'object_type_id' => '0-1', 'processing_type' => 'DYNAMIC', 'created_at' => null, 'updated_at' => null];
    }

    public function listMemberships(string $listId): iterable
    {
        $rows = [
            '11' => [
                ['record_id' => '101', 'membership_timestamp' => '2025-03-01T10:00:00+00:00'],
                ['record_id' => '102', 'membership_timestamp' => '2025-03-02T10:00:00+00:00'],
            ],
            '12' => [
                ['record_id' => '103', 'membership_timestamp' => null],
            ],
        ];

        foreach ($rows[$listId] ?? [] as $row) {
            yield ['list_id' => $listId] + $row;
        }
    }

    public function contacts(array $properties): iterable
    {
        $this->requestedProperties = $properties;

        yield ['id' => '101', 'archived' => false, 'created_at' => '2024-01-15T09:30:00+00:00', 'updated_at' => null, 'properties' => ['email' => 'anna@example.test', 'firstname' => 'Anna', 'lastname' => 'Ash', 'hs_email_optout' => null]];
        yield ['id' => '102', 'archived' => false, 'created_at' => null, 'updated_at' => null, 'properties' => ['email' => 'ben@example.test', 'firstname' => 'Ben', 'lastname' => 'Birch', 'hs_email_optout' => 'true']];
        yield ['id' => '103', 'archived' => false, 'created_at' => null, 'updated_at' => null, 'properties' => ['email' => null, 'firstname' => 'Nobody', 'lastname' => null, 'hs_email_optout' => null]];
    }

    public function subscriptionStatuses(string $email): array
    {
        if ($this->statusesThrow) {
            throw new RuntimeException('status API exploded');
        }

        return [
            'statuses' => [
                ['id' => '1001', 'name' => 'Marketing Information', 'status' => 'SUBSCRIBED', 'legal_basis' => 'LEGITIMATE_INTEREST_CLIENT', 'legal_basis_explanation' => null, 'source_of_status' => 'PORTAL_WIDE_STATUS', 'source' => null, 'timestamp' => null],
            ],
            'error' => null,
        ];
    }

    public function subscriptionStatusesBatch(array $emails): array
    {
        if ($this->statusesThrow) {
            throw new RuntimeException('status API exploded');
        }

        $this->batchCalls[] = $emails;

        if ($this->batchRefusedWith !== null) {
            throw new StatusApiRefusedException($this->batchRefusedWith);
        }

        $rows = [];
        foreach (array_diff($emails, $this->batchOmits) as $email) {
            $rows[strtolower(trim($email))] = [
                'statuses' => [
                    ['id' => '1001', 'name' => null, 'status' => 'SUBSCRIBED', 'legal_basis' => 'CONSENT_WITH_NOTICE', 'legal_basis_explanation' => null, 'source_of_status' => null, 'source' => 'SUBSCRIPTION_PREFERENCES_PAGE', 'timestamp' => '2025-02-20T10:00:00.000Z'],
                ],
                'error' => null,
            ];
        }

        return $rows;
    }

    public function subscriptionStatusesSingle(string $email): array
    {
        return $this->subscriptionStatusesSingleMany([$email])[strtolower(trim($email))];
    }

    public function subscriptionStatusesSingleMany(array $emails): array
    {
        $this->singleCalls[] = $emails;

        if ($this->singleRefusedWith !== null) {
            throw new StatusApiRefusedException($this->singleRefusedWith);
        }

        $rows = [];
        foreach ($emails as $email) {
            $key = strtolower(trim($email));

            $rows[$key] = match (true) {
                isset($this->singleErrors[$key]) => ['statuses' => [], 'error' => (string) $this->singleErrors[$key]],
                in_array($email, $this->singleNoChoice, true) => ['statuses' => [], 'error' => null],
                default => [
                    'statuses' => [
                        ['id' => '1001', 'name' => null, 'status' => 'SUBSCRIBED', 'legal_basis' => 'CONSENT_WITH_NOTICE', 'legal_basis_explanation' => null, 'source_of_status' => null, 'source' => 'SUBSCRIPTION_PREFERENCES_PAGE', 'timestamp' => '2025-03-05T09:00:00.000Z'],
                    ],
                    'error' => null,
                ],
            };
        }

        return $rows;
    }

    public function spamReportEvents(): ?iterable
    {
        if ($this->eventsUnavailable) {
            return null;
        }

        return [
            ['id' => 'evt-1', 'type' => 'SPAMREPORT', 'recipient' => 'ben@example.test', 'created' => 1735689600000],
        ];
    }
}
