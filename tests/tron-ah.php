<?php

declare(strict_types=1);

/**
 * Backend items A-H (P2F-TRON-COMPLETE-001): duplicates and refund references of a dual order, payment.duplicate,
 * one open refund per payment, final link payments, a direct Tron setup used once (by-setup, redeliver,
 * duplicate_of), and the not-found window. Answers copied from core feat/tron-backend-subs (b2c31a8) tests and
 * docs/openapi.json. The same cases as the JS SDK's test/tron-ah.test.ts.
 *
 *   php tests/tron-ah.php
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

function thrown(callable $work): ?\Throwable
{
    try {
        $work();
    } catch (\Throwable $e) {
        return $e;
    }

    return null;
}

const TRON = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';
define('BASE', '0x' . str_repeat('33', 20));
define('TXID', str_repeat('ab', 32));
define('BASE_TX', '0x' . str_repeat('be', 32));
define('REF', '0x' . str_repeat('11', 32));
define('SUB', '0x' . str_repeat('cd', 32));
define('FIRST', '0x' . str_repeat('ef', 32));

function tok(string $prefix, array $payload = []): string
{
    return $prefix . '.k1.' . rtrim(strtr(base64_encode(json_encode($payload === [] ? new stdClass() : $payload)), '+/', '-_'), '=') . '.' . str_repeat('cd', 32);
}

final class Api
{
    /** @var list<array{url: string, payload: array<string, mixed>}> */
    public array $calls = [];

    public function __construct(private array $answers = [])
    {
    }

    public function __invoke(string $url, array $payload, int $timeout, array $headers = [], string $method = 'POST'): array
    {
        $this->calls[] = ['url' => $url, 'payload' => $payload];
        $path = (string) parse_url($url, PHP_URL_PATH);
        $side = str_starts_with($path, '/tron/') ? 'tron:' : 'base:';
        $bare = (string) preg_replace('~^/tron~', '', $path);

        return $this->answers[$side . $bare] ?? $this->answers[$bare] ?? [200, []];
    }
}

function client(Api $api): P2FluxClient
{
    return new P2FluxClient(['apiUrl' => 'https://api-test.p2flux.com', 'transport' => $api]);
}

const KID = '790901b82a89fe50';
$keys = [KID => 'DXVQdU4IAKXSN-71gmA1dmubPloVhoqUCrKJlYeI47A'];
const T = 1800000000;
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x5a", 32)));
$signed = static fn (string $body): string => 't=' . T . ',kid=' . KID . ',v1=' . rtrim(strtr(base64_encode(sodium_crypto_sign_detached(T . ".{$body}", $secret)), '+/', '-_'), '=');

// --- B/E: verify and recover of a dual order ----------------------------------------------------

$dup = ['network' => 'tron', 'tx_id' => TXID, 'amount' => '10.000000', 'amount_units' => '10000000', 'at' => 1765800000, 'refund_reference' => 'tron:' . TXID];
$dualVerify = ['valid' => true, 'tx_hash' => BASE_TX, 'reference' => REF, 'amount' => '10.000000', 'refund_reference' => 'base:' . BASE_TX, 'duplicates' => [$dup]];
$v = client(new Api(['/v1/payments/verify' => [200, $dualVerify]]))->verifyPayment('p2f1.x', BASE_TX);
check('B: verify of a dual order: refund_reference and duplicates as the API sent them', $v === $dualVerify);
$v = client(new Api(['/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'tx_id' => TXID, 'refund_reference' => 'tron:' . TXID, 'duplicates' => [], 'duplicates_incomplete' => true]]]))->verifyPayment('p2f1.x', TXID);
check('B: other side unreadable: still valid, duplicates_incomplete', $v['valid'] === true && $v['duplicates_incomplete'] === true && $v['duplicates'] === []);

$tintent = tok('p2t2', ['reference' => REF]);
$v = client(new Api(['tron:/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_ALREADY_PROCESSED', 'reason' => 'PAID_ON_OTHER_NETWORK', 'refund_reference' => 'tron:' . TXID]]]))->verifyPayment($tintent, TXID);
check('B: the losing payment: PAYMENT_ALREADY_PROCESSED with its own refund_reference', $v['valid'] === false && $v['code'] === 'PAYMENT_ALREADY_PROCESSED' && $v['refund_reference'] === 'tron:' . TXID && $v['network'] === 'tron');

$r = client(new Api(['/v1/payments/recover' => [200, ['found' => true] + $dualVerify]]))->recoverPayment('p2f1.x');
check('B: recoverPayment (Base) carries duplicates', $r['found'] === true && $r['duplicates'][0]['tx_id'] === TXID && $r['refund_reference'] === 'base:' . BASE_TX);
$r = client(new Api(['tron:/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'tx_id' => TXID, 'refund_reference' => 'tron:' . TXID, 'duplicates' => [['network' => 'base', 'tx_id' => BASE_TX, 'amount' => '10.000000', 'amount_units' => '10000000', 'at' => 2, 'refund_reference' => 'base:' . BASE_TX]]]]]))->recoverPayment($tintent);
check('B: recoverPayment (Tron) carries duplicates', $r['found'] === true && $r['duplicates'][0]['refund_reference'] === 'base:' . BASE_TX);
$plain = ['valid' => true, 'tx_hash' => BASE_TX, 'reference' => REF, 'amount' => '10.00'];
check('B: a Base-only answer is returned exactly as before', client(new Api(['/v1/payments/verify' => [200, $plain]]))->verifyPayment('p2f1.x', BASE_TX) === $plain);

$api = new Api(['/v1/payments' => [200, ['intent' => 'p2f1.x', 'notify_duplicates' => true]], '/v1/links' => [200, ['link' => 'p2l1.x', 'notify_duplicates' => true]], 'tron:/v1/payments' => [200, ['intent' => $tintent, 'notify_duplicates' => true]]]);
$made = client($api)->createPayment(['recipient' => BASE, 'amount' => '10.00', 'tron_recipient' => TRON, 'notify_url' => 'https://shop.example/hook', 'notify_duplicates' => true]);
client($api)->createPaymentLink(['kind' => 'once', 'recipient' => BASE, 'amount' => '10.00', 'tron_recipient' => TRON, 'notify_url' => 'https://shop.example/hook', 'notify_duplicates' => true]);
client($api)->createPayment(['recipient' => TRON, 'amount' => '10', 'notify_duplicates' => true]);
check('E: notify_duplicates passes through on Base payments, links and Tron payments; echo kept', $api->calls[0]['payload']['notify_duplicates'] === true && $api->calls[1]['payload']['notify_duplicates'] === true && str_contains($api->calls[2]['url'], '/tron/v1/payments') && $api->calls[2]['payload']['notify_duplicates'] === true && $made['notify_duplicates'] === true);

// --- B: payment.duplicate is never a payment -------------------------------------------------------

$intent = tok('p2f1', ['reference' => REF]);
$ev = static fn (array $data): array => ['id' => 'e1', 'type' => 'payment.duplicate', 'created_at' => 1, 'data' => $data];
$api = new Api(['/v1/payments/recover' => [200, ['found' => true] + $dualVerify]]);
$r = client($api)->handleNotification($ev(['intent' => $intent, 'reference' => REF, 'network' => 'tron', 'tx_hash' => '0x' . TXID, 'received_units' => '10000000', 'refund_reference' => 'tron:' . TXID, 'paid' => ['network' => 'base', 'tx_hash' => BASE_TX]]), ['reference' => REF]);
check('payment.duplicate: never confirmed, no dedupe key, the duplicate as recover lists it', $r['confirmed'] === false && $r['reason'] === 'DUPLICATE_PAYMENT' && !isset($r['dedupe_key']) && $r['duplicate'] === $dup && $api->calls[0]['payload'] === ['intent' => $intent], json_encode($r));

$r = client(new Api(['tron:/v1/payments/verify' => [200, ['valid' => true, 'network' => 'base', 'tx_hash' => BASE_TX, 'duplicates' => [$dup]]]]))->handleNotification($ev(['intent' => $tintent, 'reference' => REF, 'network' => 'tron', 'tx_id' => TXID]), ['reference' => REF]);
check('payment.duplicate: Tron master event (tx_id) matched', $r['reason'] === 'DUPLICATE_PAYMENT' && $r['duplicate']['tx_id'] === TXID);
$r = client(new Api(['/v1/payments/recover' => [200, ['found' => true, 'valid' => true, 'tx_hash' => BASE_TX, 'duplicates' => []]]]))->handleNotification($ev(['intent' => $intent, 'reference' => REF, 'network' => 'tron', 'tx_hash' => '0x' . TXID]), ['reference' => REF]);
check('payment.duplicate: not listed by the API: NOT_FOUND', $r['confirmed'] === false && $r['reason'] === 'NOT_FOUND' && !isset($r['duplicate']));
$e = thrown(fn () => client(new Api(['/v1/payments/recover' => [200, ['found' => true, 'valid' => true, 'duplicates' => [], 'duplicates_incomplete' => true]]]))->handleNotification($ev(['intent' => $intent, 'reference' => REF, 'network' => 'tron', 'tx_hash' => '0x' . TXID]), ['reference' => REF]));
check('payment.duplicate: list incomplete: thrown RETRY_LATER (5xx, sent again)', $e instanceof P2FluxException && $e->action === 'RETRY_LATER');
$api = new Api();
$r = client($api)->handleNotification($ev(['intent' => $intent, 'reference' => REF, 'tx_hash' => '0x' . TXID]), ['reference' => '0x' . str_repeat('22', 32)]);
check('payment.duplicate: somebody else\'s order: NOT_YOUR_ORDER, no call', $r['reason'] === 'NOT_YOUR_ORDER' && $api->calls === []);
$linkId = '0x' . str_repeat('5a', 16);
$r = client($api)->handleNotification($ev(['link_id' => $linkId, 'network' => 'base', 'tx_hash' => BASE_TX, 'refund_reference' => 'base:' . BASE_TX]), ['link_id' => $linkId]);
check('payment.duplicate of a link: never confirmed, a hint', $r['confirmed'] === false && $r['reason'] === 'DUPLICATE_PAYMENT' && str_contains($r['detail'], 'never fulfil') && $api->calls === []);
$r = client($api)->handleNotification($ev(['link_id' => '0x' . str_repeat('6b', 16), 'tx_hash' => BASE_TX]), ['link_id' => $linkId]);
check('payment.duplicate of another link: NOT_YOUR_ORDER', $r['reason'] === 'NOT_YOUR_ORDER');

// --- A/F: refunds by reference, one open refund ---------------------------------------------------

$ref = 'tron:' . TXID;
$api = new Api([
    '/v1/refunds/prepare' => [200, ['refund_token' => 'p2trefund1.x', 'network' => 'tron', 'refund_reference' => $ref, 'refund_amount_units' => '4000000', 'merchant' => TRON]],
    '/v1/refunds/verify' => [200, ['status' => 'REFUNDED', 'network' => 'tron', 'refund_tx_hash' => '0x' . str_repeat('cd', 32)]],
]);
$p = client($api)->prepareRefund(['intent' => 'p2f1.x', 'refund_reference' => $ref], '4000000');
check('A: a Base intent by refund_reference: sent to Base as given', $api->calls[0]['url'] === 'https://api-test.p2flux.com/v1/refunds/prepare' && $api->calls[0]['payload'] === ['intent' => 'p2f1.x', 'refund_reference' => $ref, 'amount' => '4000000'] && $p['network'] === 'tron' && $p['refund_reference'] === $ref);
$v = client($api)->verifyRefund(['intent' => 'p2f1.x', 'refund_reference' => $ref], '4000000', str_repeat('cd', 32));
check('A: verify by refund_reference: a bare Tron id gets the 0x Base needs', $api->calls[1]['payload'] === ['intent' => 'p2f1.x', 'refund_reference' => $ref, 'refund_amount' => '4000000', 'refund_tx_hash' => '0x' . str_repeat('cd', 32)] && $v['status'] === 'REFUNDED');
client($api)->verifyRefund(['intent' => 'p2f1.x', 'tx_hash' => BASE_TX], '1', str_repeat('ef', 32));
check('A: without a refund_reference the hash is passed as given (as before)', $api->calls[2]['payload']['refund_tx_hash'] === str_repeat('ef', 32));

$api = new Api(['tron:/v1/refunds/prepare' => [200, ['refund_token' => 'p2trefund1.y']]]);
client($api)->prepareRefund(['intent' => $tintent, 'refund_reference' => $ref], '1');
check('A: a Tron intent: its tron: reference is the tx_id', $api->calls[0]['payload'] === ['intent' => $tintent, 'tx_id' => TXID, 'amount' => '1']);
$e = thrown(fn () => client($api)->prepareRefund(['intent' => $tintent, 'refund_reference' => 'base:' . BASE_TX], '1'));
check('A: a Tron intent with a base: reference: refused locally', $e instanceof P2FluxException && $e->status === 'INVALID_REQUEST' && $e->raw['reason'] === 'BASE_ONLY_OPTION' && count($api->calls) === 1);

$open = ['error' => 'REFUND_IN_PROGRESS', 'action' => 'WAIT', 'reason' => 'REFUND_EXECUTING', 'refund_amount_units' => '2000000', 'expires_at' => 1765801000, 'reserved' => true];
$e = thrown(fn () => client(new Api(['/v1/refunds/prepare' => [409, $open]]))->prepareRefund(['intent' => 'p2f1.x', 'tx_hash' => BASE_TX], '3000000'));
check('F: REFUND_IN_PROGRESS is WAIT', $e instanceof P2FluxException && $e->status === 'REFUND_IN_PROGRESS' && $e->action === 'WAIT');
check('F: refundInProgress() reads the open refund', P2FluxClient::refundInProgress($e) === ['reason' => 'REFUND_EXECUTING', 'refund_amount_units' => '2000000', 'expires_at' => 1765801000, 'reserved' => true, 'raw' => $open], json_encode(P2FluxClient::refundInProgress($e)));
check('F: refundInProgress() of anything else is null', P2FluxClient::refundInProgress(new P2FluxException('RPC_ERROR', 'RETRY_LATER', [])) === null && P2FluxClient::refundInProgress(new \RuntimeException('x')) === null);
$sent = ['error' => 'REFUND_IN_PROGRESS', 'action' => 'WAIT', 'reason' => 'REFUND_SENT_UNVERIFIED', 'refund_tx_id' => TXID, 'refund_amount_units' => '1', 'expires_at' => 1, 'reserved' => true, 'reconcile_after' => 5];
$e = thrown(fn () => client(new Api(['tron:/v1/refunds/prepare' => [409, $sent]]))->prepareRefund(['intent' => $tintent, 'tx_hash' => TXID], '2'));
check('F: Tron open refund already sent: its tx and reconcile_after', P2FluxClient::refundInProgress($e) === ['reason' => 'REFUND_SENT_UNVERIFIED', 'refund_amount_units' => '1', 'expires_at' => 1, 'reconcile_after' => 5, 'refund_tx_id' => TXID, 'reserved' => true, 'raw' => $sent]);
$same = new Api(['/v1/refunds/prepare' => [200, ['refund_token' => 'p2r1.same', 'refund_amount_units' => '2000000']]]);
check('F: the same amount again answers the same token', client($same)->prepareRefund(['intent' => 'p2f1.x', 'tx_hash' => BASE_TX], '2000000')['refund_token'] === client($same)->prepareRefund(['intent' => 'p2f1.x', 'tx_hash' => BASE_TX], '2000000')['refund_token']);
$e = thrown(fn () => client(new Api(['tron:/v1/refunds/verify' => [400, ['error' => 'REFUND_TRANSACTION_MISMATCH', 'action' => 'INVALID_REQUEST', 'reason' => 'NOT_A_PREPARED_REFUND', 'prepared_units' => '2000000']]]))->verifyRefund(['intent' => $tintent, 'tx_hash' => TXID], '3000000', str_repeat('cd', 32)));
check('F: REFUND_TRANSACTION_MISMATCH is INVALID_REQUEST with prepared_units', $e instanceof P2FluxException && $e->status === 'REFUND_TRANSACTION_MISMATCH' && $e->action === 'INVALID_REQUEST' && $e->raw['prepared_units'] === '2000000');

// --- C: final link payments --------------------------------------------------------------------------

$st = client(new Api(['/v1/links/status' => [200, ['kind' => 'reusable', 'id' => '0x01', 'payments' => [['network' => 'tron', 'tx_id' => TXID, 'paid_at' => 2, 'final' => true]]]]]))->paymentLinkStatus(['manage' => tok('p2lm1', ['c' => 84532])]);
check('C: a link payment on the other network keeps final', $st['payments'][0]['final'] === true);
$reference = $linkId . str_repeat('01', 16);
$lintent = tok('p2t2', ['reference' => $reference, 'link' => $linkId]);
$paid = ['id' => 'e', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'reference' => $reference, 'link_id' => $linkId, 'intent' => $lintent, 'tx_hash' => '0x' . TXID]];
$r = client(new Api(['tron:/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'tx_id' => TXID, 'reference' => $reference]]]))->handleNotification($paid, ['link_id' => $linkId]);
check('C: a Base link paid on Tron, with its intent: verified and confirmed', $r['confirmed'] === true, json_encode($r));
$e = thrown(fn () => client(new Api(['tron:/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'confirming']]]))->handleNotification($paid, ['link_id' => $linkId]));
check('C: not final yet: never confirmed (thrown, sent again)', $e instanceof P2FluxException);

// --- D/H: a direct Tron setup is used once ------------------------------------------------------------

$setup = tok('p2tsetup1', ['chain' => 3448148188]);
$answer = ['network' => 'tron', 'setup_expires_at' => 100, 'subscribed' => true, 'state' => 'active', 'subscription_id' => FIRST, 'first_charge' => ['tx_id' => TXID, 'tx_hash' => '0x' . TXID], 'duplicates' => [['subscription_id' => SUB, 'state' => 'active', 'duplicate_of' => FIRST]]];
$api = new Api(['tron:/v1/subscriptions/by-setup' => [200, $answer]]);
$r = client($api)->subscriptionBySetup($setup);
check('D: subscriptionBySetup: Tron API, setup only, the answer as sent', $api->calls[0]['url'] === 'https://api-test.p2flux.com/tron/v1/subscriptions/by-setup' && $api->calls[0]['payload'] === ['setup' => $setup] && $r === $answer);
check('D: subscriptionBySetup refuses a non-Tron setup', thrown(fn () => client(new Api())->subscriptionBySetup('p2setup1.x')) instanceof \InvalidArgumentException);

$api = new Api(['tron:/v1/subscriptions/redeliver' => [200, ['network' => 'tron', 'subscription_id' => SUB, 'event_id' => 'evt-1', 'queued' => true]]]);
$r = client($api)->redeliverSubscriptionCreated($setup);
check('D: redeliverSubscriptionCreated: the same event queued', $api->calls[0]['payload'] === ['setup' => $setup] && $r['queued'] === true && $r['event_id'] === 'evt-1');
foreach ([['EXCHANGE_NOT_SELLER', 'MERCHANT_TOKEN_REQUIRED', 403], ['PERMISSION_NOT_FOUND', 'NOT_SUBSCRIBED', 404], ['INVALID_REQUEST', 'NO_NOTIFY_URL', 400]] as [$code, $reason, $status]) {
    $e = thrown(fn () => client(new Api(['tron:/v1/subscriptions/redeliver' => [$status, ['error' => $code, 'action' => 'INVALID_REQUEST', 'reason' => $reason]]]))->redeliverSubscriptionCreated($setup));
    check("D: redeliver refused {$code}/{$reason}", $e instanceof P2FluxException && $e->status === $code && $e->raw['reason'] === $reason);
}
check('D: redeliver refuses a non-Tron setup', thrown(fn () => client(new Api())->redeliverSubscriptionCreated('p2setup1.x')) instanceof \InvalidArgumentException);
$base = 'p2setup2.k1.' . rtrim(strtr(base64_encode(json_encode(['c' => 84532, 'tr' => 'T' . str_repeat('A', 33)])), '+/', '-_'), '=') . '.mac';
$api = new Api(['tron:/v1/subscriptions/by-setup' => [200, ['network' => 'tron', 'setup_expires_at' => 1, 'subscribed' => false, 'state' => 'none']]]);
$r = client($api)->subscriptionBySetup($base);
check('Dual: subscriptionBySetup takes the Base setup token, sent to the Tron API', $api->calls[0]['url'] === 'https://api-test.p2flux.com/tron/v1/subscriptions/by-setup' && $api->calls[0]['payload'] === ['setup' => $base] && $r['state'] === 'none' && $r['network'] === 'tron');
$api = new Api(['tron:/v1/subscriptions/redeliver' => [200, ['network' => 'tron', 'subscription_id' => SUB, 'event_id' => 'evt-2', 'queued' => true]]]);
$r = client($api)->redeliverSubscriptionCreated($base);
check('Dual: redeliverSubscriptionCreated takes the Base setup token, sent to the Tron API', $api->calls[0]['url'] === 'https://api-test.p2flux.com/tron/v1/subscriptions/redeliver' && $api->calls[0]['payload'] === ['setup' => $base] && $r['event_id'] === 'evt-2');

$used = ['error' => 'SETUP_ALREADY_USED', 'action' => 'INVALID_REQUEST', 'reason' => 'SETUP_RESERVED', 'subscription_id' => SUB, 'state' => 'pending', 'retry_after' => 30];
$e = thrown(fn () => client(new Api(['tron:/v1/subscriptions/finalize' => [409, $used]]))->tronPost('/v1/subscriptions/finalize', ['setup' => $setup]));
check('H: SETUP_ALREADY_USED is INVALID_REQUEST with its reason', $e instanceof P2FluxException && $e->status === 'SETUP_ALREADY_USED' && $e->action === 'INVALID_REQUEST' && $e->raw['retry_after'] === 30);
check('H: ACTIONS knows SETUP_ALREADY_USED and REFUND_IN_PROGRESS', P2FluxClient::ACTIONS['SETUP_ALREADY_USED'] === 'INVALID_REQUEST' && P2FluxClient::ACTIONS['REFUND_IN_PROGRESS'] === 'WAIT');

$salt = '0x' . str_repeat('5a', 32);
$cap = tok('p2ts1', ['salt' => $salt, 'amount' => '10000000', 'period' => 2592000]);
$body = json_encode(['id' => 'e2', 'type' => 'subscription.created', 'data' => ['network' => 'tron', 'subscription' => $cap, 'subscription_id' => SUB, 'payer' => TRON, 'recipient' => TRON, 'amount_units' => '10000000', 'period' => 2592000, 'duplicate_of' => strtoupper(FIRST)]]);
$api = new Api();
$r = client($api)->handleSubscriptionCreated($body, $signed($body), ['salt' => $salt, 'keys' => $keys, 'now' => T]);
check('H: subscription.created with duplicate_of: not confirmed, no capability, named', $r['confirmed'] === false && $r['reason'] === 'DUPLICATE_SETUP_USE' && $r['duplicate_of'] === FIRST && $r['subscription_id'] === SUB && $r['payer'] === TRON && $r['network'] === 'tron' && !isset($r['subscription']) && $api->calls === [], json_encode($r));
$r = client($api)->handleSubscriptionCreated($body, $signed($body), ['salt' => '0x' . str_repeat('11', 32), 'keys' => $keys, 'now' => T]);
check('H: somebody else\'s setup is still refused first', $r['reason'] === 'NOT_YOUR_SETUP');

$api = new Api([
    'tron:/v1/charges' => [400, ['error' => 'PERMISSION_REVOKED', 'action' => 'STOP_SUBSCRIPTION', 'reason' => 'DUPLICATE_SETUP_USE', 'subscription_id' => SUB, 'duplicate_of' => FIRST]],
    'tron:/v1/subscriptions/registered' => [200, ['network' => 'tron', 'subscription_id' => SUB, 'state' => 'active', 'subscription' => tok('p2ts1'), 'duplicate_of' => FIRST]],
]);
$c = client($api)->charge(tok('p2ts1'));
check('H: charging a duplicate: STOP_SUBSCRIPTION, reason and duplicateOf', !$c->ok && $c->status === 'PERMISSION_REVOKED' && $c->action === 'STOP_SUBSCRIPTION' && $c->reason === 'DUPLICATE_SETUP_USE' && $c->duplicateOf === FIRST && !$c->retryable, json_encode($c->raw));
check('H: subscriptionRegistered names duplicate_of', client($api)->subscriptionRegistered(['subscription_id' => SUB, 'network' => 'tron'])['duplicate_of'] === FIRST);

// --- senior round 2: Base H and the duplicate evidence (core c1f0460) -------------------------------------------

$api = new Api(['base:/v1/subscriptions/finalize' => [409, ['error' => 'SETUP_ALREADY_USED', 'action' => 'INVALID_REQUEST', 'reason' => 'SETUP_USED_BY_OTHER_WALLET']]]);
$e = thrown(fn () => client($api)->finalizeSubscription('p2setup1.x', BASE, '0x' . str_repeat('11', 65)));
check('Base H: another wallet: SETUP_ALREADY_USED / SETUP_USED_BY_OTHER_WALLET from the Base API', $e instanceof P2FluxException && $e->status === 'SETUP_ALREADY_USED' && $e->action === 'INVALID_REQUEST' && $e->raw['reason'] === 'SETUP_USED_BY_OTHER_WALLET' && $api->calls[0]['url'] === 'https://api-test.p2flux.com/v1/subscriptions/finalize', (string) $e);

$evidence = ['original_subscription_id' => FIRST, 'original_tx_id' => TXID, 'duplicate_tx_id' => str_repeat('cd', 32), 'merchant_received' => '9.800000', 'refund_to' => TRON, 'charges' => 'blocked', 'evidence' => 'complete'];
check('duplicate evidence on registered (passed through)', client(new Api(['tron:/v1/subscriptions/registered' => [200, ['network' => 'tron', 'subscription_id' => SUB, 'state' => 'active', 'duplicate_of' => FIRST, 'duplicate' => $evidence]]]))->subscriptionRegistered(['subscription_id' => SUB, 'network' => 'tron'])['duplicate'] === $evidence);
$cap2 = tok('p2ts1', ['salt' => $salt, 'amount' => '10000000', 'period' => 2592000]);
$body = json_encode(['id' => 'e3', 'type' => 'subscription.created', 'data' => ['network' => 'tron', 'subscription' => $cap2, 'subscription_id' => SUB, 'payer' => TRON, 'duplicate_of' => FIRST, 'duplicate' => $evidence]]);
$r = client(new Api())->handleSubscriptionCreated($body, $signed($body), ['salt' => $salt, 'keys' => $keys, 'now' => T]);
check('duplicate evidence on the created event: not confirmed, evidence returned, no capability', $r['confirmed'] === false && $r['reason'] === 'DUPLICATE_SETUP_USE' && $r['duplicate'] === $evidence && !isset($r['subscription']));

// --- G: the not-found window -----------------------------------------------------------------------------

$v = client(new Api(['tron:/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'none', 'window' => 'not_started', 'start_by' => 1765900000]]]))->verifyPayment($tintent, '');
check('G: not started: window and start_by', $v['window'] === 'not_started' && $v['start_by'] === 1765900000 && !isset($v['expires_at']));
$closed = new Api(['tron:/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'underpaid', 'window' => 'closed', 'expires_at' => 10, 'watch_until' => 20, 'received_units' => '4000000']]]);
$v = client($closed)->verifyPayment($tintent, '');
$r = client($closed)->recoverPayment($tintent);
check('G: closed: expires_at, watch_until, received_units on verify and recover', $v['window'] === 'closed' && $v['watch_until'] === 20 && $v['received_units'] === '4000000' && $r['found'] === false && $r['expires_at'] === 10 && $r['order_status'] === 'underpaid');

// --- Rounds 4/5: PAYMENT_FEE_PENDING, duplicate refund state, Tron payment.paid paid_at -------------------------

$fee = ['valid' => false, 'code' => 'PAYMENT_FEE_PENDING', 'action' => 'WAIT', 'reason' => 'COIN_CHANGE_FEE_NOT_PAID', 'status' => 'possible', 'tx_hash' => BASE_TX];
$v = client(new Api(['/v1/payments/verify' => [200, $fee]]))->verifyPayment('p2f1.x', BASE_TX);
check('R4: PAYMENT_FEE_PENDING returned as sent; the SDK maps it to WAIT', $v === $fee && P2FluxClient::ACTIONS['PAYMENT_FEE_PENDING'] === 'WAIT');
$e = thrown(fn () => client(new Api(['/v1/payments/verify' => [200, $fee]]))->handleNotification(['id' => 'p1', 'type' => 'payment.paid', 'data' => ['intent' => $intent, 'reference' => REF, 'tx_hash' => BASE_TX]], ['reference' => REF]));
check('R4: a payment.paid whose verify says PAYMENT_FEE_PENDING is never confirmed (thrown WAIT, asked again)', $e instanceof P2FluxException && $e->status === 'PAYMENT_FEE_PENDING' && $e->action === 'WAIT');
$refunded = ['valid' => true, 'tx_hash' => BASE_TX, 'duplicates' => [$dup + ['refunded_units' => '10000000', 'refund_state' => 'refunded']]];
$v = client(new Api(['/v1/payments/verify' => [200, $refunded]]))->verifyPayment('p2f1.x', BASE_TX);
check('R5 N5: duplicates keep refunded_units / refund_state', $v['duplicates'][0]['refund_state'] === 'refunded' && $v['duplicates'][0]['refunded_units'] === '10000000');
$linkBase = ['kind' => 'once', 'state' => 'open', 'paid' => true];
$leg = ['network' => 'tron', 'tx_hash' => '0x' . TXID, 'block_number' => '0', 'reference' => REF, 'amount_units' => '10000000', 'timestamp' => 5, 'final' => true];
$s = client(new Api(['/v1/links/status' => [200, $linkBase + ['duplicates' => [$leg + ['refund_needed' => false, 'refunded_units' => '10000000', 'refund_state' => 'refunded'], $leg + ['refund_needed' => true]]]]]))->paymentLinkStatus(['manage' => 'p2lm.x']);
check('R5 N5: link manage view duplicates: refund_needed false once refunded, tx_id filled', $s['duplicates'][0]['refund_needed'] === false && $s['duplicates'][0]['refund_state'] === 'refunded' && $s['duplicates'][0]['tx_id'] === TXID && $s['duplicates'][1]['refund_needed'] === true);
check('R5: a link view without duplicates is unchanged', client(new Api(['/v1/links/status' => [200, $linkBase]]))->paymentLinkStatus(['manage' => 'p2lm.x']) === $linkBase);
$n = P2FluxClient::normalizeWebhookEvent(['id' => 'p2', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'tx_id' => TXID, 'block_number' => '0', 'paid_at' => 1765800000]]);
check('R5 N2: Tron payment.paid keeps paid_at and block_number "0"', $n['paid_at'] === 1765800000 && $n['block_number'] === '0');

echo $failures === 0 ? "\ntron-ah: all checks passed\n" : "\ntron-ah: {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
