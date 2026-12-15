<?php

declare(strict_types=1);

/**
 * Offline tests for the injectable transport and the setup/verify calls, with no API running.
 *
 *   php sdk/php/tests/transport.php
 *
 * smoke.php covers the same client against a real API; this covers the shapes a host application
 * (WordPress, Laravel) exercises when it supplies its own HTTP client.
 */

require __DIR__ . '/../src/P2FluxException.php';
require __DIR__ . '/../src/ChargeResult.php';
require __DIR__ . '/../src/P2FluxClient.php';

use P2Flux\P2FluxClient;
use P2Flux\P2FluxException;

$failures = 0;
function check(string $label, bool $condition, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "  ok    {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL  {$label}  {$detail}\n";
}

/** Records every call and replays canned responses keyed by path suffix. */
final class StubTransport
{
    /** @var array<int, array{url: string, payload: array<string, mixed>, timeout: int}> */
    public array $calls = [];
    /** @var array<string, array{0: int, 1: array<string, mixed>}> */
    private array $responses;

    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function __invoke(string $url, array $payload, int $timeout): array
    {
        $this->calls[] = ['url' => $url, 'payload' => $payload, 'timeout' => $timeout];
        foreach ($this->responses as $suffix => $response) {
            if (str_ends_with($url, $suffix)) {
                return $response;
            }
        }

        return [404, ['error' => 'INVALID_REQUEST', 'action' => 'INVALID_REQUEST']];
    }
}

// --- the transport is used instead of curl, and receives what the caller configured ----

$stub = new StubTransport([
    '/v1/subscriptions' => [200, ['setup_token' => 'p2setup2.k1.body.mac', 'salt' => '12345', 'amount' => '10.000000']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example/', 'timeout' => 7, 'transport' => $stub]);

$setup = $client->createSubscription(['recipient' => '0x' . str_repeat('a', 40), 'amount' => '10.00', 'period' => 2592000]);
check('createSubscription returns the body', $setup['setup_token'] === 'p2setup2.k1.body.mac');
check('setup carries the salt', $setup['salt'] === '12345');
check('trailing slash in apiUrl is normalized', $stub->calls[0]['url'] === 'https://api.example/v1/subscriptions', $stub->calls[0]['url']);
check('terms pass through untouched', $stub->calls[0]['payload']['period'] === 2592000);
check('no customer fields are invented', array_keys($stub->calls[0]['payload']) === ['recipient', 'amount', 'period']);
check('timeout reaches the transport', $stub->calls[0]['timeout'] === 7);

// --- one-time payment: create then verify server-side ---------------------------------

$stub = new StubTransport([
    '/v1/payments/verify' => [200, ['valid' => true, 'tx_hash' => '0xabc', 'reference' => '0xref', 'amount' => '5.000000']],
    '/v1/payments' => [200, ['intent' => 'p2f1.k1.body.mac', 'reference' => '0xref', 'amount' => '5.000000']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);

$intent = $client->createPayment(['recipient' => '0x' . str_repeat('b', 40), 'amount' => '5.00']);
check('createPayment returns an intent', $intent['intent'] === 'p2f1.k1.body.mac');

$verified = $client->verifyPayment($intent['intent'], '0xabc');
check('verifyPayment confirms', $verified['valid'] === true);
check('verify posts intent and tx_hash', $stub->calls[1]['payload'] === ['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc']);

// The settlement receipt is included only when the caller actually has one - an old server that
// does not know the field never sees it, and null/'' mean "verify for real" exactly like absence.
$client->verifyPayment('p2f1.k1.body.mac', '0xabc', 'p2paid1.k1.sealed.mac');
check('a settlement receipt rides in the payload', $stub->calls[2]['payload'] === ['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc', 'settlement_receipt' => 'p2paid1.k1.sealed.mac']);
$client->verifyPayment('p2f1.k1.body.mac', '0xabc', '');
check('an empty receipt is not sent at all', $stub->calls[3]['payload'] === ['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc']);

// A rejected payment is a 200 body, not an exception - the caller must inspect `valid`.
$rejecting = new StubTransport(['/v1/payments/verify' => [200, ['valid' => false, 'code' => 'RECIPIENT_MISMATCH']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $rejecting]);
check('invalid payment does not throw', $client->verifyPayment('p2f1.x', '0xdead')['valid'] === false);

// --- cancellation session never returns the capability --------------------------------

$stub = new StubTransport([
    '/v1/subscriptions/revoke/session' => [200, ['cancel_token' => 'p2cancel1.k1.body.mac', 'expires_at' => 1700000900]],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$session = $client->createCancellationSession('p2s2.k1.payload.mac');
check('cancellation session issues a cancel token', str_starts_with($session['cancel_token'], 'p2cancel1.'));
check('cancel token is not the capability', !str_contains(json_encode($session), 'p2s2.'));

// --- HTTP errors still throw with a stable status -------------------------------------

$failing = new StubTransport(['/v1/subscriptions' => [400, ['error' => 'PERIOD_OUT_OF_BOUNDS', 'action' => 'INVALID_REQUEST']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $failing]);
try {
    $client->createSubscription(['recipient' => '0x' . str_repeat('c', 40), 'amount' => '1.00', 'period' => 1]);
    check('rejected setup throws', false);
} catch (P2FluxException $e) {
    check('rejected setup throws PERIOD_OUT_OF_BOUNDS', $e->status === 'PERIOD_OUT_OF_BOUNDS', $e->status);
    check('exception carries the action', $e->action === 'INVALID_REQUEST', $e->action);
}

// --- a transport that cannot reach the API is a retryable charge outcome, never a throw -

$dead = new P2FluxClient([
    'apiUrl' => 'https://api.example',
    'transport' => function (): array {
        throw new P2FluxException('NETWORK_ERROR', 'RETRY_LATER', []);
    },
]);
$down = $dead->charge('p2s2.k1.payload.mac');
check('transport failure is NETWORK_ERROR', $down->status === 'NETWORK_ERROR', $down->status);
check('transport failure is retryable', $down->retryable);
check('transport failure is not ok', $down->ok === false);

// --- a non-callable transport is rejected at construction -----------------------------

try {
    new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => 'not-a-function']);
    check('non-callable transport rejected', false);
} catch (InvalidArgumentException $e) {
    check('non-callable transport rejected', true);
}

// --- recovering a payment whose transaction hash was lost ------------------------------

$stub = new StubTransport([
    '/v1/payments/recover' => [200, ['found' => true, 'valid' => true, 'tx_hash' => '0xrecovered', 'amount' => '5.000000']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);

$recovered = $client->recoverPayment('p2f1.k1.body.mac');
check('recoverPayment returns the located transaction', $recovered['tx_hash'] === '0xrecovered');
// The intent and nothing else: no hash, no hint, nothing a caller could get wrong.
check('recovery sends only the intent', array_keys($stub->calls[0]['payload']) === ['intent']);

/* Nothing settled is an ANSWER, not an exception - a merchant loop that had to catch an exception
 * to learn "keep waiting" is a loop that eventually writes off a real payment. */
$stub = new StubTransport([
    '/v1/payments/recover' => [200, ['found' => false, 'code' => 'PAYMENT_NOT_FOUND', 'as_of_block' => '45688490']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$pending = $client->recoverPayment('p2f1.k1.body.mac');
check('nothing settled is a result, not an exception', $pending['found'] === false);
check('and it names the block it was true at', $pending['as_of_block'] === '45688490');

// A settlement still confirming keeps its hash - losing it again is what recovery exists to prevent.
$stub = new StubTransport([
    '/v1/payments/recover' => [409, ['found' => true, 'valid' => false, 'code' => 'PAYMENT_CONFIRMING', 'tx_hash' => '0xconfirming']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$confirming = $client->recoverPayment('p2f1.k1.body.mac');
check('a confirming recovery reports its hash', $confirming['tx_hash'] === '0xconfirming');

// A deployment that cannot recover is an operator problem, and must not read as "no payment".
$stub = new StubTransport(['/v1/payments/recover' => [503, ['error' => 'RECOVERY_UNAVAILABLE']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
try {
    $client->recoverPayment('p2f1.k1.body.mac');
    check('an unavailable recovery throws', false);
} catch (P2FluxException $e) {
    check('an unavailable recovery throws', $e->status === 'RECOVERY_UNAVAILABLE');
    check('and maps to a retry', $e->action === 'RETRY_LATER');
}

// --- refunds: a confirming refund is an answer, and dead tokens are permanent ------------

/* 409 as of 2026-08-21, matching PAYMENT_CONFIRMING. It used to be 400, and verifyRefund threw on
 * it regardless - contradicting its own documentation and making a caller catch an exception to
 * learn "wait a moment", which is how a second refund gets sent. */
$stub = new StubTransport([
    '/v1/refunds/verify' => [409, ['error' => 'REFUND_CONFIRMING', 'action' => 'WAIT']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$confirming = $client->verifyRefund(['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc'], '2500000', '0xdef');
check('a confirming refund is returned, not thrown', ($confirming['error'] ?? '') === 'REFUND_CONFIRMING');

// The same code arrived as 400 before the correction; keyed on the code, so both still work.
$stub = new StubTransport(['/v1/refunds/verify' => [400, ['error' => 'REFUND_CONFIRMING']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$legacy = $client->verifyRefund(['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc'], '2500000', '0xdef');
check('an older deployment 400 reads the same', ($legacy['error'] ?? '') === 'REFUND_CONFIRMING');

/* A malformed or expired refund token never becomes valid. These had no ACTIONS entry, so the
 * fallback reported them as RETRY_LATER and a merchant would retry a dead token forever. */
$stub = new StubTransport(['/v1/refunds/verify' => [400, ['error' => 'INVALID_REFUND_TOKEN']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
try {
    $client->verifyRefund(['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc'], '2500000', '0xdef');
    check('a dead refund token throws', false);
} catch (P2FluxException $e) {
    check('a dead refund token throws', $e->status === 'INVALID_REFUND_TOKEN');
    check('and is permanent, not a retry', $e->action === 'INVALID_REQUEST', $e->action);
}

check('recovery codes carry actions too', P2FluxClient::ACTIONS['PAYMENT_NOT_FOUND'] === 'RETRY_LATER');

// --- the four methods that completed V1 parity (2026-08-24) ---------------------------

$stub = new StubTransport([
    '/v1/payments/resolve' => [200, ['recipient' => '0x' . str_repeat('33', 20), 'amount' => '12.500000', 'chain_id' => 8453, 'confirmations_required' => null]],
    '/v1/subscriptions/resolve' => [200, ['amount' => '5.000000', 'period' => 2592000, 'typed_data' => ['primaryType' => 'Authorization'], 'salt' => '424242']],
    '/v1/subscriptions/finalize' => [200, ['subscription' => 'p2s2.k1.body.mac', 'subscription_id' => '0x' . str_repeat('ab', 32), 'amount' => '5.000000', 'period' => 2592000]],
    '/v1/refunds/resolve' => [200, ['chain_id' => 8453, 'merchant' => '0x' . str_repeat('33', 20), 'payer' => '0x' . str_repeat('55', 20), 'amount_units' => '2500000']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);

$resolved = $client->resolvePayment('p2f1.k1.body.mac');
check('resolvePayment posts the intent', $stub->calls[0]['payload'] === ['intent' => 'p2f1.k1.body.mac']);
check('and returns the display terms', $resolved['chain_id'] === 8453 && $resolved['confirmations_required'] === null);

$resolved = $client->resolveSubscription('p2setup2.k1.body.mac');
check('resolveSubscription posts the setup token', $stub->calls[1]['payload'] === ['setup_token' => 'p2setup2.k1.body.mac']);
check('and returns the typed data to sign', ($resolved['typed_data']['primaryType'] ?? '') === 'Authorization');

$finalized = $client->finalizeSubscription('p2setup2.k1.body.mac', '0x' . str_repeat('55', 20), '0x' . str_repeat('cd', 65));
check('finalizeSubscription sends token, payer and signature', $stub->calls[2]['payload'] === [
    'setup_token' => 'p2setup2.k1.body.mac',
    'payer' => '0x' . str_repeat('55', 20),
    'signature' => '0x' . str_repeat('cd', 65),
]);
check('and returns the charge capability', $finalized['subscription'] === 'p2s2.k1.body.mac');

$resolved = $client->resolveRefund('p2refund1.k1.body.mac');
check('resolveRefund posts the refund token', $stub->calls[3]['payload'] === ['refund_token' => 'p2refund1.k1.body.mac']);
check('and returns what it authorizes', $resolved['amount_units'] === '2500000');

$stub = new StubTransport(['/v1/subscriptions/finalize' => [400, ['error' => 'SIGNATURE_VALIDATION_TOO_EXPENSIVE']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
try {
    $client->finalizeSubscription('p2setup2.k1.body.mac', '0x' . str_repeat('55', 20), '0x00');
    check('an unaffordable signature throws', false);
} catch (P2FluxException $e) {
    check('an unaffordable signature throws', $e->status === 'SIGNATURE_VALIDATION_TOO_EXPENSIVE');
    check('and points at the customer, the only one who can fix it', $e->action === 'CUSTOMER_ACTION_REQUIRED', $e->action);
}

// --- coverage the audit found missing --------------------------------------------------

$stub = new StubTransport(['/v1/refunds/prepare' => [200, ['refund_token' => 'p2refund1.k1.body.mac', 'refund_amount_units' => '2500000']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
$prep = $client->prepareRefund(['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc'], '2500000');
check('prepareRefund merges the amount into the original', $stub->calls[0]['payload'] === ['intent' => 'p2f1.k1.body.mac', 'tx_hash' => '0xabc', 'amount' => '2500000']);
check('and hands back the token', $prep['refund_token'] === 'p2refund1.k1.body.mac');

try {
    new P2FluxClient(['apiUrl' => '']);
    check('an empty apiUrl is refused', false);
} catch (\InvalidArgumentException $e) {
    check('an empty apiUrl is refused', true);
}

// --- the parity guard ------------------------------------------------------------------

/* Recovering a recurring settlement. Not found is an ANSWER - there is no catch-up billing, so a
 * period that was never collected is ordinary history - and so is a settlement still confirming. */
$stub = new StubTransport([
    '/v1/charges/recover' => [200, [
        'found' => true,
        'subscription_id' => '0x' . str_repeat('cd', 32),
        'period_index' => 3,
        'tx_hash' => '0xrecovered',
        'amount_units' => '10000000',
    ]],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
$recovered = $client->recoverCharge('p2s2.k1.body.mac', 3);
check('recoverCharge returns the settlement of that exact period', $recovered['tx_hash'] === '0xrecovered');
check('and asks for the period explicitly', $stub->calls[0]['payload'] === ['subscription' => 'p2s2.k1.body.mac', 'period_index' => 3]);

$hinted = $client->recoverCharge('p2s2.k1.body.mac', 3, ['attempted_at' => 1700000000]);
check('a hint rides along when given', ($stub->calls[1]['payload']['hint'] ?? null) === ['attempted_at' => 1700000000]);
$client->recoverCharge('p2s2.k1.body.mac', 3, []);
check('an empty hint is omitted rather than sent', !isset($stub->calls[2]['payload']['hint']));

$stub = new StubTransport(['/v1/charges/recover' => [200, ['found' => false, 'code' => 'PAYMENT_NOT_FOUND', 'as_of_block' => '45688490']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
$missing = $client->recoverCharge('p2s2.k1.body.mac', 5);
check('a period that was skipped is an answer, not an exception', $missing['found'] === false && $missing['code'] === 'PAYMENT_NOT_FOUND');

$stub = new StubTransport(['/v1/charges/recover' => [409, ['found' => true, 'code' => 'PAYMENT_CONFIRMING', 'tx_hash' => '0xconfirming']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
$confirming = $client->recoverCharge('p2s2.k1.body.mac', 3);
check('a settlement still confirming keeps its hash', $confirming['tx_hash'] === '0xconfirming');

$stub = new StubTransport(['/v1/charges/recover' => [503, ['error' => 'RECOVERY_UNAVAILABLE']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
try {
    $client->recoverCharge('p2s2.k1.body.mac', 3);
    check('a deployment that cannot recover throws', false);
} catch (P2FluxException $e) {
    check('a deployment that cannot recover throws', $e->status === 'RECOVERY_UNAVAILABLE' && $e->action === 'RETRY_LATER');
}

/* The allowance-restore session: the narrowest browser-facing token, for a subscription that is
 * still perfectly valid and just needs one approve(). */
$stub = new StubTransport([
    '/v1/allowances/restore/session' => [200, ['approve_token' => 'p2approve1.k1.body.mac', 'expires_at' => 1700000900, 'payer' => '0x' . str_repeat('55', 20)]],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
$session = $client->createAllowanceRestoreSession('p2s2.k1.body.mac');
check('an allowance session is issued for the payer', $session['approve_token'] === 'p2approve1.k1.body.mac');
check('and the response carries no capability', !str_contains(json_encode($session), 'p2s2.'));

/* The checked-in list of every public V1 merchant/server operation, mirrored in the JS SDK
 * (test/parity.test.ts) and in P2Flux/core. A new public endpoint is added to all three lists,
 * and each SDK fails here until it grows the method - an SDK can no longer fall behind silently.
 * Deliberately absent: /health (operational liveness), /metrics and /ready (loopback-only). */
$REQUIRED_OPERATIONS = [
    '/v1/payments',
    '/v1/payments/resolve',
    '/v1/payments/verify',
    '/v1/payments/recover',
    '/v1/subscriptions',
    '/v1/subscriptions/resolve',
    '/v1/subscriptions/finalize',
    '/v1/charges',
    '/v1/charges/recover',
    '/v1/subscriptions/status',
    '/v1/subscriptions/revoke/session',
    '/v1/subscriptions/revoke/prepare',
    '/v1/allowances/revoke/prepare',
    '/v1/allowances/restore/session',
    '/v1/allowances/restore/resolve',
    '/v1/refunds/prepare',
    '/v1/refunds/resolve',
    '/v1/refunds/verify',
    // Paying the network fee in the payment currency.
    '/v1/capabilities',
    '/v1/payments/sponsor',
    '/v1/allowances/restore/submit',
    // Payment links.
    '/v1/links',
    '/v1/links/open',
    '/v1/links/subscribe',
    '/v1/links/status',
    '/v1/links/collect',
    '/v1/links/stop',
    // Webhook delivery history and "retry now".
    '/v1/webhooks/deliveries',
    '/v1/webhooks/redeliver',
    // Proof of a receiving wallet, for limits per wallet.
    '/v1/merchant-token',
    // ECB exchange rates for statements.
    '/v1/rates',
    // Pay from an exchange.
    '/v1/payments/exchange',
    '/v1/payments/exchange/status',
    '/v1/payments/exchange/accept',
    '/v1/exchange/sellers',
    '/v1/exchange/sellers/status',
];

$stub = new StubTransport(['' => [200, ['status' => 'CHARGED', 'valid' => true, 'found' => true]]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.p2flux.example', 'transport' => $stub]);
$hash = '0x' . str_repeat('ab', 32);
$client->createPayment(['recipient' => '0x' . str_repeat('33', 20), 'amount' => '1.00']);
$client->resolvePayment('p2f1.x');
$client->verifyPayment('p2f1.x', $hash);
$client->recoverPayment('p2f1.x');
$client->createSubscription(['recipient' => '0x' . str_repeat('33', 20), 'amount' => '1.00', 'period' => 3600]);
$client->resolveSubscription('p2setup2.x');
$client->finalizeSubscription('p2setup2.x', '0x' . str_repeat('55', 20), '0x00');
$client->charge('p2s2.x');
$client->recoverCharge('p2s2.x', 3);
$client->status('p2s2.x');
$client->createCancellationSession('p2s2.x');
$client->prepareSubscriptionCancellation('p2s2.x');
$client->prepareAllowanceRevocation();
$client->createAllowanceRestoreSession('p2s2.x');
$client->resolveAllowanceRestore('p2approve1.x');
$client->prepareRefund(['intent' => 'p2f1.x', 'tx_hash' => $hash], '1000000');
$client->resolveRefund('p2refund1.x');
$client->verifyRefund(['intent' => 'p2f1.x', 'tx_hash' => $hash], '1000000', $hash);
$client->capabilities();
$client->sponsorPayment('p2f1.x', 'p2gas1.x', '0x' . str_repeat('55', 20), '0x00');
$client->submitAllowanceRestore('p2approve1.x', 'p2gas1.x', '0x00', '0x00');
$client->createPaymentLink(['kind' => 'once', 'recipient' => '0x' . str_repeat('33', 20), 'amount' => '1.00']);
$client->openPaymentLink('p2l1.x');
$client->subscribePaymentLink('p2l1.x', 'p2s2.x');
$client->paymentLinkStatus(['manage' => 'p2lm1.x']);
$client->collectPaymentLink('p2lm1.x', $hash);
$client->stopPaymentLink('p2lm1.x', $hash);
$client->webhookDeliveries(['intent' => 'p2f1.x']);
$client->redeliverWebhook(['manage' => 'p2lm1.x'], 'evt_1');
$client->createMerchantToken(['wallet' => '0x' . str_repeat('33', 20), 'signature' => '0x00', 'issued_at' => 1]);
$client->rates(['from' => '2026-10-01', 'to' => '2026-10-31']);
check('rates sends the range', end($stub->calls)['payload'] === ['from' => '2026-10-01', 'to' => '2026-10-31']);
$client->startExchangePayment('p2f1.x');
check('startExchangePayment sends the intent', end($stub->calls)['payload'] === ['intent' => 'p2f1.x']);
$client->exchangePaymentStatus('p2f1.x');
$client->acceptExchangePayment('p2f1.x', $hash, 3);
check('acceptExchangePayment sends tx_hash and log_index', end($stub->calls)['payload'] === ['intent' => 'p2f1.x', 'tx_hash' => $hash, 'log_index' => 3]);
$client->setExchangeSeller(['wallet' => '0x' . str_repeat('33', 20), 'action' => 'enable', 'issued_at' => 1, 'signature' => '0x00']);
$client->exchangeSellerStatus('0x' . str_repeat('33', 20));
check('exchangeSellerStatus sends the wallet', end($stub->calls)['payload'] === ['wallet' => '0x' . str_repeat('33', 20)]);

$reached = array_values(array_unique(array_map(
    static fn (array $call): string => parse_url($call['url'], PHP_URL_PATH),
    $stub->calls
)));
sort($reached);
$expected = $REQUIRED_OPERATIONS;
sort($expected);
check('every public V1 merchant operation is reachable through the SDK', $reached === $expected,
    'missing: ' . implode(', ', array_diff($expected, $reached)) . ' extra: ' . implode(', ', array_diff($reached, $expected)));

// --- a charge's own merchant_ref; webhook delivery history ---------------------------------

$stub = new StubTransport(['' => [200, ['status' => 'CHARGED', 'merchant_ref' => 'INV-2001', 'events' => [['id' => 'evt_1', 'attempts' => [['at' => 1, 'status' => 0, 'duration_ms' => 10000]], 'next_at' => null]]]]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$charged = $client->charge('p2s2.x', 'INV-2001');
check('a charge sends its own merchant_ref', $stub->calls[0]['payload'] === ['subscription' => 'p2s2.x', 'merchant_ref' => 'INV-2001']);
check('and reads it back', $charged->merchantRef === 'INV-2001');
$client->charge('p2s2.x');
check('without it the request is unchanged', end($stub->calls)['payload'] === ['subscription' => 'p2s2.x']);
check('recoverCharge echoes it', ($client->recoverCharge('p2s2.x', 3)['merchant_ref'] ?? null) === 'INV-2001');
$history = $client->webhookDeliveries(['intent' => 'p2f1.x']);
check('webhookDeliveries posts the intent', end($stub->calls)['payload'] === ['intent' => 'p2f1.x'] && str_ends_with(end($stub->calls)['url'], '/v1/webhooks/deliveries'));
check('and returns the attempts', $history['events'][0]['attempts'][0]['status'] === 0);
$client->redeliverWebhook(['manage' => 'p2lm1.x'], 'evt_1');
check('redeliverWebhook names the event', end($stub->calls)['payload'] === ['manage' => 'p2lm1.x', 'event_id' => 'evt_1'] && str_ends_with(end($stub->calls)['url'], '/v1/webhooks/redeliver'));

// --- higher limits: merchant token and partner key ------------------------------------------

check('exchangeOptInMessage is the exact text the API verifies (same as sdk-js and core)',
    P2FluxClient::exchangeOptInMessage(84532, '0xAbCdEf0000000000000000000000000000000001', 'enable', 1800000000, 'https://API-test.p2flux.com/v1')
    === "P2Flux: enable exchange payments\n\nBuyers may pay this wallet by withdrawing USDC from an exchange. It moves no funds and approves nothing.\n\n"
    . "Wallet: 0xabcdef0000000000000000000000000000000001\nAPI: https://api-test.p2flux.com\nChain ID: 84532\nIssued at: 1800000000");
check('exchangeOptInMessage disable text', str_starts_with(P2FluxClient::exchangeOptInMessage(8453, '0x01', 'disable', 1, 'https://api.p2flux.com'),
    "P2Flux: disable exchange payments\n\nBuyers may no longer pay this wallet from an exchange."));

check('merchantTokenMessage is the exact text the API verifies (same as sdk-js and core)',
    P2FluxClient::merchantTokenMessage(8453, '0xAbCdEf0000000000000000000000000000000001', 1800000000, 'https://API.p2flux.com/')
    === "P2Flux merchant token\n\nThis signature only raises your P2Flux API limits. It moves no funds and approves nothing.\n\n"
    . "Wallet: 0xabcdef0000000000000000000000000000000001\nAPI: https://api.p2flux.com\nChain ID: 8453\nIssued at: 1800000000");
check('merchantTokenMessage names the origin of apiUrl (port kept, path and default port dropped)',
    str_contains(P2FluxClient::merchantTokenMessage(84532, '0x01', 1, 'https://api-test.p2flux.com:8443/v1'), "\nAPI: https://api-test.p2flux.com:8443\n")
    && str_contains(P2FluxClient::merchantTokenMessage(84532, '0x01', 1, 'https://api-test.p2flux.com:443'), "\nAPI: https://api-test.p2flux.com\n"));
$stub = new StubTransport(['' => [200, ['merchant_token' => 'p2m1.k1.x.y', 'wallet' => '0xabc', 'expires_at' => 99]]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$minted = $client->createMerchantToken(['wallet' => '0xabc', 'signature' => '0x01', 'issued_at' => 5]);
check('createMerchantToken posts the proof', $stub->calls[0]['payload'] === ['wallet' => '0xabc', 'signature' => '0x01', 'issued_at' => 5]
    && str_ends_with($stub->calls[0]['url'], '/v1/merchant-token') && $minted['merchant_token'] === 'p2m1.k1.x.y');
check('without the options an old three-argument transport is called as before', !array_key_exists('headers', $stub->calls[0]));
$seenHeaders = null;
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'merchantToken' => 'p2m1.k1.x.y', 'partnerKey' => 'acme.s',
    'transport' => static function (string $url, array $payload, int $timeout, array $headers = []) use (&$seenHeaders): array {
        $seenHeaders = $headers;
        return [200, []];
    }]);
$client->createPayment(['recipient' => '0x' . str_repeat('33', 20), 'amount' => '1.00']);
check('merchantToken / partnerKey reach the transport as headers', $seenHeaders === ['p2flux-merchant-token' => 'p2m1.k1.x.y', 'p2flux-partner-key' => 'acme.s']);

// --- webhooks: a notification is confirmed only by asking the API again ---------------------

$ref = '0x' . str_repeat('12', 32);
$intentFor = static fn (string $r): string => 'p2f1.k1.' . rtrim(strtr(base64_encode(json_encode(['v' => 1, 'reference' => $r])), '+/', '-_'), '=') . '.mac';
$intent = $intentFor($ref);
$event = ['id' => '0x' . str_repeat('99', 32), 'type' => 'payment.paid', 'data' => ['intent' => $intent, 'tx_hash' => '0xabc', 'reference' => $ref]];
$stub = new StubTransport(['/v1/payments/verify' => [200, ['valid' => true, 'tx_hash' => '0xabc', 'reference' => $ref, 'amount' => '10.00']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$ok = $client->handleNotification(json_encode($event), ['reference' => $ref]);
check('handleNotification confirms through verify', $ok['confirmed'] === true && $ok['event_id'] === $event['id']);
check('the dedupe key comes from the verified payment', $ok['dedupe_key'] === "{$ref}:0xabc");
check('without merchant_ref the result has no such key', !array_key_exists('merchant_ref', $ok) && !array_key_exists('reference_salt', $ok));
$salt = '0x' . str_repeat('11', 32);
$mrStub = new StubTransport(['/v1/payments/verify' => [200, ['valid' => true, 'tx_hash' => '0xabc', 'reference' => $ref, 'merchant_ref' => 'INV-1042', 'reference_salt' => $salt]]]);
$mr = (new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $mrStub]))->handleNotification($event, ['reference' => $ref]);
check('a confirmed payment carries merchant_ref and reference_salt from the verdict', ($mr['merchant_ref'] ?? null) === 'INV-1042' && ($mr['reference_salt'] ?? null) === $salt);
$mrStub = new StubTransport(['/v1/payments/verify' => [200, ['valid' => true, 'tx_hash' => '0xabc', 'reference' => $ref, 'merchant_ref' => 'INV-1042', 'merchant_ref_verified' => true, 'reference_salt' => $salt]]]);
$mr = (new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $mrStub]))->handleNotification($event, ['reference' => $ref]);
check('a confirmed payment carries merchant_ref_verified from the verdict', ($mr['merchant_ref_verified'] ?? null) === true);
$vStub = new StubTransport(['' => [200, ['status' => 'CHARGED', 'merchant_ref' => 'INV-2001', 'merchant_ref_verified' => false]]]);
$vCharge = (new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $vStub]))->charge('p2s2.x');
check('a charge reads merchant_ref_verified back as merchantRefVerified', $vCharge->merchantRefVerified === false && $charged->merchantRefVerified === null);
$mrStub = new StubTransport(['/v1/payments' => [200, ['intent' => 'p2f1.x', 'merchant_ref' => 'INV-1042']]]);
(new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $mrStub]))->createPayment(['recipient' => '0x' . str_repeat('33', 20), 'amount' => '1.00', 'merchant_ref' => 'INV-1042']);
check('merchant_ref is passed through on create', ($mrStub->calls[0]['payload']['merchant_ref'] ?? null) === 'INV-1042');
check('a replay with a fresh event id has the same dedupe key', $client->handleNotification(['id' => '0x' . str_repeat('55', 32)] + $event, ['reference' => $ref])['dedupe_key'] === $ok['dedupe_key']);
check('it verifies the intent and hash from the event', $stub->calls[0]['payload'] === ['intent' => $intent, 'tx_hash' => '0xabc']);
$before = count($stub->calls);
check('another order is not confirmed', $client->handleNotification($event, ['reference' => '0x' . str_repeat('34', 32)])['reason'] === 'NOT_YOUR_ORDER');
check('and the API is not even asked', count($stub->calls) === $before);
check('a link payment matches on the link id prefix', $client->handleNotification($event, ['link_id' => substr($ref, 0, 34)])['confirmed'] === true);
check('garbage is MALFORMED, not an exception', $client->handleNotification('{nope', ['reference' => $ref])['reason'] === 'MALFORMED');
$stub = new StubTransport(['/v1/payments/verify' => [200, ['valid' => false, 'code' => 'TERMS_MISMATCH']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
check('a forged event is never confirmed', $client->handleNotification($event, ['reference' => $ref])['reason'] === 'TERMS_MISMATCH');
$stub = new StubTransport(['/v1/payments/verify' => [400, ['error' => 'INVALID_INTENT', 'action' => 'INVALID_REQUEST']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
check('a refused intent is an answer, not an exception', $client->handleNotification($event, ['reference' => $ref])['reason'] === 'INVALID_INTENT');
$swapped = $event;
$swapped['data']['intent'] = $intentFor('0x' . str_repeat('34', 32));
$before = count($stub->calls);
check('an intent for another order is refused locally', $client->handleNotification($swapped, ['reference' => $ref])['reason'] === 'NOT_YOUR_ORDER' && count($stub->calls) === $before);
$stub = new StubTransport(['/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_CONFIRMING']]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$threw = false;
try {
    $client->handleNotification($event, ['reference' => $ref]);
} catch (P2FluxException) {
    $threw = true;
}
check('a payment still confirming throws, so the endpoint answers 5xx', $threw);
$threw = false;
try {
    $client->handleNotification($event, []);
} catch (InvalidArgumentException) {
    $threw = true;
}
check('handleNotification insists on knowing your order', $threw);

$link = '0x' . str_repeat('01', 16);
$sub = '0x' . str_repeat('cd', 32);
$stub = new StubTransport(['/v1/links/status' => [200, ['kind' => 'subscription', 'id' => $link, 'subscribers' => [['subscription_id' => $sub, 'state' => 'active', 'last_period' => 1]]]]]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$charged = ['id' => '0x' . str_repeat('77', 32), 'type' => 'subscription.charged', 'data' => ['link_id' => $link, 'subscription_id' => $sub, 'period_index' => 1]];
$result = $client->handleNotification($charged, ['link_id' => $link, 'manage' => 'p2lm.x']);
check('a subscription charge is confirmed against the manage view', $result['confirmed'] === true && $result['dedupe_key'] === "{$sub}:1");
$charged['data']['period_index'] = 2;
check('a period not yet collected is not confirmed', $client->handleNotification($charged, ['link_id' => $link, 'manage' => 'p2lm.x'])['reason'] === 'NOT_CHARGED');
$charged['data']['period_index'] = 0;
check('an older or skipped period is not confirmed', $client->handleNotification($charged, ['link_id' => $link, 'manage' => 'p2lm.x'])['reason'] === 'NOT_CURRENT');
$updated = ['type' => 'subscription.updated'] + $charged;
$u = $client->handleNotification($updated, ['link_id' => $link, 'manage' => 'p2lm.x']);
check('a state change is confirmed without a dedupe key', $u['confirmed'] === true && !isset($u['dedupe_key']) && $u['subscriber']['state'] === 'active');
$charged['data']['period_index'] = 'x';
check('a period that is not a number is MALFORMED', $client->handleNotification($charged, ['link_id' => $link, 'manage' => 'p2lm.x'])['reason'] === 'MALFORMED');

// --- contracts v2: contract_version passes through, new parameters are sent only when given ---

$stub = new StubTransport([
    '/v1/payments/resolve' => [200, ['contract_version' => 2, 'gas_payment_mode' => 'auto']],
    '/v1/allowances/revoke/prepare' => [200, ['to' => '0x22', 'data' => '0x', 'contract_version' => 2, 'spender' => '0x' . str_repeat('d', 40)]],
    '/v1/payments' => [200, ['intent' => 'p2f1.x', 'contract_version' => 2, 'fees' => ['fee_bps' => 100, 'pending_change' => ['fee_bps' => 80, 'effective_at' => 1900000000]]]],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
$v2 = $client->createPayment(['recipient' => '0x33', 'amount' => '10.00', 'contract_version' => 2, 'gas_payment_mode' => 'auto']);
check('v2: contract_version and auto pass through', $stub->calls[0]['payload'] === ['recipient' => '0x33', 'amount' => '10.00', 'contract_version' => 2, 'gas_payment_mode' => 'auto']);
check('v2: the answer keeps contract_version and fees', $v2['contract_version'] === 2 && $v2['fees']['pending_change']['fee_bps'] === 80);
$client->resolvePayment('p2f1.x', true);
check('v2: resolvePayment sends sponsored only when asked', $stub->calls[1]['payload'] === ['intent' => 'p2f1.x', 'sponsored' => true]);
$client->resolvePayment('p2f1.x');
check('v2: resolvePayment default unchanged', $stub->calls[2]['payload'] === ['intent' => 'p2f1.x']);
$revoke = $client->prepareAllowanceRevocation(2);
check('v2: allowance revoke sends contract_version 2', $stub->calls[3]['payload'] === ['contract_version' => 2] && $revoke['spender'] === '0x' . str_repeat('d', 40));
$client->prepareAllowanceRevocation();
check('v2: allowance revoke default sends nothing', $stub->calls[4]['payload'] === []);

foreach (['SETTLED_ELSEWHERE', 'AMOUNT_BELOW_FEES'] as $code) {
    $client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => new StubTransport(['/v1/payments/resolve' => [409, ['error' => $code]]])]);
    try {
        $client->resolvePayment('p2f1.x');
        check("{$code} throws", false);
    } catch (P2FluxException $e) {
        check("{$code} is not retryable", $e->status === $code && $e->action === 'INVALID_REQUEST', $e->action);
    }
}
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => new StubTransport(['/v1/charges' => [409, ['error' => 'AMOUNT_BELOW_FEES', 'action' => 'INVALID_REQUEST', 'reason' => 'RAISE_PRICE_OR_RESIGN']]])]);
$below = $client->charge('p2s2.k1.payload.mac');
check('AMOUNT_BELOW_FEES on charge is a non-retryable result', $below->status === 'AMOUNT_BELOW_FEES' && !$below->retryable && !$below->ok, $below->status);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => new StubTransport(['/v1/payments/verify' => [200, ['valid' => false, 'code' => 'INVALID_REFERENCE', 'reason' => 'UNRELATED_SETTLEMENT_SAME_REFERENCE']]])]);
check('verify keeps the reason', $client->verifyPayment('p2f1.x', '0xabc')['reason'] === 'UNRELATED_SETTLEMENT_SAME_REFERENCE');

/* A host that supplies its own transport must never need curl at all.
 *
 * Not tidiness: WordPress.org rejects a plugin that calls curl directly, and a plugin vendoring
 * this SDK ships the client without shipping the curl call it will never make. So the client file
 * itself must contain no curl_ call, and the whole surface must work with CurlTransport unloaded -
 * which is exactly the state this test process is in, since it never required that file. */
check('the client file calls no curl function', !str_contains(file_get_contents(__DIR__ . '/../src/P2FluxClient.php'), 'curl_'));
check('and the tests above ran with CurlTransport never loaded', !class_exists('P2Flux\\CurlTransport', false));

// --- P2F-SUB-001: auto_collect, and stop / resume / collection -----------------------------

$stub = new StubTransport([
    '/v1/subscriptions/stop' => [200, ['subscription_id' => '0x' . str_repeat('ab', 32), 'collection' => 'p2flux', 'state' => 'stopped', 'in_flight' => null, 'authorization_revoked' => false]],
    '/v1/subscriptions/resume' => [200, ['state' => 'active']],
    '/v1/subscriptions/collection' => [200, ['state' => 'active']],
    '/v1/subscriptions' => [400, ['error' => 'INVALID_REQUEST', 'reason' => 'AUTO_COLLECT_UNAVAILABLE', 'action' => 'INVALID_REQUEST']],
]);
$client = new P2FluxClient(['apiUrl' => 'https://api.example', 'transport' => $stub]);
try {
    $client->createSubscription(['recipient' => '0x' . str_repeat('a', 40), 'amount' => '10', 'period' => 86400, 'notify_url' => 'https://shop/hook', 'auto_collect' => true]);
    check('a refused auto_collect throws', false);
} catch (P2FluxException $e) {
    check('a refused auto_collect throws with its reason', ($e->raw['reason'] ?? null) === 'AUTO_COLLECT_UNAVAILABLE');
}
check('auto_collect is sent as given, once (never retried without it)', count($stub->calls) === 1 && $stub->calls[0]['payload']['auto_collect'] === true);
$stopped = $client->stopSubscription('p2s2.k1.x.mac', 'period_end');
check('stop posts the token and at', $stub->calls[1]['payload'] === ['subscription' => 'p2s2.k1.x.mac', 'at' => 'period_end']);
check('stop says the authorization is not revoked', $stopped['authorization_revoked'] === false && $stopped['state'] === 'stopped');
$client->resumeSubscription(['subscription_id' => '0x' . str_repeat('ab', 32)]);
check('resume by id', $stub->calls[2]['payload'] === ['subscription_id' => '0x' . str_repeat('ab', 32)] && str_ends_with($stub->calls[2]['url'], '/v1/subscriptions/resume'));
check('collection', $client->subscriptionCollection('p2s2.k1.x.mac')['state'] === 'active');

echo $failures === 0 ? "\nphp sdk transport OK\n" : "\n{$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
