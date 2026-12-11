<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Export;

use DateTimeInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request as Psr7Request;
use HubSpot\Client\CommunicationPreferences\ApiException as CommunicationPreferencesApiException;
use HubSpot\Client\CommunicationPreferences\Model\PublicSubscriptionStatus;
use HubSpot\Client\CommunicationPreferences\Model\SubscriptionDefinition;
use HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectWithAssociations;
use HubSpot\Client\Crm\Lists\Model\JoinTimeAndRecordId;
use HubSpot\Client\Crm\Lists\Model\ListSearchRequest;
use HubSpot\Client\Crm\Lists\Model\PublicObjectListSearchResult;
use HubSpot\Config;
use HubSpot\Discovery\Discovery;
use HubSpot\Http\Request as HubspotRequest;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use Visualbuilder\FilamentHubspot\Contracts\MarketingExportSource;

/**
 * MarketingExportSource backed by the hubspot/api-client SDK.
 *
 * Rate limits are handled by the retry middleware HubspotApiServiceProvider
 * registers on the Guzzle client. Single-contact status reads cap in-flight
 * requests at `export.status_concurrency`.
 */
class SdkMarketingExportSource implements MarketingExportSource
{
    /** HubSpot object type id for contacts. */
    public const CONTACT_OBJECT_TYPE_ID = '0-1';

    /**
     * @param  ClientInterface|null  $http  the Guzzle client behind $hubspot, for concurrent single-contact reads
     * @param  Config|null  $config  the SDK config behind $hubspot, for the token and base URL
     */
    public function __construct(
        protected Discovery $hubspot,
        protected ?ClientInterface $http = null,
        protected ?Config $config = null,
    ) {}

    public function subscriptionDefinitions(): array
    {
        $response = $this->hubspot->communicationPreferences()->definitionApi()->getPage();

        return array_values(array_map(
            fn (SubscriptionDefinition $definition): array => [
                'id' => (string) $definition->getId(),
                'name' => (string) $definition->getName(),
                'description' => $definition->getDescription(),
                'purpose' => $definition->getPurpose(),
                'communication_method' => $definition->getCommunicationMethod(),
                'is_active' => (bool) $definition->getIsActive(),
                'is_internal' => (bool) $definition->getIsInternal(),
            ],
            $response->getSubscriptionDefinitions() ?? [],
        ));
    }

    public function contactLists(): iterable
    {
        $offset = 0;

        do {
            $response = $this->hubspot->crm()->lists()->listsApi()->doSearch(
                new ListSearchRequest(['offset' => $offset, 'count' => 500])
            );

            /** @var PublicObjectListSearchResult $list */
            foreach ($response->getLists() ?? [] as $list) {
                if ($list->getObjectTypeId() !== self::CONTACT_OBJECT_TYPE_ID) {
                    continue;
                }

                yield [
                    'list_id' => (string) $list->getListId(),
                    'name' => (string) $list->getName(),
                    'object_type_id' => (string) $list->getObjectTypeId(),
                    'processing_type' => $list->getProcessingType(),
                    'created_at' => self::formatDate($list->getCreatedAt()),
                    'updated_at' => self::formatDate($list->getUpdatedAt()),
                ];
            }

            // A response that repeats its own offset with hasMore would loop forever
            // against the rate limit, a known quirk of the legacy list endpoints.
            $previous = $offset;
            $offset = (int) $response->getOffset();
        } while ($response->getHasMore() && $offset !== $previous);
    }

    public function listMemberships(string $listId): iterable
    {
        $after = null;
        $pageSize = (int) config('filament-hubspot.export.membership_page_size', 250);

        do {
            $response = $this->hubspot->crm()->lists()->membershipsApi()->getPage($listId, $after, null, $pageSize);

            /** @var JoinTimeAndRecordId $row */
            foreach ($response->getResults() ?? [] as $row) {
                yield [
                    'list_id' => $listId,
                    'record_id' => (string) $row->getRecordId(),
                    'membership_timestamp' => self::formatDate($row->getMembershipTimestamp()),
                ];
            }

            $after = $response->getPaging()?->getNext()?->getAfter();
        } while ($after !== null && $after !== '');
    }

    public function contacts(array $properties): iterable
    {
        $after = null;
        $pageSize = (int) config('filament-hubspot.export.page_size', 100);

        do {
            // $archived = false: archived (deleted) HubSpot contacts are deliberately excluded.
            $response = $this->hubspot->crm()->contacts()->basicApi()->getPage($pageSize, $after, $properties, null, null, false);

            /** @var SimplePublicObjectWithAssociations $contact */
            foreach ($response->getResults() ?? [] as $contact) {
                yield [
                    'id' => (string) $contact->getId(),
                    'archived' => (bool) $contact->getArchived(),
                    'created_at' => self::formatDate($contact->getCreatedAt()),
                    'updated_at' => self::formatDate($contact->getUpdatedAt()),
                    'properties' => (array) ($contact->getProperties() ?? []),
                ];
            }

            $after = $response->getPaging()?->getNext()?->getAfter();
        } while ($after !== null && $after !== '');
    }

    public function subscriptionStatuses(string $email): array
    {
        try {
            $response = $this->hubspot->communicationPreferences()->statusApi()->getEmailStatus($email);
        } catch (CommunicationPreferencesApiException $e) {
            return ['statuses' => [], 'error' => (string) $e->getCode()];
        }

        return [
            'statuses' => array_values(array_map(
                fn (PublicSubscriptionStatus $status): array => [
                    'id' => (string) $status->getId(),
                    'name' => $status->getName(),
                    'status' => (string) $status->getStatus(),
                    'legal_basis' => $status->getLegalBasis(),
                    'legal_basis_explanation' => $status->getLegalBasisExplanation(),
                    'source_of_status' => $status->getSourceOfStatus(),
                    'source' => null,
                    'timestamp' => null,
                ],
                $response->getSubscriptionStatuses() ?? [],
            )),
            'error' => null,
        ];
    }

    public function subscriptionStatusesBatch(array $emails): array
    {
        $keys = array_values(array_unique(array_map(
            fn (string $email): string => Str::lower(trim($email)),
            $emails,
        )));

        try {
            // The SDK (13.x) has v3 only; the same Guzzle client carries the retry middleware.
            $response = $this->hubspot->apiRequest([
                'method' => 'POST',
                'path' => '/communication-preferences/v4/statuses/batch/read',
                'qs' => ['channel' => 'EMAIL'],
                'body' => ['inputs' => array_values($emails)],
            ]);
        } catch (ClientException|ServerException $e) {
            $code = $e->getResponse()->getStatusCode();

            if ($code === 401 || $code === 403) {
                throw new StatusApiRefusedException($code);
            }

            return array_fill_keys($keys, ['statuses' => [], 'error' => (string) $code]);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        $results = is_array($decoded) && is_array($decoded['results'] ?? null) ? $decoded['results'] : [];

        $byEmail = [];
        foreach ($results as $result) {
            if (is_array($result)) {
                $byEmail[Str::lower(trim((string) ($result['subscriberIdString'] ?? '')))] = $result;
            }
        }

        if ($byEmail !== [] && array_intersect_key($byEmail, array_flip($keys)) === []) {
            throw new RuntimeException('HubSpot v4 status response matched none of the '.count($emails).' inputs.');
        }

        // An input missing from results (or listed only under errors[]) is
        // unknown, not "no preferences": it gets an error so the importer
        // never reads its empty status list as consent absent.
        $rows = [];
        foreach ($keys as $key) {
            $rows[$key] = isset($byEmail[$key])
                ? ['statuses' => $this->v4StatusRows((array) ($byEmail[$key]['statuses'] ?? [])), 'error' => null]
                : ['statuses' => [], 'error' => self::ERROR_INVALID_RESPONSE];
        }

        return $rows;
    }

    public function subscriptionStatusesSingle(string $email): array
    {
        $key = Str::lower(trim($email));

        try {
            $response = $this->hubspot->apiRequest($this->singleRequestOptions($key));
        } catch (ClientException|ServerException $e) {
            $code = $e->getResponse()->getStatusCode();

            if ($code === 401 || $code === 403) {
                throw new StatusApiRefusedException($code);
            }

            return ['statuses' => [], 'error' => (string) $code];
        }

        return $this->singleResponseRow($response);
    }

    public function subscriptionStatusesSingleMany(array $emails): array
    {
        $keys = array_values(array_unique(array_map(
            fn (string $email): string => Str::lower(trim($email)),
            $emails,
        )));

        if ($this->http === null || $this->config === null) {
            return collect($keys)->mapWithKeys(fn (string $key): array => [$key => $this->subscriptionStatusesSingle($key)])->all();
        }

        $requests = function () use ($keys) {
            foreach ($keys as $key) {
                $request = new HubspotRequest($this->config, $this->singleRequestOptions($key));

                yield $key => new Psr7Request($request->getMethod(), $request->getUrl(), $request->getOptionsForSending()['headers'] ?? []);
            }
        };

        $results = [];
        $refusedWith = null;

        $pool = new Pool($this->http, $requests(), [
            'concurrency' => max(1, (int) config('filament-hubspot.export.status_concurrency', 5)),
            'fulfilled' => function (ResponseInterface $response, string $key) use (&$results, &$refusedWith): void {
                $code = $response->getStatusCode();

                if ($code === 401 || $code === 403) {
                    $refusedWith ??= $code;
                } elseif ($code >= 400) {
                    $results[$key] = ['statuses' => [], 'error' => (string) $code];
                } else {
                    $results[$key] = $this->singleResponseRow($response);
                }
            },
            'rejected' => function (mixed $reason, string $key) use (&$results, &$refusedWith): void {
                $code = $reason instanceof RequestException ? $reason->getResponse()?->getStatusCode() : null;

                if ($code === 401 || $code === 403) {
                    $refusedWith ??= $code;
                } elseif ($code !== null) {
                    $results[$key] = ['statuses' => [], 'error' => (string) $code];
                } else {
                    throw $reason instanceof Throwable ? $reason : new RuntimeException('HubSpot v4 status read failed.');
                }
            },
        ]);

        $pool->promise()->wait();

        if ($refusedWith !== null) {
            throw new StatusApiRefusedException($refusedWith);
        }

        // Rows follow the order of the inputs, whatever order the responses arrived in.
        return collect($keys)->mapWithKeys(fn (string $key): array => [
            $key => $results[$key] ?? ['statuses' => [], 'error' => self::ERROR_INVALID_RESPONSE],
        ])->all();
    }

    /**
     * @return array{method: string, path: string, qs: array<string, string>}
     */
    protected function singleRequestOptions(string $email): array
    {
        return [
            'method' => 'GET',
            'path' => '/communication-preferences/v4/statuses/'.rawurlencode($email),
            'qs' => ['channel' => 'EMAIL'],
        ];
    }

    /**
     * @return array{statuses: list<array<string, mixed>>, error: ?string}
     */
    protected function singleResponseRow(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);

        if (! is_array($decoded)) {
            return ['statuses' => [], 'error' => self::ERROR_INVALID_RESPONSE];
        }

        return ['statuses' => $this->v4StatusRows((array) ($decoded['results'] ?? [])), 'error' => null];
    }

    /**
     * SUBSCRIBED and UNSUBSCRIBED statuses on the EMAIL channel, or with no
     * channel, in the v3 row shape; NOT_SPECIFIED and any other value are dropped.
     *
     * @param  array<int, mixed>  $statuses
     * @return list<array{id: string, name: ?string, status: string, legal_basis: ?string, legal_basis_explanation: ?string, source_of_status: ?string, source: ?string, timestamp: ?string}>
     */
    protected function v4StatusRows(array $statuses): array
    {
        $rows = [];

        foreach ($statuses as $status) {
            if (! is_array($status)) {
                continue;
            }

            $channel = $status['channel'] ?? null;
            $mapped = match ($status['status'] ?? null) {
                'SUBSCRIBED' => 'SUBSCRIBED',
                'UNSUBSCRIBED' => 'NOT_SUBSCRIBED',
                default => null,
            };

            if ($mapped === null || ($channel !== null && $channel !== 'EMAIL')) {
                continue;
            }

            $rows[] = [
                'id' => (string) ($status['subscriptionId'] ?? ''),
                'name' => null,
                'status' => $mapped,
                'legal_basis' => $status['legalBasis'] ?? null,
                'legal_basis_explanation' => $status['legalBasisExplanation'] ?? null,
                'source_of_status' => null,
                'source' => $status['source'] ?? null,
                'timestamp' => $status['timestamp'] ?? null,
            ];
        }

        return $rows;
    }

    public function spamReportEvents(): ?iterable
    {
        // The SDK has no typed client for the legacy email events endpoint.
        // The first page is fetched eagerly so an unavailable endpoint can be
        // reported as null instead of surfacing from inside a generator.
        try {
            $first = $this->fetchSpamReportPage(null);
        } catch (ClientException) {
            return null;
        } catch (ServerException $e) {
            // Logged, then treated as unavailable: failing here would throw away the
            // subscription statuses that have already been read.
            report($e);

            return null;
        }

        return $this->spamReportPages($first);
    }

    /**
     * @param  array{events?: list<array<string, mixed>>, hasMore?: bool, offset?: mixed}  $page
     * @return iterable<array<string, mixed>>
     */
    protected function spamReportPages(array $page): iterable
    {
        $offset = null;

        while (true) {
            foreach ($page['events'] ?? [] as $event) {
                yield $event;
            }

            // A page that repeats the offset it was fetched with would loop forever.
            if (empty($page['hasMore']) || ! isset($page['offset']) || $page['offset'] === $offset) {
                return;
            }

            $offset = $page['offset'];
            $page = $this->fetchSpamReportPage($offset);
        }
    }

    /**
     * @return array{events?: list<array<string, mixed>>, hasMore?: bool, offset?: mixed}
     */
    protected function fetchSpamReportPage(mixed $offset): array
    {
        $query = ['eventType' => 'SPAMREPORT', 'limit' => 1000];

        if ($offset !== null) {
            $query['offset'] = $offset;
        }

        $response = $this->hubspot->apiRequest([
            'path' => '/email/public/v1/events',
            'qs' => $query,
        ]);

        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    protected static function formatDate(?DateTimeInterface $date): ?string
    {
        return $date?->format(DATE_ATOM);
    }
}
