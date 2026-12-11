<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use HubSpot\Client\CommunicationPreferences\Api\StatusApi;
use HubSpot\Client\CommunicationPreferences\ApiException as CommunicationPreferencesApiException;
use HubSpot\Client\Crm\Contacts\Api\BasicApi;
use HubSpot\Client\Crm\Contacts\Model\CollectionResponseSimplePublicObjectWithAssociationsForwardPaging;
use HubSpot\Client\Crm\Contacts\Model\ForwardPaging;
use HubSpot\Client\Crm\Contacts\Model\NextPage;
use HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectWithAssociations;
use HubSpot\Client\Crm\Lists\Api\ListsApi;
use HubSpot\Client\Crm\Lists\Model\ListSearchResponse;
use HubSpot\Client\Crm\Lists\Model\PublicObjectListSearchResult;
use HubSpot\Config;
use HubSpot\Discovery\Discovery;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Visualbuilder\FilamentHubspot\Contracts\MarketingExportSource;
use Visualbuilder\FilamentHubspot\Export\MarketingExporter;
use Visualbuilder\FilamentHubspot\Export\SdkMarketingExportSource;
use Visualbuilder\FilamentHubspot\Export\StatusApiRefusedException;
use Visualbuilder\FilamentHubspot\Tests\Fixtures\FakeMarketingExportSource;

beforeEach(function () {
    Storage::fake('exports');
    config()->set('filament-hubspot.export.disk', 'exports');
    config()->set('filament-hubspot.export.directory', 'hubspot-exports');

    $this->source = new FakeMarketingExportSource;
    app()->instance(MarketingExportSource::class, $this->source);
});

function hsxRunDir(): string
{
    $dirs = Storage::disk('exports')->directories('hubspot-exports');
    expect($dirs)->toHaveCount(1);
    expect(basename($dirs[0]))->toStartWith('hubspot-');

    return $dirs[0];
}

function hsxReadJsonl(string $path): array
{
    $lines = array_filter(explode("\n", Storage::disk('exports')->get($path)), fn (string $line) => trim($line) !== '');

    return array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_values($lines));
}

function hsxReadJson(string $path): array
{
    return json_decode(Storage::disk('exports')->get($path), true, flags: JSON_THROW_ON_ERROR);
}

it('writes every file and a manifest with correct counts into a timestamped run directory', function () {
    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $dir = hsxRunDir();
    $disk = Storage::disk('exports');

    foreach ([
        MarketingExporter::FILE_DEFINITIONS, MarketingExporter::FILE_LISTS, MarketingExporter::FILE_MEMBERSHIPS,
        MarketingExporter::FILE_CONTACTS, MarketingExporter::FILE_STATUSES, MarketingExporter::FILE_EVENTS,
        MarketingExporter::FILE_MAPPING_TEMPLATE, MarketingExporter::FILE_MANIFEST,
    ] as $file) {
        $disk->assertExists("{$dir}/{$file}");
    }

    $contacts = hsxReadJsonl("{$dir}/contacts.jsonl");
    expect($contacts)->toHaveCount(3)
        ->and($contacts[0]['properties']['email'])->toBe('anna@example.test')
        ->and(hsxReadJsonl("{$dir}/list_memberships.jsonl"))->toHaveCount(3)
        ->and(hsxReadJsonl("{$dir}/subscription_statuses.jsonl"))->toHaveCount(2) // contact 103 has no email
        ->and(hsxReadJsonl("{$dir}/email_events.jsonl"))->toHaveCount(1);

    $manifest = hsxReadJson("{$dir}/manifest.json");
    expect($manifest['counts'])->toBe(['contacts' => 3, 'lists' => 2, 'memberships' => 3, 'statuses' => 2, 'spam_reports' => 1])
        ->and($manifest['preferences'])->toBe('exported')
        ->and($manifest['email_events'])->toBe('exported')
        ->and($manifest['contact_properties'])->toContain('email', 'hs_email_optout', 'hs_email_hard_bounce_reason_enum', 'company', 'jobtitle', 'hs_analytics_source_data_1')
        ->and($manifest['status_api'])->toBe('v4')
        ->and($manifest['status_api_fallback'])->toBeNull()
        ->and($manifest['files'])->toContain('manifest.json')
        ->and($manifest['exported_at'])->not->toBeEmpty();

    // The configured properties (plus any extras) are what the source was asked for.
    expect($this->source->requestedProperties)->toBe($manifest['contact_properties']);
});

it('lists every list and subscription type in the mapping template with action skip', function () {
    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $template = hsxReadJson(hsxRunDir().'/mapping.template.json');

    expect($template['version'])->toBe(1)
        ->and($template['import_unlisted_contacts'])->toBeFalse()
        ->and($template['opt_in_date_property'])->toBeNull()
        ->and(array_column($template['lists'], 'hubspot_list_id'))->toBe(['11', '12'])
        ->and(array_column($template['lists'], 'hubspot_name'))->toBe(['Newsletter', 'Old Webinar'])
        ->and(array_column($template['subscription_types'], 'hubspot_subscription_id'))->toBe(['1001', '1002'])
        ->and(collect($template['lists'])->pluck('action')->unique()->all())->toBe(['skip'])
        ->and(collect($template['subscription_types'])->pluck('action')->unique()->all())->toBe(['skip'])
        ->and($template['lists'][0])->toHaveKeys(['hubspot_list_id', 'hubspot_name', 'action', 'target_slug', 'target_name']);
});

it('skips the per-email status loop with --skip-preferences', function () {
    $this->artisan('hubspot:export-marketing', ['--skip-preferences' => true])->assertSuccessful();

    $dir = hsxRunDir();

    Storage::disk('exports')->assertMissing("{$dir}/subscription_statuses.jsonl");
    expect(hsxReadJson("{$dir}/manifest.json")['preferences'])->toBe('skipped');
});

it('records unavailable spam-report events in the manifest and warns', function () {
    $this->source->eventsUnavailable = true;

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('Spam-report events endpoint unavailable; complaints will import as unsubscribes via hs_email_optout')
        ->assertSuccessful();

    $dir = hsxRunDir();

    Storage::disk('exports')->assertMissing("{$dir}/email_events.jsonl");
    expect(hsxReadJson("{$dir}/manifest.json")['email_events'])->toBe('unavailable');
});

it('fails when the disk refuses a write', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->andReturn(false);
    $disk->shouldReceive('writeStream')->andReturn(false);

    Storage::shouldReceive('disk')->with('exports')->andReturn($disk);

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('Failed to write')
        ->assertFailed();
});

it('follows the after cursor across contact pages and never asks for archived contacts', function () {
    config()->set('filament-hubspot.export.page_size', 100);
    $properties = ['email', 'firstname'];

    $page1 = new CollectionResponseSimplePublicObjectWithAssociationsForwardPaging([
        'results' => [
            new SimplePublicObjectWithAssociations(['id' => '1', 'archived' => false, 'properties' => ['email' => 'one@example.test', 'firstname' => 'One']]),
            new SimplePublicObjectWithAssociations(['id' => '2', 'archived' => false, 'properties' => ['email' => 'two@example.test', 'firstname' => 'Two']]),
        ],
        'paging' => new ForwardPaging(['next' => new NextPage(['after' => 'cursor-2'])]),
    ]);
    $page2 = new CollectionResponseSimplePublicObjectWithAssociationsForwardPaging([
        'results' => [
            new SimplePublicObjectWithAssociations(['id' => '3', 'archived' => false, 'properties' => ['email' => 'three@example.test', 'firstname' => 'Three']]),
        ],
        'paging' => null,
    ]);

    $basicApi = Mockery::mock(BasicApi::class);
    $basicApi->shouldReceive('getPage')->once()->ordered()->with(100, null, $properties, null, null, false)->andReturn($page1);
    $basicApi->shouldReceive('getPage')->once()->ordered()->with(100, 'cursor-2', $properties, null, null, false)->andReturn($page2);

    $contactsDiscovery = Mockery::mock();
    $contactsDiscovery->shouldReceive('basicApi')->andReturn($basicApi);
    $crm = Mockery::mock();
    $crm->shouldReceive('contacts')->andReturn($contactsDiscovery);
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('crm')->andReturn($crm);

    $rows = iterator_to_array((new SdkMarketingExportSource($hubspot))->contacts($properties), false);

    expect(array_column($rows, 'id'))->toBe(['1', '2', '3'])
        ->and($rows[0]['archived'])->toBeFalse()
        ->and($rows[2]['properties']['email'])->toBe('three@example.test');
});

it('keeps the bulk files but no manifest when the status loop throws', function () {
    $this->source->statusesThrow = true;

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('status API exploded')
        ->assertFailed();

    $dir = hsxRunDir();
    $disk = Storage::disk('exports');

    $disk->assertExists("{$dir}/lists.json");
    $disk->assertExists("{$dir}/list_memberships.jsonl");
    $disk->assertExists("{$dir}/contacts.jsonl");
    $disk->assertMissing("{$dir}/subscription_statuses.jsonl");
    $disk->assertMissing("{$dir}/manifest.json");
});

it('skips the spam-report events with --skip-events', function () {
    $this->artisan('hubspot:export-marketing', ['--skip-events' => true])->assertSuccessful();

    $dir = hsxRunDir();

    Storage::disk('exports')->assertMissing("{$dir}/email_events.jsonl");
    expect(hsxReadJson("{$dir}/manifest.json")['email_events'])->toBe('skipped');
});

it('merges extra --property values with the configured ones without duplicates', function () {
    config()->set('filament-hubspot.export.contact_properties', ['email', 'firstname', 'lifecyclestage']);

    $this->artisan('hubspot:export-marketing', ['--property' => ['custom_x', 'lifecyclestage', 'custom_x']])->assertSuccessful();

    expect($this->source->requestedProperties)->toBe(['email', 'firstname', 'lifecyclestage', 'custom_x'])
        ->and(hsxReadJson(hsxRunDir().'/manifest.json')['contact_properties'])->toBe(['email', 'firstname', 'lifecyclestage', 'custom_x']);
});

it('writes to the disk and directory given on the command line', function () {
    Storage::fake('other');

    $this->artisan('hubspot:export-marketing', ['--disk' => 'other', '--dir' => 'custom/base/'])
        ->expectsOutputToContain('Export written to disk "other" at custom/base/hubspot-')
        ->assertSuccessful();

    expect(Storage::disk('other')->directories('custom/base'))->toHaveCount(1)
        ->and(Storage::disk('exports')->directories('hubspot-exports'))->toBe([]);
});

it('fails when the disk refuses a streamed write', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->andReturn(true);
    $disk->shouldReceive('writeStream')->andReturn(false);

    Storage::shouldReceive('disk')->with('exports')->andReturn($disk);

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('Failed to write')
        ->assertFailed();
});

it('stops paging contact lists when HubSpot repeats the same offset', function () {
    $page = new ListSearchResponse([
        'lists' => [new PublicObjectListSearchResult(['list_id' => '11', 'name' => 'Newsletter', 'object_type_id' => '0-1'])],
        'has_more' => true,
        'offset' => 1,
    ]);

    $listsApi = Mockery::mock(ListsApi::class);
    $listsApi->shouldReceive('doSearch')->twice()->andReturn($page);
    $lists = Mockery::mock();
    $lists->shouldReceive('listsApi')->andReturn($listsApi);
    $crm = Mockery::mock();
    $crm->shouldReceive('lists')->andReturn($lists);
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('crm')->andReturn($crm);

    $rows = iterator_to_array((new SdkMarketingExportSource($hubspot))->contactLists(), false);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['list_id'])->toBe('11');
});

it('stops paging spam reports when HubSpot repeats the same offset', function () {
    $body = json_encode(['events' => [['id' => 'evt-1', 'type' => 'SPAMREPORT', 'recipient' => 'one@example.test']], 'hasMore' => true, 'offset' => 'abc']);

    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->twice()->andReturn(new Response(200, [], $body));

    $events = iterator_to_array((new SdkMarketingExportSource($hubspot))->spamReportEvents(), false);

    expect($events)->toHaveCount(2);
});

it('reports the spam-report endpoint as unavailable on a client or server error', function () {
    $request = new Request('GET', '/email/public/v1/events');

    foreach ([new ClientException('nope', $request, new Response(404)), new ServerException('down', $request, new Response(503))] as $exception) {
        $hubspot = Mockery::mock(Discovery::class);
        $hubspot->shouldReceive('apiRequest')->once()->andThrow($exception);

        expect((new SdkMarketingExportSource($hubspot))->spamReportEvents())->toBeNull();
    }
});

it('maps a preference API error onto the status row', function () {
    $statusApi = Mockery::mock(StatusApi::class);
    $statusApi->shouldReceive('getEmailStatus')->with('one@example.test')->andThrow(new CommunicationPreferencesApiException('rate limited', 429));
    $preferences = Mockery::mock();
    $preferences->shouldReceive('statusApi')->andReturn($statusApi);
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('communicationPreferences')->andReturn($preferences);

    expect((new SdkMarketingExportSource($hubspot))->subscriptionStatuses('one@example.test'))->toBe(['statuses' => [], 'error' => '429']);
});

it('reads v4 statuses in batches and fills the definition name', function () {
    config()->set('filament-hubspot.export.status_batch_size', 1);

    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $rows = hsxReadJsonl(hsxRunDir().'/subscription_statuses.jsonl');

    expect($this->source->batchCalls)->toBe([['anna@example.test'], ['ben@example.test']])
        ->and(array_column($rows, 'contact_id'))->toBe(['101', '102'])
        ->and($rows[0]['statuses'][0])->toBe([
            'id' => '1001', 'name' => 'Marketing Information', 'status' => 'SUBSCRIBED', 'legal_basis' => 'CONSENT_WITH_NOTICE',
            'legal_basis_explanation' => null, 'source_of_status' => null, 'source' => 'SUBSCRIPTION_PREFERENCES_PAGE', 'timestamp' => '2025-02-20T10:00:00.000Z',
        ]);
});

it('reads one address at a time with no dates when status_api is v3', function () {
    config()->set('filament-hubspot.export.status_api', 'v3');

    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $dir = hsxRunDir();
    $status = hsxReadJsonl("{$dir}/subscription_statuses.jsonl")[0]['statuses'][0];

    expect($this->source->batchCalls)->toBe([])
        ->and($status['source'])->toBeNull()
        ->and($status['timestamp'])->toBeNull()
        ->and($status['legal_basis'])->toBe('LEGITIMATE_INTEREST_CLIENT')
        ->and(hsxReadJson("{$dir}/manifest.json")['status_api'])->toBe('v3');
});

it('stops before writing files when status_api is not v4 or v3', function () {
    config()->set('filament-hubspot.export.status_api', 'v5');

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('status_api must be "v4" or "v3"')
        ->assertFailed();

    expect(Storage::disk('exports')->directories('hubspot-exports'))->toBe([]);
});

it('maps a v4 batch response onto status rows by email', function () {
    $body = json_encode(['results' => [[
        'subscriberIdString' => 'One@Example.test',
        'statuses' => [
            ['channel' => 'EMAIL', 'subscriptionId' => 1001, 'status' => 'SUBSCRIBED', 'source' => 'SUBSCRIPTION_PREFERENCES_PAGE', 'legalBasis' => 'CONSENT_WITH_NOTICE', 'legalBasisExplanation' => 'Form', 'timestamp' => '2025-02-20T10:00:00.000Z'],
            ['channel' => 'EMAIL', 'subscriptionId' => 1003, 'status' => 'UNSUBSCRIBED', 'source' => 'UNSUBSCRIBE_LINK', 'legalBasis' => null, 'legalBasisExplanation' => null, 'timestamp' => '2025-05-01T08:00:00.000Z'],
            ['channel' => 'EMAIL', 'subscriptionId' => 1004, 'status' => 'NOT_SPECIFIED', 'source' => null, 'legalBasis' => null, 'legalBasisExplanation' => null, 'timestamp' => null],
            ['channel' => 'SMS', 'subscriptionId' => 2001, 'status' => 'SUBSCRIBED', 'source' => null, 'legalBasis' => null, 'legalBasisExplanation' => null, 'timestamp' => null],
        ],
    ]]]);

    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->once()->with(Mockery::on(fn (array $o): bool => $o['method'] === 'POST'
        && $o['path'] === '/communication-preferences/v4/statuses/batch/read'
        && $o['qs'] === ['channel' => 'EMAIL']
        && $o['body'] === ['inputs' => ['one@example.test', 'two@example.test']]))
        ->andReturn(new Response(200, [], $body));

    expect((new SdkMarketingExportSource($hubspot))->subscriptionStatusesBatch(['one@example.test', 'two@example.test']))->toBe([
        'one@example.test' => ['statuses' => [
            ['id' => '1001', 'name' => null, 'status' => 'SUBSCRIBED', 'legal_basis' => 'CONSENT_WITH_NOTICE', 'legal_basis_explanation' => 'Form', 'source_of_status' => null, 'source' => 'SUBSCRIPTION_PREFERENCES_PAGE', 'timestamp' => '2025-02-20T10:00:00.000Z'],
            ['id' => '1003', 'name' => null, 'status' => 'NOT_SUBSCRIBED', 'legal_basis' => null, 'legal_basis_explanation' => null, 'source_of_status' => null, 'source' => 'UNSUBSCRIBE_LINK', 'timestamp' => '2025-05-01T08:00:00.000Z'],
        ], 'error' => null],
        'two@example.test' => ['statuses' => [], 'error' => 'invalid_response'],
    ]);
});

it('gives an address listed under errors or missing from a v4 response the invalid_response error', function () {
    $body = json_encode([
        'status' => 'COMPLETE',
        'results' => [['subscriberIdString' => 'one@example.test', 'statuses' => []]],
        'errors' => [['status' => 'error', 'category' => 'VALIDATION_ERROR', 'message' => 'Invalid email', 'context' => ['subscriberIdString' => ['two@example.test']]]],
    ]);

    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->once()->andReturn(new Response(200, [], $body));

    expect((new SdkMarketingExportSource($hubspot))->subscriptionStatusesBatch(['one@example.test', 'two@example.test', 'three@example.test']))->toBe([
        'one@example.test' => ['statuses' => [], 'error' => null],
        'two@example.test' => ['statuses' => [], 'error' => 'invalid_response'],
        'three@example.test' => ['statuses' => [], 'error' => 'invalid_response'],
    ]);
});

it('gives every address the invalid_response error when a v4 response has no results', function () {
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->once()->andReturn(new Response(200, [], json_encode(['status' => 'COMPLETE'])));

    expect((new SdkMarketingExportSource($hubspot))->subscriptionStatusesBatch(['one@example.test']))->toBe([
        'one@example.test' => ['statuses' => [], 'error' => 'invalid_response'],
    ]);
});

it('writes the invalid_response error for an address the batch source leaves out', function () {
    $this->source->batchOmits = ['ben@example.test'];

    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $rows = collect(hsxReadJsonl(hsxRunDir().'/subscription_statuses.jsonl'))->keyBy('contact_id');

    expect($rows['101']['error'])->toBeNull()
        ->and($rows['101']['statuses'])->toHaveCount(1)
        ->and($rows['102']['error'])->toBe('invalid_response')
        ->and($rows['102']['statuses'])->toBe([]);
});

it('gives every address in a failed batch the status code', function () {
    $request = new Request('POST', '/x');

    foreach ([
        '429' => new ClientException('rate limited', $request, new Response(429)),
        '503' => new ServerException('down', $request, new Response(503)),
    ] as $code => $exception) {
        $hubspot = Mockery::mock(Discovery::class);
        $hubspot->shouldReceive('apiRequest')->once()->andThrow($exception);

        expect((new SdkMarketingExportSource($hubspot))->subscriptionStatusesBatch(['one@example.test', 'two@example.test']))->toBe([
            'one@example.test' => ['statuses' => [], 'error' => (string) $code],
            'two@example.test' => ['statuses' => [], 'error' => (string) $code],
        ]);
    }
});

it('raises StatusApiRefusedException when HubSpot refuses the v4 endpoint', function () {
    foreach ([403, 401] as $code) {
        $hubspot = Mockery::mock(Discovery::class);
        $hubspot->shouldReceive('apiRequest')->once()->andThrow(new ClientException('refused', new Request('POST', '/x'), new Response($code)));

        expect(fn () => (new SdkMarketingExportSource($hubspot))->subscriptionStatusesBatch(['one@example.test']))
            ->toThrow(StatusApiRefusedException::class, "HubSpot refused the v4 subscription status API (HTTP {$code}).");
    }
});

it('stops when a v4 response matches none of the addresses', function () {
    $body = json_encode(['results' => [['subscriberIdString' => 'other@example.test', 'statuses' => []]]]);

    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->once()->andReturn(new Response(200, [], $body));

    expect(fn () => (new SdkMarketingExportSource($hubspot))->subscriptionStatusesBatch(['one@example.test']))
        ->toThrow(RuntimeException::class, 'matched none of the 1 inputs');
});

it('reads each contact from the v4 single-contact endpoint when the batch API is refused', function () {
    $this->source->batchRefusedWith = 403;

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('reading statuses one contact at a time with v4 for the whole run')
        ->expectsOutputToContain('v4 batch subscription status API refused (HTTP 403); statuses were read one contact at a time with v4')
        ->assertSuccessful();

    $dir = hsxRunDir();
    $manifest = hsxReadJson("{$dir}/manifest.json");
    $rows = hsxReadJsonl("{$dir}/subscription_statuses.jsonl");

    expect($this->source->batchCalls)->toBe([['anna@example.test', 'ben@example.test']])
        ->and($this->source->singleCalls)->toBe([['anna@example.test', 'ben@example.test']])
        ->and($manifest['status_api'])->toBe('v4')
        ->and($manifest['status_api_mode'])->toBe('single')
        ->and($manifest['status_api_fallback'])->toBe('HTTP 403')
        ->and($manifest['counts']['statuses'])->toBe(2)
        ->and(array_column($rows, 'contact_id'))->toBe(['101', '102'])
        ->and($rows[0]['statuses'][0]['name'])->toBe('Marketing Information')
        ->and($rows[0]['statuses'][0]['source'])->toBe('SUBSCRIPTION_PREFERENCES_PAGE')
        ->and($rows[0]['statuses'][0]['timestamp'])->toBe('2025-03-05T09:00:00.000Z');
});

it('falls back to v3 for the whole run when the batch and single-contact APIs are both refused', function () {
    $this->source->batchRefusedWith = 403;
    $this->source->singleRefusedWith = 401;

    $this->artisan('hubspot:export-marketing')
        ->expectsOutputToContain('v4 single-contact status API refused (HTTP 401); reading statuses with v3 for the whole run')
        ->expectsOutputToContain('v4 subscription status API refused (HTTP 403); statuses were read with v3')
        ->assertSuccessful();

    $dir = hsxRunDir();
    $manifest = hsxReadJson("{$dir}/manifest.json");
    $status = hsxReadJsonl("{$dir}/subscription_statuses.jsonl")[0]['statuses'][0];

    expect($manifest['status_api'])->toBe('v3')
        ->and($manifest['status_api_mode'])->toBeNull()
        ->and($manifest['status_api_fallback'])->toBe('HTTP 403')
        ->and($manifest['counts']['statuses'])->toBe(2)
        ->and($status['legal_basis'])->toBe('LEGITIMATE_INTEREST_CLIENT')
        ->and($status['timestamp'])->toBeNull();
});

it('writes the error on the row of a contact whose single read fails and finishes the export', function () {
    $this->source->batchRefusedWith = 403;
    $this->source->singleErrors = ['ben@example.test' => 500];

    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $rows = collect(hsxReadJsonl(hsxRunDir().'/subscription_statuses.jsonl'))->keyBy('contact_id');

    expect($rows['101']['error'])->toBeNull()
        ->and($rows['101']['statuses'])->toHaveCount(1)
        ->and($rows['102']['error'])->toBe('500')
        ->and($rows['102']['statuses'])->toBe([]);
});

it('writes an empty status list and no error for a contact with no recorded choice', function () {
    $this->source->batchRefusedWith = 403;
    $this->source->singleNoChoice = ['ben@example.test'];

    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $rows = collect(hsxReadJsonl(hsxRunDir().'/subscription_statuses.jsonl'))->keyBy('contact_id');

    expect($rows['102']['statuses'])->toBe([])
        ->and($rows['102']['error'])->toBeNull();
});

it('records the batch mode and makes no single reads when the batch API is accepted', function () {
    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    $manifest = hsxReadJson(hsxRunDir().'/manifest.json');

    expect($this->source->singleCalls)->toBe([])
        ->and($manifest['status_api'])->toBe('v4')
        ->and($manifest['status_api_mode'])->toBe('batch');
});

it('records no status_api_mode when status_api is v3', function () {
    config()->set('filament-hubspot.export.status_api', 'v3');
    $this->artisan('hubspot:export-marketing')->assertSuccessful();

    expect(hsxReadJson(hsxRunDir().'/manifest.json')['status_api_mode'])->toBeNull();
});

it('reads single contacts concurrently through the SDK client and keeps input order', function () {
    config()->set('filament-hubspot.export.status_concurrency', 2);

    $body = fn (string $status): string => json_encode(['results' => [
        ['channel' => 'EMAIL', 'subscriptionId' => 1001, 'status' => $status, 'source' => 'FORM', 'legalBasis' => 'CONSENT_WITH_NOTICE', 'legalBasisExplanation' => null, 'timestamp' => '2025-02-20T10:00:00.000Z'],
        ['channel' => 'EMAIL', 'subscriptionId' => 1004, 'status' => 'NOT_SPECIFIED'],
    ]]);

    $seen = [];
    $mock = new MockHandler([
        new Response(200, [], $body('SUBSCRIBED')),
        new Response(200, [], $body('UNSUBSCRIBED')),
        new Response(200, [], json_encode(['results' => []])),
        new Response(500),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::mapRequest(function ($request) use (&$seen) {
        $seen[] = [(string) $request->getUri(), $request->getHeaderLine('Authorization')];

        return $request;
    }));

    $config = new Config;
    $config->setAccessToken('test-token');

    $source = new SdkMarketingExportSource(Mockery::mock(Discovery::class), new Client(['handler' => $stack, 'http_errors' => true]), $config);

    $rows = $source->subscriptionStatusesSingleMany(['a@example.test', 'B@example.test', 'c@example.test', 'd@example.test']);

    expect(array_keys($rows))->toBe(['a@example.test', 'b@example.test', 'c@example.test', 'd@example.test'])
        ->and($rows['a@example.test']['statuses'])->toHaveCount(1)
        ->and($rows['a@example.test']['statuses'][0]['status'])->toBe('SUBSCRIBED')
        ->and($rows['b@example.test']['statuses'][0]['status'])->toBe('NOT_SUBSCRIBED')
        ->and($rows['c@example.test'])->toBe(['statuses' => [], 'error' => null])
        ->and($rows['d@example.test'])->toBe(['statuses' => [], 'error' => '500'])
        ->and($seen[0])->toBe(['https://api.hubapi.com/communication-preferences/v4/statuses/a%40example.test?channel=EMAIL', 'Bearer test-token']);
});

it('raises StatusApiRefusedException when a concurrent single read is refused', function () {
    $mock = new MockHandler([new Response(200, [], json_encode(['results' => []])), new Response(403)]);
    $config = new Config;
    $config->setAccessToken('test-token');

    $source = new SdkMarketingExportSource(Mockery::mock(Discovery::class), new Client(['handler' => HandlerStack::create($mock)]), $config);

    expect(fn () => $source->subscriptionStatusesSingleMany(['a@example.test', 'b@example.test']))
        ->toThrow(StatusApiRefusedException::class, 'HTTP 403');
});

it('reads one contact from the v4 single-contact endpoint and maps a refusal', function () {
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->once()->with(Mockery::on(fn (array $o): bool => $o['method'] === 'GET'
        && $o['path'] === '/communication-preferences/v4/statuses/one%40example.test'
        && $o['qs'] === ['channel' => 'EMAIL']))
        ->andReturn(new Response(200, [], json_encode(['results' => [
            ['channel' => 'EMAIL', 'subscriptionId' => 1003, 'status' => 'UNSUBSCRIBED', 'source' => 'UNSUBSCRIBE_LINK', 'legalBasis' => null, 'legalBasisExplanation' => null, 'timestamp' => '2025-05-01T08:00:00.000Z'],
        ]])));

    expect((new SdkMarketingExportSource($hubspot))->subscriptionStatusesSingle('One@example.test'))->toBe([
        'statuses' => [['id' => '1003', 'name' => null, 'status' => 'NOT_SUBSCRIBED', 'legal_basis' => null, 'legal_basis_explanation' => null, 'source_of_status' => null, 'source' => 'UNSUBSCRIBE_LINK', 'timestamp' => '2025-05-01T08:00:00.000Z']],
        'error' => null,
    ]);

    $refused = Mockery::mock(Discovery::class);
    $refused->shouldReceive('apiRequest')->once()->andThrow(new ClientException('refused', new Request('GET', '/x'), new Response(403)));

    expect(fn () => (new SdkMarketingExportSource($refused))->subscriptionStatusesSingle('one@example.test'))
        ->toThrow(StatusApiRefusedException::class);

    $down = Mockery::mock(Discovery::class);
    $down->shouldReceive('apiRequest')->once()->andThrow(new ServerException('down', new Request('GET', '/x'), new Response(503)));

    expect((new SdkMarketingExportSource($down))->subscriptionStatusesSingle('one@example.test'))->toBe(['statuses' => [], 'error' => '503']);
});

it('keeps input order in the concurrent read when responses arrive out of order', function () {
    config()->set('filament-hubspot.export.status_concurrency', 2);

    $subscribed = fn (): Response => new Response(200, [], json_encode(['results' => [['channel' => 'EMAIL', 'subscriptionId' => 1, 'status' => 'SUBSCRIBED']]]));
    $slow = new Promise(function () use (&$slow, $subscribed): void {
        $slow->resolve($subscribed());
    });
    $calls = 0;
    $handler = function (RequestInterface $request) use (&$slow, &$calls) {
        $calls++;
        $body = fn (string $status): Response => new Response(200, [], json_encode(['results' => [['channel' => 'EMAIL', 'subscriptionId' => 1, 'status' => $status]]]));

        if ($calls === 1) {
            return $slow;
        }

        if ($calls === 2) {
            return Create::promiseFor($body('UNSUBSCRIBED'));
        }

        return Create::promiseFor($body('SUBSCRIBED'));
    };

    $config = new Config;
    $config->setAccessToken('test-token');
    $source = new SdkMarketingExportSource(Mockery::mock(Discovery::class), new Client(['handler' => $handler]), $config);

    $rows = $source->subscriptionStatusesSingleMany(['a@example.test', 'b@example.test', 'c@example.test']);

    expect(array_keys($rows))->toBe(['a@example.test', 'b@example.test', 'c@example.test'])
        ->and($rows['a@example.test']['statuses'][0]['status'])->toBe('SUBSCRIBED')
        ->and($rows['b@example.test']['statuses'][0]['status'])->toBe('NOT_SUBSCRIBED');
});

it('gives a concurrent read of a non-JSON body the invalid_response error and refuses on 401', function () {
    $config = new Config;
    $config->setAccessToken('test-token');

    $source = new SdkMarketingExportSource(Mockery::mock(Discovery::class), new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], 'not json')]))]), $config);

    expect($source->subscriptionStatusesSingleMany(['a@example.test']))
        ->toBe(['a@example.test' => ['statuses' => [], 'error' => MarketingExportSource::ERROR_INVALID_RESPONSE]]);

    $refused = new SdkMarketingExportSource(Mockery::mock(Discovery::class), new Client(['handler' => HandlerStack::create(new MockHandler([new Response(401)]))]), $config);

    expect(fn () => $refused->subscriptionStatusesSingleMany(['a@example.test']))->toThrow(StatusApiRefusedException::class, 'HTTP 401');
});

it('rethrows a connection failure from the concurrent read', function () {
    $config = new Config;
    $config->setAccessToken('test-token');
    $mock = new MockHandler([new ConnectException('down', new Request('GET', '/x'))]);

    $source = new SdkMarketingExportSource(Mockery::mock(Discovery::class), new Client(['handler' => HandlerStack::create($mock)]), $config);

    expect(fn () => $source->subscriptionStatusesSingleMany(['a@example.test']))->toThrow(ConnectException::class);
});

it('reads one by one through the SDK when no HTTP client is given to the concurrent read', function () {
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->twice()->andReturn(new Response(200, [], json_encode(['results' => []])));

    expect((new SdkMarketingExportSource($hubspot))->subscriptionStatusesSingleMany(['A@example.test', 'a@example.test', 'b@example.test']))
        ->toBe([
            'a@example.test' => ['statuses' => [], 'error' => null],
            'b@example.test' => ['statuses' => [], 'error' => null],
        ]);
});

it('keeps only EMAIL or channel-less SUBSCRIBED and UNSUBSCRIBED statuses from a single read', function () {
    $hubspot = Mockery::mock(Discovery::class);
    $hubspot->shouldReceive('apiRequest')->once()->andReturn(new Response(200, [], json_encode(['results' => [
        ['channel' => 'EMAIL', 'subscriptionId' => 1, 'status' => 'SUBSCRIBED'],
        ['subscriptionId' => 2, 'status' => 'UNSUBSCRIBED'],
        ['channel' => 'SMS', 'subscriptionId' => 3, 'status' => 'SUBSCRIBED'],
        ['channel' => 'EMAIL', 'subscriptionId' => 4, 'status' => 'NOT_SPECIFIED'],
    ]])));

    $row = (new SdkMarketingExportSource($hubspot))->subscriptionStatusesSingle('a@example.test');

    expect(array_column($row['statuses'], 'id'))->toBe(['1', '2'])
        ->and(array_column($row['statuses'], 'status'))->toBe(['SUBSCRIBED', 'NOT_SUBSCRIBED']);
});
