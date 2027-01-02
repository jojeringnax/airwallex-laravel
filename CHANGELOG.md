# Release notes

## 0.6.7

Fix [#202](https://github.com/jojeringnax/airwallex-laravel/issues/202). Recovery now records a refusal when the Intent timestamp advances and the same latest Attempt changes from `RECEIVED` to `FAILED` at an unchanged timestamp. The [Attempt rules](docs/payments.md#payment-attempts-and-saved-card-authentication) also cover expiry, cancellation and progress from authorization through payment. The Intent's own status and captured amount determine whether it is paid.

Follow the [upgrade from v0.6.6](UPGRADING.md#upgrading-from-066) to recover existing rows. The SDK requirement, schema, configuration and API version are unchanged.

## 0.6.6

Fix [#200](https://github.com/jojeringnax/airwallex-laravel/issues/200). When Airwallex cancels a PaymentIntent in the same second as a refused Attempt, the package can now record `CANCELLED` and finish recovery. The [cancellation checks](docs/payments.md#cancellation-at-an-unchanged-intent-timestamp) require explicit zero capture and consistent evidence from the same latest Attempt.

Follow the [upgrade from v0.6.5](UPGRADING.md#upgrading-from-065) to recover existing rows. The SDK requirement, schema, configuration and API version are unchanged.

## 0.6.5

Recover a refused payment when Airwallex reports the same Attempt as `RECEIVED` and then `FAILED` at unchanged Intent and Attempt timestamps. The [same rule](docs/payments.md#payment-attempts-and-saved-card-authentication) covers `CANCELLED` and `EXPIRED`. The Intent stays unpaid and the application can observe the outcome without retrying the charge. [#198](https://github.com/jojeringnax/airwallex-laravel/issues/198)

Follow the [upgrade from v0.6.4](UPGRADING.md#upgrading-from-064). The schema, configuration and API version remain unchanged.

## 0.6.4

- Recover a full capture at an unchanged PaymentIntent timestamp even if the latest PaymentAttempt has yet to reach `PAID`. The same Attempt must advance from `RECEIVED` to `AUTHORIZED`, `CAPTURE_REQUESTED`, `SETTLED` or `PAID` without an older timestamp. The Intent must advance from `REQUIRES_PAYMENT_METHOD` with explicit zero capture to `SUCCEEDED` with the full amount captured. [Capture evidence](docs/payments.md)
- Add [`Instruments::disableMethod()`](docs/instruments.md#disable-a-saved-method) for an owned Payment Method with SDK v0.3.1 or later. The command revokes all local instruments sharing that Method and clears any affected default before dispatch. Recovery checks the original Method without repeating the write.

Follow the [upgrade from v0.6.3](UPGRADING.md#upgrading-from-063). The package schema, configuration and API/webhook version remain unchanged.

## 0.6.3

- Accept a full capture that Airwallex reports at an unchanged Intent timestamp. A `REQUIRES_PAYMENT_METHOD` Intent with explicit zero capture advances to `SUCCEEDED` when the same latest PaymentAttempt advances from `RECEIVED` to `PAID` with a non-regressing Attempt timestamp and the full Intent amount captured. Canonical recovery still rejects a different Attempt, a partial capture, older Attempt evidence and a later pending observation at that timestamp.

Follow the [upgrade from v0.6.2](UPGRADING.md#upgrading-from-062). The package schema, configuration and API/webhook version remain unchanged.

## 0.6.2

Qualify this release with [SDK v0.3.3](https://github.com/jojeringnax/airwallex-php-sdk/releases/tag/v0.3.3), which refreshes access tokens early and handles a cached entry that expires during a request. The same SDK adds Apple Pay domain management for applications that configure their checkout domains.

Follow the [upgrade from v0.6.1](UPGRADING.md#upgrading-from-061) to update the application lock. The package schema and API/webhook version remain unchanged.

## 0.6.1

- Return the owned PaymentIntent when a concurrent receipt has already proven its creation. Canonical Intent reads and confirmation of journaled actions retry a bounded number of revision races using fresh reads.
- Accept forward capture and settlement status changes for the same latest PaymentAttempt when Airwallex reports the same timestamp. Paid Intents remain readable for refund preflight and recovery.

Upgrading from v0.6.0 requires no additional migration or SDK upgrade.

## 0.5.0

Add a card for an existing Payments Customer through [standalone browser setup](docs/instruments.md#add-a-card-without-an-order-payment). Laravel issues a short-lived credential for the authorized billable and verifies the returned Consent and Method in the same Payments account.

This release requires `jojeringnax/airwallex-php-sdk:^0.3.0` and needs no package migration. Follow the [upgrade from v0.4.1](UPGRADING.md#upgrading-from-041).

## 0.4.1

The default `all` migration profile supports Billing and Payments together on Oracle MySQL 8.0.42. Existing Payments-only installations can enable Billing on the same database. Follow the [upgrade from v0.4.0](UPGRADING.md#upgrading-from-040).

## 0.4.0

This release requires `jojeringnax/airwallex-php-sdk:^0.2.0`. Follow the [v0.3.0 upgrade steps](UPGRADING.md#upgrading-from-030) for dependency and Payments schema changes.

- Read owned [Payment Attempts and saved-card authentication challenges](docs/payments.md#payment-attempts-and-saved-card-authentication). Resume customer authentication on the original intent.
- Discover and reconcile [refunds created outside the package](docs/refunds.md#refunds-created-outside-the-package) against the original owned capture.
- Adopt [verified cards by exact migration report references](docs/instruments.md#adopt-cards-from-an-airwallex-migration-report). Qualification with an externally migrated consent still needs an [Airwallex-approved pilot](https://github.com/jojeringnax/airwallex-laravel/issues/129).
- Reconcile [settlements and bank payouts](docs/reconciliation.md), observe [owned payment disputes](docs/payments-webhooks.md#owned-payment-disputes), and receive or recover [Global Account deposit observations](docs/payments-webhooks.md#incoming-global-account-deposits).
- Recover a Payment Intent after a lost create response by finding one candidate for the original merchant order and verifying it against the original operation. Recovery sends only reads to Airwallex.
- Reject merchant order IDs longer than 64 characters before recording an Intent or Operation.
- Run standalone Payments on MySQL 8.0.42 with the opt-in [Payments-only migration profile](docs/payments.md#payments-only-migrations). Billing on MySQL requires 8.4.11 or later in the 8.4 LTS series.

## 0.3.0 — 2026-11-16

This minor release changes creation retry behavior to prevent a new action key from silently authorizing a duplicate provider resource. Follow the [v0.2.0 upgrade steps](UPGRADING.md#upgrading-from-020).

- A different action key no longer automatically supersedes an unknown-ID creation or releases its reservation. Competing Billing and Payments commands fail before a second creation request, with the holding operation ID when available. Same-key calls retain the original intent/request ID and never replay an attempted write. Consumers must explicitly authorize `CreationRetries::allowRetry()` to accept duplicate risk; repeated release cannot displace a replacement. Existing superseded history remains quarantined. Rejecting a competing key leaves the original response eligible for canonical adoption.

No schema migration or SDK upgrade is required from v0.2.0. PHP, Laravel, database and SDK `^0.1.3` support remain unchanged. Account-specific Sandbox journeys remain supplemental; this release makes no new provider financial or settlement claim.

## 0.2.0 — 2026-11-13

This minor release changes dependency support and creation retry behavior. Publication and the exact tagged source are verified separately on [Packagist](https://packagist.org/packages/jojeringnax/airwallex-laravel). Follow [upgrade guidance](UPGRADING.md#upgrading-from-010) before deployment.

- Requires released SDK `^0.1.3` for Coupons, Credit Notes, Invoice transactions and optional object-preserving views. The normal 24-cell runtime/database/dependency matrix now covers these features; obsolete extension-only coverage and capability refusal are removed. The locked advisory audit has bounded retries for classified network errors, without retrying tests or suppressing advisories.
- Allows a new creation action key after an unknown-ID attempted creation, deliberately permitting provider duplicates. Original commands remain auditable and unknown; same-key writes are never replayed. Late original locators are quarantined. An additive migration preserves merchant-order history while reserving only the current generation. Billing validates local SDK configuration before claiming dispatch.
- Creates Billing Payment Sources from verified, owned Payments instruments using durable commands and read-only ambiguity recovery. Instrument revocation emits observations; a consumer-configured handler can apply an explicit subscription policy. Subscription changes remain opt-in.
- Adds exact trial end timestamps and dated subscription ending with explicit provider financial controls, saved original bounds and guarded restoration. The package computes no proration or automatic refund.
- Adds verified percentage/fixed Coupon application for subscription creation and supported existing-subscription flows. Coupon terms and original Discount evidence are retained; stacking, currency mismatches and undocumented timing assumptions are refused. Provider CUSTOM duration remains calendar-based rather than an invented invoice-count guarantee.
- Adds standalone Payments customers, browser setup, saved instruments, intent confirmation/capture/cancellation, partial/full refunds, signed receipts and durable observations. Billing adds Cashier coexistence, explicit queue connections, persisted sweeps, renewal restoration and deferred transitions.
- Adds owned Invoice transaction reads and three-stage original-Invoice credits. The existing experimental FLAT/ONCE first-charge helper retains its explicit Invoice-attribution and provider-timing limitations. Application ledgers, commercial policy and financial allocations remain consumer-owned.

PHP 8.3–8.5, Laravel 12.69+/13.30+, SQLite and MySQL retain their [declared support boundary](docs/compatibility.md). API/webhook pin `2026-08-21` is unchanged. Deterministic checks establish library behavior and artifact integrity; account-specific Sandbox journeys are supplemental and unexecuted cases remain explicit. Browser/wallet eligibility, actual provider financial effects, settlement and atomic future-boundary guarantees are not inferred.

## 0.1.0 — 2026-11-10

The first Laravel integration provides persisted Billable customer mappings, explicit customer link/subscription import, named multi-item subscriptions, direct and HOSTED checkout creation, SETUP source collection, verified source reads/replacement, explicit item/price/quantity/proration changes and scheduled/immediate cancellation. Browser/setup success grants no independent access; eligibility follows owned canonical subscription state and confirmed bounds.

Signed Billing webhooks use the released SDK verifier/decoder, encrypted durable receipts, context/version checks and canonical reconciliation. Bounded read-only recovery commands and an immutable event outbox handle dispatch/worker failures without mutation replay. Lightweight owned Invoice objects expose complete invoice/line reads and nullable observed PDF/hosted links without a local invoice ledger, downloader or renewal clock.

The package includes extensible model/profile/access-policy interfaces, twelve executable consumer recipes, operational/offboarding guidance and exact-archive installation tooling. [Compatibility](docs/compatibility.md) owns the PHP 8.3–8.5/Laravel 12.69+/13 and SQLite/MySQL support boundary and array/file-cache plus sync/database-queue set. The runtime dependency is released Packagist SDK v0.1.1 at `bd11abb67e2e5761b86a9ca9d4a1b7993900de6e`; selected API and webhook contracts are `2026-08-21`. Final evidence records the actual resolved dependency graph for its exact candidate commit.

Accepted decisions remain explicit: [#10](https://github.com/jojeringnax/airwallex-laravel/issues/10) support/identity/license/distribution policy; [#34](https://github.com/jojeringnax/airwallex-laravel/issues/34) durable command/public behavior and confirmed date bounds; [#39](https://github.com/jojeringnax/airwallex-laravel/issues/39) configured routing and per-resource optional response fields; [#40](https://github.com/jojeringnax/airwallex-laravel/issues/40) known item acknowledgements versus observed fulfillment. [#37](https://github.com/jojeringnax/airwallex-laravel/issues/37) records SDK-decoded representation proof limits. An acknowledged item action is not a settlement/effectiveness guarantee and is never replayed; irreducible ambiguity remains visible.

Deterministic tests and synthetic SDK fixtures establish package behavior. They do not establish Billing activation, account permissions, optional routing-field presence, hosted delivery timing, natural trial/renewal/ending, configured dunning, charge success/settlement, invoice-link renewal/expiry or Sandbox cleanup observations. [Provider evidence](docs/provider-contracts.md) and the supplemental Sandbox evidence record distinguish these gaps. Historical lowest dependencies excluded by current security floors are not supported; an upstream Symfony Translation 6.4.0 PHP 8.4 nullable deprecation remains visible in the allowed lowest test graph.

At this release, standalone Payments/refunds, multiple Billing organizations/connected routing, OAuth, catalogue administration, embedded components, customer portal UI, generic local trials, tax/coupons/usage billing, pause/reactivation and unverified resume/link/PDF/mailing conveniences were deferred. [Scope](docs/scope.md) records current capabilities. Raw SDK capabilities remain accessible within application authorization.

Release qualification and delivery are recorded in the [release tracker](https://github.com/jojeringnax/airwallex-laravel/issues/1). The local `0.1.0-RC1` descriptor remains an exact-commit review archive; registry publication is verified separately. See [upgrade guidance](UPGRADING.md), [security](SECURITY.md) and [reproduction instructions](docs/release.md).
