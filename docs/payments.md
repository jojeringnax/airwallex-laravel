# Account-owned Payments

The separate opt-in [Payments receiver and recovery](payments-webhooks.md) reconciles canonical resources and delivers durable safe observations for application accounting.
The separately authorized [Payments sandbox journey](payments-sandbox.md) records account/client qualification and unexecuted obligations.

Standalone Payments uses one explicitly configured merchant login account, independently of the Billing organization. Set `airwallex.payments.environment`, `account_id`, `client_id`, `api_key` and optional `cache_store`. Configuration is lazy and cacheable. The SDK receives `loginAccountId` and partitions token reuse by environment, credentials and account. Connected-account delegation is outside this launch profile. A replacement `Payments\Client` binding must retain the same immutable context.

## Payments-only migrations

Set `AIRWALLEX_MIGRATION_PROFILE=payments` before migrating an application that uses only standalone Payments. If you maintain a published config, add `'migration_profile' => env('AIRWALLEX_MIGRATION_PROFILE', 'all')` to `config/airwallex.php`. Rebuild cached configuration and routes when changing the profile, then run `php artisan migrate`. The profile loads the Payments tables and shared recovery sweep table, with the Payments webhook and recovery commands available independently of Billing configuration. See the [qualified database versions](compatibility.md) and [migration upgrade guidance](../UPGRADING.md#payments-only-migration-profile).

All qualified database versions work with both profiles. Use the default `all` profile for managed Billing, including the Payments-to-Billing Source bridge.

Call mutations after the host transaction commits, or use the [dedicated package database connection](operations.md#database-connection-and-transaction-boundaries).

Authorize the persisted application model before creating this explicit entry point. It does not install an authentication guard or change Cashier methods:

```php
use Jojeringnax\AirwallexLaravel\Payments;

$payments = Payments::for($authorizedTeam);
$customer = $payments->createCustomer($persistedCommandKey, ['business_name' => 'Example']);
// Alternative: explicitly associate an existing customer after application authorization.
$customer = $payments->linkCustomer($operatorVerifiedPaymentsCustomerId);
$customer = $payments->syncCustomer($anotherPersistedCommandKey, ['business_name' => 'Updated']);
$payments->offboard(); // Local write restriction; retains mapping/history/recovery obligations.
```

Payments Customer, Billing Customer, Consent, Method and Billing Source IDs are different identities. Association never uses email. Separate `airwallex_payment_customers` and `airwallex_payment_operations` tables preserve immutable environment/account/owner, exact IDs, stable application action key, generated request ID and encrypted original intent. Unique local/remote identities and composite foreign keys prevent reassignment or cross-context operations. New additive migrations preserve existing Billing records. Back up the encryption key and database together; loss of the key prevents recovery of encrypted command intent.

Persist the application command key before calling the package. Reusing it with changed kind/target/intent conflicts. An uncertain mutation retains its original request ID and reservation; credential rotation, local offboarding or a clock never authorizes mutation replay. A different creation key cannot release that reservation. Only an explicit consumer/operator release under the [retry policy](operations.md#retrying-an-unknown-creation) permits another attempt despite an unknown outcome. A successful operation means its canonical resource/intent was confirmed; it is not a cash or settlement assertion. Customer profiles/snapshots and command payloads are hidden in ordinary model serialization and encrypted at rest; canonical snapshots omit client secrets. Retrieve client bootstrap only through an explicit authorized workflow, never by serializing a customer.

```php
// Recovery reads the original merchant customer ID within the configured account.
$customer = $payments->recoverCustomer($safeLocalOperationId);
```

A complete list with one candidate supplies a locator for Retrieve. The original request ID, profile fields and merchant ownership must match before the mapping is attached. You can also supply an independently established remote ID in the second argument. Existing confirmed mappings return locally for a fresh create key. Use `syncCustomer` for explicit profile changes. Offboarding blocks new writes while retaining reads and recovery. Application retention must keep mappings referenced by financial history. [Provider contract](provider-contracts.md#payments-creation-discovery)

## Payment intents and exact amounts

```php
$intent = $payments->createIntentMinor($createCommand, $merchantOrderId, '12345', 'EUR');
// Or createIntent($createCommand, $merchantOrderId, '123.45', 'EUR').
$intent = $payments->confirmIntent($intent, $chargeCommand, $verifiedMerchantConsentId);
// Customer-present tokenized method, after owned browser collection:
$intent = $payments->confirmIntentWithMethod($intent, $confirmCommand, $ownedMethodId);
$clientPayload = $payments->intentBootstrap($intent)->expose(); // Deliberate authorized handoff.
$intent = $payments->continueIntent($intent); // Browser callback triggers GET only.
$intent = $payments->captureIntent($intent, $captureCommand, '40.00');
$intent = $payments->cancelIntent($intent, $cancelCommand);
$intent = $payments->recoverIntent($localOperationId, $optionalOperatorKnownIntentId);
```

These are alternative paths selected from canonical state, not a sequence to execute unconditionally. Merchant consent must be canonically verified for this customer/account and allow merchant-unscheduled charges. The provider request uses that Consent ID and follows its stored terms. An existing command retains its original request identity and same-key recovery behavior. Customer-present card/Apple Pay/Google Pay methods use the same retained owner/version/status proof as saved instruments; an older CREATED response cannot overwrite a known Method disable. The common customer lock rechecks Method eligibility before reservation and the mutation claim. Local Consent revocation alone does not detach its Method or prohibit a new explicit customer-present action. Customer-present methods must be owned and usable; raw PAN/CVC/PIN data is outside these APIs. Airwallex.js/eligible mobile clients own tokenization, wallet availability and 3DS next actions. `continueIntent` consumes no callback result or server-side PIN/microdeposit payload; it only reads the known intent. The SDK's `confirmContinue` endpoint is not a generic 3DS return handler.

Use the [save-card workflow](instruments.md#save-a-card-while-paying) to collect a future-use agreement during confirmation and adopt the matching Consent from its initial paid Intent.

Persist every command key. The current merchant-order reservation is unique across customers within environment/account. An explicit consumer/operator release may free its own customer's unknown-ID Intent reservation; a different creation key alone cannot. The historical order identity remains unchanged. Confirmed or foreign-customer order reservations cannot be displaced. Choose an application namespace for order IDs when several order domains share an account. Immutable intent amount/currency/customer/order and canonical request correlation protect each action. An unresolved operation retains its original customer mutex. Other instrument and financial mutations serialize on that same customer. The actual mutation claim rechecks local offboarding/revocation under the customer lock. Already claimed work retains its original obligation when a later revoke arrives. Repeating the same original confirm command validates its stored customer/target/body and recovers read-only even after later instrument revocation; a fresh or never-attempted command still requires current eligibility.

After a lost create response, call `recoverIntent($localOperationId)` to look up the original merchant order in the configured Payments account. A complete list with one candidate supplies a locator. The package retrieves it and verifies the original request, Customer, order, amount and currency before attaching it and resolving the operation. You can retry recovery or provide an independently established `operatorKnownId`. Both paths are read-only at Airwallex. [Provider contract](provider-contracts.md#payments-creation-discovery)

For either Customer or Intent discovery, `AmbiguousOperationException::causeCategory` is `not_found` when a complete listing is empty. Incomplete pages, multiple candidates and contradictory identities retain their evidence or ownership classifications. All these cases hold the original reservation because the creation outcome remains unknown.

[Decision #85](https://github.com/jojeringnax/airwallex-laravel/issues/85) accepts this common-Customer reservation for launch. An uncertain operation can delay otherwise independent writes for the same customer. Separate customers use independent reservations with distinct context-scoped action keys. An authorized operator can also [release an unresolved action after canonical terminal evidence](payments-webhooks.md#releasing-an-unresolved-payments-action).

Selected HTTP 400 refusals of an Intent confirm, capture or cancel, or a refund create, raise `RejectedOperationException` after canonical reads agree with the refusal. Its `operationId`, `httpStatus` and `providerCode` identify the failed command. The package records the code and releases the customer reservation. Correct the underlying failure and authorize a fresh command key before attempting a new action. Unrecognized or contradictory refusals, duplicates, conflicts, timeouts, rate limits and transport failures retain the original command for reconciliation. [Payments mutation evidence](provider-contracts.md#payments-mutation-evidence)

All amount/minor-unit inputs are strings. `Payments\Amount` converts integer minor units and performs reservation arithmetic with decimal digits, preserving values above PHP's integer range. The official [currency precision table](https://www.airwallex.com/docs/payments/reference/supported-currencies), rechecked 2026-11-12, is the authority for the bundled 137-currency exponent reference; this is unit conversion, not FX or Payments-method eligibility. SLE uses the provider's precision 0: minor-unit input `"100"` becomes major amount `"100"`, and major input `"100.00"` canonicalizes to `"100"`. Unknown currencies/excess nonzero precision/floats fail without rounding. Existing stored amounts and original command identities are preserved. Zero totals are an application business completion and cause no artificial charge.

`Intent::paid()` requires owned canonical `SUCCEEDED` and a positive explicit `captured_amount`. It identifies captured funds, including a partial capture, and does not mark an application payable fully paid or prove settlement. Missing capture proof, authorization, action-required, review, pending, unknown states and frontend success grant no paid state. Compare captured value with the application payable and deduplicate the account/provider/financial identity. Canonical timestamps and local revision fences reject older or conflicting equal-version observations. Safe financial observations commit with the projection and use a stable delivery identity; the application also deduplicates the financial identity across deliveries and Billing external references.

Airwallex can return pending and paid canonical observations with the same Intent timestamp. A `REQUIRES_PAYMENT_METHOD` Intent with explicit zero capture can advance to `SUCCEEDED` at that timestamp when the original latest Attempt advances from `RECEIVED` to `AUTHORIZED`, `CAPTURE_REQUESTED`, `SETTLED` or `PAID` with a non-regressing Attempt timestamp and the captured amount equals the full Intent amount. Once capture starts, the Attempt can move only forward through those capture statuses at an unchanged Attempt timestamp. A pending observation at the same Intent timestamp cannot overwrite the paid state. [Airwallex Payment Attempts](https://www.airwallex.com/docs/api/payments/payment_attempts/retrieve)

Capture/cancellation request acceptance alone leaves an acknowledged operation and its mutex until a canonical capture advance or `CANCELLED` is positively observed. Recovery is read-only. A failed local precondition releases only a never-attempted prepared hold; no uncertain write is reissued. SDK errors remain classified without payload diagnostics. `intentBootstrap` deliberately exposes a fresh retrieved secret and next action, while ordinary JSON/debug output and persisted snapshots omit it. The documented [Intent client secret](https://www.airwallex.com/docs/api/payments/payment_intents) is returned by create/retrieve and valid for 60 minutes; no local expiry/renewal guarantee is inferred. Actual browser/wallet behavior and account-specific capture availability remain separate qualification obligations.

The [released SDK](compatibility.md) owns HTTP, API request validation, signatures and exact number encoding. Official [Customers](https://www.airwallex.com/docs/api/payments/customers), [Consents](https://www.airwallex.com/docs/api/payments/payment_consents), [Methods](https://www.airwallex.com/docs/api/payments/payment_methods), [Intents](https://www.airwallex.com/docs/api/payments/payment_intents), [Attempts](https://www.airwallex.com/docs/api/payments/payment_attempts) and [Refunds](https://www.airwallex.com/docs/api/payments/refunds) page metadata was rechecked on 2026-11-11 with `currentVersion=2026-08-21`. Customer create/update require `request_id`; responses expose merchant/customer and request identities. The [API-key guide](https://www.airwallex.com/docs/developer-tools/api/manage-api-keys) distinguishes account Payments from organization Billing. Synthetic tests establish package behavior, never activation, instrument availability, actual charges or provider delivery. Separately scoped [Payments sandbox qualification](https://github.com/jojeringnax/airwallex-laravel/issues/64) remains required.

Installed application recipes, cumulative cash/refund accounting and exact archive evidence are described in [Payments qualification](payments-qualification.md).

### Cancellation at an unchanged Intent timestamp

Airwallex can cancel an Intent in the same second that an Attempt fails. For example, a canonical read can show `CANCELLED` while the latest Attempt still shows `FAILED`. The package must already have recorded the refusal for this case. A single read that changes the Attempt from `RECEIVED` to `FAILED` and closes the Intent at that timestamp still fails the evidence check. The cancelled Intent stays unpaid and a later read at that timestamp cannot reopen it.

Both observations must show explicit zero capture and identify the same latest Attempt. Its update time must be present in both and stay the same or move forward. The package accepts these combinations at an unchanged Intent timestamp.

| Retained Intent | Retained Attempt | Attempt when the Intent becomes `CANCELLED` |
| --- | --- | --- |
| `REQUIRES_PAYMENT_METHOD` | `FAILED`, `EXPIRED` or `CANCELLED` | Same status |
| `REQUIRES_PAYMENT_METHOD` | `RECEIVED` | `RECEIVED` or `CANCELLED` |
| `REQUIRES_CUSTOMER_ACTION` | `AUTHENTICATION_REDIRECTED` | `AUTHENTICATION_REDIRECTED` or `CANCELLED` |
| `REQUIRES_CAPTURE` | `AUTHORIZED` | `AUTHORIZED` or `CANCELLED` |

If the Intent closes first, the same `RECEIVED`, `AUTHENTICATION_REDIRECTED` or `AUTHORIZED` Attempt can still advance to `CANCELLED` at that timestamp. Repeating an unchanged read reuses the [observation](payments-webhooks.md). [Provider evidence](provider-contracts.md#payment-attempts-and-saved-card-authentication) distinguishes the reported sequence from the other cases.

## Payment attempts and saved-card authentication

```php
$attempt = $payments->paymentAttempt($ownedIntent); // The latest canonical attempt, or null.
$historical = $payments->paymentAttempt($ownedIntent, $knownAttemptId);
```

`paymentAttempt(Intent $intent, ?string $attemptId = null): ?PaymentAttempt` verifies the latest Intent under its original Customer and configured merchant account. It reads the attempt separately and verifies its original Intent ID and any returned currency/context. An omitted attempt reference retains the last confirmed ID if available and returns null otherwise. A supplied attempt ID requires that same canonical ownership proof, including for historical attempts. In `REQUIRES_PAYMENT_METHOD`, null indicates the provider supplied no latest attempt. A returned `FAILED` Attempt identifies a prior failure. Check the Intent status before offering another payment method.

When the Intent's `updated_at` advances but the same latest Attempt's `updated_at` stays unchanged, the package accepts two kinds of progress from `RECEIVED`.

- For `FAILED`, `CANCELLED` or `EXPIRED`, both Intent reads must show explicit zero capture.
- For `AUTHORIZED`, `CAPTURE_REQUESTED`, `SETTLED` or `PAID`, the package records the newer Intent's captured amount, including a partial capture. A missing amount stays unknown. Only a `SUCCEEDED` Intent with a positive captured amount satisfies `Intent::paid()`.

This rule cannot reopen a cancelled Intent or advance it to capture. The Attempt can still finish cancelling while the Intent stays cancelled with zero capture. An older Attempt timestamp still blocks a status change. [Report #202](https://github.com/jojeringnax/airwallex-laravel/issues/202) describes a refusal where the Intent timestamp caught up to the Attempt timestamp one second later.

While the Intent stays in `REQUIRES_PAYMENT_METHOD` with explicit zero capture, the same latest Attempt can advance from `RECEIVED` to `FAILED`, `CANCELLED` or `EXPIRED` even if neither timestamp changes. Both reads must include the Attempt timestamp. If the Intent closes, the [cancellation checks](#cancellation-at-an-unchanged-intent-timestamp) apply. A return to `RECEIVED` or a switch between these terminal statuses at that timestamp still fails the evidence check. [Provider evidence](provider-contracts.md#payment-attempts-and-saved-card-authentication)

The readonly result exposes `id`, `paymentIntentId`, provider `status`, general `failureCode`, specific `declineCode`, `issuerCode` and `reason` when available. It also exposes optional `cardBrand`, `consentId`, `methodId` and exact `capturedAmount` in the original Intent currency. Failure descriptions are provider text for an authorized operator. Display an application-selected message to the shopper. Make retry decisions using the original Intent state, command state and error codes.

`merchantAdviceCode` exposes the optional advice returned on the canonical Attempt. `retryAdvice()` classifies only failed Attempts. The Mastercard rules require both the documented advice and issuer response, preserving leading zeros. [Airwallex merchant advice codes](https://www.airwallex.com/docs/payments/troubleshooting/response-codes/merchant-advice-code) · [Airwallex payment errors](https://www.airwallex.com/docs/payments/troubleshooting/error-response-codes)

| Canonical decline evidence | `retryAdvice()` |
| --- | --- |
| Mastercard advice `01` with issuer `00`, `05`, `14`, `51`, `54`, `79` or `82` | `do_not_retry` with the original credentials. The issuer advises updated account information. |
| Mastercard advice `02` with issuer `51`, `79`, `82` or `83` | `retry_later`. The provider's table advises waiting 72 hours. |
| Mastercard advice `03` with issuer `05`, `14`, `51`, `54`, `79`, `82` or `83`, or advice `21` with issuer `05` | `do_not_retry` |
| Airwallex `authentication_declined` when no Mastercard advice takes precedence | `authentication_required` |
| Airwallex `risk_declined` or `card_brand_not_supported` when no Mastercard advice takes precedence | `do_not_retry` with the original credentials. |
| Other and undocumented combinations | `unknown` |

Advice informs a separately authorized application decision. The package issues no retry and preserves the existing `outcome()` classification.

| Attempt evidence | `outcome()` |
| --- | --- |
| `RECEIVED` or `PENDING_AUTHORIZATION` | `pending` |
| `AUTHENTICATION_REDIRECTED` | `customer_action_required` |
| `AUTHORIZED`; `CAPTURE_REQUESTED`; `SETTLED` or `PAID` | `authorized`, `capture_requested`, or `captured`, respectively |
| FAILED, provider/system unavailable or Visa/Mastercard issuer code 51 | `temporary_decline` |
| FAILED, unsupported card brand or Visa/Mastercard issuer code 14 or 54 | `unusable_card` |
| Other FAILED, expired/cancelled or unfamiliar status | `failed`, `ended`, or `unrecognized`, respectively |

Before sending a confirmation, the package records the previously observed Attempt ID in the same transaction that claims the write. A confirmation still reading `REQUIRES_PAYMENT_METHOD` retains its reservation until it can prove a newly failed Attempt or a definite refusal. If Retrieve retains the original Create request ID, the package proves a successful Confirm request through the distinct Attempt ID durably recorded from the same-target response. The canonical Attempt must use the original Consent or Method and agree with the Intent on authorization, customer action, failure or capture. Capture requires the same positive exact amount on both reads. A missing Confirm response leaves the original operation unresolved when Retrieve keeps the Create request ID. A fresh confirm requires a canonically unsuccessful preceding attempt. Compare the original Intent's canonical `paid()` and captured amount with the application payable before posting money.

For a merchant saved-card confirm that returns `REQUIRES_CUSTOMER_ACTION`, present the original challenge to the authorized cardholder:

```php
$intent = $payments->confirmIntent($ownedIntent, $persistedConfirmKey, $verifiedConsentId, [
    'return_url' => $registeredApplicationReturnUrl,
]);
// In the authorized customer-present endpoint for this original intent:
$challenge = $payments->savedCardChallenge($intent, $verifiedConsentId);
return response()->json($challenge->expose())->header('Cache-Control', 'no-store');
```

The package verifies the original merchant confirm request, an eligible Consent and Method, and the current attempt's link to that same saved card. It exposes the provider's HTTPS `redirect_iframe` GET action and the original Intent and Attempt IDs. Use the action URL as the iframe source for that shopper session. Keep it out of logs, analytics, browser history where possible, and persisted application state. The URL is available only through `expose()`. Projection snapshots and consumer events omit challenge action data, and ordinary serialization and debug output exclude it. Raw signed receipt bytes retain separate encrypted replay controls. Configure the return endpoint to avoid query logging. If using `postMessage` to trigger a refresh, check the sender origin and iframe window.

On return, authorize the original local payment and call `continueIntent($ownedIntent)`. Treat every browser value as untrusted. The package reads the existing Intent, and the application can read its canonical attempt again. Overlapping or duplicate returns trigger reads of the same Intent. Retry a transient read failure without restarting the browser challenge or confirming another charge. Use `recoverIntent($originalOperationId)` for a retained ambiguous or acknowledged operation. A terminal decline with no outstanding challenge requires a separate, explicit business decision. [Provider contract and evidence](provider-contracts.md#payment-attempts-and-saved-card-authentication)

### Shopper-present saved cards

Use the owned Method ID on a saved instrument for a shopper-present checkout. This applies to a Method linked to either a customer- or merchant-triggered Consent. The current shopper action and the terms of a later merchant charge are separate. If the integration requires the shopper's CVC, use the Airwallex.js CVC Element with the original Intent bootstrap, the Method ID and `triggered_by: 'customer'`. The package does not accept or journal CVC. After the browser action, use `continueIntent()` and `paymentAttempt()` on the same authorized Intent. [Airwallex Card Element](https://www.airwallex.com/docs/js/payments/card/)

For account and method configurations that support the server-issued confirmation without CVC, use `confirmIntentWithMethod($ownedIntent, $persistedConfirmKey, $ownedMethodId, ['return_url' => $registeredReturnUrl])`. If it returns `REQUIRES_CUSTOMER_ACTION`, expose `intentBootstrap($ownedIntent)->expose()['next_action']` only to the authorized browser with `Cache-Control: no-store`. Use the applicable Airwallex redirect or iframe flow, then read the same Intent after return. Treat the action and all browser credentials as transient. Customer-present server confirmation with a Consent ID alone and the live challenge round trip still require provider qualification. [Registered-user Native API checkout](https://www.airwallex.com/docs/payments/integration-options/web-checkout/native-api/registered-user-checkout)

### Apple Pay and Google Pay

Create and authorize the original PaymentIntent, then pass its `intentBootstrap()->expose()` ID and transient client secret to the application's Airwallex.js wallet checkout. Enable each wallet on the chosen merchant account, register the embedded checkout domain in Payments settings, and test with a supported browser, device, region and wallet configuration. Use the provider's corresponding test setup. The API contract is the same original Intent and canonical read on browser return, followed by refund through the owned capture when needed. The package samples have no recorded wallet checkout for a package-created Intent. Each host qualifies the wallet UI and provider delivery on its own merchant configuration. [Apple Pay web checkout](https://www.airwallex.com/docs/payments/payment-methods/global/apple-pay/web-checkout) · [Google Pay web checkout](https://www.airwallex.com/docs/payments/payment-methods/global/google-paytm/web-checkout)

## Settlement and payout reconciliation

Use [merchant reconciliation reads](reconciliation.md) to retrieve batch totals, their itemized fees and transactions, wallet activity and external bank payouts under the configured Payments account. The application owns ledger postings and allocation.
