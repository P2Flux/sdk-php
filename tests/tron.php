<?php

declare(strict_types=1);

/**
 * USDT on Tron through the same client: which API each call goes to, the exact wire fields the Tron API
 * (P2Flux/core apps/api-tron at e209537) takes, and the answers read back with Base's keys added. The same
 * cases as the JS SDK's test/tron.test.ts; tests/fixtures/tron holds answers captured from api-test/tron.
 *
 *   php tests/tron.php
 */

require __DIR__ . '/../src/P2FluxException.php';
require __DIR__ . '/../src/ChargeResult.php';
require __DIR__ . '/../src/P2FluxClient.php';

use P2Flux\ChargeResult;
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

/** The P2FluxException $work throws, or null when it returns. */
function thrown(callable $work): ?P2FluxException
{
    try {
        $work();
    } catch (P2FluxException $e) {
        return $e;
    }

    return null;
}

const TRON = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';
const NILE = 3448148188;
define('BASE', '0x' . str_repeat('33', 20));
define('TXID', str_repeat('ab', 32));

/** A token in the API's shape `<prefix>.<kid>.<base64url(json)>.<mac>`; the SDK only reads the json. */
function tok(string $prefix, array $payload = []): string
{
    return $prefix . '.k1.' . rtrim(strtr(base64_encode(json_encode($payload === [] ? new stdClass() : $payload)), '+/', '-_'), '=') . '.' . str_repeat('cd', 32);
}

function payloadOf(string $token): array
{
    return json_decode(base64_decode(strtr(explode('.', $token)[2], '-_', '+/')), true);
}

/** An answer captured from https://api-test.p2flux.com/tron on 15 Dec 2026. */
function fx(string $name): array
{
    $f = json_decode((string) file_get_contents(__DIR__ . "/fixtures/tron/{$name}.json"), true);

    return [$f['status'], $f['body']];
}

/**
 * Answers per path and records every call. A key 'tron:/v1/x' or 'base:/v1/x' answers only that API, a bare
 * '/v1/x' either one; a call to the wrong API gets the default [200, []].
 */
final class Api
{
    /** @var list<array{url: string, payload: array<string, mixed>, method: string}> */
    public array $calls = [];

    public function __construct(private array $answers = [])
    {
    }

    public function __invoke(string $url, array $payload, int $timeout, array $headers = [], string $method = 'POST'): array
    {
        $this->calls[] = ['url' => $url, 'payload' => $payload, 'method' => $method];
        $path = (string) parse_url($url, PHP_URL_PATH);
        $side = str_starts_with($path, '/tron/') ? 'tron:' : 'base:';
        $bare = (string) preg_replace('~^/tron~', '', $path);

        return $this->answers[$side . $bare] ?? $this->answers[$bare] ?? [200, []];
    }

    public function last(): array
    {
        return $this->calls[count($this->calls) - 1];
    }
}

function client(Api $api, string $apiUrl = 'https://api-test.p2flux.com', ?string $tronApiUrl = null): P2FluxClient
{
    return new P2FluxClient(['apiUrl' => $apiUrl, 'transport' => $api] + ($tronApiUrl === null ? [] : ['tronApiUrl' => $tronApiUrl]));
}

const T_API = 'https://api-test.p2flux.com/tron';

// --- routing by recipient -------------------------------------------------------------------

$intent = tok('p2t2', ['reference' => '0x' . str_repeat('11', 32)]);
$api = new Api(['/v1/payments' => [200, ['network' => 'tron', 'intent' => $intent, 'reference' => '0x' . str_repeat('11', 32), 'amount' => '5.000000']]]);
$made = client($api)->createPayment(['recipient' => TRON, 'amount' => '5.00', 'merchant_ref' => 'INV-1']);
check('a T recipient creates on the Tron API', $api->calls[0]['url'] === T_API . '/v1/payments', $api->calls[0]['url']);
check('Tron createPayment sends the terms as given', $api->calls[0]['payload'] === ['recipient' => TRON, 'amount' => '5.00', 'merchant_ref' => 'INV-1']);
check('Tron createPayment answers network tron', $made['network'] === 'tron' && $made['intent'] === $intent);

$api = new Api(['/v1/payments' => [200, ['intent' => 'p2f1.x', 'reference' => '0x1', 'amount' => '5.00', 'tron_recipient' => TRON]]]);
$both = client($api)->createPayment(['recipient' => BASE, 'amount' => '5.00', 'tron_recipient' => TRON]);
check('a Base recipient with tron_recipient stays on Base', $api->calls[0]['url'] === 'https://api-test.p2flux.com/v1/payments');
check('tron_recipient is sent to Base as given', $api->calls[0]['payload'] === ['recipient' => BASE, 'amount' => '5.00', 'tron_recipient' => TRON]);
check('the Base answer is returned untouched (no network key added)', $both === ['intent' => 'p2f1.x', 'reference' => '0x1', 'amount' => '5.00', 'tron_recipient' => TRON]);

// --- where the Tron API is ------------------------------------------------------------------

$api = new Api();
client($api, 'https://api.p2flux.com/')->createPayment(['recipient' => TRON, 'amount' => '1']);
check('api.p2flux.com: the Tron API is /tron on the same host', $api->calls[0]['url'] === 'https://api.p2flux.com/tron/v1/payments', $api->calls[0]['url']);
$api = new Api();
client($api, 'https://pay.shop.example', 'https://tron.shop.example/')->createPayment(['recipient' => TRON, 'amount' => '1']);
check('tronApiUrl is used as given', $api->calls[0]['url'] === 'https://tron.shop.example/v1/payments', $api->calls[0]['url']);
$api = new Api();
$own = client($api, 'https://pay.shop.example');
$e = thrown(fn () => $own->createPayment(['recipient' => TRON, 'amount' => '1']));
check('another apiUrl without tronApiUrl: TRON_NOT_CONFIGURED / INVALID_REQUEST', $e !== null && $e->status === 'TRON_NOT_CONFIGURED' && $e->action === 'INVALID_REQUEST');
$charged = $own->charge(tok('p2ts1'));
check('charge() returns TRON_NOT_CONFIGURED as a result', $charged->status === 'TRON_NOT_CONFIGURED' && $charged->action === 'INVALID_REQUEST' && !$charged->retryable && $charged->network === 'tron');
check('nothing was sent to a guessed host', $api->calls === []);
$own->createPayment(['recipient' => BASE, 'amount' => '1']);
check('Base calls are untouched by it', $api->calls[0]['url'] === 'https://pay.shop.example/v1/payments');
foreach (['https://api-test.p2flux.com.evil.example', 'http://api.p2flux.com', 'https://API.p2flux.com'] as $near) {
    $api = new Api();
    check("no Tron default for {$near}", thrown(fn () => client($api, $near)->createPayment(['recipient' => TRON, 'amount' => '1']))?->status === 'TRON_NOT_CONFIGURED' && $api->calls === []);
}

// --- verify and recover ---------------------------------------------------------------------

$intent = tok('p2t2');
$api = new Api(['/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'status' => 'paid', 'tx_id' => TXID, 'tx_ids' => [TXID], 'reference' => '0x11', 'amount' => '5.000000', 'payer' => TRON, 'paid_at' => 77, 'merchant_ref' => 'INV-1']]]);
$v = client($api)->verifyPayment($intent, '0x' . TXID);
check('Tron verify goes to /tron', $api->calls[0]['url'] === T_API . '/v1/payments/verify');
check('Tron verify sends tx_id without 0x', $api->calls[0]['payload'] === ['intent' => $intent, 'tx_id' => TXID]);
check('Tron verify: Base tx_hash = 0x + tx_id, tx_id as the API gave it', $v['valid'] === true && $v['tx_hash'] === '0x' . TXID && $v['tx_id'] === TXID && $v['network'] === 'tron' && $v['status'] === 'paid');
client($api)->verifyPayment($intent, '');
check('Tron verify without a transaction: the API searches', $api->calls[1]['payload'] === ['intent' => $intent]);
$api = new Api(['/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'late']]]);
$nv = client($api)->verifyPayment($intent, '');
check('Tron not paid is an answer with the order status', $nv['valid'] === false && $nv['code'] === 'PAYMENT_NOT_FOUND' && $nv['status'] === 'late' && $nv['network'] === 'tron');

$api = new Api(['/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'tx_hash' => '0x' . TXID, 'reference' => '0x11']]]);
$dual = client($api)->verifyPayment('p2f1.x', TXID);
check('Base verify of a bare 64-hex id adds the 0x', $api->calls[0]['payload'] === ['intent' => 'p2f1.x', 'tx_hash' => '0x' . TXID]);
check('Base verify of a dual order paid on Tron passes network through', $dual['network'] === 'tron');
client($api)->verifyPayment('p2f1.x', '0xabc');
check('Base verify of any other hash sends it unchanged', $api->calls[1]['payload'] === ['intent' => 'p2f1.x', 'tx_hash' => '0xabc']);

$api = new Api(['tron:/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'tx_id' => TXID, 'amount' => '5.000000']]]);
$r = client($api)->recoverPayment($intent);
check('Tron recover is a verify without a transaction id', $api->calls[0]['url'] === T_API . '/v1/payments/verify' && $api->calls[0]['payload'] === ['intent' => $intent]);
check('Tron recover found', $r['found'] === true && $r['valid'] === true && $r['tx_hash'] === '0x' . TXID && $r['network'] === 'tron');
$api = new Api(['tron:/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'underpaid']]]);
$r = client($api)->recoverPayment($intent);
check('Tron recover not found carries order_status', $r['found'] === false && $r['code'] === 'PAYMENT_NOT_FOUND' && $r['order_status'] === 'underpaid');

// --- subscriptions --------------------------------------------------------------------------

$salt = '0x' . str_repeat('5a', 32);
$setup = tok('p2tsetup1', ['chain' => NILE, 'salt' => $salt, 'amount' => '10000000', 'period' => 2592000]);
$cap = tok('p2ts1', ['salt' => $salt]);
$api = new Api([
    '/v1/subscriptions' => [200, ['network' => 'tron', 'setup' => $setup, 'amount' => '10.000000', 'period' => 2592000, 'expires_at' => 9]],
    'tron:/v1/capabilities' => fx('capabilities'),
    '/v1/charges' => [200, ['status' => 'CHARGED', 'action' => 'SUCCESS', 'network' => 'tron', 'subscription_id' => '0xid', 'period_index' => 1, 'period_start' => '2027-01-01T00:00:00.000Z', 'period_end' => '2027-01-31T00:00:00.000Z', 'next_period_at' => '2027-01-31T00:00:00.000Z', 'tx_id' => TXID, 'amount' => '10.000000', 'net' => '9.800000', 'fee' => '0.150000', 'fixed_fee' => '0.050000', 'gas_reimbursement' => '0.420000']],
    '/v1/subscriptions/status' => [200, ['network' => 'tron', 'subscription_id' => '0xid', 'recipient' => TRON, 'period' => 2592000, 'revoked' => false, 'ended' => false, 'current_period' => 2, 'last_charged_period' => 2, 'due' => false, 'next_charge_at' => 1800000000, 'allowance_ok' => true, 'balance_ok' => false]],
    '/v1/subscriptions/registered' => [200, ['network' => 'tron', 'subscription_id' => '0xid', 'state' => 'active', 'subscription' => $cap, 'next_charge_at' => 5]],
]);
$client = client($api);
$s = $client->createSubscription(['recipient' => TRON, 'amount' => '10', 'period' => 2592000, 'notify_url' => 'https://s.example/h']);
check('Tron createSubscription goes to /tron with the terms as given', $api->calls[0]['url'] === T_API . '/v1/subscriptions' && $api->calls[0]['payload'] === ['recipient' => TRON, 'amount' => '10', 'period' => 2592000, 'notify_url' => 'https://s.example/h']);
check('Tron setup: setup_token, salt and chain_id from the setup', $s['setup_token'] === $setup && $s['salt'] === $salt && $s['chain_id'] === NILE && $s['setup'] === $setup && $s['network'] === 'tron');
check('Tron setup: contract from Tron capabilities, asked with GET', $s['contract'] === 'TUWgPz7ccfBYyP6pEKx8AUFuXNbSm5sYkK' && $api->calls[1]['url'] === T_API . '/v1/capabilities' && $api->calls[1]['method'] === 'GET');
$client->createSubscription(['recipient' => TRON, 'amount' => '10', 'period' => 2592000]);
check('the contract is asked once per client', count(array_filter($api->calls, static fn (array $c): bool => str_ends_with($c['url'], '/capabilities'))) === 1);
check('the hosted checkout opens a Tron setup on the same route', $client->checkoutLink('subscribe', $s['setup_token']) === 'https://pay-test.p2flux.com/#/subscribe/' . rawurlencode($setup));

$c = $client->charge($cap);
check('Tron charge goes to /tron with the capability only', $api->last()['url'] === T_API . '/v1/charges' && $api->last()['payload'] === ['subscription' => $cap]);
check('Tron charge reads into ChargeResult', $c->ok && $c->status === 'CHARGED' && $c->txHash === '0x' . TXID && $c->txId === TXID && $c->network === 'tron' && $c->periodIndex === 1);
check('Tron charge: net, fee, fixed fee, gas and period', [$c->net, $c->fee, $c->fixedFee, $c->gasReimbursement, $c->periodStart, $c->periodEnd] === ['9.800000', '0.150000', '0.050000', '0.420000', '2027-01-01T00:00:00.000Z', '2027-01-31T00:00:00.000Z']);

$st = $client->status($cap);
check('Tron status goes to /tron', $api->last()['url'] === T_API . '/v1/subscriptions/status');
check('Tron status: Base keys from the Tron numbers', $st['active'] === true && $st['due'] === false && $st['charged_this_period'] === true && $st['period_index'] === 2 && $st['allowance_ok'] === true && $st['allowance_unlimited'] === false && $st['network'] === 'tron');
check('Tron status: next_period_at and the current period bounds', $st['next_period_at'] === gmdate('Y-m-d\TH:i:s.000\Z', 1800000000)
    && $st['period_start'] === gmdate('Y-m-d\TH:i:s.000\Z', 1800000000 - 2592000) && $st['period_end'] === gmdate('Y-m-d\TH:i:s.000\Z', 1800000000));
$fresh = (new ReflectionMethod(P2FluxClient::class, 'tronStatus'))->invoke(null, ['current_period' => -1, 'last_charged_period' => -1, 'period' => 60, 'next_charge_at' => 100]);
check('Tron status before the first period: no bounds, nothing charged', $fresh['period_index'] === null && $fresh['period_start'] === null && $fresh['charged_this_period'] === false);

$reg = $client->subscriptionRegistered(['subscription_id' => '0xid', 'network' => 'tron']);
check('subscriptionRegistered asks the Tron API by id', $api->last()['url'] === T_API . '/v1/subscriptions/registered' && $api->last()['payload'] === ['subscription_id' => '0xid']);
check('subscriptionRegistered answers the capability', $reg['state'] === 'active' && $reg['subscription'] === $cap && $reg['network'] === 'tron');
try {
    $client->subscriptionRegistered(['subscription_id' => '0xid', 'network' => 'base']);
    check('subscriptionRegistered refuses another network', false);
} catch (InvalidArgumentException) {
    check('subscriptionRegistered refuses another network', true);
}

$api = new Api(['/v1/charges' => [503, ['error' => 'NETWORK_FEE_HIGH', 'action' => 'RETRY_LATER']]]);
$r = client($api)->charge(tok('p2ts1'));
check('a Tron charge refusal is a result with its action', !$r->ok && $r->status === 'NETWORK_FEE_HIGH' && $r->action === 'RETRY_LATER' && $r->retryable && $r->network === 'tron');
$down = new P2FluxClient(['apiUrl' => 'https://api-test.p2flux.com', 'transport' => static function (): array {
    throw new P2FluxException('NETWORK_ERROR', 'RETRY_LATER', ['detail' => 'down']);
}]);
$r = $down->charge(tok('p2ts1'));
check('an unreachable Tron API is NETWORK_ERROR, as on Base', $r->status === 'NETWORK_ERROR' && $r->retryable && ($r->raw['detail'] ?? '') === 'down');
$api = new Api(['/v1/x' => [409, ['error' => 'SOMETHING_NEW', 'action' => 'CUSTOMER_ACTION_REQUIRED']]]);
$e = thrown(fn () => client($api)->tronPost('/v1/x', ['a' => 1]));
check('tronPost: a code the SDK lacks keeps the Tron API action', $e !== null && $e->status === 'SOMETHING_NEW' && $e->action === 'CUSTOMER_ACTION_REQUIRED' && $api->calls[0]['url'] === T_API . '/v1/x' && $api->calls[0]['payload'] === ['a' => 1]);

// --- payment links --------------------------------------------------------------------------

$tronLink = tok('p2l1', ['c' => NILE, 'k' => 'o']);
$tronManage = tok('p2lm1', ['c' => NILE, 'k' => 'o']);
$api = new Api([
    '/v1/links' => [200, ['network' => 'tron', 'kind' => 'once', 'id' => '0x01', 'chain_id' => NILE, 'link' => $tronLink, 'manage' => $tronManage]],
    '/v1/links/status' => [200, ['network' => 'tron', 'kind' => 'once', 'id' => '0x01', 'chain_id' => NILE, 'state' => 'open', 'paid' => true, 'payment' => ['tx_id' => TXID, 'payer' => TRON, 'paid_units' => '5000000', 'paid_at' => 3, 'reference' => '0x11']]],
]);
$client = client($api);
$link = $client->createPaymentLink(['kind' => 'once', 'recipient' => TRON, 'amount' => '5.00']);
check('a T recipient creates the link on Tron', $api->calls[0]['url'] === T_API . '/v1/links' && $api->calls[0]['payload'] === ['kind' => 'once', 'recipient' => TRON, 'amount' => '5.00'] && $link['network'] === 'tron');
check('the hosted checkout opens a Tron link on the same route', $client->checkoutLink('link', $link['link']) === 'https://pay-test.p2flux.com/#/link/' . rawurlencode($tronLink));
$st = $client->paymentLinkStatus(['manage' => $tronManage]);
check('a Tron manage token reads status from /tron', $api->last()['url'] === T_API . '/v1/links/status');
check('a Tron link payment gets Base keys too', $st['payment']['tx_hash'] === '0x' . TXID && $st['payment']['tx_id'] === TXID && $st['payment']['amount_units'] === '5000000' && $st['payment']['timestamp'] === 3);
$client->collectPaymentLink($tronManage, '0xid');
$client->stopPaymentLink($tronManage, '0xid');
check('collect and stop of a Tron link go to /tron', array_map(static fn (array $c): string => $c['url'], array_slice($api->calls, -2)) === [T_API . '/v1/links/collect', T_API . '/v1/links/stop']);
$client->paymentLinkStatus(['manage' => tok('p2lm1', ['c' => 8453, 'k' => 'o'])]);
check('a Base manage token stays on Base', $api->last()['url'] === 'https://api-test.p2flux.com/v1/links/status');
$api = new Api(['/v1/links/status' => [200, ['kind' => 'once', 'chain_id' => 84532, 'payments' => [['network' => 'base', 'tx_id' => '0x' . TXID, 'paid_at' => 1], ['network' => 'tron', 'tx_id' => TXID, 'paid_at' => 2], ['tx_hash' => '0x' . str_repeat('1', 64), 'amount_units' => '1', 'timestamp' => 5]]]]]);
$st = client($api)->paymentLinkStatus(['manage' => tok('p2lm1', ['c' => 84532])]);
check('a dual link: the Base leg keeps its 0x id, the Tron leg gets one', $st['payments'][0]['tx_hash'] === '0x' . TXID && $st['payments'][0]['tx_id'] === '0x' . TXID && $st['payments'][1]['tx_hash'] === '0x' . TXID && $st['payments'][1]['tx_id'] === TXID);
check('a Base payment of a Base link is untouched', $st['payments'][2] === ['tx_hash' => '0x' . str_repeat('1', 64), 'amount_units' => '1', 'timestamp' => 5]);
$api = new Api(['/v1/links' => [200, ['kind' => 'once', 'chain_id' => 8453, 'tron_recipient' => TRON]]]);
client($api)->createPaymentLink(['kind' => 'once', 'recipient' => BASE, 'amount' => '5.00', 'tron_recipient' => TRON]);
check('a dual link is created on Base with tron_recipient', $api->calls[0]['url'] === 'https://api-test.p2flux.com/v1/links' && $api->calls[0]['payload'] === ['kind' => 'once', 'recipient' => BASE, 'amount' => '5.00', 'tron_recipient' => TRON]);

// --- refunds --------------------------------------------------------------------------------

$intent = tok('p2t2');
$api = new Api([
    '/v1/refunds/prepare' => [200, ['network' => 'tron', 'refund_token' => 'p2trefund1.x', 'chain_id' => NILE, 'refunded_units' => '0', 'transfer' => ['from' => TRON, 'to' => 'TPayer', 'amount_units' => '5000000']]],
    '/v1/refunds/verify' => [200, ['network' => 'tron', 'status' => 'CONFIRMING', 'state' => 'confirming', 'refund_tx_id' => str_repeat('ef', 32), 'retry_after' => 10]],
]);
$client = client($api);
$prep = $client->prepareRefund(['intent' => $intent, 'tx_hash' => '0x' . TXID], '5000000');
check('Tron prepareRefund: intent, tx_id without 0x, amount', $api->calls[0]['url'] === T_API . '/v1/refunds/prepare' && $api->calls[0]['payload'] === ['intent' => $intent, 'tx_id' => TXID, 'amount' => '5000000']);
check('Tron prepareRefund answers the transfer to sign', $prep['transfer']['to'] === 'TPayer' && $prep['network'] === 'tron');
$v = $client->verifyRefund(['intent' => $intent, 'tx_hash' => TXID], '5000000', '0x' . str_repeat('ef', 32));
check('Tron verifyRefund: refund_tx_id without 0x', $api->calls[1]['payload'] === ['intent' => $intent, 'tx_id' => TXID, 'refund_amount' => '5000000', 'refund_tx_id' => str_repeat('ef', 32)]);
check('Tron CONFIRMING is REFUND_CONFIRMING / WAIT, not an exception', $v['status'] === 'REFUND_CONFIRMING' && $v['action'] === 'WAIT' && $v['refund_tx_hash'] === '0x' . str_repeat('ef', 32));
$manage = tok('p2lm1', ['c' => NILE]);
$api = new Api(['/v1/refunds/verify' => [200, ['network' => 'tron', 'status' => 'REFUNDED', 'refund_tx_id' => str_repeat('ef', 32), 'refund_amount' => '5.000000', 'refunded_units' => '5000000', 'refund_state' => 'refunded']]]);
$r = client($api)->verifyRefund(['manage' => $manage, 'tx_hash' => TXID], '5000000', str_repeat('ef', 32));
check('a Tron link payment refunds by its manage token', $api->calls[0]['url'] === T_API . '/v1/refunds/verify' && $api->calls[0]['payload'] === ['manage' => $manage, 'tx_id' => TXID, 'refund_amount' => '5000000', 'refund_tx_id' => str_repeat('ef', 32)] && $r['status'] === 'REFUNDED');
$api = new Api(['/v1/refunds/prepare' => [403, ['error' => 'EXCHANGE_NOT_SELLER', 'action' => 'INVALID_REQUEST', 'reason' => 'MERCHANT_TOKEN_REQUIRED']]]);
$e = thrown(fn () => client($api)->prepareRefund(['intent' => $intent, 'tx_hash' => TXID], '1'));
check('a Tron refund without a merchant token throws the API code', $e !== null && $e->status === 'EXCHANGE_NOT_SELLER' && $e->action === 'INVALID_REQUEST');
$api = new Api(['/v1/refunds/verify' => [400, ['error' => 'REFUND_TRANSACTION_MISMATCH', 'action' => 'INVALID_REQUEST']]]);
$e = thrown(fn () => client($api)->verifyRefund(['intent' => $intent, 'tx_hash' => TXID], '1', TXID));
check('a Tron refund verify error throws', $e !== null && $e->status === 'REFUND_TRANSACTION_MISMATCH');

// --- webhook history, merchant token, capabilities -------------------------------------------

$api = new Api([
    '/v1/merchant-token' => [200, ['network' => 'tron', 'merchant_token' => 'p2m1.x', 'wallet' => TRON, 'expires_at' => 5]],
    'tron:/v1/capabilities' => fx('capabilities'),
]);
$client = client($api);
$client->webhookDeliveries(['intent' => $intent]);
$client->redeliverWebhook(['intent' => $intent], '0xe');
$t = $client->createMerchantToken(['wallet' => TRON, 'signature' => '0x01', 'issued_at' => 5]);
$caps = $client->capabilities('tron');
check('webhook history, merchant token and capabilities go to /tron', array_map(static fn (array $c): array => [str_replace('https://api-test.p2flux.com', '', $c['url']), $c['method']], $api->calls) === [
    ['/tron/v1/webhooks/deliveries', 'POST'], ['/tron/v1/webhooks/redeliver', 'POST'], ['/tron/v1/merchant-token', 'POST'], ['/tron/v1/capabilities', 'GET'],
]);
check('redeliver sends the event id', $api->calls[1]['payload'] === ['intent' => $intent, 'event_id' => '0xe']);
check('the Tron merchant token comes back', $t['merchant_token'] === 'p2m1.x');
check('Tron capabilities: supported, chain id, signing keys', $caps['supported'] === true && $caps['chain_id'] === NILE && $caps['webhook_signing_keys'][0]['kid'] === '66b5468aae90baba');
check('Tron capabilities: one token in the Base shape', $caps['tokens'] === [[
    'address' => '', 'symbol' => 'USDT', 'decimals' => 6, 'gas_payment_modes' => ['native'], 'fixed_network_fee_units' => '0',
    'operations' => ['one_time_payment' => true, 'subscription' => true, 'refund' => true, 'coin_change' => true, 'gasfree' => true],
    'sponsor_contracts' => [], 'zero_native_revoke' => false,
]]);
check('tronMerchantTokenMessage: the core text, base58 address as is', P2FluxClient::tronMerchantTokenMessage(NILE, TRON, 1700000000, 'https://api-test.p2flux.com/tron')
    === "P2Flux merchant token\n\nThis signature only raises your P2Flux API limits. It moves no funds and approves nothing.\n\nWallet: " . TRON . "\nAPI: https://api-test.p2flux.com\nChain ID: " . NILE . "\nIssued at: 1700000000");

// --- normalizeWebhookEvent ------------------------------------------------------------------

check('normalizeWebhookEvent: a Tron event', P2FluxClient::normalizeWebhookEvent(['id' => 'e', 'created_at' => 7, 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'tx_id' => TXID, 'reference' => '0x1']])
    == ['type' => 'payment.paid', 'network' => 'tron', 'tx_id' => TXID, 'event_id' => 'e', 'event_created_at' => 7, 'reference' => '0x1']);
check('normalizeWebhookEvent: a Base event', P2FluxClient::normalizeWebhookEvent(['type' => 'payment.paid', 'data' => ['tx_hash' => '0xab']])
    == ['type' => 'payment.paid', 'network' => 'base', 'tx_id' => '0xab', 'tx_hash' => '0xab']);
check('normalizeWebhookEvent: a Base answer about a Tron payment gives the Tron id', P2FluxClient::normalizeWebhookEvent(['type' => 'payment.paid', 'data' => ['network' => 'tron', 'tx_hash' => '0x' . TXID]])['tx_id'] === TXID);
check('normalizeWebhookEvent: nothing in, defaults out', P2FluxClient::normalizeWebhookEvent([]) === ['type' => '', 'network' => 'base']);
check('normalizeWebhookEvent: the event id wins over a data key of that name', P2FluxClient::normalizeWebhookEvent(['id' => 'real', 'data' => ['event_id' => 'forged', 'network' => 'evil']])['event_id'] === 'real'
    && P2FluxClient::normalizeWebhookEvent(['data' => ['network' => 'evil']])['network'] === 'base');

// --- signed events (the API's test vector key, as in webhook-signature.php) -------------------

const KID = '790901b82a89fe50';
$keys = [KID => 'DXVQdU4IAKXSN-71gmA1dmubPloVhoqUCrKJlYeI47A'];
const T = 1800000000;
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x5a", 32)));
$signed = static fn (string $body): string => 't=' . T . ',kid=' . KID . ',v1=' . rtrim(strtr(base64_encode(sodium_crypto_sign_detached(T . ".{$body}", $secret)), '+/', '-_'), '=');

$capOf = static fn (string $salt): string => tok('p2ts1', ['salt' => $salt, 'amount' => '10000000', 'period' => 2592000]);
$created = static fn (string $subscription): string => json_encode(['id' => '0x' . str_repeat('77', 32), 'type' => 'subscription.created', 'data' => ['network' => 'tron', 'subscription' => $subscription, 'subscription_id' => '0x' . str_repeat('CD', 32), 'payer' => TRON, 'recipient' => TRON, 'amount_units' => '10000000', 'period' => 2592000]]);
$api = new Api(['/v1/subscriptions/status' => [200, ['network' => 'tron', 'subscription_id' => '0xcd', 'recipient' => TRON]]]);
$client = client($api);
$body = $created($capOf($salt));
$r = $client->handleSubscriptionCreated($body, $signed($body), ['salt' => $salt, 'recipient' => TRON, 'amount_units' => '10000000', 'period' => 2592000, 'keys' => $keys, 'now' => T]);
check('a Tron subscription.created is confirmed by the salt inside its capability', $r['confirmed'] === true, json_encode($r));
check('the Tron result: capability, case-kept payer, network, dedupe on the id', ($r['subscription'] ?? '') === $capOf($salt) && ($r['payer'] ?? '') === TRON && ($r['network'] ?? '') === 'tron' && ($r['dedupe_key'] ?? '') === '0x' . str_repeat('cd', 32));
check('the capability was checked by the Tron API', $api->calls[0]['url'] === T_API . '/v1/subscriptions/status');
$other = $created($capOf('0x' . str_repeat('11', 32)));
check("somebody else's Tron setup: NOT_YOUR_SETUP, no API call", $client->handleSubscriptionCreated($other, $signed($other), ['salt' => $salt, 'keys' => $keys, 'now' => T])['reason'] === 'NOT_YOUR_SETUP' && count($api->calls) === 1);
check('a Tron setup with other terms: TERMS_MISMATCH', $client->handleSubscriptionCreated($body, $signed($body), ['salt' => $salt, 'amount_units' => '1', 'keys' => $keys, 'now' => T])['reason'] === 'TERMS_MISMATCH');
check('the hex salt in any case matches', $client->handleSubscriptionCreated($body, $signed($body), ['salt' => '0x' . strtoupper(substr($salt, 2)), 'keys' => $keys, 'now' => T])['confirmed'] === true);
$api = new Api(['/v1/subscriptions/status' => [400, ['error' => 'INVALID_SUBSCRIPTION', 'action' => 'INVALID_REQUEST']]]);
check('a capability the Tron API refuses is not confirmed', client($api)->handleSubscriptionCreated($body, $signed($body), ['salt' => $salt, 'keys' => $keys, 'now' => T])['reason'] === 'INVALID_SUBSCRIPTION');

$baseEvent = json_encode(['id' => 'e', 'type' => 'subscription.created', 'data' => ['subscription' => 'p2s2.k1.abc.mac', 'subscription_id' => '0x' . str_repeat('cd', 32), 'salt' => '1']]);
foreach (['a Base event' => [$baseEvent, $signed($baseEvent)], 'a body that is not JSON' => ['not json', 'x']] as $label => [$raw, $sig]) {
    $api = new Api();
    try {
        client($api)->handleSubscriptionCreated($raw, $sig, ['salt' => $salt, 'keys' => $keys, 'now' => T]);
        check("a hex salt with {$label} throws as before", false);
    } catch (InvalidArgumentException) {
        check("a hex salt with {$label} throws as before", $api->calls === []);
    }
}

// --- handleNotification ---------------------------------------------------------------------

$reference = '0x' . str_repeat('11', 32);
$intent = tok('p2t2', ['reference' => $reference]);
$api = new Api(['/v1/payments/verify' => [200, ['valid' => true, 'network' => 'tron', 'status' => 'paid', 'tx_id' => TXID, 'reference' => $reference]]]);
$r = client($api)->handleNotification(['id' => 'e', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $intent, 'reference' => $reference, 'tx_id' => TXID]], ['reference' => $reference]);
check('a Tron payment.paid (tx_id) is confirmed through the Tron verify', $r['confirmed'] === true && $r['dedupe_key'] === "{$reference}:0x" . TXID, json_encode($r));
check('the Tron verify got the bare tx_id', $api->calls[0]['url'] === T_API . '/v1/payments/verify' && $api->calls[0]['payload'] === ['intent' => $intent, 'tx_id' => TXID]);

[, $opened] = fx('link-open');
$linkIntent = $opened['intent'];
$linkReference = $opened['reference'];
$linkId = $opened['id'];
check('the captured Tron link intent names its link, with a random reference', payloadOf($linkIntent)['link'] === $linkId && !str_starts_with($linkReference, $linkId));
$verify = ['valid' => true, 'network' => 'tron', 'status' => 'paid', 'tx_id' => TXID, 'tx_ids' => [TXID], 'reference' => $linkReference, 'amount' => '5.000000'];
$note = ['id' => 'e', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $linkIntent, 'reference' => $linkReference, 'tx_id' => TXID, 'link' => $linkId]];
$api = new Api(['tron:/v1/payments/verify' => [200, $verify]]);
$r = client($api)->handleNotification($note, ['link_id' => $linkId]);
check('link_id: a Tron link payment is matched by the link id inside its intent', $r['confirmed'] === true && $api->calls[0]['url'] === T_API . '/v1/payments/verify', json_encode($r));
$r = client($api)->handleNotification($note, ['link_id' => '0x' . str_repeat('00', 16)]);
check('another link id: NOT_YOUR_ORDER without an API call', $r['confirmed'] === false && $r['reason'] === 'NOT_YOUR_ORDER' && count($api->calls) === 1);
$api = new Api(['tron:/v1/payments/verify' => [200, ['reference' => '0x' . str_repeat('22', 32)] + $verify]]);
$r = client($api)->handleNotification($note, ['link_id' => $linkId]);
check('the verified intent names another reference: not trusted', $r['confirmed'] === false && $r['reason'] === 'NOT_YOUR_ORDER');
$moved = $note;
$moved['data']['reference'] = '0x' . str_repeat('22', 32);
$api = new Api(['tron:/v1/payments/verify' => [200, $verify]]);
$r = client($api)->handleNotification($moved, ['link_id' => $linkId]);
check("an event whose reference is not its intent's: NOT_YOUR_ORDER, no call", $r['reason'] === 'NOT_YOUR_ORDER' && $api->calls === []);
$api = new Api(['tron:/v1/payments/verify' => [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => 'underpaid']]]);
$e = thrown(fn () => client($api)->handleNotification($note, ['link_id' => $linkId]));
check('a Tron payment not paid in full yet throws (answer 5xx, it comes again)', $e !== null && $e->status === 'PAYMENT_NOT_FOUND' && $e->action === 'RETRY_LATER');

// --- Base-only options on Tron, refused before any request ----------------------------------

$api = new Api();
$client = client($api);
$refused = static function (callable $work, array $names): bool {
    $e = thrown($work);

    return $e !== null && $e->status === 'INVALID_REQUEST' && $e->action === 'INVALID_REQUEST' && ($e->raw['reason'] ?? '') === 'BASE_ONLY_OPTION'
        && $e->raw['options'] === $names && str_contains((string) $e->raw['detail'], $names[0]);
};
check('createPayment: Base-only options', $refused(fn () => $client->createPayment(['recipient' => TRON, 'amount' => '1', 'gas_payment_mode' => 'payment_token', 'contract_version' => 2, 'private_payment' => 'hinkal', 'exchange' => true]), ['gas_payment_mode', 'contract_version', 'private_payment', 'exchange']));
check('createPayment: confirmation, tron_recipient', $refused(fn () => $client->createPayment(['recipient' => TRON, 'amount' => '1', 'confirmation' => 'fast', 'tron_recipient' => TRON]), ['confirmation', 'tron_recipient']));
check('createSubscription: allowance, return_url', $refused(fn () => $client->createSubscription(['recipient' => TRON, 'amount' => '10', 'period' => 86400, 'allowance' => 'unlimited', 'return_url' => 'https://s.example']), ['allowance', 'return_url']));
check('createPaymentLink: private_payment', $refused(fn () => $client->createPaymentLink(['kind' => 'once', 'recipient' => TRON, 'amount' => '5', 'private_payment' => 'hinkal']), ['private_payment']));
check('resolvePayment: sponsored', $refused(fn () => $client->resolvePayment(tok('p2t2'), true), ['sponsored']));
check('resolveSubscription: gas_payment_mode', $refused(fn () => $client->resolveSubscription(tok('p2tsetup1'), 'payment_token', TRON), ['gas_payment_mode']));
check('verifyPayment: settlement receipt', $refused(fn () => $client->verifyPayment(tok('p2t2'), TXID, 'receipt'), ['settlement_receipt']));
check('prepareRefund: a Tron renewal', $refused(fn () => $client->prepareRefund(['subscription' => tok('p2ts1'), 'tx_hash' => '0x' . TXID], '1'), ['subscription']));
check('prepareRefund: period_index with a Tron intent', $refused(fn () => $client->prepareRefund(['intent' => tok('p2t2'), 'tx_hash' => TXID, 'period_index' => 0], '1'), ['period_index']));
check('setExchangeSeller: a signed opt-in', $refused(fn () => $client->setExchangeSeller(['wallet' => TRON, 'action' => 'enable', 'issued_at' => 1, 'signature' => '0x']), ['issued_at', 'signature']));
$c = $client->charge(tok('p2ts1'), 'INV-1');
check('charge: merchant_ref comes back as a result', !$c->ok && $c->status === 'INVALID_REQUEST' && $c->action === 'INVALID_REQUEST' && !$c->retryable && $c->network === 'tron' && $c->raw['options'] === ['merchant_ref']);
check('nothing was sent', $api->calls === []);
check('a null option is not an option', $client->createPayment(['recipient' => TRON, 'amount' => '1', 'gas_payment_mode' => null]) === ['network' => 'tron'] && count($api->calls) === 1);

// --- the routes added in JS review 1, with answers captured from api-test ---------------------

[, $created] = fx('subscription-create');
[, $linkMade] = fx('link-create');
[, $paymentMade] = fx('payment-create');
$api = new Api([
    'tron:/v1/subscriptions' => fx('subscription-create'),
    'tron:/v1/capabilities' => fx('capabilities'),
    'tron:/v1/subscriptions/resolve' => fx('subscription-resolve-payer'),
    'tron:/v1/links/open' => fx('link-open'),
    'tron:/v1/refunds/resolve' => fx('refund-resolve-bad'),
    'tron:/v1/payments/push/status' => fx('payment-push-status'),
    'tron:/v1/payments/push/start' => fx('payment-push-start-off'),
    'tron:/v1/push/exchange/status' => fx('exchange-seller-status'),
    'tron:/v1/payments/resolve' => fx('payment-resolve'),
    // As revokeCall (apps/api-tron/src/subscriptions.ts, e209537) answers; needs a live capability to capture.
    'tron:/v1/subscriptions/revoke/prepare' => [200, ['network' => 'tron', 'contract' => 'TUWgPz7ccfBYyP6pEKx8AUFuXNbSm5sYkK', 'function' => 'revoke((address,address,address,uint256,uint48,uint48,uint48,bytes32,uint256))', 'data' => '0xabcdef', 'payer' => 'TPayer']],
]);
$client = client($api);
$made = $client->createSubscription(['recipient' => 'TLv21jYBqiSbtfe5N1hhUvtcdV3yojvTRr', 'amount' => '10.00', 'period' => 2592000]);
check('captured setup: salt and chain from inside it, contract from capabilities', $made['salt'] === payloadOf($created['setup'])['salt'] && $made['chain_id'] === NILE && $made['contract'] === 'TUWgPz7ccfBYyP6pEKx8AUFuXNbSm5sYkK');
$rs = $client->resolveSubscription($created['setup'], null, TRON);
check('resolveSubscription on Tron: setup and payer', $api->last()['url'] === T_API . '/v1/subscriptions/resolve' && $api->last()['payload'] === ['setup' => $created['setup'], 'payer' => TRON]);
check('resolveSubscription on Tron: contract = spender, chain and salt from the setup', $rs['network'] === 'tron' && $rs['contract'] === 'TUWgPz7ccfBYyP6pEKx8AUFuXNbSm5sYkK' && $rs['chain_id'] === NILE && $rs['salt'] === payloadOf($created['setup'])['salt'] && $rs['typed_data'] !== []);
$opened = $client->openPaymentLink($linkMade['link']);
check('openPaymentLink of a captured Tron link goes to /tron', $api->last()['url'] === T_API . '/v1/links/open' && $opened['intent'] === fx('link-open')[1]['intent']);
$e = thrown(fn () => $client->resolveRefund('p2trefund1.tt1.e30.' . str_repeat('ab', 32)));
check('resolveRefund of a Tron token goes to /tron and throws its code', $e?->status === 'INVALID_REFUND_TOKEN' && $api->last()['url'] === T_API . '/v1/refunds/resolve');
$cancel = $client->prepareSubscriptionCancellation(tok('p2ts1', ['chain' => NILE]));
check('prepareSubscriptionCancellation on Tron: to, data, description, chain', $cancel['network'] === 'tron' && $cancel['chain_id'] === NILE && $cancel['to'] === 'TUWgPz7ccfBYyP6pEKx8AUFuXNbSm5sYkK' && $cancel['data'] === '0xabcdef' && str_starts_with($cancel['description'], 'revoke('));
$rp = $client->resolvePayment($paymentMade['intent']);
check('resolvePayment on Tron: pay merged in, the top level wins', $rp['recipient'] === 'TLv21jYBqiSbtfe5N1hhUvtcdV3yojvTRr' && $rp['amount_units'] === '5000000' && $rp['chain_id'] === NILE && $rp['network'] === 'tron' && $rp['amount'] === '5.000000');
$ex = $client->exchangePaymentStatus($paymentMade['intent']);
check('exchangePaymentStatus on Tron: push status', $api->last()['url'] === T_API . '/v1/payments/push/status' && $ex['status'] === 'none' && $ex['tx_hashes'] === []);
$e = thrown(fn () => $client->startExchangePayment($paymentMade['intent']));
check('startExchangePayment on Tron: push start, its refusal as is', $e?->status === 'EXCHANGE_NOT_ENABLED' && $e->action === 'INVALID_REQUEST' && ($e->raw['reason'] ?? '') === 'EXCHANGE_OFF');
$seller = $client->exchangeSellerStatus('TLv21jYBqiSbtfe5N1hhUvtcdV3yojvTRr');
check('exchangeSellerStatus on Tron', $api->last()['payload'] === ['recipient' => 'TLv21jYBqiSbtfe5N1hhUvtcdV3yojvTRr'] && $seller['exchange_enabled'] === false && $seller['wallet'] === 'TLv21jYBqiSbtfe5N1hhUvtcdV3yojvTRr');
$client->acceptExchangePayment($paymentMade['intent'], '0x' . TXID, 3);
check('acceptExchangePayment on Tron: tx_id only', $api->last()['url'] === T_API . '/v1/payments/push/accept' && $api->last()['payload'] === ['intent' => $paymentMade['intent'], 'tx_id' => TXID]);
$client->setExchangeSeller(['wallet' => TRON, 'action' => 'enable']);
check('setExchangeSeller on Tron', $api->last()['url'] === T_API . '/v1/push/exchange' && $api->last()['payload'] === ['recipient' => TRON, 'enabled' => true]);
check('every one of these went to the Tron API', array_filter($api->calls, static fn (array $c): bool => !str_starts_with($c['url'], T_API . '/')) === []);
try {
    $client->setExchangeSeller(['wallet' => TRON, 'action' => 'on']);
    check('setExchangeSeller on Tron refuses an unknown action', false);
} catch (InvalidArgumentException) {
    check('setExchangeSeller on Tron refuses an unknown action', true);
}
$api = new Api(['tron:/v1/capabilities' => [503, ['error' => 'RPC_ERROR']], '/v1/subscriptions' => fx('subscription-create')]);
$client = client($api);
check('no capabilities: the subscription is still made, contract empty', $client->createSubscription(['recipient' => TRON, 'amount' => '10', 'period' => 86400])['contract'] === '');
$client->createSubscription(['recipient' => TRON, 'amount' => '10', 'period' => 86400]);
check('a failed contract ask is asked again next time', count(array_filter($api->calls, static fn (array $c): bool => str_ends_with($c['url'], '/capabilities'))) === 2);

// --- every client method: a Tron value never reaches the Base API ----------------------------

$intent = $paymentMade['intent'];
$setup = $created['setup'];
$link = $linkMade['link'];
$manage = $linkMade['manage'];
$cap = tok('p2ts1', ['chain' => NILE, 'salt' => '0x' . str_repeat('11', 32)]);
$approve = tok('p2tapprove1');
$sub = json_encode(['id' => 'e', 'type' => 'subscription.created', 'data' => ['network' => 'tron', 'subscription' => $cap, 'subscription_id' => '0x' . str_repeat('cd', 32)]]);
$rows = [
    'createPayment' => fn (P2FluxClient $c) => $c->createPayment(['recipient' => TRON, 'amount' => '5']),
    'resolvePayment' => fn (P2FluxClient $c) => $c->resolvePayment($intent),
    'startExchangePayment' => fn (P2FluxClient $c) => $c->startExchangePayment($intent),
    'exchangePaymentStatus' => fn (P2FluxClient $c) => $c->exchangePaymentStatus($intent),
    'acceptExchangePayment' => fn (P2FluxClient $c) => $c->acceptExchangePayment($intent, TXID, 0),
    'setExchangeSeller' => fn (P2FluxClient $c) => $c->setExchangeSeller(['wallet' => TRON, 'action' => 'enable']),
    'exchangeSellerStatus' => fn (P2FluxClient $c) => $c->exchangeSellerStatus(TRON),
    'sponsorPayment' => fn (P2FluxClient $c) => $c->sponsorPayment($intent, 'q', TRON, '0x'),
    'submitAllowanceRestore' => fn (P2FluxClient $c) => $c->submitAllowanceRestore($approve, 'q', '0x', '0x'),
    'createMerchantToken' => fn (P2FluxClient $c) => $c->createMerchantToken(['wallet' => TRON, 'signature' => '0x', 'issued_at' => 1]),
    'capabilities' => fn (P2FluxClient $c) => $c->capabilities('tron'),
    'verifyPayment' => fn (P2FluxClient $c) => $c->verifyPayment($intent, TXID),
    'createSubscription' => fn (P2FluxClient $c) => $c->createSubscription(['recipient' => TRON, 'amount' => '10', 'period' => 86400]),
    'handleSubscriptionCreated' => fn (P2FluxClient $c) => $c->handleSubscriptionCreated($sub, $signed($sub), ['salt' => '0x' . str_repeat('11', 32), 'keys' => $keys, 'now' => T]),
    'resolveSubscription' => fn (P2FluxClient $c) => $c->resolveSubscription($setup),
    'finalizeSubscription' => fn (P2FluxClient $c) => $c->finalizeSubscription($setup, TRON, '0x'),
    'charge' => fn (P2FluxClient $c) => $c->charge($cap),
    'subscriptionRegistered' => fn (P2FluxClient $c) => $c->subscriptionRegistered(['subscription_id' => '0x' . str_repeat('cd', 32), 'network' => 'tron']),
    'tronPost' => fn (P2FluxClient $c) => $c->tronPost('/v1/subscriptions/finalize', ['setup' => $setup]),
    'createPaymentLink' => fn (P2FluxClient $c) => $c->createPaymentLink(['kind' => 'once', 'recipient' => TRON, 'amount' => '5']),
    'openPaymentLink' => fn (P2FluxClient $c) => $c->openPaymentLink($link, TRON),
    'subscribePaymentLink' => fn (P2FluxClient $c) => $c->subscribePaymentLink($link, $cap),
    'paymentLinkStatus' => fn (P2FluxClient $c) => $c->paymentLinkStatus(['manage' => $manage]),
    'collectPaymentLink' => fn (P2FluxClient $c) => $c->collectPaymentLink($manage, '0x' . str_repeat('cd', 32)),
    'stopPaymentLink' => fn (P2FluxClient $c) => $c->stopPaymentLink($manage, '0x' . str_repeat('cd', 32)),
    'status' => fn (P2FluxClient $c) => $c->status($cap),
    'recoverPayment' => fn (P2FluxClient $c) => $c->recoverPayment($intent),
    'recoverCharge' => fn (P2FluxClient $c) => $c->recoverCharge($cap, 0),
    'createAllowanceRestoreSession' => fn (P2FluxClient $c) => $c->createAllowanceRestoreSession($cap),
    'resolveAllowanceRestore' => fn (P2FluxClient $c) => $c->resolveAllowanceRestore($approve),
    'createCancellationSession' => fn (P2FluxClient $c) => $c->createCancellationSession($cap),
    'prepareSubscriptionCancellation' => fn (P2FluxClient $c) => $c->prepareSubscriptionCancellation($cap),
    'prepareRefund' => fn (P2FluxClient $c) => $c->prepareRefund(['intent' => $intent, 'tx_hash' => TXID], '1'),
    'verifyRefund' => fn (P2FluxClient $c) => $c->verifyRefund(['intent' => $intent, 'tx_hash' => TXID], '1', TXID),
    'resolveRefund' => fn (P2FluxClient $c) => $c->resolveRefund('p2trefund1.tt1.e30.' . str_repeat('ab', 32)),
    'webhookDeliveries' => fn (P2FluxClient $c) => $c->webhookDeliveries(['intent' => $intent]),
    'redeliverWebhook' => fn (P2FluxClient $c) => $c->redeliverWebhook(['intent' => $intent], 'e'),
    'handleNotification' => fn (P2FluxClient $c) => $c->handleNotification(['id' => 'e', 'type' => 'payment.paid', 'data' => ['intent' => $intent, 'reference' => $paymentMade['reference'], 'tx_id' => TXID]], ['reference' => $paymentMade['reference']]),
    'paywallChallenge' => fn (P2FluxClient $c) => $c->paywallChallenge(TRON, '0.01'),
    'paywallRedeem' => fn (P2FluxClient $c) => $c->paywallRedeem(TRON, '0.01', 'header'),
    'paywallVerify' => fn (P2FluxClient $c) => $c->paywallVerify(TRON, '0.01', 'header'),
];
// No token or address to route: local helpers, and Base-only reads that take none.
$none = ['__construct', 'merchantTokenMessage', 'tronMerchantTokenMessage', 'exchangeOptInMessage', 'checkMerchantRef', 'normalizeWebhookEvent', 'verifyWebhook', 'checkoutLink', 'rates', 'prepareAllowanceRevocation'];
$public = array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(P2FluxClient::class))->getMethods(ReflectionMethod::IS_PUBLIC));
$missing = array_values(array_diff($public, $none, array_keys($rows)));
check('every public client method has a row here (a new one needs one)', $missing === [] && array_diff(array_keys($rows), $public) === [], implode(', ', $missing));
foreach ($rows as $name => $run) {
    $api = new Api();
    $error = null;
    $result = null;
    try {
        $result = $run(client($api));
    } catch (P2FluxException $e) {
        $error = $e;
    }
    $toBase = array_filter($api->calls, static fn (array $c): bool => !str_starts_with($c['url'], T_API . '/'));
    $local = $error !== null ? [$error->status, $error->raw['reason'] ?? ''] : ($result instanceof ChargeResult ? [$result->status, $result->raw['reason'] ?? ''] : null);
    check("{$name}: no Tron value reaches the Base API", $toBase === [], json_encode(array_values($toBase)));
    if ($api->calls === []) {
        check("{$name}: no request, so refused locally", $local !== null && $local[0] === 'INVALID_REQUEST' && in_array($local[1], ['TRON_NOT_SUPPORTED_HERE', 'BASE_ONLY_OPTION'], true), json_encode($local));
    }
}
$e = thrown(fn () => client(new Api())->sponsorPayment('p2f1.x', 'q', TRON, '0x'));
check('a local refusal names the method', $e?->raw['method'] === 'sponsorPayment' && $e->raw['reason'] === 'TRON_NOT_SUPPORTED_HERE' && str_contains((string) $e->raw['detail'], 'tronPost'));

echo $failures === 0 ? "\ntron: all checks passed\n" : "\ntron: {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
