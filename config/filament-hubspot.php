<?php


return [

    /*
    |--------------------------------------------------------------------------
    | HubSpot Access Token
    |--------------------------------------------------------------------------
    |
    | Use this for OAuth-based authentication.
    |
    */
    'access_token'      => env('HUBSPOT_ACCESS_TOKEN'),

    /*
   |--------------------------------------------------------------------------
   | HubSpo Private App Token
   |--------------------------------------------------------------------------
   |
   | Use this for private apps
   |
   */
    'private_app_token' => env('HUBSPOT_PRIVATE_APP_TOKEN'),

    /*
     * Secret key used to validate webhook requests
     */
    'client_secret'     => env('HUBSPOT_CLIENT_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Guzzle Client Options
    |--------------------------------------------------------------------------
    |
    | Configure additional options for Guzzle HTTP client.
    |
    */
    'client_options'    => [
        'timeout'     => 30,
        'http_errors' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retry Middleware
    |--------------------------------------------------------------------------
    |
    | Configure delays for handling HubSpot API rate limits.
    |
    */
    'retry'             => [
        'constant_delay'    => env('HUBSPOT_CONSTANT_DELAY', false),
        // Base of the back-off on 429: retry n waits base^(n-1) seconds, so 2 gives 1, 2, 4, 8, 16. false turns it off.
        'exponential_delay' => env('HUBSPOT_EXPONENTIAL_DELAY', 2),
        // Longest wait in seconds before one retry, also when HubSpot sends a longer Retry-After.
        'max_delay'         => env('HUBSPOT_MAX_RETRY_DELAY', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | HubSpot Webhook Options
    |--------------------------------------------------------------------------
    |  Enabling adds a route at /api/hubspot/webhook
    |  Valid requests will trigger an event HubspotWebhookReceived
    |
    */
    'webhook'           => [
        'enabled'             => env('HUBSPOT_WEBHOOK_ENABLED', true),
        'slug'                => env('HUBSPOT_WEBHOOK_SLUG', 'api/hubspot/webhook'),

        /**
         * Replace this with your own Contact Model preference
         */
        'local_contact_model' => \App\Models\Lead::class,
        'match_on_attribute'  => [
            'hubspot'    => 'email',
            'localModel' => 'email'
        ],

        /**
         * What to do when a webhook is received
         *  Event triggers these Listeners
         */
        'listeners'           => [
            Visualbuilder\FilamentHubspot\Events\HubspotWebhookReceived::class => [
                Visualbuilder\FilamentHubspot\Listeners\SyncHubspotContactListener::class,
                // Additional listeners can be added here...
            ],
        ],
    ],

    /*
     |--------------------------------------------------------------------------
     | HubSpot -> Filament Mappings
     |--------------------------------------------------------------------------
     |  Setup hubspot fields =>  model attribute mapping
     |  These fields will be requested from hubspot, the values are the model mappings
     |
     */
    'mappings'          => [
        'firstname'        => ['attribute' => 'first_name'],
        'lastname'         => ['attribute' => 'last_name'],
        'email'            => ['attribute' => 'email'],
        'company'          => ['attribute' => 'company'],
        'website'          => ['attribute' => 'website'],
        'jobtitle'         => ['attribute' => 'job_title'],
        'message'          => ['attribute' => 'message'],
        'lastmodifieddate' => ['attribute' => 'updated_at'],
        'lifecyclestage'   => ['attribute' => null],
        'hs_object_id'     => ['attribute' => 'hs_id'],

        // Relations can be added and auto created if not existing
        // in this case leadsource may contain LinkedIn, Facebook etc as a string and will populate a related model if the source is not found
        'leadsource'       => [
            'relation'         => 'leadSource',
            'lookup_field'     => 'name',           // the column to find or create related model
            'foreign_key'      => 'lead_source_id', // optional, otherwise inferred automatically
            'not_found_action' => 'create',         // use ignore or create missing lookup relation
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Marketing Export (hubspot:export-marketing)
    |--------------------------------------------------------------------------
    |
    | Where the export run directories are written and which contact
    | properties are pulled. Archived contacts are never exported.
    |
    */
    'export'            => [
        'disk'                 => env('HUBSPOT_EXPORT_DISK', 'local'),
        'directory'            => env('HUBSPOT_EXPORT_DIRECTORY', 'hubspot-exports'),
        'page_size'            => 100, // contacts getPage limit
        'membership_page_size' => 250, // list memberships getPage limit
        'contact_properties'   => [
            'email', 'firstname', 'lastname', 'createdate', 'lastmodifieddate',
            'lifecyclestage', 'hs_analytics_source', 'hs_legal_basis',
            'hs_email_optout', 'hs_email_hard_bounce_reason_enum',
            'company', 'jobtitle', 'hs_analytics_source_data_1',
        ],
        // v4: batch reads with per-preference dates, or one read per contact when HubSpot refuses the batch API;
        // v3: one getEmailStatus call per address and no dates.
        'status_api'        => env('HUBSPOT_EXPORT_STATUS_API', 'v4'),
        'status_batch_size' => 100,
        // Single-contact reads in flight at once; HubSpot allows about 19 requests per second.
        'status_concurrency' => 5,
    ],

];
