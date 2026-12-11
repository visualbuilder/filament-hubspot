<?php

declare(strict_types=1);

namespace Visualbuilder\FilamentHubspot\Export;

use Composer\InstalledVersions;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Visualbuilder\FilamentHubspot\Contracts\MarketingExportSource;

/**
 * Writes a HubSpot marketing export (contacts, lists, memberships,
 * subscription preferences and spam reports) to a filesystem disk.
 *
 * Files are written in a fixed order so a failure while reading the
 * subscription statuses (v4 batches, v4 single-contact reads, or v3 one call per address) never loses
 * the bulk data already on the disk. The manifest is written last; a run
 * directory without one is incomplete.
 */
class MarketingExporter
{
    public const FILE_DEFINITIONS = 'subscription_definitions.json';

    public const FILE_LISTS = 'lists.json';

    public const FILE_MEMBERSHIPS = 'list_memberships.jsonl';

    public const FILE_CONTACTS = 'contacts.jsonl';

    public const FILE_STATUSES = 'subscription_statuses.jsonl';

    public const FILE_EVENTS = 'email_events.jsonl';

    public const FILE_MAPPING_TEMPLATE = 'mapping.template.json';

    public const FILE_MANIFEST = 'manifest.json';

    protected const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(protected MarketingExportSource $source) {}

    /**
     * @param  list<string>  $extraProperties
     * @param  null|callable(string $message): void  $progress
     * @return array<string, mixed> the manifest, plus `run_dir`
     *
     * @throws InvalidArgumentException when `filament-hubspot.export.status_api` is not "v4" or "v3"
     * @throws RuntimeException when a non-empty v4 status response matches none of the addresses
     */
    public function export(
        string $disk,
        string $directory,
        bool $withPreferences = true,
        bool $withEvents = true,
        array $extraProperties = [],
        ?callable $progress = null,
    ): array {
        $api = config('filament-hubspot.export.status_api', 'v4');

        if ($api !== 'v4' && $api !== 'v3') {
            throw new InvalidArgumentException('filament-hubspot.export.status_api must be "v4" or "v3".');
        }

        $startedAt = now();
        $runDir = rtrim($directory, '/').'/hubspot-'.$startedAt->format('Y-m-d-His');
        $filesystem = Storage::disk($disk);
        $progressLine = fn (string $message) => $progress ? $progress($message) : null;

        $properties = array_values(array_unique([
            ...(array) config('filament-hubspot.export.contact_properties', []),
            ...$extraProperties,
        ]));

        $counts = ['contacts' => 0, 'lists' => 0, 'memberships' => 0, 'statuses' => 0, 'spam_reports' => 0];
        $files = [];

        // 1. Subscription definitions
        $definitions = $this->source->subscriptionDefinitions();
        $this->putJson($filesystem, $disk, "{$runDir}/".self::FILE_DEFINITIONS, $definitions);
        $files[] = self::FILE_DEFINITIONS;
        $progressLine(count($definitions).' subscription definitions');

        // 2. Lists
        $lists = [];
        foreach ($this->source->contactLists() as $list) {
            $lists[] = $list;
        }
        $counts['lists'] = count($lists);
        $this->putJson($filesystem, $disk, "{$runDir}/".self::FILE_LISTS, $lists);
        $files[] = self::FILE_LISTS;
        $progressLine($counts['lists'].' contact lists');

        // 3. Memberships
        $counts['memberships'] = $this->writeJsonl($filesystem, $disk, "{$runDir}/".self::FILE_MEMBERSHIPS, (function () use ($lists) {
            foreach ($lists as $list) {
                yield from $this->source->listMemberships((string) $list['list_id']);
            }
        })());
        $files[] = self::FILE_MEMBERSHIPS;
        $progressLine($counts['memberships'].' list memberships');

        // 4. Contacts; remember contact_id => email for the status loop.
        $emails = [];
        $counts['contacts'] = $this->writeJsonl($filesystem, $disk, "{$runDir}/".self::FILE_CONTACTS, (function () use (&$emails, $properties) {
            foreach ($this->source->contacts($properties) as $contact) {
                $email = trim((string) ($contact['properties']['email'] ?? ''));
                if ($email !== '') {
                    $emails[(string) $contact['id']] = $email;
                }

                yield $contact;
            }
        })());
        $files[] = self::FILE_CONTACTS;
        $progressLine($counts['contacts'].' contacts');

        // 5. Subscription statuses: v4 (batch, else one read per contact), or v3 one call per address.
        //    A v4 refusal (HTTP 401 or 403) moves the whole run to the next reader: batch, then
        //    single-contact, then v3. writeJsonl() writes nothing until its generator finishes,
        //    so no partial file is left.
        $preferences = 'skipped';
        $statusApiUsed = $api;
        $statusApiMode = null;
        $statusApiFallback = null;
        if ($withPreferences) {
            $statusesPath = "{$runDir}/".self::FILE_STATUSES;

            if ($api === 'v4') {
                try {
                    $statusApiMode = 'batch';
                    $counts['statuses'] = $this->writeJsonl($filesystem, $disk, $statusesPath, $this->v4StatusRows($emails, $definitions));
                } catch (StatusApiRefusedException $e) {
                    $statusApiFallback = 'HTTP '.$e->statusCode;
                    $statusApiMode = 'single';
                    $progressLine("v4 batch subscription status API refused ({$statusApiFallback}); reading statuses one contact at a time with v4 for the whole run");

                    try {
                        $counts['statuses'] = $this->writeJsonl($filesystem, $disk, $statusesPath, $this->v4SingleStatusRows($emails, $definitions));
                    } catch (StatusApiRefusedException $single) {
                        $statusApiUsed = 'v3';
                        $statusApiMode = null;
                        $progressLine('v4 single-contact status API refused (HTTP '.$single->statusCode.'); reading statuses with v3 for the whole run');
                        $counts['statuses'] = $this->writeJsonl($filesystem, $disk, $statusesPath, $this->v3StatusRows($emails));
                    }
                }
            } else {
                $counts['statuses'] = $this->writeJsonl($filesystem, $disk, $statusesPath, $this->v3StatusRows($emails));
            }

            $files[] = self::FILE_STATUSES;
            $preferences = 'exported';
            $progressLine($counts['statuses'].' subscription statuses');
        }

        // 6. Spam-report events
        $emailEvents = 'skipped';
        if ($withEvents) {
            $events = $this->source->spamReportEvents();

            if ($events === null) {
                $emailEvents = 'unavailable';
            } else {
                $counts['spam_reports'] = $this->writeJsonl($filesystem, $disk, "{$runDir}/".self::FILE_EVENTS, $events);
                $files[] = self::FILE_EVENTS;
                $emailEvents = 'exported';
            }
            $progressLine($counts['spam_reports'].' spam reports ('.$emailEvents.')');
        }

        // 7. Mapping template: every list and subscription type, all "skip".
        $this->putJson($filesystem, $disk, "{$runDir}/".self::FILE_MAPPING_TEMPLATE, [
            'version' => 1,
            'import_unlisted_contacts' => false,
            'opt_in_date_property' => null,
            'lists' => array_map(fn (array $list): array => [
                'hubspot_list_id' => (string) $list['list_id'],
                'hubspot_name' => (string) $list['name'],
                'action' => 'skip',
                'target_slug' => null,
                'target_name' => null,
            ], $lists),
            'subscription_types' => array_map(fn (array $definition): array => [
                'hubspot_subscription_id' => (string) $definition['id'],
                'hubspot_name' => (string) $definition['name'],
                'action' => 'skip',
                'target_slug' => null,
                'target_name' => null,
            ], $definitions),
        ]);
        $files[] = self::FILE_MAPPING_TEMPLATE;

        // 8. Manifest, always last.
        $manifest = [
            'exported_at' => $startedAt->toIso8601String(),
            'package_version' => InstalledVersions::isInstalled('visualbuilder/filament-hubspot')
                ? InstalledVersions::getPrettyVersion('visualbuilder/filament-hubspot')
                : null,
            'contact_properties' => $properties,
            'counts' => $counts,
            'preferences' => $preferences,
            'status_api' => $withPreferences ? $statusApiUsed : null,
            'status_api_mode' => $withPreferences ? $statusApiMode : null,
            'status_api_fallback' => $withPreferences ? $statusApiFallback : null,
            'email_events' => $emailEvents,
            'files' => [...$files, self::FILE_MANIFEST],
        ];
        $this->putJson($filesystem, $disk, "{$runDir}/".self::FILE_MANIFEST, $manifest);

        return $manifest + ['run_dir' => $runDir];
    }

    /**
     * v3: one getEmailStatus call per address, no per-preference dates.
     *
     * @param  array<string, string>  $emails  contact_id => email
     * @return Generator<int, array{contact_id: string, email: string, statuses: list<array<string, mixed>>, error: ?string}>
     */
    protected function v3StatusRows(array $emails): Generator
    {
        foreach ($emails as $contactId => $email) {
            $result = $this->source->subscriptionStatuses($email);

            yield [
                'contact_id' => (string) $contactId,
                'email' => $email,
                'statuses' => $result['statuses'],
                'error' => $result['error'],
            ];
        }
    }

    /**
     * v4: one batch read per `status_batch_size` addresses, rows in contact
     * order, each status named from the subscription definitions.
     *
     * @param  array<string, string>  $emails  contact_id => email
     * @param  list<array{id: string, name: string}>  $definitions
     * @return Generator<int, array{contact_id: string, email: string, statuses: list<array<string, mixed>>, error: ?string}>
     *
     * @throws StatusApiRefusedException when HubSpot refuses the v4 endpoint
     */
    protected function v4StatusRows(array $emails, array $definitions): Generator
    {
        $batchSize = max(1, (int) config('filament-hubspot.export.status_batch_size', 100));

        foreach (array_chunk($emails, $batchSize, true) as $chunk) {
            yield from $this->namedStatusRows($chunk, $definitions, $this->source->subscriptionStatusesBatch(array_values($chunk)));
        }
    }

    /**
     * v4 single-contact reads, `status_concurrency` at a time, in pages of
     * `status_batch_size` addresses; rows in contact order.
     *
     * @param  array<string, string>  $emails  contact_id => email
     * @param  list<array{id: string, name: string}>  $definitions
     * @return Generator<int, array{contact_id: string, email: string, statuses: list<array<string, mixed>>, error: ?string}>
     *
     * @throws StatusApiRefusedException when HubSpot refuses the single-contact endpoint
     */
    protected function v4SingleStatusRows(array $emails, array $definitions): Generator
    {
        $pageSize = max(1, (int) config('filament-hubspot.export.status_batch_size', 100));

        foreach (array_chunk($emails, $pageSize, true) as $chunk) {
            yield from $this->namedStatusRows($chunk, $definitions, $this->source->subscriptionStatusesSingleMany(array_values($chunk)));
        }
    }

    /**
     * @param  array<string, string>  $chunk  contact_id => email
     * @param  list<array{id: string, name: string}>  $definitions
     * @param  array<string, array{statuses: list<array<string, mixed>>, error: ?string}>  $results  keyed by lower-cased email
     * @return Generator<int, array{contact_id: string, email: string, statuses: list<array<string, mixed>>, error: ?string}>
     */
    protected function namedStatusRows(array $chunk, array $definitions, array $results): Generator
    {
        $names = array_column($definitions, 'name', 'id');

        foreach ($chunk as $contactId => $email) {
            $result = $results[Str::lower(trim($email))] ?? ['statuses' => [], 'error' => MarketingExportSource::ERROR_INVALID_RESPONSE];

            yield [
                'contact_id' => (string) $contactId,
                'email' => $email,
                'statuses' => array_map(
                    fn (array $status): array => array_replace($status, ['name' => $names[$status['id']] ?? null]),
                    $result['statuses'],
                ),
                'error' => $result['error'],
            ];
        }
    }

    protected function putJson(Filesystem $filesystem, string $disk, string $path, array $data): void
    {
        $json = json_encode($data, self::JSON_FLAGS | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        // Disks configured with 'throw' => false return false instead of throwing.
        if ($filesystem->put($path, $json) === false) {
            throw new RuntimeException("Failed to write {$path} to disk {$disk}");
        }
    }

    /**
     * Streams one JSON object per line into a temp stream, then writes the
     * whole file at once. Returns the number of lines written.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    protected function writeJsonl(Filesystem $filesystem, string $disk, string $path, iterable $rows): int
    {
        $handle = fopen('php://temp', 'w+b');
        $count = 0;

        try {
            foreach ($rows as $row) {
                fwrite($handle, json_encode($row, self::JSON_FLAGS | JSON_THROW_ON_ERROR).PHP_EOL);
                $count++;
            }

            rewind($handle);

            if ($filesystem->writeStream($path, $handle) === false) {
                throw new RuntimeException("Failed to write {$path} to disk {$disk}");
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return $count;
    }
}
