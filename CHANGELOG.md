# Changelog

All notable changes to `filament-hubspot` will be documented in this file.

## 5.5.0 - Unreleased

### Fixed
- The 429 back-off used `exponential_delay` as the base of a power while its default (2000) and comment treated it as milliseconds, so the second retry waited 4,000,000 seconds. The default is now 2: retry n waits 2^(n-1) seconds (1, 2, 4, 8, 16). An app that sets `HUBSPOT_EXPONENTIAL_DELAY` must set it to a small base such as 2.

### Added
- The retry honours HubSpot's `Retry-After` header (seconds or HTTP-date) and caps every wait at `retry.max_delay` seconds (env `HUBSPOT_MAX_RETRY_DELAY`, default 60). A negative wait becomes 0, and an empty or zero cap uses 60.
- `HubspotApiServiceProvider::retryHandlerStack()` builds the Guzzle handler stack with the retry middleware.

## 5.4.0 - 2026-12-11

### Added
- When HubSpot refuses the v4 batch status read (HTTP 401 or 403), the export reads each contact from `GET /communication-preferences/v4/statuses/{email}` (channel EMAIL) and writes the same rows as a batch read, with `source` and `timestamp` (NB-4120). v3 is the last resort, used when the single-contact read is refused as well.
- Single-contact reads run `export.status_concurrency` at a time (default 5) through the package's Guzzle client, so the retry middleware still handles rate limits. Rows keep contact order.
- New contract methods `MarketingExportSource::subscriptionStatusesSingle()` and `subscriptionStatusesSingleMany()`. `MarketingExportSource` gains these two methods, so a third-party implementer must add them.
- The manifest records `status_api_mode`: `batch` or `single`; null for v3 or when preferences are skipped. `status_api` stays `v4` for a single-contact run, and `status_api_fallback` keeps the batch refusal code.

### Changed
- `HubspotApiServiceProvider` binds the Guzzle client (`filament-hubspot.http-client`) and the SDK `Config` in the container. `SdkMarketingExportSource` takes them as optional constructor arguments.

## 5.3.0 - 2026-12-08

### Added
- Subscription statuses are read from the HubSpot v4 batch endpoint (`POST /communication-preferences/v4/statuses/batch/read`, channel EMAIL) by default, in batches of `status_batch_size` (NB-4041). Each status row gains `source` and `timestamp` (null with v3). v4 `UNSUBSCRIBED` is written as `NOT_SUBSCRIBED`, and `NOT_SPECIFIED` rows are dropped.
- New contract method `MarketingExportSource::subscriptionStatusesBatch()`. Custom sources must implement it.
- New config keys `export.status_api` (`v4` or `v3`, env `HUBSPOT_EXPORT_STATUS_API`) and `export.status_batch_size` (default 100).
- The manifest records `status_api` and `status_api_fallback`.
- `company`, `jobtitle` and `hs_analytics_source_data_1` are default contact properties.

### Changed
- When HubSpot refuses the v4 endpoint (HTTP 401 or 403), the export reads every status with v3 for the whole run and prints a warning.
- An address the v4 response does not answer (missing from `results`, for example one listed only under `errors`) gets the error `invalid_response` (`MarketingExportSource::ERROR_INVALID_RESPONSE`) and an empty status list, so the importer treats its preferences as unknown, not as none.

## 5.2.0 - 2026-10-15

### Added
- `hubspot:export-marketing` exports contacts, lists, list memberships, subscription preferences and spam-report events to a disk for the neurohub marketing import (NB-3138). Archived contacts are not exported; the preference export makes one API call per contact.

## 5.1.1 - 2026-09-25

### Security
- The webhook now verifies HubSpot's `X-HubSpot-Signature-v3` HMAC. Previously any request carrying a signature header and a fresh timestamp was accepted. The signature is computed over the raw request body (re-encoding the decoded JSON changed the bytes, which is why the earlier check failed in production) and the https URL HubSpot called. Mismatches return 401 and log the signed URI.

## 2.0.0 - 2026-03-31

### Added
- Filament 5.x compatibility
- Pest 4.x support
- PHPUnit 12.x support

### Changed
- Updated Filament dependency from ^4.0 to ^5.0
- Updated Pest dependencies from ^3.0 to ^4.0
- Updated test assertions for Filament 5 version

### Notes
- **ZERO source code changes required** - Pure Laravel architecture ensures seamless upgrade
- All 38 tests passing with Filament 5.4.3 and Livewire 4.2.3
- Migration completed in under 30 minutes as predicted (MINIMAL RISK profile validated)

## 1.0.0 - 202X-XX-XX

- initial release
