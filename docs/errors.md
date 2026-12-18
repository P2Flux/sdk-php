# Errors and retries

Two shapes, and the difference matters:

- **`charge()` never throws on a payment outcome.** It returns a `ChargeResult`; "the customer has
  no funds" is an answer, not an error.
- **Everything else throws `P2Flux\P2FluxException`** on HTTP 400 and above, carrying
  `->status` (the protocol code), `->action` (what to do about it) and `->raw` (the API body).
  Verification verdicts, `recoverPayment()`, `recoverCharge()` not-found and confirming results are
  deliberate exceptions to that: they are answers, returned with HTTP 200 semantics.

**Classify on `action`, never on `status`.** A code this client has never seen maps to
`RETRY_LATER`, which is the safe default; a `match` on status alone breaks the day the API grows a
code.

## What to do


| You got | Do |
|---|---|
| `action: SUCCESS` with `txHash` | Mark paid. |
| `action: SUCCESS` without `txHash` (`ALREADY_CHARGED`) | Mark the period collected; `recoverCharge()` for the settlement before you attribute or refund. |
| `action: WAIT` (`CONFIRMING`, `PAYMENT_CONFIRMING`, `REFUND_CONFIRMING`) | Poll the same hash. Never a failure, never a second transaction. |
| `action: RETRY_LATER` | Nothing was spent. Retry the identical call later, on a bounded schedule. Honour `retry_after` on 429s. |
| `RATE_LIMITED` on a payment whose network fee is paid in USDC | The buyer wallet's sponsored simulations keep failing (there is no quota on successful sponsored transactions). Nothing was spent. Retry after `retry_after`, or let the buyer pay the network fee with ETH. |
| `NOT_DUE` | Retry at `nextPeriodAt`, not before. |
| `action: CUSTOMER_ACTION_REQUIRED` | `INSUFFICIENT_BALANCE`: bounded dunning. `INSUFFICIENT_ALLOWANCE`: the approve flow; retrying alone cannot fix it. |
| `action: STOP_SUBSCRIPTION` | Stop billing. The customer must authorize again to resume. |
| `action: INVALID_REQUEST` | Do not retry. Fix the stored reference or the request. |
| `P2FluxException` `NETWORK_ERROR` | The request never reached the API. Retry; treat as unknown, not as declined. |

## Recipes

Each one is a real situation, what it means, and the only safe move.

### The API was unreachable

`P2FluxException` with `NETWORK_ERROR`, or your transport threw. `charge()` turns it into a
`ChargeResult` with `NETWORK_ERROR` / `RETRY_LATER` instead of throwing.

**The answer is "unknown", never "declined".** The operation may have happened.

```php
try {
    $verdict = $p2flux->verifyPayment($intent, $txHash);
} catch (P2FluxException $e) {
    // Reads are free to repeat: verification changes nothing.
    return $this->retryLater($e->status);
}
```

Retry reads immediately. For a write that may have landed — a charge, a sponsorship — ask again
rather than sending a second one: the contract answers `ALREADY_CHARGED`, and
[Recovery](recovery.md#after-an-ambiguous-request) has the table per operation. Never cancel a
subscription on this.

### The request was invalid

`action: INVALID_REQUEST` — `INVALID_REQUEST`, `AMOUNT_OUT_OF_BOUNDS`, `PERIOD_OUT_OF_BOUNDS`,
`TERMS_MISMATCH`, `INVALID_SUBSCRIPTION`, a malformed or expired token.

**Do not retry.** The same call returns the same answer forever. Fix the request, or the stored
reference. An expired token (`INTENT_EXPIRED`, `SETUP_TOKEN_EXPIRED`) needs a new one — but note
that expiry never makes an existing settlement unverifiable, so check
[Recovery](recovery.md) before you assume nothing happened.

### `RATE_LIMITED` (HTTP 429)

Infrastructure protection: the request was refused before anything could move. Two different
limits wear this code.

| Where | Who is limited | What to do |
|---|---|---|
| Ordinary calls | Per IP and per subscription | Back off, honour `retry_after`, repeat the identical call |
| A payment whose network fee is paid in USDC | Per **buyer wallet**: repeated failed simulations (no quota on successful sponsored transactions) | Tell the buyer to try later, or offer the ordinary path where their wallet holds ETH |

Nothing was spent either way, and your `charge()` calls are never counted against the buyer limit.

```php
if (($verdict['code'] ?? '') === 'RATE_LIMITED') {
    $this->scheduleRetry(seconds: (int) ($verdict['retry_after'] ?? 60));
}
```

### `CONCURRENCY_LIMIT`

Too many simultaneous requests about the same subject. Not a payment outcome and not your quota:
one of your own workers is probably racing another over the same subscription.

Serialize per subscription, then repeat the identical call. Nothing was spent.

### Payment links

| Code | Meaning | Move |
|---|---|---|
| `INVALID_LINK` | Not a link this deployment signed, or a link used where its manage token belongs | Use the `link` or `manage` token exactly as `createPaymentLink()` returned it |
| `LINK_EXPIRED` | The link's date has passed | Create a new link. Payments made before stay valid; subscriptions already signed keep being collected. |
| `LINK_UNAVAILABLE` | That kind of link is not offered here, its contract was replaced, or the subscription store is full (`reason`) | Create a new link, or use a direct payment |
| `ALREADY_SUBSCRIBED` | This wallet already has a live subscription through this link | Nothing to do - the buyer manages it from the link |

### Sanctions screening

Nothing was submitted when either code is returned. Show buyers a neutral message such as "This
wallet cannot be used with P2Flux. No transaction was submitted." - do not explain the rule.

| Code | Meaning | What to do |
|---|---|---|
| `PAYER_SANCTIONED` | The paying wallet is on the U.S. OFAC list, or restricted by the token issuer | Stop charging that subscription; do not retry with this wallet |
| `RECIPIENT_SANCTIONED` | The receiving (merchant) wallet is on the U.S. OFAC list: nothing is created for it or sent to it | Do not retry - the answer is the same; check the configured wallet |

### Sponsorship is unavailable

| Code | Meaning | Move |
|---|---|---|
| `PAYMENT_TOKEN_GAS_UNSUPPORTED` | This deployment does not sponsor that token or operation | Fall back to `'native'`. A fact about the deployment: retrying cannot change it. Check `capabilities()` first and the buyer never sees this. |
| `PAYMENT_TOKEN_GAS_UNAVAILABLE` | Temporarily off | Retry later, or offer the native path now |
| `PAYMENT_TOKEN_GAS_LIMIT_EXCEEDED` | An operator-side ceiling | Retry later |
| `INSUFFICIENT_PAYMENT_TOKEN_FOR_GAS` | The wallet cannot cover price plus network fee | The buyer tops up |
| `SPONSORSHIP_CONFIRMING` | In flight | Look the settlement up. Never send another. |

```php
$caps = $p2flux->capabilities();
$usdc = array_values(array_filter($caps['tokens'], fn ($t) => $t['symbol'] === 'USDC'))[0] ?? null;
$mode = $usdc && in_array('payment_token', $usdc['gas_payment_modes'], true) ? 'payment_token' : 'native';
```

### The gas price moved

`PAYMENT_TOKEN_GAS_QUOTE_EXPIRED` — the quoted network fee is stale, so the signature no longer
matches what it would cost. Only the buyer can fix it: they requote and sign again, which the hosted
checkout does for them.

`GAS_TOO_HIGH`, `GAS_FEE_TOO_HIGH`, `GAS_QUOTE_UNAVAILABLE` on a recurring charge — gas could not be
priced, or rose above what the subscription authorized. **Nothing was spent and the subscription is
untouched.** Retry the charge later on a bounded schedule; there is nothing for the customer to do.

### It already happened

| Code | Where | What it means |
|---|---|---|
| `ALREADY_CHARGED` | `charge()` | Success. The period is collected. No `tx_hash` — [recover it](recovery.md#a-lost-recurring-charge) if you need to attribute or refund it. |
| `PAYMENT_ALREADY_PROCESSED` | one-time payments | The intent is settled. Verify it rather than creating another. |
| `SETTLED_ELSEWHERE` | one-time payments (contracts v2) | These exact terms were settled through another P2Flux contract. Not paid here: treat it as a duplicate or unrelated settlement. |
| `AMOUNT_BELOW_FEES` | `charge()` on a v2 subscription | At today's fee-registry rates the amount no longer covers the fees, so P2Flux cannot run the charge. The subscription is still valid: raise the price or have the payer sign again. |
| `ALREADY_SETTLED` | sponsored operations | A repeat of a request that already worked. Not an error. |

The mistake to avoid is treating any of these as a failure and issuing a second operation.

### The response never arrived

You sent a charge, or a sponsorship, and the connection died mid-call. See
[Recovery: after an ambiguous request](recovery.md#after-an-ambiguous-request) for the per-operation
table. In short: read again, never write again — except `charge()`, whose repeat is itself the safe
read.

### Who acts, at a glance

| `action` | Who | When |
|---|---|---|
| `SUCCESS` | you | Mark it paid |
| `WAIT` | nobody | Poll the same hash; change nothing |
| `RETRY_LATER` | your scheduler | Bounded retry of the identical call |
| `CUSTOMER_ACTION_REQUIRED` | the customer | Top up, approve again, or requote |
| `STOP_SUBSCRIPTION` | you | Stop billing; it is final |
| `INVALID_REQUEST` | a human | Fix the call; retrying is pointless |


### USDT on Tron

Tron renewals add their own codes. `NETWORK_FEE_HIGH` (the energy for this renewal costs more than it may
right now) and `TOKEN_FEE_ENABLED` (Tether switched on a transfer fee) sent nothing: ask again later in the same
period. `NETWORK_FEE_ABOVE_SIGNED_MAX`, `PAYER_PERMISSIONS_CHANGED` and `PAYER_PERMISSIONS_UNSUPPORTED` need the
buyer to subscribe again. Tron refunds: `REFUND_PAYER_UNSUPPORTED` (the payer is a contract) and
`REFUND_RECORDED_ELSEWHERE` (that refund transfer is already counted for another payment).
`REFUND_IN_PROGRESS` (action `WAIT`, both networks): the payment has an open refund for another amount - show
`P2FluxClient::refundInProgress($e)`, never prepare a second one. `SETUP_ALREADY_USED` (action `INVALID_REQUEST`):
a direct setup makes one subscription only. Base: `raw['reason']` `SETUP_USED_BY_OTHER_WALLET` (another wallet signed
it first: make a new setup; the same wallet is answered again, never refused). Tron: `raw['reason']` `SETUP_RESERVED`
(`retry_after`), `FIRST_PAYMENT_SEEN`, `RESERVATION_LAPSED`, or none (used) - read it with `subscriptionBySetup()`.
`PAYMENT_FEE_PENDING` (action `WAIT`, from `verifyPayment()`): a coin change delivery whose P2Flux fee is not paid
(`reason` `COIN_CHANGE_FEE_NOT_PAID`, `status` `possible`) - the money moved, never ask the buyer to pay again. `EXCHANGE_NOT_SELLER`
means the call needs this client's merchant token for the receiving wallet. A Tron code this client does not know
keeps the `action` the Tron API sent with it.

### Dual subscriptions (USDC on Base or USDT on Tron, one setup)

Every code below comes with `raw['reason']`; the `status` and `action` are existing ones, so a client that does not
know the reason still does the right thing. `INVALID_REQUEST` with `reason` `DUAL_SUBSCRIPTIONS_OFF`: this API has
dual subscriptions switched off - create the same setup or link without `tron_recipient` (USDC on Base only, exactly
as before). `NO_SECOND_WALLET`: `dual`/`single` without `tron_recipient`. `TRON_SIDE_REFUSED`: the terms are not valid
on Tron (at least 1 USDT). `SETUP_ALREADY_USED` with `reason` `SETUP_LOCKED_TO_OTHER_NETWORK` (and `raw['network']`): the
buyer's wallet already signed this setup on the other network - one setup is one subscription; read it with
`subscriptionBySetup()`. `reason` `SETUP_LOCK_UNREADABLE`: P2Flux cannot read the setup's network lock and refuses both
networks (fails closed) - make a new setup. `INVALID_REQUEST` with `reason` `MERCHANT_REF_NOT_ON_TRON`: "collect now"
with `merchant_ref` for a Tron subscriber of a dual link - collect it without `merchant_ref`. `RPC_ERROR` with `reason`
`TRON_SIDE_UNAVAILABLE` (action `RETRY_LATER`): a dual link's status while the Tron side cannot be read - ask again;
a partial list is never returned.

Refused before any request, with `INVALID_REQUEST`:

- `TRON_NOT_CONFIGURED`: a Tron token or `T...` address was used with an `apiUrl` that has no known Tron API.
  Set the `tronApiUrl` option.
- `TRANSPORT_TOO_OLD`: a custom transport takes too few arguments for this Tron call (the headers, or the GET
  method); `raw['detail']` names them. Accept `($url, $payload, $timeout, $headers, $method)`.
- A Base-only option on a Tron call (`gas_payment_mode`, `contract_version`, `private_payment`, `exchange`,
  `confirmation`, `allowance`, ...): `raw['reason']` `BASE_ONLY_OPTION`, the options in
  `raw['options']`.
- A Base-only method given a Tron token or address (`finalizeSubscription()`, `recoverCharge()`, ...):
  `raw['reason']` `TRON_NOT_SUPPORTED_HERE`, the method in `raw['method']`.

`charge()`, `collectPaymentLink()` and `subscribePaymentLink()` return these as a `ChargeResult` instead of throwing.

## Codes by action

Straight from the `ACTIONS` map in `P2FluxClient` — the complete list this client knows.

| `action` | Codes |
|---|---|
| `SUCCESS` | `CHARGED`, `ALREADY_CHARGED` |
| `WAIT` | `CONFIRMING`, `PAYMENT_CONFIRMING`, `REFUND_CONFIRMING`, `SPONSORSHIP_CONFIRMING`, `REFUND_IN_PROGRESS`, `PAYMENT_FEE_PENDING` |
| `RETRY_LATER` | `PAYMENT_NOT_FOUND`, `PAYMENT_RECOVERY_INCONSISTENT`, `RECOVERY_UNAVAILABLE`, `NOT_DUE`, `RPC_ERROR`, `RELAYER_ERROR`, `TRANSACTION_REVERTED`, `INTERNAL_ERROR`, `NETWORK_ERROR`, `RATE_LIMITED`, `CONCURRENCY_LIMIT`, `GAS_TOO_HIGH`, `GAS_QUOTE_UNAVAILABLE`, `GAS_FEE_TOO_HIGH`, `RELAYER_TX_COST_TOO_HIGH`, `RELAYER_BUDGET_EXCEEDED`, `RELAYER_NOT_READY`, `RPC_BUSY`, `TRANSACTION_NOT_FOUND`, `PAYMENT_TOKEN_GAS_UNAVAILABLE`, `PAYMENT_TOKEN_GAS_LIMIT_EXCEEDED`, `SPONSORED_TRANSACTION_FAILED`, `SPONSORED_PERMIT_FAILED`, `NETWORK_FEE_HIGH`, `TOKEN_FEE_ENABLED` |
| `CUSTOMER_ACTION_REQUIRED` | `INSUFFICIENT_BALANCE`, `INSUFFICIENT_ALLOWANCE`, `SIGNATURE_VALIDATION_TOO_EXPENSIVE`, `PAYMENT_TOKEN_GAS_QUOTE_EXPIRED`, `INSUFFICIENT_PAYMENT_TOKEN_FOR_GAS`, `NETWORK_FEE_ABOVE_SIGNED_MAX`, `PAYER_PERMISSIONS_CHANGED`, `PAYER_PERMISSIONS_UNSUPPORTED` |
| `STOP_SUBSCRIPTION` | `PERMISSION_REVOKED`, `SUBSCRIPTION_EXPIRED`, `PAYER_SANCTIONED` |
| `INVALID_REQUEST` | `INVALID_REFUND_TOKEN`, `REFUND_TOKEN_EXPIRED`, `REFUND_AMOUNT_INVALID`, `REFUND_WRONG_MERCHANT`, `REFUND_TRANSACTION_MISMATCH`, `REFUND_ORIGINAL_PAYMENT_INVALID`, `INVALID_SUBSCRIPTION`, `INVALID_REQUEST`, `AMOUNT_OUT_OF_BOUNDS`, `PERIOD_OUT_OF_BOUNDS`, `INVALID_INTENT`, `INTENT_EXPIRED`, `INVALID_REFERENCE`, `INVALID_SETUP_TOKEN`, `SETUP_TOKEN_EXPIRED`, `INVALID_CANCEL_TOKEN`, `CANCEL_TOKEN_EXPIRED`, `TERMS_MISMATCH`, `PERMISSION_NOT_FOUND`, `INVALID_SIGNATURE`, `UNSUPPORTED_SIGNATURE_FORMAT`, `WRONG_SPENDER`, `WRONG_TOKEN`, `INVALID_EXTRA_DATA`, `PAYMENT_ALREADY_PROCESSED`, `SETTLED_ELSEWHERE`, `AMOUNT_BELOW_FEES`, `PAYMENT_TOKEN_GAS_UNSUPPORTED`, `INVALID_GAS_QUOTE`, `INVALID_LINK`, `LINK_EXPIRED`, `LINK_UNAVAILABLE`, `ALREADY_SUBSCRIBED`, `RECIPIENT_SANCTIONED`, `WEBHOOK_SIGNATURE_INVALID`, `WEBHOOK_TOO_OLD`, `REFUND_PAYER_UNSUPPORTED`, `REFUND_RECORDED_ELSEWHERE`, `TRON_NOT_CONFIGURED`, `TRANSPORT_TOO_OLD`, `SETUP_ALREADY_USED` |

The authoritative catalogue with per-code guidance is the
[errors page](https://p2flux.com/docs/errors.html).

## Codes worth knowing

| Code | Meaning |
|---|---|
| `RATE_LIMITED` | Infrastructure protection, refused before any money could move: per-IP and per-subscription on ordinary calls, and per buyer wallet (repeated failed simulations) on transactions whose [network fee is paid in USDC](network-fee-in-usdc.md). Honour `retry_after`. |
| `CONCURRENCY_LIMIT` | Too many simultaneous requests for the same subject. Nothing was spent; repeat the identical call. |
| `PAYMENT_TOKEN_GAS_UNSUPPORTED` | This deployment does not sponsor that token or operation. Fall back to `native` — retrying cannot change a fact about a deployment. Check `capabilities()` before offering the option. |
| `PAYMENT_TOKEN_GAS_QUOTE_EXPIRED` | The quoted network fee is stale. The buyer requotes and signs again; only they can. |
| `INSUFFICIENT_PAYMENT_TOKEN_FOR_GAS` | The wallet cannot cover the price plus the quoted network fee. |
| `GAS_TOO_HIGH`, `GAS_FEE_TOO_HIGH`, `GAS_QUOTE_UNAVAILABLE` | Gas could not be priced, or moved above what the subscription authorized. Nothing was spent; the charge waits for better conditions. |
| `INSUFFICIENT_BALANCE` / `INSUFFICIENT_ALLOWANCE` | The customer must top up, or approve once. The signed authorization is intact in both cases. |
| `PERMISSION_REVOKED`, `SUBSCRIPTION_EXPIRED` | Final. Stop billing. |
| `INVALID_REQUEST`, `INVALID_SUBSCRIPTION`, `TERMS_MISMATCH`, `AMOUNT_OUT_OF_BOUNDS`, `PERIOD_OUT_OF_BOUNDS` | Deterministic. Fix the request; retrying returns the same answer forever. |
| `INTENT_EXPIRED`, `SETUP_TOKEN_EXPIRED`, `REFUND_TOKEN_EXPIRED`, `CANCEL_TOKEN_EXPIRED` | A dead token never becomes valid. Mint a new one; a settlement that already happened stays verifiable. |
| `NETWORK_ERROR` | The SDK's own code for a request that never reached the API. Unknown, not declined — retry. |

## Security

- **`p2s2` is a bearer capability.** Whoever holds it can ask P2Flux to collect the customer's next
  period. It can only ever pay the recipient the customer signed for, so it is not a theft
  primitive — but it is the customer's standing permission, and it belongs server-side only.
- Never log it, never put it in HTML, never put it in a URL. The one protocol-defined exception is
  the hosted checkout's own `#/cancel/`, `#/approve/` and `#/refund/` routes, which take the narrow
  session tokens minted for the purpose — never the capability itself.
- Encrypt it at rest. Redact every P2Flux token prefix from anything you log.
- **Browser messages are claims.** `p2flux.payment.completed` and `p2flux.subscription.created` say
  what a wallet did; only your server's `verifyPayment()` / `status()` / `charge()` decides anything.
- Store the environment with every order, and use the stored one for every later call.
- There is no API authentication in v1: a payment is bound to an exact recipient, amount and period
  by the customer's signature, and the contract refuses a second charge in a period. What that does
  not protect is the service itself, so the API rate-limits per IP and per subscription.

## Next

- [The payment lifecycle](payment-flow.md) · [Recovery](recovery.md)
- [Testing](testing.md) — a canned response per code above
- [Production checklist](production-checklist.md)
