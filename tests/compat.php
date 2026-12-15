<?php

declare(strict_types=1);

/**
 * Pre-Tron merchant code, as written against 0.16.0: an old three-argument transport (a WordPress-style
 * wp_remote_post wrapper), Base payments, subscriptions, links, refunds and webhooks. Every request must
 * be sent exactly as before and every answer come back exactly as the API gave it - the Tron release
 * adds keys only to Tron answers.
 *
 *   php tests/compat.php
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

$wallet = '0x' . str_repeat('e', 40);
$hash = '0x' . str_repeat('1', 64);
$reference = '0x' . str_repeat('ab', 32);
$intent = 'p2f1.k1.' . rtrim(strtr(base64_encode((string) json_encode(['reference' => $reference])), '+/', '-_'), '=') . '.mac';
$answers = [
    '/v1/payments' => [200, ['intent' => $intent, 'reference' => $reference, 'amount' => '12.500000', 'checkout_url' => 'https://pay-test.p2flux.com/#/pay/x']],
    '/v1/payments/resolve' => [200, ['intent' => $intent, 'amount' => '12.500000', 'recipient' => $wallet]],
    '/v1/payments/verify' => [200, ['valid' => true, 'tx_hash' => $hash, 'reference' => $reference, 'amount' => '12.500000']],
    '/v1/payments/recover' => [404, ['found' => false, 'code' => 'PAYMENT_NOT_FOUND', 'as_of_block' => 5]],
    '/v1/subscriptions' => [200, ['setup_token' => 'p2setup2.k1.x.mac', 'salt' => '12345', 'amount' => '5.000000']],
    '/v1/subscriptions/status' => [200, ['terms' => ['salt' => '12345', 'amount_units' => '5000000', 'recipient' => $wallet, 'period' => 2592000], 'due' => true]],
    '/v1/charges' => [200, ['status' => 'CHARGED', 'action' => 'SUCCESS', 'tx_hash' => $hash, 'amount' => '5.000000', 'period_index' => 3, 'next_period_at' => '2026-10-07T00:00:00Z']],
    '/v1/subscriptions/revoke/prepare' => [200, ['chain_id' => 8453, 'to' => $wallet, 'data' => '0x01', 'description' => 'revoke']],
    '/v1/links' => [200, ['link' => 'p2l1.k1.x.mac', 'manage' => 'p2lm1.k1.x.mac', 'kind' => 'once', 'id' => '0x01']],
    '/v1/links/status' => [200, ['kind' => 'once', 'state' => 'open', 'paid' => true, 'payment' => ['tx_hash' => $hash, 'amount_units' => '1', 'timestamp' => 5]]],
    '/v1/refunds/prepare' => [200, ['refund_token' => 'p2refund1.k1.x.mac', 'refund_amount' => '2.500000']],
    '/v1/refunds/verify' => [409, ['error' => 'REFUND_CONFIRMING', 'action' => 'WAIT']],
    '/v1/capabilities' => [200, ['chain_id' => 8453, 'supported' => true, 'tokens' => []]],
    '/v1/webhooks/deliveries' => [200, ['events' => []]],
    '/v1/merchant-token' => [200, ['merchant_token' => 'p2m1.x', 'wallet' => $wallet, 'expires_at' => 5]],
];
$calls = [];
// Exactly the 0.16.0 transport contract: three parameters, POST, [status, body].
$transport = static function (string $url, array $payload, int $timeout) use (&$calls, $answers): array {
    $calls[] = ['url' => $url, 'payload' => $payload, 'args' => func_num_args()];

    return $answers[(string) parse_url($url, PHP_URL_PATH)] ?? [404, ['error' => 'INVALID_REQUEST']];
};
$p2flux = new P2FluxClient(['apiUrl' => 'https://api-test.p2flux.com', 'transport' => $transport]);
$body = static fn (string $path): array => $answers[$path][1];
$last = static function () use (&$calls): array {
    return $calls[count($calls) - 1];
};

$order = $p2flux->createPayment(['recipient' => $wallet, 'amount' => '12.50', 'merchant_ref' => 'INV-1']);
check('createPayment: same request, same answer', $last()['payload'] === ['recipient' => $wallet, 'amount' => '12.50', 'merchant_ref' => 'INV-1'] && $order === $body('/v1/payments'));
check('resolvePayment: same answer', $p2flux->resolvePayment($intent) === $body('/v1/payments/resolve') && $last()['payload'] === ['intent' => $intent]);
check('verifyPayment: same request, same answer', $p2flux->verifyPayment($intent, $hash) === $body('/v1/payments/verify') && $last()['payload'] === ['intent' => $intent, 'tx_hash' => $hash]);
check('recoverPayment: not found is an answer, untouched', $p2flux->recoverPayment($intent) === $body('/v1/payments/recover'));
check('createSubscription: same answer', $p2flux->createSubscription(['recipient' => $wallet, 'amount' => '5', 'period' => 2592000]) === $body('/v1/subscriptions'));
check('status: same answer', $p2flux->status('p2s2.k1.x.mac') === $body('/v1/subscriptions/status'));
check('prepareSubscriptionCancellation: same answer', $p2flux->prepareSubscriptionCancellation('p2s2.k1.x.mac') === $body('/v1/subscriptions/revoke/prepare'));
check('createPaymentLink: same answer', $p2flux->createPaymentLink(['kind' => 'once', 'recipient' => $wallet, 'amount' => '5']) === $body('/v1/links'));
check('paymentLinkStatus: same answer', $p2flux->paymentLinkStatus(['manage' => 'p2lm1.k1.x.mac']) === $body('/v1/links/status'));
check('prepareRefund: same request, same answer', $p2flux->prepareRefund(['intent' => $intent, 'tx_hash' => $hash], '2500000') === $body('/v1/refunds/prepare')
    && $last()['payload'] === ['intent' => $intent, 'tx_hash' => $hash, 'amount' => '2500000']);
check('verifyRefund: REFUND_CONFIRMING is still an answer, untouched', $p2flux->verifyRefund(['subscription' => 'p2s2.k1.x.mac', 'tx_hash' => $hash, 'period_index' => 1], '1', $hash) === $body('/v1/refunds/verify')
    && $last()['payload'] === ['subscription' => 'p2s2.k1.x.mac', 'tx_hash' => $hash, 'period_index' => 1, 'refund_amount' => '1', 'refund_tx_hash' => $hash]);
check('capabilities(): same answer, still POST {}', $p2flux->capabilities() === $body('/v1/capabilities') && $last()['payload'] === []);
check('webhookDeliveries: same answer', $p2flux->webhookDeliveries(['intent' => $intent]) === $body('/v1/webhooks/deliveries'));
check('createMerchantToken: same request', $p2flux->createMerchantToken(['wallet' => $wallet, 'signature' => '0x01', 'issued_at' => 5]) === $body('/v1/merchant-token')
    && $last()['payload'] === ['wallet' => $wallet, 'signature' => '0x01', 'issued_at' => 5]);

$result = $p2flux->charge('p2s2.k1.x.mac');
check('charge: the 0.16.0 ChargeResult reads the same', $result instanceof ChargeResult && $result->ok && !$result->alreadyPaid && $result->status === 'CHARGED' && $result->action === 'SUCCESS'
    && $result->txHash === $hash && $result->amount === '5.000000' && $result->periodIndex === 3 && $result->nextPeriodAt === '2026-10-07T00:00:00Z' && $result->raw === $body('/v1/charges'));
check('charge: new properties are additive (network base, txId = the hash)', $result->network === 'base' && $result->txId === $hash && $result->net === null);
check('charge: same request', $last()['payload'] === ['subscription' => 'p2s2.k1.x.mac']);

$note = $p2flux->handleNotification(['id' => 'e', 'type' => 'payment.paid', 'data' => ['intent' => $intent, 'reference' => $reference, 'tx_hash' => $hash]], ['reference' => $reference]);
check('handleNotification: confirmed, the same keys as before', $note === ['confirmed' => true, 'event_id' => 'e', 'type' => 'payment.paid', 'dedupe_key' => "{$reference}:{$hash}", 'payment' => $body('/v1/payments/verify')]);
$other = $p2flux->handleNotification(['id' => 'e', 'type' => 'payment.paid', 'data' => ['intent' => $intent, 'reference' => '0x' . str_repeat('cd', 32), 'tx_hash' => $hash]], ['reference' => $reference]);
check('handleNotification: another order is refused as before', $other === ['confirmed' => false, 'event_id' => 'e', 'type' => 'payment.paid', 'reason' => 'NOT_YOUR_ORDER']);
try {
    $p2flux->handleSubscriptionCreated('{}', 'x', ['salt' => '0x' . str_repeat('5a', 32)]);
    check('handleSubscriptionCreated: a hex salt throws as before', false);
} catch (InvalidArgumentException) {
    check('handleSubscriptionCreated: a hex salt throws as before', true);
}
check('the old transport always got exactly three arguments, every call to the Base API', array_filter($calls, static fn (array $c): bool => $c['args'] !== 3 || !str_starts_with($c['url'], 'https://api-test.p2flux.com/v1/')) === []);

// With a merchant token: the same four-argument call as 0.16.0.
$seen = [];
$withToken = new P2FluxClient(['apiUrl' => 'https://api-test.p2flux.com', 'merchantToken' => 'p2m1.x', 'transport' => static function (string $url, array $payload, int $timeout, array $headers) use (&$seen): array {
    $seen[] = func_num_args() . ':' . json_encode($headers);

    return [200, ['valid' => true]];
}]);
$withToken->verifyPayment($intent, $hash);
$withToken->capabilities();
check('a merchant token still arrives as the fourth argument, and only four', $seen === ['4:{"p2flux-merchant-token":"p2m1.x"}', '4:{"p2flux-merchant-token":"p2m1.x"}']);

// Codes and actions merchants already switch on are unchanged.
foreach (['CHARGED' => 'SUCCESS', 'CONFIRMING' => 'WAIT', 'INSUFFICIENT_ALLOWANCE' => 'CUSTOMER_ACTION_REQUIRED', 'PERMISSION_REVOKED' => 'STOP_SUBSCRIPTION', 'PAYMENT_NOT_FOUND' => 'RETRY_LATER', 'INVALID_SUBSCRIPTION' => 'INVALID_REQUEST'] as $code => $action) {
    check("ACTIONS[{$code}] is still {$action}", P2FluxClient::ACTIONS[$code] === $action);
}

echo $failures === 0 ? "\ncompat: all checks passed\n" : "\ncompat: {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
