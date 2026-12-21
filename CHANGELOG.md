# Changelog

## 0.18.1 - unreleased

### Fixed

- **Statements include contracts v2.** `Statement::statement()` now also reads P2FluxRecurringV2 (subscription
  charges: same event as v1, `network_fee` is the registry's fixed fee) and P2FluxPaymentsV2 (one-time payments,
  both entrances: `gross` is the amount, `p2flux_fee` the fee, `network_fee` the fixed fee, `net` = amount - fee -
  fixed fee; the buyer's gas reimbursement is not in `gross`). Before, v2 renewals and v2 one-time payments were
  missing from statements. A wallet paid on v1 and v2 gets every settlement once.
- `Statement::NETWORKS` carries `payments_v2`/`recurring_v2` and their deploy blocks for `base` and `base-sepolia`;
  `Statement::TOPICS['payment_settled']` is new. Same rows as the JS SDK 0.18.1.
- Each log is one row: a log a node serves twice is counted once (by transaction hash and
  log index).

## 0.18.0 - 2026-12-20

### Added

- **One subscription setup for USDC on Base and USDT on Tron (P2F-DUAL-SUB-001).** `createSubscription` takes
  `tron_recipient` (your Tron wallet) with a `0x` recipient, where the API has dual subscriptions on. The buyer's wallet in
  the hosted checkout decides the network; renewals stay on it. `handleSubscriptionCreated` confirms the Tron signup
  of such a setup with the Base salt you stored (its Tron salt is derived from it) and checks `tron_recipient`. Without the
  option nothing changes.
- **Dual subscription links.** `createPaymentLink` sends `dual` (opt-in: the buyer's wallet picks the network) or
  `single` (implies `dual`, one subscriber in total) beside `tron_recipient` on a `subscription` link; the link's manage
  token covers its Tron subscribers too. Without either, `tron_recipient` on a subscription link changes nothing.
- **Recovery of a dual setup with its Base token.** `subscriptionBySetup()` and `redeliverSubscriptionCreated()` also
  take the Base setup token (`p2setup2.`) of a dual setup and ask the Tron API about its Tron subscription.

## 0.17.0 - 2026-12-18

### Added

- **USDT on Tron, through the same client.** Calls go to the Tron API (`<apiUrl>/tron` on P2Flux's hosts, or the
  new `tronApiUrl` option) when the recipient is a `T...` address or the token is Tron's (`p2t...` intents,
  setups, subscriptions and refunds; `p2l1` / `p2lm1` links by their chain id). Everything else goes to the Base
  API exactly as before. Without a known Tron API a Tron call throws `TRON_NOT_CONFIGURED` (action
  `INVALID_REQUEST`); `charge()` and `collectPaymentLink()` return it as a result.
- Routed: `createPayment`, `resolvePayment` (Tron `pay` merged in), `verifyPayment` (Tron: `''` as the hash lets
  the API find the payment; `tx_id` sent without 0x), `recoverPayment` (Tron: verify without an id; not found adds
  `order_status`; a payment still settling is `code` / `error` `PAYMENT_CONFIRMING`, `action` `WAIT` as on Base,
  and `recoverPayment` reports it `found`), `createSubscription` (Tron `setup` also as `setup_token`, `salt` and `chain_id` read from it,
  `contract` from Tron capabilities, asked once per client), `resolveSubscription`, `handleSubscriptionCreated`,
  `charge`, `status` (Base keys `active`, `charged_this_period`, `period_index`, `period_start`, `period_end`,
  `next_period_at` computed from the Tron numbers), `prepareSubscriptionCancellation` (Tron `revoke` call as `to`,
  `data`, `description`), `createPaymentLink`, `openPaymentLink`, `paymentLinkStatus`, `collectPaymentLink`,
  `stopPaymentLink`, `prepareRefund` / `verifyRefund` (a Tron intent, or a Tron link payment's `manage` token, with
  `tx_hash`; Tron `CONFIRMING` comes back in Base's shape: `error` and `code` `REFUND_CONFIRMING`, `action`
  `WAIT`, Tron's own `status` kept), `resolveRefund`, `webhookDeliveries`,
  `redeliverWebhook`, `createMerchantToken` (a `T...` wallet), `capabilities('tron')` (GET; its token mapped into
  `tokens`), `handleNotification` (Tron `payment.paid` with `tx_id`; with `link_id`, a Tron link payment is matched
  by the link id inside its intent, trusted only after the Tron verify; see below for a link's payment on its other
  network and the subscription events), and the exchange path
  (`startExchangePayment`, `exchangePaymentStatus`, `acceptExchangePayment`, `setExchangeSeller`,
  `exchangeSellerStatus`) on Tron's push orders.
- Dual merchants: `tron_recipient` on `createPayment` and `createPaymentLink` (passed to the Base API as given).
- Base-only options on a Tron call (`gas_payment_mode`, `contract_version`, `private_payment`, `exchange`,
  `exchange_tolerance_bps`, `confirmation`, `tron_recipient` with a `T...` recipient, `allowance`, subscription
  `return_url`, `sponsored`, a settlement receipt, a Tron capability or `period_index`
  in a refund original, a signed exchange opt-in) are refused locally: `INVALID_REQUEST`, `raw['reason']`
  `BASE_ONLY_OPTION`, `raw['options']`. Base-only methods given a Tron token or address (`finalizeSubscription`,
  `subscribePaymentLink`, `recoverCharge`, `createAllowanceRestoreSession`, `resolveAllowanceRestore`,
  `submitAllowanceRestore`, `createCancellationSession`, `sponsorPayment`, `paywallChallenge`, `paywallRedeem`,
  `paywallVerify`) are refused locally: `raw['reason']` `TRON_NOT_SUPPORTED_HERE`, `raw['method']`. A test checks
  every public client method: a Tron value never reaches the Base API.
- New: `subscriptionRegistered(['subscription_id' => ..., 'network' => 'tron'])`, the low-level
  `tronPost($path, $body)`, `P2FluxClient::normalizeWebhookEvent($event)` (`type`, `network`, `tx_id`, `event_id`,
  `event_created_at` and the data), `P2FluxClient::tronMerchantTokenMessage(...)`.
- Tron answers carry `network` 'tron' and, where a Base answer has `tx_hash`, `tx_hash` = `0x` + the Tron `tx_id`.
  `ChargeResult` gains `$network`, `$txId`, `$net`, `$fee`, `$fixedFee`, `$gasReimbursement`, `$periodStart`,
  `$periodEnd`. Link payments listed the Tron way also get `tx_hash`, `amount_units` and `timestamp`.
- Codes: `NETWORK_FEE_HIGH`, `TOKEN_FEE_ENABLED` (`RETRY_LATER`), `NETWORK_FEE_ABOVE_SIGNED_MAX`,
  `PAYER_PERMISSIONS_CHANGED`, `PAYER_PERMISSIONS_UNSUPPORTED` (`CUSTOMER_ACTION_REQUIRED`),
  `REFUND_PAYER_UNSUPPORTED`, `REFUND_RECORDED_ELSEWHERE`, `TRON_NOT_CONFIGURED`, `TRANSPORT_TOO_OLD` (`INVALID_REQUEST`). No new action.
- `CurlTransport` takes an optional fifth argument `$method` ('POST' by default, 'GET' for Tron capabilities).
- `verifyPayment` on Base adds the `0x` to a 64-hex transaction hash given without it.
- `charge($tronCapability, $merchantRef)`: the Tron charge takes the capability only, so `$merchantRef` is not
  sent (and not echoed); the renewal goes ahead. Keep the ref on your side.
- `handleNotification` and payment links paid on their OTHER network (a Base link with `tron_recipient` paid on
  Tron, a Tron link with a Base wallet paid on Base): the API sends these `payment.paid` events without an intent.
  For an invoice link, pass `['link_id' => ..., 'manage' => ...]`: the event is confirmed from the link's own
  manage view (its one decided payment, matched on transaction and reference). Otherwise the answer is
  `reason` `NEEDS_LINK_STATUS` (not confirmed, no exception: answer 2xx and reconcile with
  `paymentLinkStatus(['manage' => ...])`). A reusable link's other-network payment is always `NEEDS_LINK_STATUS`
  for now (its view does not say the payment is final; a backend change will add the intent to these events).
- `handleNotification`: `subscription.held` (Tron: this period's renewal is on hold, `held_reason` e.g.
  `NETWORK_FEE_HIGH`) is answered like `subscription.updated` (confirmed from the link's subscriber). A direct
  (non-link) Tron subscription's `subscription.charged` for period 0 (no `link_id`) answers `UNKNOWN_EVENT`
  instead of throwing; use `status()` / `subscriptionRegistered()` for it.
- `tronPost($path)` takes an API path only (`/v1/...`, lowercase letters, digits, `_`, `-`): anything with a host,
  `..`, `//` or a query throws `InvalidArgumentException`.

### Added: backend items A-H (dual orders, duplicates, one open refund, setups used once)

- **Duplicates of a dual order (B).** Verify and recover answers of a `tron_recipient` order carry
  `refund_reference`, `duplicates` (every other final payment, each with its own `refund_reference`) and
  `duplicates_incomplete`, returned as the API sends them. Documented; absent for Base-only orders.
- **`payment.duplicate` (B/E).** `notify_duplicates` passes through `createPayment()` / `createPaymentLink()`.
  `handleNotification()` answers the event as NOT a payment, never `confirmed`: reason `DUPLICATE_PAYMENT`, with
  `duplicate` once recover lists that same transaction (else `NOT_FOUND`; an incomplete list throws
  `RETRY_LATER`). A link's duplicate is a hint with `detail`.
- **Refund by reference (A).** `prepareRefund()` / `verifyRefund()` take `['intent' => ..., 'refund_reference' => ...]`:
  a Base intent passes it through (a bare Tron refund id gets the `0x` Base needs); a Tron intent sends its `tron:`
  reference as `tx_id`, and a `base:` one is refused locally (`BASE_ONLY_OPTION`).
- **One open refund (F).** `ACTIONS` knows `REFUND_IN_PROGRESS` (`WAIT`); `P2FluxClient::refundInProgress($e)` reads
  the open refund (`reason`, `refund_amount_units`, `expires_at`, `reserved`, `reconcile_after`, `refund_tx_id`).
  `/v1/refunds/reserve` is the hosted refund page's own call: not wrapped.
- **Final link payments (C).** Link payments keep `final`; `payment.paid` events that now carry the other network's
  `intent` are verified as intents.
- **A direct Tron setup is used once (D/H).** `subscriptionBySetup($setup)` and `redeliverSubscriptionCreated($setup)`.
  `ACTIONS` knows `SETUP_ALREADY_USED` (`INVALID_REQUEST`). `handleSubscriptionCreated()` answers an event with
  `duplicate_of` as `confirmed => false`, reason `DUPLICATE_SETUP_USE`, with `duplicate_of` and no capability.
  `ChargeResult` gains `reason` and `duplicateOf`.
- **The not-found window (G).** A Tron `PAYMENT_NOT_FOUND` carries `window`, `start_by`, `expires_at`,
  `watch_until`, `received_units` (returned as sent).

- **Senior round 2 (core c1f0460).** Base: one wallet per setup - `finalizeSubscription()` by another wallet throws
  `SETUP_ALREADY_USED`, reason `SETUP_USED_BY_OTHER_WALLET` (the same wallet is answered again). Tron: the
  `duplicate` evidence block (`original_tx_id`, `duplicate_tx_id`, `merchant_received`, `refund_to`, `charges`,
  `evidence`) passed through, and returned by `handleSubscriptionCreated()` with DUPLICATE_SETUP_USE. The Tron
  reservation `release: true` is the hosted page's own call: documented, not wrapped.
- **Senior rounds 4 and 5 (core ade0738).** `ACTIONS['PAYMENT_FEE_PENDING']` is `WAIT` (verify of a coin change
  delivery whose P2Flux fee is not paid: `reason` `COIN_CHANGE_FEE_NOT_PAID`, `status` `possible`; the money moved,
  never ask the buyer to pay again). `handleNotification()` treats it as not final (throws, so the event comes again).
  `duplicates[]` of verify/recover carry `refunded_units` and `refund_state` (`not_refunded` / `partially_refunded` /
  `refunded`) as the API sends them; `paymentLinkStatus()` manage view lists `duplicates` (Tron ids filled like
  `payments`) with `refund_needed` false once refunded in full. A Tron payment's `block_number` is "0": order by
  `timestamp` / the Tron `payment.paid` event's `paid_at`. All additive.

### Upgrade notes (Base merchants)

- Base answers are returned exactly as before: no key is added to a Base array. Only `ChargeResult` gains
  properties (`$network` is 'base' on Base, `$txId` the hash).
- A `T...` recipient now creates a Tron payment, subscription or link (before: the Base API refused it). With an
  `apiUrl` of your own and no `tronApiUrl`, it throws `TRON_NOT_CONFIGURED`.
- **Custom transports and Tron.** A custom `transport` gets a fifth argument ('GET', after the headers) for
  Tron's GET calls (`capabilities('tron')`, and `createSubscription()` with a `T...` recipient, which reads the
  recurring contract). With `merchantToken` or `partnerKey` set, every call passes the headers as the fourth
  argument. Before a Tron call, the client counts the transport's parameters: one that would drop what the call
  needs (fewer than 5 for a GET; fewer than 4 when a token or key is set) is refused before anything is sent with
  `TRANSPORT_TOO_OLD` (action `INVALID_REQUEST`, `raw['detail']` names the missing arguments). A variadic
  transport counts as enough. Base calls are never checked and are sent exactly as before.
  WordPress / WooCommerce / Tipster: accept `($url, $payload, $timeout, $headers = [], $method = 'POST')` and
  call `wp_remote_request($url, ['method' => $method, 'headers' => $headers + ['Content-Type' => ...], ...])`
  (a GET sends no body).
- `match` / `switch` on statuses or actions: the new codes above can arrive (from Tron calls only).
- A hex salt in `handleSubscriptionCreated` is accepted only for a Tron event; with a Base event it throws the
  same `InvalidArgumentException` as before.

## 0.16.0 - 2026-11-27

- PHP 8.5+: no more `curl_close()` deprecation notice (it has done nothing since PHP 8.0 and is skipped there).
- `confirmation` ('standard' | 'fast' | 'safe') documented on createPayment and createPaymentLink.

### Added

- **Pay from an exchange.** `createPayment` passes `exchange` / `exchange_tolerance_bps` through as before
  (any field does). New methods `startExchangePayment($intent)`, `exchangePaymentStatus($intent)`,
  `acceptExchangePayment($intent, $txHash, $logIndex)` (seller only: a merchant token for the receiving wallet; the API refuses partner keys there since 27 Nov 2026),
  `setExchangeSeller(['wallet', 'action', 'issued_at'?, 'signature'?])`, `exchangeSellerStatus($wallet)` and
  `P2FluxClient::exchangeOptInMessage($chainId, $wallet, $action, $issuedAt, $apiUrl)`. Confirm an exchange
  payment with `exchangePaymentStatus`; `handleNotification` still verifies by transaction and does not confirm
  exchange events yet.
- **`subscription.created` webhook.** `createSubscription()` takes `notify_url` and `return_url` (API from
  2026-11-21) and returns `checkout_valid_until`; `handleSubscriptionCreated($rawBody, $signature, ['salt' => ...])`
  answers the event: signature, your setup's salt, and the API's own reading of the reference. Use it: a buyer who
  signs in a phone wallet's browser is otherwise never reported to your page.

- **Contracts v2.** `createPayment()` / `createSubscription()` pass `contract_version` (1|2) through like any
  field (and `gas_payment_mode` `auto`, v2 only); answers carry `contract_version`, `fees` / `fee_bps` and
  `pending_change` / `pending_changes`. `resolvePayment($intent, $sponsored = false)` prices the sponsored path of a
  v2 `auto` payment; `prepareAllowanceRevocation($contractVersion = null)` with 2 removes the RecurringV2
  allowance. New codes `SETTLED_ELSEWHERE` and `AMOUNT_BELOW_FEES` (both `INVALID_REQUEST`); a `valid => false`
  verify carries `reason` when the API gives one. Old calls send exactly what they sent before.

## 0.15.0 - 2026-11-04

### Added

- **Signed webhooks.** `verifyWebhook($rawBody, $header, ['keys' => ..., 'tolerance_sec' => 300])`
  checks the `p2flux-signature` header (Ed25519 via ext-sodium, listed in `suggest`; without it verifying throws a `LogicException`) and returns the event,
  or throws `WEBHOOK_SIGNATURE_INVALID` / `WEBHOOK_TOO_OLD`. Keys default to the API's own
  (`capabilities()['webhook_signing_keys']`), cached per PHP process (under PHP-FPM that is per request; pass `keys` to skip the fetch). `handleNotification()` takes an
  optional `signature` (plus `keys` / `tolerance_sec`) and refuses a bad one as `confirmed => false`.
- **merchant_ref.** Passed through on `createPayment()`, `createPaymentLink()`, `createSubscription()`
  and `charge($ref, $merchantRef)` (`ChargeResult::$merchantRef`); confirmed notifications carry
  `merchant_ref` / `reference_salt`. `P2FluxClient::checkMerchantRef($reference, $salt, $ref)` proves
  the commitment with a vendored pure-PHP Keccak-256 (`P2Flux\Keccak`).
- **Accounting statement**: `P2Flux\Statement::statement([...])` and `Statement::toCsv($rows,
  'generic'|'xero'|'quickbooks')`, the same rows and CSV as the JS SDK (refunds of payments up to
  `lookback_days` (90) before the window included), raw JSON-RPC through the
  transport.
- **Webhook delivery history**: `webhookDeliveries(['intent' => ...] | ['manage' => ...])` and
  `redeliverWebhook($token, $eventId)`.
- **Exchange rates**: `rates(['from' => ..., 'to' => ...])` - ECB daily euro reference rates (USD, GBP)
  from `/v1/rates`.
- **Statement currencies**: `'currencies' => ['EUR', 'GBP']` (and `api_url`) adds `value_usd` (USDC
  1:1), `value_eur`, `value_gbp` and `rate_date`; generic CSV adds the columns, Xero/QuickBooks name them
  in the description. Same bytes as the JS SDK.
- **Higher limits**: `createMerchantToken(['wallet', 'signature', 'issued_at'])` and
  `P2FluxClient::merchantTokenMessage($chainId, $wallet, $issuedAt, $apiUrl)` (`$apiUrl` = the API the token is for); options `merchantToken` and
  `partnerKey` send the `p2flux-merchant-token` / `p2flux-partner-key` headers (a custom transport gets
  them as a fourth argument, only when set).

All additive; needs an API with these features (an older one refuses `merchant_ref`).

## 0.14.0 - 2026-10-27

### Added

- **Private payments with Hinkal** (live on the P2Flux API since 26 October 2026).
  `'private_payment' => 'hinkal'` on `createPayment()` and `createPaymentLink()` (`once` and `reusable`, not subscriptions) adds "Pay
  privately with Hinkal" to the hosted checkout; the answer, `resolvePayment()` and link terms carry
  `private_payment`. A verification's `accounting.refundable` is `false` for a payment made through a
  privacy service (refund it by hand); link payments in the manage view carry `refundable` and
  `screening`. Requests and answers were already passed through unchanged, so 0.13.0 code can use it
  too; this release documents it. (https://p2flux.com/docs/payments.html#private)

## 0.13.0 - 2026-10-22

### Added

- **Redirect checkout.** `return_url` on `createPayment()` and `createPaymentLink()`: after paying, the
  hosted checkout sends the buyer back with `p2flux_reference`, `p2flux_tx` and `p2flux_status` in
  the query. Every create answer now carries `checkout_url`, the hosted page to send the buyer to.
  `resolvePayment()` and link terms report `return_url`. An older API leaves both out. Answers were
  already passed through unchanged, so 0.12.0 code sees the new fields too; this release documents
  them. (https://p2flux.com/docs/payments.html#return)

## 0.12.0 - 2026-10-15

### Added

- **Optional webhooks** (live on the P2Flux API since 15 October 2026). Add `notify_url` (a public
  https URL) to `createPayment()` or `createPaymentLink()` and P2Flux POSTs `payment.paid`,
  `subscription.charged` or `subscription.updated` there, retrying for about 18 hours. Without it
  nothing changes. The response repeats `notify_url` only when the payment or link is watched.
  (https://p2flux.com/docs/webhooks.html)
- `handleNotification($body, $expect)` - confirms a notification with the API before you fulfil:
  `['reference' => ...]` for a payment, `['link_id' => ..., 'manage' => ...]` for a link. Returns
  `confirmed`, a `dedupe_key` built from the verified payment (never the event id), and throws
  `P2FluxException` when the answer is not final yet (answer 5xx; it is sent again).

## 0.11.1 - 2026-10-08

### Fixed

- Paywall helper: a refusal from P2Flux (a 429 rate limit above all) is answered with a 402 again -
  never served free through `onUnavailable` 'free', and never turned into a 503 for every agent
  because somebody flooded junk payment headers. Only an unreachable or failing P2Flux
  (`NETWORK_ERROR`, `INTERNAL_ERROR`, `RPC_ERROR`, `RELAYER_NOT_READY`, `RPC_BUSY`) is "unavailable".

## 0.11.0 - 2026-10-08

### Added

- **Sanctions screening** (live since 7 October 2026): error codes `PAYER_SANCTIONED` (action
  `STOP_SUBSCRIPTION` - stop charging that subscription) and `RECIPIENT_SANCTIONED` (action
  `INVALID_REQUEST` - the receiving wallet is on the OFAC list; retrying gives the same answer).
  Nothing was submitted when either is returned. Show buyers a neutral message such as "This wallet
  cannot be used with P2Flux. No transaction was submitted." (https://p2flux.com/docs/errors.html#sanctions)
- `verifyPayment()` passes through `screening: 'clear' | 'sanctioned' | 'unknown'` (documented in the
  return shape).

## 0.10.0 - 2026-10-04

### Added

- **Payment links** - `createPaymentLink()`, `paymentLinkStatus()`, `collectPaymentLink()`,
  `stopPaymentLink()` and, for custom checkouts, `openPaymentLink()` and `subscribePaymentLink()`. Invoices paid once, fixed
  prices paid many times, and subscriptions P2Flux collects for you - no server needed.
  (https://p2flux.com/docs/payment-links.html)
- `checkoutLink('link' | 'links', $token)` for the buyer's link and the merchant's overview.
- Error codes `INVALID_LINK`, `LINK_EXPIRED`, `LINK_UNAVAILABLE`, `ALREADY_SUBSCRIBED`.

## 0.9.0 - 2026-10-03

### Added

- **`checkoutLink($page, $token)`** — the address that opens a checkout page (`pay`, `subscribe`,
  `cancel`, `refund`, `approve`) for a token the API issued, with the token in the fragment.
- **`checkoutUrl` option** — where buyers open the checkout. Defaults to P2Flux's hosted checkout for
  the API in use; set it when you host the checkout yourself
  (https://p2flux.com/docs/self-hosted-checkout.html). Must be https (http only for localhost).

Nothing else changed.

## 0.8.0 - 2026-10-01

### Added

- **x402 paywall** — charge AI agents for a page or an API route without an x402 library:
  `P2Flux\Paywall` (`guard($paymentHeader, $url, $userAgent)`), and the two calls under it,
  `P2FluxClient::paywallChallenge()` and `paywallRedeem()`. Pay-per-request and prepaid balance; the
  payment is settled before anything is served and serves one response. `examples/paywall.php`.
- **Usage pricing** — `Paywall::usage($paymentHeader, $url, $maxPrice, $work)` and
  `P2FluxClient::paywallVerify()`: the agent signs for at most `$maxPrice` (x402 `upto`), you charge
  what the request cost (`paywallRedeem(..., $amount)`).
- Requests signed as bots (Web Bot Auth) count as agents under `agentsOnly` (`guard(..., ['signed' => true])`);
  an agent's prepaid refund request is answered with its receipt.
  Nothing else changed.

## 0.7.3 - 2026-09-07

Documentation, examples and PHPDoc. **No behaviour changed**: every method keeps its name, arguments
and return shape, and no API or payment path was touched.

### Added

- **`docs/payment-flow.md`** — the whole merchant lifecycle in one page, including the browser half
  the SDK never sees: the checkout handshake, why `p2flux.payment.completed` is a claim, and how to
  make the paid transition happen exactly once.
- **`docs/recovery.md`** — `recoverPayment()`, `recoverCharge()` and a table of what to do after an
  ambiguous request, per operation. Both other pages now link here instead of repeating it.
- **`docs/frameworks/laravel.md`** and **`docs/frameworks/symfony.md`** — the SDK used through the
  container: binding, constructor injection, a create action, a repeat-safe verify action, a renewal
  command and exception mapping. No Laravel package and no Symfony bundle: neither is needed.
- **`docs/testing.md`** — how to test an integration without spending anything: the transport
  contract, a fake transport, a canned response per outcome worth a test, and the Laravel and
  Symfony overrides. The SDK still ships no dev dependencies.
- **`docs/production-checklist.md`** — short, and every line is something that has gone wrong.
- **A recipes section in `docs/errors.md`** — API unreachable, validation, `RATE_LIMITED`,
  `CONCURRENCY_LIMIT`, sponsorship unavailable, gas quotes, "it already happened", and who acts.
- **A glossary in `docs/getting-started.md`** — intent, reference, capability, salt, base units.
- **`examples/complete-payment-flow/`** — a runnable merchant integration: order, checkout
  handshake, repeat-safe verification, recovery fallback. It runs against the canned API, so no
  wallet, USDC or chain is involved. `tests/complete-flow.php` drives it end to end in `composer test`.
- **More, smaller examples**, one operation each: `create-sponsored-payment.php`,
  `recover-payment.php`, `subscription-signup.php`, `charge-subscription.php`, `recover-charge.php`.
  `subscription.php` is gone; `network-fee-in-usdc.php` now explains the accounting block.

### Changed

- **PHPDoc array shapes** on every response a caller reads — `createPayment()`, `verifyPayment()`,
  `recoverPayment()`, `recoverCharge()`, `capabilities()`, `status()`, `prepareRefund()` and the
  rest — so PhpStorm and PHPStan can see the keys. The shapes are unsealed (`...`), so a new API
  field never breaks a static analyser. Two methods carried a second docblock that hid the first
  from every IDE; those are merged. No signature changed.
- **The README** leads with the first successful integration: install, a five-minute payment, the
  checkout flow, verify before fulfilling, USDC network fees, subscriptions, then links.
- `tests/stub-api.php` answers `PAYMENT_CONFIRMING` for a hash starting `0xc0` and
  `TRANSACTION_NOT_FOUND` for one starting `0xbad`, so the waiting and rejection paths are reachable
  offline.
- `tests/docs.php` checks documentation recursively, derives the current version from
  `package.json` rather than a hard-coded list, and fails on claims this product does not support.

## 0.7.2 - 2026-09-07

Packaging and documentation only. **No behaviour changed**: every method keeps its name, arguments
and return shape, and no API or payment path was touched.

### Changed

- **The Composer package is `p2flux/sdk-php`** and is published on Packagist, so installation is
  `composer require p2flux/sdk-php` — no `repositories` block and no VCS pin. The namespace,
  `P2Flux\`, and the PSR-4 layout are unchanged; the old name was never published anywhere.
- `composer.json` carries production metadata (keywords, homepage, issue/source/docs links) and
  `composer test`, which runs the whole offline suite.
- The README is a standalone entry point: install, requirements, a five-minute quickstart,
  configuration, the USDC-network-fee flow, error handling and links to everything else.
- The integration guide was split into one page per topic — `docs/getting-started.md`,
  `docs/payments.md`, `docs/network-fee-in-usdc.md`, `docs/subscriptions.md`, `docs/refunds.md` and
  `docs/errors.md`. `docs/guide.md` is now the index.
- Every example loads `vendor/autoload.php` and reads its configuration from the environment, and
  fails with the missing variable's name rather than a stack trace. `examples/one-time.php` is now
  `examples/create-payment.php`.

### Added

- `examples/verify-payment.php` — server-side verification and the `recoverPayment()` fallback.
  P2Flux sends no webhooks; this is the trust boundary, and the documentation now says so plainly.
- `tests/examples.php` runs every example against `tests/stub-api.php`, a canned API on loopback,
  and `tests/docs.php` checks that every documented class, method, option and snippet still exists
  and parses. Both are offline and part of `composer test`.
- `.gitattributes` keeps the Composer dist archive to the library itself.

## 0.7.1 - 2026-09-06

### Added

- Documentation for paying the network fee in USDC: a full guide section, `capabilities()` and the
  sponsored accounting fields in `docs/protocol-contract.md`, and per-wallet limit guidance in the
  errors table. `capabilities()` already returned `sponsor_contracts` (the client passes the body
  through unchanged); the JS SDK gained the same field in its typed shape, so both are level again.
- The guide has a full "Paying the network fee in USDC" section, `docs/protocol-contract.md` lists
  `capabilities()` and the sponsored accounting fields, and `examples/network-fee-in-usdc.php` is a
  worked end-to-end example.

## 0.7.0 - 2026-09-06

Released with `payment_token` live on Base Mainnet (2026-09-06): `P2FluxSponsoredSplitter`
`0x95E18ec05D4282acB3aab7aD60325bA4EEeEa8df`, `P2FluxGasSponsor` `0xD1DDAaa301403d18fD4A23Fc69493ef48af90285`.

### Added

- **Paying the network fee in the payment currency.** `createPayment(['gas_payment_mode' =>
  'payment_token', ...])` creates a payment a buyer can complete holding only the payment token and
  none of the chain's native currency. The buyer signs one token authorization; P2Flux sends the
  transaction and takes the quoted network cost out of that same authorization, so nothing is
  fronted on credit. The buyer is debited the price plus that network fee and nothing else - P2Flux's
  percentage fee and its fixed network fee both come out of the amount, so the merchant funds them,
  exactly as a subscription does. `resolvePayment()` carries the price and its
  expiry, `sponsorPayment($intent, $quote, $payer, $signature)` executes it, and `verifyPayment()`
  now returns an `accounting` block naming every unit: price, P2Flux fee, network fee, fixed network
  fee, merchant net, buyer total.
- **`capabilities()`** — what a deployment actually supports, per token and per operation. Ask
  before offering a buyer the option: a token that is technically capable is not the same as a
  network P2Flux has deployed and tested, and this reports the second.
- **Zero-native-gas subscription signup.** `resolveSubscription($setupToken, 'payment_token',
  $payer)` prices the allowance transaction P2Flux would send for a customer holding no native
  currency and returns the two messages they sign; pass those to
  `finalizeSubscription($setupToken, $payer, $signature, $sponsorship)`. The capability is minted
  first and costs nothing, so a sponsorship that fails is reported in `sponsorship.status` rather
  than thrown: the subscription exists, and the allowance can still be repaired from the restore
  flow. `ALREADY_SETTLED` is a repeat of a request that already worked. The mode is asked for at
  resolve rather than at creation because the price depends on whose allowance is being set, and
  that is not known until a wallet is connected.
- **Zero-native-gas allowance repair.** `resolveAllowanceRestore($token, 'payment_token')` returns
  the two messages a customer signs, and `submitAllowanceRestore(...)` carries them onto the chain.
  Passing `allowance_units` of `"0"` removes the allowance, which stops collection - it does not
  revoke the recurring authorization, which only the payer's own transaction can do.
- New error codes with actions: `PAYMENT_TOKEN_GAS_UNSUPPORTED` (fall back to native gas),
  `PAYMENT_TOKEN_GAS_QUOTE_EXPIRED` (requote and re-sign), `PAYMENT_TOKEN_GAS_UNAVAILABLE`,
  `PAYMENT_TOKEN_GAS_LIMIT_EXCEEDED`, `INVALID_GAS_QUOTE`, `INSUFFICIENT_PAYMENT_TOKEN_FOR_GAS`,
  `SPONSORED_TRANSACTION_FAILED`, `SPONSORED_PERMIT_FAILED`, `SPONSORSHIP_CONFIRMING`.

### Unchanged

- Every existing call. A payment created without `gas_payment_mode` behaves exactly as before,
  settles through the same contract, and pays the same 1% - there is no fixed network fee outside the
  new mode. Recurring economics are untouched: 2%, the existing fixed network fee, and the buyer's
  gas reimbursement, with no second fixed fee for onboarding without native currency.

## 0.6.0 - 2026-09-02

### Added

- **`recoverCharge($subscription, $periodIndex, $hint = null)`** — the transaction that charged one
  recurring period. `ALREADY_CHARGED` proves a period was collected and names no transaction, so a
  worker that lost the first response was left with a paid period it could not attribute, audit or
  refund (refunds start from the original settlement). The period index is required and exact:
  reconciliation is about one specific collection, today or in a year. `found => false` is ordinary
  rather than an error — there is no catch-up billing, so a period that was never collected is a
  normal history — and a settlement still confirming comes back with its hash, both following the
  rule `recoverPayment()` already set.
- **`createAllowanceRestoreSession($subscription)`** and **`resolveAllowanceRestore($token)`** —
  `INSUFFICIENT_ALLOWANCE` is not a dead subscription: the signed authorization is intact and the
  customer needs one `approve()`. The session is the narrowest token P2Flux issues (payer, spender,
  token, amount) and can neither charge nor revoke nor refund; open
  `<checkout>/#/approve/<approve_token>`, then charge the SAME subscription again.

### Changed

- **The curl transport moved to its own class, `P2Flux\CurlTransport`.** Nothing changes for a
  Composer install (the client falls back to it exactly as before) but the client file no longer
  contains a single `curl_` call, which is what lets a WordPress plugin vendor these three files and
  pass `wp_remote_post`: WordPress.org rejects plugins that call curl directly. `ext-curl` moves
  from `require` to `suggest` for the same reason, and the test suite proves the whole surface works
  with `CurlTransport` never loaded.

## 0.5.0 - 2026-08-24

### Added

- **Complete public V1 parity — 15/15 operations.** `resolvePayment()` (authoritative display
  terms from an intent), `resolveSubscription()` (terms plus the exact EIP-712 `typed_data` the
  customer signs), `finalizeSubscription()` (the customer's signature → the `p2s2.` charge
  capability, for merchants running their own checkout instead of the hosted one) and
  `resolveRefund()` (what a refund token authorizes). The JS SDK reached the same 15 in its
  v0.4.0, so both official SDKs now cover the identical public merchant/server surface.
- **A parity guard in the test suite.** `tests/transport.php` carries the checked-in list of all
  15 public V1 merchant operations, calls every method against the stub transport, and fails if
  any operation stops being reachable — the JS SDK and P2Flux/core hold the same list, so a new
  public endpoint turns all three red until both SDKs support it.
- `ACTIONS` entries for the codes the API ships without an `action`: dead or mismatched tokens
  (`INVALID_INTENT`, `SETUP_TOKEN_EXPIRED`, `TERMS_MISMATCH`, …) map to `INVALID_REQUEST` instead
  of falling back to `RETRY_LATER` — retrying a dead token forever helps nobody —
  `TRANSACTION_NOT_FOUND` stays `RETRY_LATER` (the chain can still answer differently), and
  `SIGNATURE_VALIDATION_TOO_EXPENSIVE` is `CUSTOMER_ACTION_REQUIRED`, because only the customer
  can switch wallets.
- `examples/` — a one-time payment (`one-time.php`), a subscription from setup to cancellation
  (`subscription.php`), and a refund (`refund.php`), all runnable in-repo.

### Fixed

- **The README transport example never worked as written.** It passed the payload where
  `wp_remote_post` expects its options array (so nothing was sent) and returned the raw JSON
  string where the client expects a decoded array (so every call quietly became an empty body).
  The documented contract is now the real one — `fn(string $url, array $payload, int $timeout):
  [int, array]` — with a working WordPress sample; `docs/protocol-contract.md` matches.
- `charge()` silently discarded the caught transport exception, so the one place an operator most
  needs to know WHY the API was unreachable — the renewal job's log — never saw curl's detail.
  The exception's raw body now rides into `ChargeResult->raw`.
- `verifyRefund()` recognised `REFUND_CONFIRMING` only under the `error` key; it now also accepts
  `code`, exactly as `recoverPayment()` always has, so the answer survives either response shape.

### Changed

- curl now sets `CURLOPT_CONNECTTIMEOUT` (10 s, bounded by the `timeout` option): a black-holed
  host fails in seconds instead of holding a renewal worker for the full request timeout.

## 0.4.0 - 2026-08-21

### Added

- **`verifyPayment()` accepts an optional third argument, `$settlementReceipt`** - the sealed
  token a previous CONFIRMED verification returned (couriered from the buyer's checkout to your
  callback). Passing it lets the server answer without re-reading the chain; a missing, expired or
  mismatched receipt silently falls back to the full verification, so it is always safe to pass
  whatever the browser handed you. Omitting it keeps the exact previous behaviour, and old servers
  ignore nothing - the field is only sent when non-empty.

### Fixed

- **`verifyRefund()` threw on a refund that was merely still settling**, contradicting its own
  documentation. A caller forced to catch an exception to learn "wait a moment" is a caller that
  eventually sends a second refund. `REFUND_CONFIRMING` is now returned as a result, matching the JS
  SDK; every other failure still throws.

- **Six codes had no `ACTIONS` entry**, so the `?? 'RETRY_LATER'` fallback reported permanent
  failures as retryable — a merchant would retry a dead refund token forever. Added:
  `INVALID_REFUND_TOKEN` and `REFUND_TOKEN_EXPIRED` (`INVALID_REQUEST`), and `PAYMENT_NOT_FOUND`,
  `PAYMENT_RECOVERY_INCONSISTENT`, `RECOVERY_UNAVAILABLE` (`RETRY_LATER`).

### Changed

- **`REFUND_CONFIRMING` now arrives as HTTP 409 from the API** (previously 400). Handling is keyed on
  the error code, so both statuses behave identically and an older deployment keeps working.
