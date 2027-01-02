# Installation and upgrades

## Upgrading from 0.6.6

Update the application lock and restart long-running queue workers after deployment. No migration, configuration change or SDK upgrade is required.

```sh
composer require "jojeringnax/airwallex-laravel:^0.6.7" --with-all-dependencies
composer audit --locked
```

If `Payments attempt status contradicts the retained version.` blocked an [Attempt whose timestamp stayed unchanged](docs/payments.md#payment-attempts-and-saved-card-authentication), let the next scheduled [Payments sweep](docs/payments-webhooks.md) run with the receipt and event workers active. To refresh one payment immediately, run `php artisan airwallex:payments-recover --family=intent --id=LOCAL_INTENT_ID` with the original local Intent ID. Recovery reads the existing payment without submitting another charge.

## Upgrading from 0.6.5

Update the application lock and restart long-running queue workers after deployment. No migration, configuration change or SDK upgrade is required for this fix.

```sh
composer require "jojeringnax/airwallex-laravel:^0.6.6" --with-all-dependencies
composer audit --locked
```

If a [same-second cancellation](docs/payments.md#cancellation-at-an-unchanged-intent-timestamp) blocked recovery, let the scheduled [Payments sweep](docs/payments-webhooks.md) run with the receipt and event workers active. To refresh one Intent immediately, run `php artisan airwallex:payments-recover --family=intent --id=LOCAL_INTENT_ID`. If a package cancellation command is still unresolved, use `--family=operation --id=LOCAL_OPERATION_ID` for that original operation. Recovery reads the provider state without resubmitting the cancellation.

## Upgrading from 0.6.4

Update the application lock, review the dependency changes and restart long-running queue workers after deployment. No migration or configuration change is required.

```sh
composer require "jojeringnax/airwallex-laravel:^0.6.5" --with-all-dependencies
composer audit --locked
```

If a [refused Attempt](docs/payments.md#payment-attempts-and-saved-card-authentication) stalled with `Payments attempt status contradicts the retained version.`, the next scheduled Payments sweep can recover it. To refresh it immediately, run `php artisan airwallex:payments-recover --family=intent --id=LOCAL_INTENT_ID` with the original local Intent ID. Keep [receipt and event workers](docs/payments-webhooks.md) running to process pending deliveries. Recovery reads the original payment without issuing a new charge.

## Upgrading from 0.6.3

Update the Laravel package in the application lock and audit the result.

```sh
composer require "jojeringnax/airwallex-laravel:^0.6.4" --with-all-dependencies
composer audit --locked
```

The package still accepts SDK `^0.3.0`. The new [Payment Method disable command](docs/instruments.md#disable-a-saved-method) requires SDK v0.3.1 or later. Use v0.3.3 or later on that line for early token refresh. Authorize the effect on all linked Consents before disabling a shared Method. To revoke just one Consent, keep using `Instruments::disable()`.

Deploy the updated lock and restart long-running queue workers. The schema and configuration are unchanged.

If a full capture stalled with `Equal-version Payments observations contain contradictory financial evidence.`, scheduled sweeps retry when they reach that pending Intent. For immediate recovery, run `php artisan airwallex:payments-recover --family=intent --id=LOCAL_INTENT_ID` with the local Intent ID. This reads the original payment without issuing another capture.

## Upgrading from 0.6.2

Update the Laravel package in the application lock:

```sh
composer require "jojeringnax/airwallex-laravel:^0.6.3"
```

The SDK requirement is unchanged. Keep SDK v0.3.3 or later on the v0.3 line for early token refresh. Run `composer audit --locked` on the application lock. Deploy the updated lock and restart long-running queue workers. The package schema and configuration are unchanged.

## Upgrading from 0.6.1

Update the Laravel package and SDK in the application lock together:

```sh
composer require "jojeringnax/airwallex-laravel:^0.6.2" "jojeringnax/airwallex-php-sdk:^0.3.3" --with-all-dependencies
```

The token refresh fix runs with SDK v0.3.3 or later on the v0.3 line. For an existing framework lock, update to Laravel 12.74.0 or 13.44.1 or later on the selected major before deploying. Run `composer audit --locked` on the application lock. Deploy the updated lock and restart long-running queue workers. The package schema and configuration are unchanged.

## Upgrading from 0.4.1

Run `composer require jojeringnax/airwallex-laravel:^0.5.0 --with-all-dependencies`. Update any application-level SDK pin to allow `jojeringnax/airwallex-php-sdk:^0.3.0`. The API and webhook pin is `2026-08-21`. This upgrade requires no package migration.

Applications can add [standalone browser card setup](docs/instruments.md#add-a-card-without-an-order-payment) to an existing Payments Customer. Authorize the billable before issuing its short-lived browser credential and again before completing setup.

## Upgrading from 0.4.0

Run `composer require jojeringnax/airwallex-laravel:^0.4.1 --with-all-dependencies`. The [default migration profile](docs/compatibility.md) supports Billing and Payments together on MySQL 8.0.42.

To enable Billing in a Payments-only installation, set `AIRWALLEX_MIGRATION_PROFILE=all`, configure Billing, and rebuild cached configuration and routes before running `php artisan migrate`. The existing Billing migrations add the Billing schema while preserving the Payments tables, records, and migration history. Use the same application encryption key and review the [profile migration guidance](#payments-only-migration-profile) if the application has published migration copies.

## Upgrading from 0.3.0

Select `jojeringnax/airwallex-laravel:^0.4` and update your application lock with dependencies. The release requires `jojeringnax/airwallex-php-sdk:^0.2.0`. Update any application-level SDK constraint or references to an older SDK source. The API and webhook versions remain `2026-08-21`.

Take a database backup and rehearse the upgrade on a disposable copy. Apply pending package migrations before starting new web and queue workers. They add intent confirmation evidence, support provider-originated refunds and create dispute and deposit tables. If the application owns published migrations, compare recorded basenames and copy missing migrations before running `php artisan migrate`. Retain the existing application encryption keys and rebuild the config cache.

If you maintain a published config and use incoming deposits, add the [Global Account setting](docs/payments-webhooks.md#incoming-global-account-deposits) to your Payments configuration before rebuilding the cache.

The provider-originated refund migration refuses rollback once a refund without a local operation has been recorded. Include that case in your recovery rehearsal if you use [provider refund discovery](docs/refunds.md#refunds-created-outside-the-package).

New intent creation validates merchant order IDs before reserving them. Supply a stable ID of 1–64 UTF-8 characters. Preserve original operation IDs and request identities when servicing previous attempts. `recoverIntent($localOperationId)` can look up an intent after a lost create response using the stored merchant order. Review the [Payments workflow](docs/payments.md#payment-intents-and-exact-amounts) before handling an ambiguous result.

Standalone Payments installations can select the [Payments-only migration profile](#payments-only-migration-profile). Existing Billing installations use the default profile.

## Upgrading from 0.2.0

Select `jojeringnax/airwallex-laravel:^0.3` and update the application lock with dependencies. The SDK requirement remains `jojeringnax/airwallex-php-sdk:^0.1.3`. No new schema migration is required by v0.3.0; apply any outstanding older package migrations. Restart long-running queue workers so every command uses the new reservation policy.

Ordinary Billing and Payments creation calls no longer release earlier uncertain creations automatically. A different key now raises `ConflictException` while the reservation remains active; its nullable `operationId` identifies the holding operation when available. Reuse one persisted application command key across requests, queue attempts and recovery for the same business action; changing the key does not resolve a lost response. Same-key calls retain the original provider request ID and never send an attempted creation again. Resolve an unknown outcome through the existing read-only recovery APIs or commands.

Applications that intentionally permit another creation despite possible duplicates must explicitly authorize the original operation and call `Services\CreationRetries::allowRetry($operation, $actor, $reason)` before issuing a new command. The [retry runbook](docs/operations.md#retrying-an-unknown-creation) explains the audit and retained obligations. The override does not cancel an active worker, provider resource or request and does not prove noncreation. Repeating the override cannot release a replacement operation.

This replaces v0.2.0's automatic new-key policy and ships in a new minor release under the [compatibility policy](docs/compatibility.md). No schema change is needed. Existing `superseded` rows, original request identities, retry audits and late-resource quarantine remain intact; the fix does not revive them or cancel any existing provider duplicates. Inspect and service historical obligations separately.

## Released v0.2.0

The following sections record the v0.1.0 to v0.2.0 upgrade. The v0.3.0 section above supersedes their automatic retry behavior. Verify version availability and exact source on [Packagist](https://packagist.org/packages/jojeringnax/airwallex-laravel). The [candidate installation guide](docs/release.md) covers exact review archives separately from published tags.

## Upgrading from 0.1.0

Back up the application database and encryption keys, rehearse migrations against a disposable data copy, and preserve existing financial history. For an upgrade directly to v0.3.0, select `jojeringnax/airwallex-laravel:^0.3`, follow the section above and update the lock with dependencies. The required SDK is now `jojeringnax/airwallex-php-sdk:^0.1.3`; remove incompatible application pins. Coupons, Credit Notes, transactions and object-preserving views require no development archive or capability override. Default SDK array views remain unchanged; enable `airwallex.preserve_response_objects` explicitly when object/list metadata proof is needed.

Apply all pending package migrations before deploying the new code. They include routing evidence, the encrypted operation observation, persisted sweeps/transitions, Payments tables and the additive creation-retry history migration. Automatic discovery loads them. If the application publishes migrations, compare recorded names and copy only missing files without overwriting customizations or duplicating table creation.

### Creation retries and retained obligations

In v0.2.0, a new creation action key could supersede an unknown-ID `in_flight` or `ambiguous` creation and release its local reservation automatically. This deliberately accepts possible provider duplicates; it does not prove the original failed. Reusing an attempted original key never resends it. Original intents/request identities remain history. Known remote resources and other mutation coordination keep their existing rules. Correcting local SDK configuration can resume an unattempted prepared original under its same key.

Implement listeners for [retry and late-locator observations](docs/operations.md#retrying-an-unknown-creation) when the application needs duplicate servicing. Billing uses `CreationRetryObserved`; Payments uses `PaymentObserved` classifications. Late locators stay quarantined until explicitly inspected and serviced by the consumer. The context-scoped `airwallex:allow-creation-retry` command records an actor/reason privately. v0.2.0 also released reservations automatically for ordinary new-key calls; v0.3.0 requires the explicit action.

The migration backfills current `order_reservation` values from immutable `merchant_order_id`. Superseded Intent generations release their own current reservation while retaining order history. Rollback to the old unique-order schema refuses once duplicate-order history exists. Do not delete or rename financial records to force rollback. Canonically observed remote refunds still consume refundable capacity after an unseen local reservation is released.

### Saved instruments and optional subscription servicing

Embedded Payments setup can create a Billing Source after canonical Consent/Method verification. Payments and Billing Customers must represent the same billable/environment, and the Billing collector must equal the Payments account. [The source workflow](docs/instruments.md) retains independent command identities; setup/source creation does not establish successful collection or remove possible browser action.

Merge the new `payments.events.instrument_revoked_handler` configuration key into a published config if needed. Its default is `null`, leaving subscriptions unchanged. A configured `Contracts\InstrumentRevocationHandler` selects an explicitly authorized replacement/cancellation policy using the package's ordinary durable commands and chosen financial controls. Local revocation and a later remote disable may produce distinct observations. Deduplicate event redelivery by event ID, and reconcile the consumer's persisted desired subscription state across observations; event-ID deduplication alone does not combine those separate facts.

### Timing, discounts and existing commands

`trialUntil()` sets an exact timezone-bearing trial end for direct and hosted creation and cannot be combined with `trialDays()`. `cancelAt()` requires explicit update proration/billing controls and supported original renewal bounds. It schedules the same owned generation; restoration uses its saved cancellation action and original bounds. It computes no refund or shortened-period charge. See [timing contracts](docs/contracts.md#dated-subscription-ending).

Managed Coupons use `withCoupon()`, `applyCoupon()` and `removeCoupon()`. Replace direct raw creation `discounts` with `withCoupon($couponId)`. A valid single top-level raw hosted Coupon remains accepted through the managed proof path. Existing raw hosted operations without saved Coupon terms keep their earlier unverified contract and hashes; they cannot be retrofitted or authorize `removeCoupon()` as managed originals.

Use the dedicated verified Coupon API for managed subscription discounts; migrate raw discount inputs as described in [public contracts](docs/contracts.md). Coupon administration remains application-owned through the SDK. Do not reinterpret provider CUSTOM calendar duration as a guaranteed count of discounted invoices or assume ONCE affects a later invoice on an already-ACTIVE subscription. Existing bounded free-period and experimental first-charge commands retain their original intent hashes and evidence requirements. Run the operation-observation migration before using discount evidence or [owned Invoice credits](docs/contracts.md#owned-invoice-credits). Credit creation, exact original-line additions and approved finalization remain separate durable actions; financial effects and settlement are separate observations.

New deferred transitions use financial baseline shape v3, including billing anchor/cadence/tax controls. Saved v1/v2 plans and existing prepared operations retain their identities. Explicitly cancel/recreate an unattempted plan to adopt stronger guards. Generic item helpers refuse discount mutation inputs because item confirmation does not prove discount effects. Already-attempted originals retain read-only recovery.

Use [renewal restoration](docs/contracts.md#adoption-amounts-and-provider-routing) only for its supported combinations. Imported/old schedules without saved original bounds cannot reconstruct them. An indefinite AUTO_CHARGE original requires the explicit null bounds triplet when scheduling. Custom subclasses overriding `cancelAtPeriodEnd`, `applyTransition` or `SubscriptionSynchronizer::reconcile` must match the current optional parameters before loading.

### Configuration and deployment

Review published configuration, rebuild `config:cache`, restart workers and verify the application's queue/cache/lock tables and scheduler. Billing queue-connection defaults preserve the application default. Payments uses separate account credentials, webhook signing and an opt-in receiver; a Billing organization/Source/secret is not a Payments identity. See [operations](docs/operations.md), [Payments recovery](docs/payments-webhooks.md) and [supported profiles](docs/compatibility.md).

Existing standalone `Billable` calls remain available. Models already using Cashier should use `AirwallexBillable` for authorized Airwallex work and retain original-provider routes for historical renewals/refunds. Never derive Payments mappings from Billing, email or Stripe identifiers. Each application qualifies its own deployment and client integration. Account-specific Sandbox journeys are supplemental to library release qualification; fixtures establish no account activation, payment success or settlement.

## Payments-only migration profile

Existing installations can keep `AIRWALLEX_MIGRATION_PROFILE=all` and run `php artisan migrate`. The package reorganizes migration directories while retaining the recorded migration names. The database and application encryption key continue to hold the existing Payments and Billing state.

Select the [Payments-only profile](docs/payments.md#payments-only-migrations) before first migration when standalone Payments is the complete deployment. When moving a previously combined installation to this profile, retain its existing Billing tables and migration ledger. Use the profile that created the batch when rolling back package migrations. To add Billing on the same supported database, configure `all`, rebuild configuration and routes, and run migrations. Billing creates its tables and retry-history column while retaining the Payments schema and records. See [database compatibility](docs/compatibility.md).

Laravel also runs migrations copied into the application's own migration paths. If you previously published the complete set and are choosing Payments-only, remove or move the copied Billing files out of those paths and compare your copied shared and Payments files to the current package versions before migrating. Preserve any application-specific customizations and the database migration records. Publishing the `airwallex-migrations` tag under the selected profile copies its active migrations by their original basenames. Prefer the package's automatically discovered migrations when your application has no custom migration copies.

## Identity, rollback and uninstall

Keep environment/organization/account, billable morph identity and remote parent/resource IDs stable. Credential rotation does not change mapping identity. Retain database backups and old encryption keys needed to decrypt history. Morph-map or custom-table changes require an application data/schema migration preserving unique/FK constraints, immutable fields and casts.

Routing and schedule-cap backfills use positively owned provider evidence; they do not fabricate missing bounds or erase previously confirmed routing contradictions. Reconcile incomplete observations. Preserve receipts, operations, request IDs, delivery IDs and history through upgrades; restoring a prepared row does not prove its old write was never sent.

During 0.x, breaking public changes require a new minor, release notes and migration guidance; only the latest minor is maintained. Compare exact package/SDK/API/webhook versions and qualify dependency audit, migrations and recipes on the application's chosen profile. API headers alone do not migrate webhook-subscription versions.

For uninstall, follow [offboarding and retention](docs/operations.md#retention-replay-and-offboarding). Explicitly service subscriptions, pending commands and lawful history access first. Removing code, rolling back tables or deleting a billable never cancels provider resources. Schema rollback is a data-removing uninstall operation, not a financial recovery strategy.
