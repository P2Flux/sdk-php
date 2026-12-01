# P2Flux PHP SDK — call and result contract

The client is a thin wrapper over the P2Flux HTTP API: it normalizes result codes and nothing
else. Production API: `https://api.p2flux.com` (Base Mainnet, real money). Test API:
`https://api-test.p2flux.com` (Base Sepolia). Full protocol documentation lives at
[p2flux.com/docs](https://p2flux.com/docs/) and the canonical
[OpenAPI specification](https://p2flux.com/openapi.json) — this file only states what the PHP
client itself guarantees.

## Scope

This is a **merchant-server SDK**: it implements the complete public V1 server-side surface —
creating and resolving payment intents and subscriptions, verifying settlements, finalizing
authorizations, requesting recurring charges, recovery, refunds, and cancellation preparation.
The buyer-side wallet experience is the hosted checkout (`https://pay.p2flux.com`), not an SDK.
The JS SDK (`@p2flux/sdk`) covers the same 18 public operations — full parity, guarded by a
checked-in parity test in both repositories.

## Calls

| Method | Notes |
|---|---|
| `capabilities()` | Which networks, tokens and operations this deployment really supports, and which contract carries each (`sponsor_contracts`). Ask before offering `payment_token`. |
| `createPayment(array $terms)` | `['recipient', 'amount', 'gas_payment_mode'?]` → intent. API enforces a 0.01 USDC minimum. `'payment_token'` lets a buyer holding no ETH pay by signing; the network fee is taken in USDC. |
| `verifyPayment(string $intent, string $txHash, ?string $settlementReceipt = null)` | The trust boundary. A rejected payment is `['valid' => false, 'code' => …]` with HTTP 200 — never an exception. The optional settlement receipt (couriered from the checkout) lets the server answer without re-reading the chain; a bad one silently falls back to full verification. |
| `recoverPayment(string $intent)` | Finds a settlement whose tx hash was lost. |
| `resolvePayment(string $intent)` | Authoritative display terms for a checkout, read from the intent. |
| `createSubscription(array $terms)` | `['recipient', 'amount', 'period']` → setup token. |
| `resolveSubscription(string $setupToken)` | Terms plus the exact EIP-712 `typed_data` the customer signs. |
| `finalizeSubscription(string $setupToken, string $payer, string $signature)` | Signature → the `p2s2.` charge capability. |
| `recoverCharge(string $subscription, int $periodIndex, ?array $hint = null)` | The settlement of one EXACT period, for when `ALREADY_CHARGED` left a paid period with no hash. The `SubscriptionCharged` event is the proof; the period marker is not. Not-found (a skipped period is ordinary) and confirming are results, not exceptions. A hint narrows and is never evidence. |
| `charge(string $subscription)` | Returns a `ChargeResult`; `REFUND_CONFIRMING`/`PAYMENT_CONFIRMING`-class outcomes are results, not exceptions. |
| `status(string $subscription)` | Period, due-ness, allowance, revocation — read from chain. |
| `createCancellationSession(string $subscription)` | Cancel token for the hosted cancel page. |
| `prepareSubscriptionCancellation(string $subscription)` | Calldata for the buyer's own `revoke()`. |
| `prepareAllowanceRevocation()` | Calldata for the global allowance stop. |
| `createAllowanceRestoreSession(string $subscription)` / `resolveAllowanceRestore(string $token)` | `INSUFFICIENT_ALLOWANCE` is not a dead subscription: the signed authorization is intact and one `approve()` fixes it. The `p2approve1` session cannot charge, revoke or refund; it opens `#/approve/<token>`. |
| `prepareRefund(...)` / `resolveRefund(...)` / `verifyRefund(...)` | Merchant-sent refunds, verified by P2Flux. |
| `createPaymentLink($terms)` | `kind`, `recipient`, `amount`, optional `label`, `expires_at`, `gas_payment_mode`, `period`, `periods` → a public `link` and a private `manage` token. Nothing is stored. |
| `openPaymentLink($link, $payer = null)` | For a checkout of your own: the intent or setup token a link opens into. |
| `subscribePaymentLink($link, $subscriptionRef)` | For a checkout of your own: join a subscription link with the capability the buyer just signed. Charges the first period; kept only when that charge landed or is confirming. A `ChargeResult`, never throws. |
| `paymentLinkStatus(['link' => ...] or ['manage' => ...])` | Invoice paid or not; with `manage`, every payment read from chain or every subscriber. |
| `collectPaymentLink($manage, $subscriptionId)` / `stopPaymentLink($manage, $subscriptionId)` | "Collect now" (a `ChargeResult`, never throws) and "stop collecting" (reversible) for one subscriber. |

## Paying the network fee in USDC

`'gas_payment_mode' => 'payment_token'` changes who sends the transaction, not who is owed what. The
buyer signs a token authorization for `amount + quoted_network_fee`; P2Flux submits it and pays the
Base network fee in ETH. Your share still settles directly, in that same transaction.

- `capabilities()` first — a token that implements the right standards on a network P2Flux has not
  deployed to reports `false`, and the request is refused with `PAYMENT_TOKEN_GAS_UNSUPPORTED`.
- `verifyPayment()` and `recoverPayment()` add `gas_payment_mode` and an `accounting` block
  (`payment_units`, `payment_fee_units`, `network_fee_units`, `fixed_network_fee_units`,
  `merchant_net_units`, `buyer_total_units`, `payer`) — every figure in USDC base units.
- The 1% and the fixed network fee (0.10 USDC on v1, 0.05 USDC on v2) are merchant-funded out of the amount, exactly as on a
  subscription collection. The buyer is debited the price plus the quoted network fee and nothing else.
- Per buyer wallet there is no quota on successful sponsored transactions: two on-chain reverts in a
  day refuse it for that day (`PAYMENT_TOKEN_GAS_UNAVAILABLE`), repeated failed simulations answer
  `RATE_LIMITED`, and one sponsored transaction may be unresolved at a time (`CONCURRENCY_LIMIT`).
  Every refusal carries `retry_after`; nothing is spent. Your `charge()` calls are never counted.

## Transport

Default transport is `P2Flux\CurlTransport` (60 s request timeout, 10 s connect timeout, both bounded
by the `timeout` option), loaded only when no `transport` is given - the client itself contains no curl call. A custom transport is a callable
`fn(string $url, array $payload, int $timeout)` returning `[int $httpStatus, array $decodedBody]`
— the body decoded, not the JSON string. Throw `P2FluxException('NETWORK_ERROR', ...)` when the
request never reached the API; see the README for a working WordPress `wp_remote_post` example. `throwIfError()` throws `P2FluxException` only on HTTP ≥ 400, carrying the API's `error`
code and its recommended `action` (`WAIT`, `RETRY_LATER`, `CUSTOMER_ACTION_REQUIRED`,
`STOP_SUBSCRIPTION`, `INVALID_REQUEST`, `SUCCESS`).

## The checkout handoff (subscriptions)

This client's job ends at HTTP; the hosted checkout talks to your PAGE by `postMessage`. After
`p2flux.subscription.created` delivers the capability, your page attempts the first charge with
`charge()` and must answer the still-open popup: `p2flux.finalized` (optional `tx_hash`) on
success, `p2flux.activation_failed` with a bare CODE for failures your renewal job will not
quietly recover — the `ChargeResult->action` already makes the split (`CUSTOMER_ACTION_REQUIRED`
and `STOP_SUBSCRIPTION` are worth reporting; for `RETRY_LATER`/`WAIT` send nothing). The checkout
owns all customer-facing wording. Full protocol:
[p2flux.com/docs/subscriptions.html#handoff](https://p2flux.com/docs/subscriptions.html#handoff).

## Result codes

The `ACTIONS` map in `P2FluxClient` is the complete list the client knows; anything unknown maps
to `RETRY_LATER`. The authoritative catalogue with per-code guidance is the
[errors page](https://p2flux.com/docs/errors.html).
