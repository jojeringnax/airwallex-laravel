# Saved instruments and browser setup

The application authorizes the billable, obtains its distinct Payments Customer through `Payments::for($billable)`, and owns web/mobile/admin endpoints and UI. Billing Customer/Source and existing Stripe tokens are separate identities. Use the account-owned `Payments\Instruments` service:

```php
use Jojeringnax\AirwallexLaravel\Payments;
use Jojeringnax\AirwallexLaravel\Payments\Instruments;

$customer = Payments::for($authorizedBillable)->customer();
$instruments = app(Instruments::class);
$setup = $instruments->createSetup($customer, $persistedSetupCommandKey, [
    'next_triggered_by' => 'merchant',
    'merchant_trigger_reason' => 'unscheduled',
]);
return response()->json($setup->expose()); // Explicit authorized browser disclosure.
```

The selected client contract uses Airwallex Elements/native mobile Consent setup. Clients collect card/device data with Airwallex, handle required actions, and call an authorized server completion endpoint. Normal JSON/debug exposes safe identity/status/bootstrap availability. Only `expose()` releases the create response's secret/next action; keep that private response out of response-body logs, caches and queues. The package persists neither secrets nor raw card/CVC/device data.

The [Consent API](https://www.airwallex.com/docs/api/payments/payment_consents) describes the secret as create-only and valid for 60 minutes. Stable-key recovery reads the original Consent and returns a setup without a secret; `expose()` fails when no secret/next action is available. Lost create responses require a separately authorized new setup/key, never automatic recreation. [Accepted decision #74](https://github.com/jojeringnax/airwallex-laravel/issues/74) retains this transient-secret recovery policy. Hosted/Elements/mobile/wallet readiness requires separate client/account validation.

```php
$instrument = $instruments->complete($customer, $submittedConsentId); // Known setup, canonical reads.
$instruments->setDefault($customer, $instrument);
$default = $instruments->default($customer); // Fresh canonical verification.
$usable = $instruments->verified($customer, $submittedConsentId); // Merchant/unscheduled saved card.
```

Callbacks supply locators, never trusted success/status/customer/method claims. Completion verifies Consent/Method identity, customer, selected account client and any returned account/environment proof. Both require canonical timezone-bearing update versions; stale versions and equal-version eligibility contradictions fail closed. Method proof is retained independently across all Consents referencing it, so a rejected stale Consent cannot erase a freshly observed Method disable. Saved-card use requires Consent `VERIFIED`, Method `CREATED`, card linkage and no local revocation. `verified()` also requires `merchant`/`unscheduled`. Missing, failed, disabled, expired/unknown states cannot grant eligibility. Verification does not establish payment completion/settlement; no inferred local expiry clock replaces provider status.

`all($customer)` explicitly adopts existing same-customer consents after collecting all filtered pages and canonically reading each Consent/Method. Duplicate IDs, foreign owners and incomplete pages fail the call. `Instruments::complete()` requires a known setup. Non-card observations remain inspectable without invented saved-card eligibility.

`Instrument::card()` returns `brand`, `last4`, `expiry_month`, `expiry_year`, `fingerprint`, `issuer_country_code` and `card_type` from the last canonical card Method observation. Missing fields are null. Existing instruments pick up the new fields on their next canonical read. The snapshot is encrypted and omitted from normal model serialization. Compare fingerprints only within the authorized customer's saved cards and omit them from shopper-facing responses. [Airwallex Payment Method schema](https://www.airwallex.com/docs/api/2026-08-21/payments/payment_methods/retrieve)

`verify($customer, $key, $consentId, $methodId, $options)` accepts an owned tokenized card ID and optional `return_url`/`descriptor`, returning `BrowserSetup` with canonical status and an explicit response next action when present. Browser SDKs own card/device collection. `continueVerification($customer, $key, $consentId, $options)` accepts selected SDK `type`/`micro_deposit` continuation fields. `update($customer, $key, $consentId, $metadata)` retains reserved setup correlation metadata. `disable($customer, $key, $consentId)` revokes locally before attempting provider disable.

Consent mutations use durable original action/request IDs. Creation recovery verifies the original options, Customer and correlation metadata. Other uncertain actions require proof of the target and the requested effect. Insufficient evidence retains ambiguity and the mutex. `recover($operation, $operatorKnownConsentId)` reads only, rejecting never-attempted/failed actions. No request-ID lookup, safe replay interval or absence proof is assumed.

Local defaults are preferences: `setDefault($customer, null)` clears one. No provider default/detach/delete endpoint is fabricated. Disable clears the default and preserves local revocation through timeout and late reads; history remains. All Consent mutations share the Customer's durable mutex with Payments financial commands. Unresolved noncreation actions and known-resource mutations retain their same-customer holds. A new creation key can supersede an attempted unknown-ID creation under the [retry policy](operations.md#retrying-an-unknown-creation), deliberately permitting a duplicate. Charge reservations recheck local usability under the Customer lock; already claimed charges finish/recover their original workflow. Changing defaults or disabling consent does not cancel/refund pending charges or change active Billing subscription Sources.

```php
$source = $instruments->createBillingSource($customer, $consentId, $authorizedBillingCustomer, $persistedSourceCommandKey);
$subscription->updatePaymentSource($replacementCommandKey, $source->id);
```

`createBillingSource()` uses the Billing source-create API with the verified merchant/unscheduled card Method, explicit linked account and one durable Billing operation. The two Customers must represent the same billable/environment and the configured Billing collector must equal the Payments account. Source identity, Method linkage and original correlation are confirmed through canonical reads. Repeating the action key reads the original source; an unknown-ID timeout requires a canonically correlated source locator through `airwallex:operations --reconcile --id=LOCAL_OPERATION --remote-id=SOURCE_ID`. Neither creation nor recovery replays a write. Browser verification, including any required 3DS action, must finish before creation. A Source does not establish that a later collection succeeds or avoids customer action; invoice/subscription payment recovery remains separate.

The installed [instrument recipe](../examples/payments-instruments.php) accepts optional authorized Billing Customer and source-command arguments to exercise this bridge. It retains the standalone Payments path when they are omitted.

`billingSource($paymentsCustomer, $consentId, $authorizedBillingCustomer, $sourceId)` is an explicit read-only proof. Both mappings must represent the same billable/environment; canonical Source customer/collector and `external_id` must match the verified Payments account/card Method. Equal opaque Method IDs alone never bridge different collector accounts. It performs no source swap. The [Source API](https://www.airwallex.com/docs/api/billing/payment_sources) uses Method linkage and requires merchant/unscheduled authorization. Separate Billing source replacement remains an explicit action that may retry an invoice.

Downstream work owns agreement text, callback authorization, wallet/domain setup, deployed client builds and instrument migration or recollection.

## Disable a saved Method

Authorize the entire funding source when the customer asks to remove a saved card. Several Consents can share one Method. Use `disable()` to end an individual Consent and `disableMethod()` to disable the funding source.

```php
$instruments->disableMethod($customer, $persistedMethodDisableKey, $ownedMethodId);
```

Method disable requires SDK v0.3.1 or later. The command keeps one request ID, revokes all local instruments referencing that Method, and clears any affected default before the provider write. Laravel sends the Method disable and retains the Consent records for canonical reconciliation. Airwallex also disabled the linked Consent in the recorded Sandbox case. Authorize the Method command with the possible effect on all agreements using that funding source. [Provider evidence](provider-contracts.md#payment-method-disable)

If the outcome is ambiguous, retry with the same key or run `php artisan airwallex:payments-recover --family=operation --id=LOCAL_OPERATION_ID`. Recovery reads the original Method and releases the reservation after canonical `DISABLED` evidence. It leaves local revocation in effect during the hold.

## Add a card without an order payment

For an existing Payments Customer, authorize the same persisted billable in both of your application endpoints. The bootstrap endpoint accepts no provider Customer ID from the browser. Serve it over HTTPS with your normal authentication and CSRF controls. Return only the explicitly disclosed credential with a no-store response.

```php
$payments = \Jojeringnax\AirwallexLaravel\Payments::for($authorizedBillable);

return response()->json($payments->customerClientSecret()->expose())
    ->header('Cache-Control', 'private, no-store');
```

In the browser, initialize Airwallex.js in the same environment as Laravel Payments and mount a Card Element. Once the shopper agrees to save the card, use the Customer credential in the page and submit just the resulting Consent and Method IDs to your authenticated completion endpoint. Keep the disclosed credential in memory and exclude the response body from logs and analytics. The `expired_time` field comes from Airwallex. Request a fresh credential if the browser handoff expires. [Airwallex.js Card Element](https://www.airwallex.com/docs/js/payments/card/)

```js
const result = await card.createPaymentConsent({
    customer_id: bootstrap.customer_id,
    client_secret: bootstrap.client_secret,
    currency: 'USD',
    next_triggered_by: 'customer',
});

const methodId = result.payment_method?.id;
if (!result.payment_consent_id || !methodId) {
    throw new Error('Airwallex did not return a Consent and Method.');
}

await completeCardSetup({
    consent_id: result.payment_consent_id,
    payment_method_id: methodId,
});
```

The example selects shopper-initiated reuse. A merchant-initiated agreement requires separate explicit shopper authorization and the corresponding Airwallex agreement fields. Complete any customer action in Airwallex.js. Airwallex may return a provider-generated verification Intent even when the application supplies no order or Intent. [Airwallex.js Card Element](https://www.airwallex.com/docs/js/payments/card/#createpaymentconsentdata)

```php
$instrument = \Jojeringnax\AirwallexLaravel\Payments::for($authorizedBillable)
    ->completeCardSetup($validated['consent_id'], $validated['payment_method_id']);
```

Validate both fields as required strings at the endpoint. Laravel reads the exact Consent and Method under the configured Payments account and mapped Customer. It accepts a linked `VERIFIED` Consent and a `CREATED` card Method, stores their sanitized Instrument, and preserves the existing default. Foreign ownership raises `OwnershipException`. A mismatched Method or unverified result raises `EvidenceException`; let the browser finish the provider action before trying completion again. The existing merchant charge and Billing Source checks still require canonical merchant-unscheduled authorization.

## Save a card while paying

Authorize the billable and its order, create the Payment Intent, and disclose its [browser bootstrap](payments.md#payment-intents-and-exact-amounts) to that shopper. After the shopper agrees to future use, pass the agreement at confirmation. For the Card Element, use the authorized Intent credential and your selected terms. [Airwallex save and reuse guide](https://www.airwallex.com/docs/payments/online-payments/save-and-reuse-payment-details)

```js
await card.confirm({
    intent_id: bootstrap.payment_intent_id,
    client_secret: bootstrap.client_secret,
    payment_consent: {
        next_triggered_by: 'merchant',
        merchant_trigger_reason: 'unscheduled',
    },
});
```

With a Drop-in Element in payment mode and a mapped Customer, set `autoSaveCardForFuturePayments: false` in the element options to leave the save checkbox unchecked and let the shopper opt in. Confirm the saved agreement on the server before authorizing any later use. [Airwallex Drop-in Element](https://www.airwallex.com/docs/js/payments/dropin)

A server integration that already has an authorized, owned tokenized Method can pass the same `payment_consent` fields in the `confirmIntentWithMethod()` options. Keep the two-step Intent creation and confirmation flow. Airwallex documents Create Intent's `payment_consent` as effective only when Create also includes a card Method. [Airwallex Create Intent](https://www.airwallex.com/docs/api/payments/payment_intents/create)

After browser completion, load the Intent associated with the authorized order. Call the server with that local Intent. Use the same read path after a webhook or a retried completion.

```php
$payments = \Jojeringnax\AirwallexLaravel\Payments::for($authorizedBillable);
$instrument = $payments->completePaymentCardSetup($authorizedIntent);
```

The method requires a canonical paid Intent. If that read includes no Consent ID, it returns `null` and creates no Instrument. Otherwise the canonical Consent must identify this Intent as its initial payment, belong to the same Customer and account, and be `VERIFIED` with a `CREATED` card Method. Completion makes only provider reads and preserves the local default. It records the Intent linkage and converges on one Instrument when retried. Charge the card through the existing merchant-initiated flow only when its canonical terms permit merchant-unscheduled use and the application has authorized that new payment. See [provider evidence and Sandbox status](provider-contracts.md#saving-a-card-during-payment).

## Adopt cards from an Airwallex migration report

Arrange the encrypted card-data transfer with Airwallex and the previous processor. Import only the migration **output report** into an authorized application workflow. Scope each import to its approved environment, merchant account and previous processor. Use the External customer ID to find an authorized local billable and the External Card ID to match a known instrument under that same customer. Treat both as opaque identifiers. The report supplies Airwallex Customer, Consent and Payment Method IDs, verification result, migration failure reason and finish time. [Airwallex card data migration](https://www.airwallex.com/docs/payments/test-and-go-live/card-data-migration)

Before any package call, quarantine rows with a missing ID, an unrecognized external pair, a reported failure or a missing or false verification result. Collapse identical rows into one import decision. If one external pair maps to different Airwallex references, or one Airwallex reference maps to incompatible local owners, quarantine the affected rows together and resolve the mapping with the migration owner. The application owns this staging, audit and retry policy. Keep the original processor's credentials and encrypted card file outside the application.

For a row that passes those checks, use the three Airwallex identifiers from the report and the independently authorized local billable.

```php
use Jojeringnax\AirwallexLaravel\Payments;
use Jojeringnax\AirwallexLaravel\Payments\Instruments;

$payments = Payments::for($authorizedBillable);
$customer = $payments->linkCustomer($reportCustomerId);
$instrument = app(Instruments::class)->adoptVerifiedCard($customer, $reportConsentId, $reportMethodId);
```

`linkCustomer()` verifies the Customer and its `merchant_customer_id` under the configured Payments account. It rejects a different existing Customer association with `OwnershipException`. A rejected instrument row leaves a successfully linked Customer in place. `adoptVerifiedCard()` verifies the exact Consent and Method under that mapped Customer, checks canonical card eligibility including `merchant` and `unscheduled` authorization, and stores the targeted association. Repeating the same row returns the same local Instrument. A foreign owner raises `OwnershipException`, contradictory or unusable evidence raises `EvidenceException`, and a concurrent projection change raises `ConflictException`. A missing provider resource surfaces the SDK read failure. Quarantine failures and correct the evidence before retrying. Adoption preserves the default selection. The ordinary default and charge reads still enforce provider and local eligibility.

Authorize each new payable separately. Pass the adopted Consent ID as an explicit argument to the [saved-card payment flow](payments.md), with independent persistent action keys for Intent creation and confirmation. A deterministic SDK-transport test exercises report replay, conflicting Customer and Method references, ineligible cards and a successful canonical merchant-initiated capture. On 2026-11-18, the package adopted a verified Consent created using the Airwallex Sandbox Card Element and an official test card. The replay kept one Instrument and preserved the default selection. One authorized merchant charge captured USD 1.23, and its full Sandbox cleanup refund reached `ACCEPTED`. This qualifies adoption and subsequent payment with a Sandbox-created Consent. An Airwallex-approved report and its corresponding Consent supply evidence for provider migration. Use fresh explicit card setup when migration is unavailable. [Sandbox test cards](https://www.airwallex.com/docs/payments/test-and-go-live/test-card-numbers#test-cards)

## Optional subscription servicing after revocation

Local revocation and canonical Consent/Method disable observations produce durable `PaymentObserved` events for the Instrument. The payload includes `revoked_at` when locally revoked. Default selection is cleared; existing Billing Sources and subscriptions remain unchanged. The selected provider API establishes no source-delete/revoke endpoint or automatic cascade from Consent disable to Billing subscriptions. A replacement card creates a new Source; moving a subscription uses its explicit `updatePaymentSource()` command and may retry a failed invoice.

A consumer can register an ordinary event listener or configure `airwallex.payments.events.instrument_revoked_handler` with a container-resolvable class implementing `Contracts\InstrumentRevocationHandler`. Its `handle(PaymentObserved $event): void` selects the consumer's authorized subscription policy: for example notify the owner, use an explicitly approved replacement, or deliberately cancel with chosen proration controls. The default is `null`, so the package performs no automatic subscription change. Configuration uses a class name and remains config-cache compatible. Delivery can repeat; deduplicate redelivery by event ID and preserve original command keys on recovery. Local revocation and later remote disable can produce distinct observations for the same instrument. Reconcile the consumer’s persisted desired subscription state across them and reuse the stable key for that logical decision; event-ID deduplication alone does not collapse separate observations. A handler failure leaves the observation recoverable through the existing event outbox.
