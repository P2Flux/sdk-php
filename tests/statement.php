<?php

declare(strict_types=1);

/**
 * Keccak, checkMerchantRef and the accounting statement, against a recorded-log JSON-RPC stub: no
 * network, no chain. Same fixtures and expected rows/CSV as the JS SDK's test/statement.test.ts.
 *
 *   php tests/statement.php
 */

require __DIR__ . '/../src/P2FluxException.php';
require __DIR__ . '/../src/ChargeResult.php';
require __DIR__ . '/../src/P2FluxClient.php';
require __DIR__ . '/../src/Keccak.php';
require __DIR__ . '/../src/Statement.php';

use P2Flux\Keccak;
use P2Flux\P2FluxClient;
use P2Flux\Statement;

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

// --- keccak: standard vectors and the JS implementation's outputs --------------------------
check('keccak of the empty string', Keccak::hash256('') === '0xc5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470');
check('keccak of abc', Keccak::hash256('abc') === '0x4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45');
check('keccak at 135 bytes (one padding byte)', Keccak::hash256(str_repeat('a', 135)) === '0x34367dc248bbd832f4e3e69dfaac2f92638bd0bbd18f2912ba4ef454919cf446');
check('keccak across the block boundary', Keccak::hash256(str_repeat('a', 200)) === '0x96ea54061def936c4be90b518992fdc6f12f535068a256229aca54267b4d084d');
foreach (['paid' => 'Paid(bytes32,address,address,uint256,uint256)', 'sponsored_paid' => 'SponsoredPaid(bytes32,address,address,uint256,uint256,uint256,uint256)',
    'subscription_charged' => 'SubscriptionCharged(bytes32,address,address,uint256,uint256,uint256,uint256,uint256)', 'transfer' => 'Transfer(address,address,uint256)',
    'payment_settled' => 'PaymentSettled(bytes32,bytes32,address,address,uint256,uint256,uint256,uint256,uint8)'] as $k => $sig) {
    check("topic {$k} is keccak({$sig})", Statement::TOPICS[$k] === Keccak::hash256($sig));
}

// --- checkMerchantRef: the API's published vector ------------------------------------------
$salt = '0x' . str_repeat('11', 32);
$reference = '0x03f0752ac8d6e9e6b5bffa5a84881ce0d69c595da28be9ddd91fca4306478f52';
check('checkMerchantRef: the published vector', P2FluxClient::checkMerchantRef($reference, $salt, 'INV-1042'));
check('another ref is false', !P2FluxClient::checkMerchantRef($reference, $salt, 'INV-1043'));
check('another salt is false', !P2FluxClient::checkMerchantRef($reference, '0x' . str_repeat('12', 32), 'INV-1042'));
check('a merchant_ref with a trailing newline is false (the API never accepts one)', !P2FluxClient::checkMerchantRef(
    Keccak::hash256('p2flux.merchant_ref.v1' . hex2bin(substr($salt, 2)) . "INV-1042\n"), $salt, "INV-1042\n"));
check('malformed input is false', !P2FluxClient::checkMerchantRef($reference, '0x11', 'INV-1042') && !P2FluxClient::checkMerchantRef('nope', $salt, 'INV-1042')
    && !P2FluxClient::checkMerchantRef($reference, $salt, 'a@b.com'));

// --- the statement --------------------------------------------------------------------------
$net = Statement::NETWORKS['base-sepolia'];
const GENESIS = 1790000000;
const LATEST = 46500000;
$tsOf = static fn (int $n): int => GENESIS + 2 * $n;
$addr = static fn (string $c): string => '0x' . str_repeat($c, 40);
$topic = static fn (string $a): string => '0x' . str_pad(substr($a, 2), 64, '0', STR_PAD_LEFT);
$data = static fn (int ...$n): string => '0x' . implode('', array_map(static fn (int $v): string => str_pad(dechex($v), 64, '0', STR_PAD_LEFT), $n));
$hash = static fn (string $c): string => '0x' . str_repeat($c, 64);

$WALLET = $addr('a');
[$P1, $P2, $P3, $STRANGER] = [$addr('1'), $addr('2'), $addr('3'), $addr('9')];
[$REF1, $REF2, $SUB] = [$hash('e'), $hash('f'), $hash('d')];
[$B1, $B2, $B3, $B4, $B5] = [46440000, 46441000, 46442000, 46443000, 46444000];
[$BS, $B6, $P4, $REF3] = [46300000, 46445000, $addr('4'), $hash('b')]; // "September" payment by P4, "October" refund
$log = static fn (string $address, array $topics, string $d, int $block, string $tx, int $index = 0): array =>
    ['address' => $address, 'topics' => $topics, 'data' => $d, 'blockNumber' => '0x' . dechex($block), 'transactionHash' => $tx, 'logIndex' => '0x' . dechex($index)];
$T = Statement::TOPICS;
$transfer = static fn (string $from, string $to, int $units, int $block, string $tx, int $index = 0): array =>
    $log($net['usdc'], [$T['transfer'], $topic($from), $topic($to)], $data($units), $block, $tx, $index);
$LOGS = [
    $log($net['splitter'], [$T['paid'], $REF1, $topic($WALLET), $topic($net['usdc'])], $data(9900000, 100000), $B1, $hash('1'), 3),
    $log($net['splitter'], [$T['paid'], $hash('0'), $topic($addr('b')), $topic($net['usdc'])], $data(1, 0), $B1, $hash('7')),
    $log($net['sponsored_splitter'], [$T['sponsored_paid'], $REF2, $topic($WALLET), $topic($P2)], $data(12275000, 125000, 4147, 100000), $B2, $hash('2')),
    $log($net['recurring'], [$T['subscription_charged'], $SUB, $topic($P3), $topic($WALLET)], $data(4, 4900000, 50000, 50000, 3000), $B3, $hash('3')),
    $transfer($WALLET, $P1, 1000000, $B4, $hash('4')),
    $transfer($WALLET, $STRANGER, 2000000, $B5, $hash('5')),
    $transfer($WALLET, $P2, 99000000, $B5, $hash('6'), 1),
    $log($net['splitter'], [$T['paid'], $REF3, $topic($WALLET), $topic($net['usdc'])], $data(19800000, 200000), $BS, $hash('9'), 2),
    $transfer($WALLET, $P4, 5000000, $B6, $hash('a')),
    $log($net['splitter'], [$T['paid'], $hash('c'), $topic($WALLET), $topic($net['usdc'])], $data(1, 0), 46000000, $hash('8')),
    // The refund case: wallet W2 (addr 7), payer P5 (addr 8) pays 10 and 1; W2 sends 10, 10, 10, 1.
    $log($net['sponsored_splitter'], [$T['sponsored_paid'], $hash('5'), $topic($addr('7')), $topic($addr('8'))], $data(9900000, 100000, 0, 0), 46440100, $hash('c')),
    $log($net['sponsored_splitter'], [$T['sponsored_paid'], $hash('6'), $topic($addr('7')), $topic($addr('8'))], $data(990000, 10000, 0, 0), 46440200, $hash('d')),
    $transfer($addr('7'), $addr('8'), 10000000, 46441100, $hash('e')),
    $transfer($addr('7'), $addr('8'), 10000000, 46441200, $hash('f')),
    $transfer($addr('7'), $addr('8'), 10000000, 46441300, $hash('0')),
    $transfer($addr('7'), $addr('8'), 1000000, 46441400, '0x' . str_repeat('ab', 32)),
    // A huge row (2^59 units, ~576 billion USDC) for wallet addr 6: beyond the currency math's native ints.
    $log($net['sponsored_splitter'], [$T['sponsored_paid'], $hash('9'), $topic($addr('6')), $topic($addr('d'))], $data(1 << 59, 0, 0, 0), 46440300, $hash('9')),
];
// The payers' USDC transfers into the wallet (what a receipt holds too); wallet addr e: a native payment whose transfer is not in the logs.
array_push($LOGS,
    $transfer($P1, $WALLET, 9900000, $B1, $hash('1'), 1),
    $transfer($P4, $WALLET, 19800000, $BS, $hash('9'), 1),
    $transfer($addr('5'), $WALLET, 1, 46000000, $hash('8'), 1),
    $log($net['splitter'], [$T['paid'], $hash('3'), $topic($addr('e')), $topic($net['usdc'])], $data(2000000, 0), 46440400, '0x' . str_repeat('cd', 32), 4),
);
/* Contracts v2 beside v1 (same fixtures as the JS SDK's "statement v1 + v2" tests, at the real Sepolia v2
 * addresses, above their deploy blocks): wallet W5 takes charges on Recurring v1 (2% + 0.10) and RecurringV2
 * (1.5% + 0.05), PaymentsV2 payments (sponsored, and self-pay in the same tx as a v1 charge), refunds P7. */
$W5 = '0x' . str_repeat('c5', 20);
[$P6, $P7] = [$addr('6'), '0x' . str_repeat('d7', 20)];
[$SUB1, $SUB2, $REF7, $REF8] = ['0x' . str_repeat('51', 32), '0x' . str_repeat('52', 32), '0x' . str_repeat('77', 32), '0x' . str_repeat('78', 32)];
[$C1, $C2, $C3, $C4, $C5] = [63050000, 63050100, 63050200, 63050300, 63050400];
$settled = static fn (int $amount, int $fee, int $fixed, int $gas, int $entrance, string $payer): string =>
    '0x' . str_pad(substr($payer, 2), 64, '0', STR_PAD_LEFT) . substr($data($amount, $fee, $fixed, $gas, $entrance), 2);
$V2_LOGS = [
    $log($net['recurring'], [$T['subscription_charged'], $SUB1, $topic($P6), $topic($W5)], $data(0, 880000, 20000, 100000, 0), $C1, '0x' . str_repeat('2a', 32), 1),
    $log($net['recurring_v2'], [$T['subscription_charged'], $SUB2, $topic($P6), $topic($W5)], $data(0, 935000, 15000, 50000, 0), $C2, '0x' . str_repeat('2b', 32), 2),
    $log($net['payments_v2'], [$T['payment_settled'], $hash('4'), $REF7, $topic($W5)], $settled(10000000, 100000, 50000, 4000, 1, $P6), $C3, '0x' . str_repeat('2c', 32), 5),
    $log($net['recurring'], [$T['subscription_charged'], $SUB1, $topic($P6), $topic($W5)], $data(1, 880000, 20000, 100000, 0), $C4, '0x' . str_repeat('2d', 32), 3),
    $log($net['payments_v2'], [$T['payment_settled'], $hash('5'), $REF8, $topic($W5)], $settled(2000000, 30000, 0, 0, 0, $P7), $C4, '0x' . str_repeat('2d', 32), 7),
    $transfer($W5, $P7, 2000000, $C5, '0x' . str_repeat('2e', 32)),
    // another merchant's v2 settlements: not W5's
    $log($net['payments_v2'], [$T['payment_settled'], $hash('6'), $REF7, $topic($addr('b'))], $settled(5000000, 50000, 50000, 0, 1, $P6), $C3, '0x' . str_repeat('2f', 32), 1),
];
array_push($LOGS, ...$V2_LOGS);
// A node that serves a v2 log twice (wallet W6, a copy of W5's v2 charge and v2 payment): one row each.
$W6 = '0x' . str_repeat('c6', 20);
foreach ([1, 2, 1, 2] as $i) {
    $l = $V2_LOGS[$i];
    $l['topics'][3] = $topic($W6);
    $LOGS[] = $l;
}
$RECEIPTS = ['0x' . str_repeat('cd', 32) => ['from' => $addr('5'), 'logs' => []]] + [$hash('9') => ['from' => $P4, 'logs' => [$transfer($P4, $WALLET, 19800000, $BS, $hash('9'), 1)]], $hash('1') => ['from' => $addr('5'), 'logs' => [$transfer($P1, $WALLET, 9900000, $B1, $hash('1'), 1), $transfer($P1, $addr('f'), 100000, $B1, $hash('1'), 2)]]];

$matches = static fn (mixed $want, ?string $got): bool => $want === null
    || (is_array($want) ? in_array(strtolower((string) $got), array_map('strtolower', $want), true) : strtolower($want) === strtolower((string) $got));
$seen = [];
$requests = 0;
/* limit: the widest eth_getLogs range served (wider is a JSON-RPC error); status(n): the HTTP status of the n-th request. */
/* tsAt: the chain's block times (default 2 s a block); earliest: the first block a pruned node still serves logs for. */
$makeStub = static function (int $limit = 5000, ?callable $status = null, ?callable $tsAt = null, int $earliest = 0, int $latest = LATEST) use (&$seen, &$requests, $LOGS, $RECEIPTS, $tsOf, $matches): callable {
    $tsOf = $tsAt ?? $tsOf;
    return static function (string $url, array $batch, int $timeout) use (&$seen, &$requests, $limit, $status, $earliest, $latest, $LOGS, $RECEIPTS, $tsOf, $matches): array {
    $code = $status === null ? 200 : $status($requests);
    $requests++;
    if ($code !== 200) {
        return [$code, []];
    }
    $out = [];
    foreach ($batch as $r) {
        $seen[] = $r;
        [$method, $params] = [$r['method'], $r['params']];
        $answer = ['error' => ['code' => -32601, 'message' => "no {$method}"]];
        if ($method === 'eth_getBlockByNumber') {
            $n = $params[0] === 'latest' ? $latest : hexdec($params[0]);
            $answer = ['result' => ['number' => '0x' . dechex($n), 'timestamp' => '0x' . dechex($tsOf($n))]];
        } elseif ($method === 'eth_getLogs') {
            $f = $params[0];
            [$from, $to] = [hexdec($f['fromBlock']), hexdec($f['toBlock'])];
            $answer = $from < $earliest ? ['error' => ['code' => -32000, 'message' => "pruned history unavailable: requested {$from}, earliest available {$earliest}"]] : ($to - $from > $limit
                ? ['error' => ['code' => -32005, 'message' => "query exceeds max block range {$limit}"]]
                : ['result' => array_values(array_filter($LOGS, static function (array $l) use ($f, $from, $to, $matches): bool {
                    $n = hexdec($l['blockNumber']);
                    foreach ($f['topics'] as $i => $t) {
                        if (!$matches($t, $l['topics'][$i] ?? null)) {
                            return false;
                        }
                    }
                    return strtolower($l['address']) === strtolower($f['address']) && $n >= $from && $n <= $to;
                }))]);
        } elseif ($method === 'eth_getTransactionReceipt') {
            $answer = ['result' => $RECEIPTS[$params[0]] ?? null];
        }
        $out[] = ['jsonrpc' => '2.0', 'id' => $r['id']] + $answer;
    }

    return [200, array_reverse($out)]; // batches may come back in any order
    };
};
$stub = $makeStub();
$intent = static fn (array $payload): string => 'p2f1.k1.' . rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=') . '.sig';
$run = static fn (array $extra = []): array => Statement::statement($extra + [
    'wallet' => $WALLET,
    'from' => (new DateTimeImmutable())->setTimestamp($tsOf($B1 - 50000)),
    'to' => $tsOf($B5 + 10),
    'network' => 'base-sepolia',
    'rpc_urls' => ['https://rpc.example'],
    'transport' => $stub,
]);
$iso = static fn (int $block): string => gmdate('Y-m-d\TH:i:s.000\Z', $tsOf($block));

// A pasted intent is decoded without its signature: a merchant_ref that breaks the API's rule is not joined.
$forged = $run(['intents' => [$intent(['v' => 1, 'reference' => $REF1, 'mr' => '=HYPERLINK("http://x")']), $intent(['v' => 1, 'reference' => $REF2, 'mr' => 'a b'])]]);
check('merchant_ref from a pasted intent only when it follows MERCHANT_REF', array_column($forged, 'merchant_ref') === ['', '', '', ''], json_encode(array_column($forged, 'merchant_ref')));
$rows = $run(['intents' => [$intent(['v' => 1, 'reference' => $REF1, 'mr' => 'INV-1042']), 'not-an-intent']]);
$expected = [
    ['date' => $iso($B1), 'tx_hash' => $hash('1'), 'kind' => 'payment', 'payer' => $P1, 'reference' => $REF1, 'merchant_ref' => 'INV-1042', 'gross' => '10.000000', 'p2flux_fee' => '0.100000', 'network_fee' => '0.000000', 'net' => '9.900000'],
    ['date' => $iso($B2), 'tx_hash' => $hash('2'), 'kind' => 'payment', 'payer' => $P2, 'reference' => $REF2, 'merchant_ref' => '', 'gross' => '12.500000', 'p2flux_fee' => '0.125000', 'network_fee' => '0.100000', 'net' => '12.275000'],
    ['date' => $iso($B3), 'tx_hash' => $hash('3'), 'kind' => 'subscription', 'payer' => $P3, 'reference' => $SUB, 'merchant_ref' => '', 'gross' => '5.000000', 'p2flux_fee' => '0.050000', 'network_fee' => '0.050000', 'net' => '4.900000'],
    ['date' => $iso($B4), 'tx_hash' => $hash('4'), 'kind' => 'refund?', 'payer' => $P1, 'reference' => $REF1, 'merchant_ref' => 'INV-1042', 'gross' => '-1.000000', 'p2flux_fee' => '0.000000', 'network_fee' => '0.000000', 'net' => '-1.000000'],
];
check('native, sponsored, subscription and a refund to a known payer, in block order', $rows === $expected, json_encode($rows));

$seen = [];
$window = $run(['from' => $tsOf($B2), 'to' => $tsOf($B3)]);
check('the window is by date', array_column($window, 'tx_hash') === [$hash('2'), $hash('3')], json_encode(array_column($window, 'tx_hash')));
$logCalls = array_filter($seen, static fn (array $r): bool => $r['method'] === 'eth_getLogs');
check('no read below a deploy block, no empty range', array_filter($logCalls, static fn (array $r): bool =>
    hexdec($r['params'][0]['fromBlock']) < $net['splitter_deploy_block'] || hexdec($r['params'][0]['toBlock']) < hexdec($r['params'][0]['fromBlock'])) === []);
check('no read below the window when the wallet sent nothing', array_filter($logCalls, static fn (array $r): bool => hexdec($r['params'][0]['fromBlock']) < $B2 - 10) === []);
$october = ['from' => $tsOf($B6 - 1000), 'to' => $tsOf($B6 + 10)];
$refund = $run($october + ['intents' => [$intent(['v' => 1, 'reference' => $REF3, 'mr' => 'INV-0930'])]]);
check('September payment, October refund: the October statement shows the refund, not the payment', $refund === [
    ['date' => $iso($B6), 'tx_hash' => $hash('a'), 'kind' => 'refund?', 'payer' => $P4, 'reference' => $REF3, 'merchant_ref' => 'INV-0930', 'gross' => '-5.000000', 'p2flux_fee' => '0.000000', 'network_fee' => '0.000000', 'net' => '-5.000000'],
], json_encode($refund));
check('a 1-day look-back (or none) does not reach a payment ~3.4 days back', $run($october + ['lookback_days' => 1]) === [] && $run($october + ['lookback_days' => 0]) === []);
$refunds = $run(['wallet' => $addr('7')]);
check('refunds: P5 pays 10 and 1, the wallet sends 10, 10, 10, 1 - one -10 and one -1, the other 10s are not refunds',
    array_map(static fn (array $r): array => [$r['kind'], $r['reference'], $r['net']], $refunds) === [
        ['payment', $hash('5'), '9.900000'], ['payment', $hash('6'), '0.990000'], ['refund?', $hash('5'), '-10.000000'], ['refund?', $hash('6'), '-1.000000'],
    ], json_encode($refunds));
check('refunds: CSV byte-identical to the JS SDK', Statement::toCsv($refunds) === file_get_contents(__DIR__ . '/fixtures/statement-refunds.csv'));
check('a wallet with nothing in the window is an empty list', $run(['wallet' => $addr('c')]) === []);
foreach (['bad wallet' => ['wallet' => 'nope'], 'from after to' => ['from' => $tsOf($B2), 'to' => $tsOf($B1)], 'unknown network' => ['network' => 'mars'], 'negative lookback_days' => ['lookback_days' => -1]] as $label => $bad) {
    $threw = false;
    try {
        $run($bad);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check("{$label} is an InvalidArgumentException", $threw);
}
$threw = false;
try {
    $run(['transport' => static fn (): array => [503, []]]);
} catch (RuntimeException) {
    $threw = true;
}
check('an RPC that keeps failing is an error, not a short statement', $threw);

// --- currencies: USD 1:1, EUR and GBP at the ECB rate of the row's day, from the API's /v1/rates ----
$asked = [];
$withRates = static function (callable $rpc) use (&$asked): callable {
    return static function (string $url, array $payload, int $timeout) use ($rpc, &$asked): array {
        if (!str_ends_with($url, '/v1/rates')) {
            return $rpc($url, $payload, $timeout);
        }
        $asked[] = $payload;
        $rates = [];
        for ($d = strtotime($payload['from'] . 'T00:00:00Z'); $d <= strtotime($payload['to'] . 'T00:00:00Z'); $d += 86400) {
            $rates[gmdate('Y-m-d', $d)] = ['USD' => 1.0799, 'GBP' => 0.83728, 'rate_date' => gmdate('Y-m-d', $d)];
        }

        return [200, ['source' => 'ECB', 'base' => 'EUR', 'fetched_at' => 1, 'rates' => $rates]];
    };
};
$FIXTURE = json_decode((string) file_get_contents(__DIR__ . '/fixtures/statement-currencies.json'), true);
$rows = $run(['currencies' => ['EUR', 'GBP'], 'api_url' => 'https://api.p2flux.example', 'transport' => $withRates($stub),
    'intents' => [$intent(['v' => 1, 'reference' => $REF1, 'mr' => 'INV-1042'])]]);
check('currencies: one rates call over the rows\' days', count($asked) === 1 && $asked[0] === ['from' => substr($rows[0]['date'], 0, 10), 'to' => substr(end($rows)['date'], 0, 10)], json_encode($asked));
check('currencies: value_usd 1:1, EUR and GBP of net, half away from zero', array_map(static fn (array $r): array => [$r['net'], $r['value_usd'], $r['value_eur'], $r['value_gbp']], $rows) === [
    ['9.900000', '9.90', '9.17', '7.68'], ['12.275000', '12.28', '11.37', '9.52'], ['4.900000', '4.90', '4.54', '3.80'], ['-1.000000', '-1.00', '-0.93', '-0.78'],
], json_encode($rows));
check('currencies: generic CSV is byte-identical to the JS SDK', Statement::toCsv($rows) === $FIXTURE['generic']);
check('currencies: xero CSV is byte-identical to the JS SDK', Statement::toCsv($rows, 'xero') === $FIXTURE['xero']);
check('currencies: quickbooks CSV is byte-identical to the JS SDK', Statement::toCsv($rows, 'quickbooks') === $FIXTURE['quickbooks']);
$huge = null;
try {
    $run(['wallet' => $addr('6'), 'currencies' => ['EUR', 'GBP'], 'transport' => $withRates($stub)]);
} catch (Throwable $e) {
    $huge = $e;
}
check('a row too large for the currency math is a RuntimeException, not a TypeError', $huge instanceof RuntimeException, $huge === null ? 'no error' : get_class($huge) . ': ' . $huge->getMessage());
$gbp = $run(['currencies' => ['GBP'], 'transport' => $withRates($stub)]);
check('GBP only: value_usd, value_gbp, rate_date', array_slice(array_keys($gbp[0]), -4) === ['net', 'value_usd', 'value_gbp', 'rate_date']);
$asked = [];
$plain = $run(['transport' => $withRates($stub)]);
check('no currencies: no rates call, no new keys', $asked === [] && !isset($plain[0]['value_usd']));
foreach ([
    'a day without a rate' => static fn (string $u, array $p, int $t): array => str_ends_with($u, '/v1/rates') ? [200, ['rates' => []]] : $stub($u, $p, $t),
    'rates unavailable' => static fn (string $u, array $p, int $t): array => str_ends_with($u, '/v1/rates') ? [503, ['error' => 'RATES_UNAVAILABLE']] : $stub($u, $p, $t),
] as $label => $transport) {
    $threw = false;
    try {
        $run(['currencies' => ['EUR'], 'transport' => $transport]);
    } catch (RuntimeException) {
        $threw = true;
    }
    check("{$label} is an error", $threw);
}
$threw = false;
try {
    $run(['currencies' => ['JPY']]);
} catch (InvalidArgumentException) {
    $threw = true;
}
check('an unknown currency is refused', $threw);

// --- CSV: same bytes as the JS SDK ------------------------------------------------------------
$ROWS = [
    ['date' => '2026-10-01T12:00:00.000Z', 'tx_hash' => $hash('1'), 'kind' => 'payment', 'payer' => $P1, 'reference' => $REF1, 'merchant_ref' => '-INV,"1"', 'gross' => '10.000000', 'p2flux_fee' => '0.100000', 'network_fee' => '0.000000', 'net' => '9.900000'],
    ['date' => '2026-10-02T08:30:00.000Z', 'tx_hash' => $hash('4'), 'kind' => 'refund?', 'payer' => $P1, 'reference' => $REF1, 'merchant_ref' => '', 'gross' => '-1.000000', 'p2flux_fee' => '0.000000', 'network_fee' => '0.000000', 'net' => '-1.000000'],
];
$h1 = $hash('1');
$h4 = $hash('4');
check('generic CSV', Statement::toCsv($ROWS) === implode("\r\n", [
    'date,tx_hash,kind,payer,reference,merchant_ref,gross,p2flux_fee,network_fee,net',
    "2026-10-01T12:00:00.000Z,{$h1},payment,{$P1},{$REF1},\"'-INV,\"\"1\"\"\",10.000000,0.100000,0.000000,9.900000",
    "2026-10-02T08:30:00.000Z,{$h4},refund?,{$P1},{$REF1},,-1.000000,0.000000,0.000000,-1.000000",
]) . "\r\n");
check('xero CSV', Statement::toCsv($ROWS, 'xero') === implode("\r\n", [
    'Date,Amount,Payee,Description,Reference',
    "01/10/2026,9.90,{$P1},\"P2Flux payment {$h1}: gross 10.000000, P2Flux fee 0.100000, network fee 0.000000, net 9.900000\",\"'-INV,\"\"1\"\"\"",
    "02/10/2026,-1.00,{$P1},\"P2Flux refund? {$h4}: gross -1.000000, P2Flux fee 0.000000, network fee 0.000000, net -1.000000\",{$REF1}",
]) . "\r\n");
check('quickbooks CSV', Statement::toCsv($ROWS, 'quickbooks') === implode("\r\n", [
    'Date,Description,Amount',
    "10/01/2026,\"P2Flux payment -INV,\"\"1\"\" {$h1}: gross 10.000000, P2Flux fee 0.100000, network fee 0.000000, net 9.900000\",9.90",
    "10/02/2026,\"P2Flux refund? {$REF1} {$h4}: gross -1.000000, P2Flux fee 0.000000, network fee 0.000000, net -1.000000\",-1.00",
]) . "\r\n");
$nets = ['0.004999', '0.005000', '-0.005000', '-0.004999', '1234.565000', '0.000000'];
$netRows = array_map(static fn (string $n): array => ['merchant_ref' => '', 'gross' => $n, 'net' => $n] + $ROWS[0], $nets);
$amounts = static fn (string $csv, int $col): array => array_map(static fn (string $l): string => array_slice(explode(',', $l), $col)[0], array_slice(explode("\r\n", trim($csv)), 1));
$want = ['0.00', '0.01', '-0.01', '0.00', '1234.57', '0.00'];
check('xero and quickbooks amounts: 2 decimals, half away from zero; generic keeps 6',
    $amounts(Statement::toCsv($netRows, 'xero'), 1) === $want && $amounts(Statement::toCsv($netRows, 'quickbooks'), -1) === $want && $amounts(Statement::toCsv($netRows), -1) === $nets,
    json_encode([$amounts(Statement::toCsv($netRows, 'xero'), 1), $amounts(Statement::toCsv($netRows, 'quickbooks'), -1)]));
$threw = false;
try {
    Statement::toCsv($ROWS, 'excel');
} catch (InvalidArgumentException) {
    $threw = true;
}
check('an unknown format is refused', $threw);

// --- RPC: batched spans, one Transfer scan, 429 backoff ---------------------------------------
$count = static function (string $method) use (&$seen): int {
    return count(array_filter($seen, static fn (array $r): bool => $r['method'] === $method));
};
$wide = ['from' => $tsOf($B1 - 30 * 43200), 'to' => $tsOf($B5 + 10)];
[$seen, $requests] = [[], 0];
$rows30 = $run($wide + ['transport' => $makeStub(1000000)]);
check('30 days: getLogs spans 20 to a batch, few HTTP requests', $requests <= 40, "requests: {$requests}");
check('native payers from one Transfer scan, no receipt', $count('eth_getTransactionReceipt') === 0);
check('the same rows as with a node that refuses wide ranges', $rows30 === $run($wide));
[$seen, $requests] = [[], 0];
$w4 = $run(['wallet' => $addr('e')]);
check('a payment whose transfer is not in the logs: payer from the receipt', ($w4[0]['payer'] ?? '') === $addr('5') && $count('eth_getTransactionReceipt') === 1, json_encode([$w4, $count('eth_getTransactionReceipt')]));
[$seen, $requests] = [[], 0];
$run(['transport' => $makeStub(1000000)]);
$clean = $count('eth_getLogs');
[$seen, $requests] = [[], 0];
$rows429 = $run(['transport' => $makeStub(1000000, static fn (int $n): int => $n === 5 ? 429 : 200)]);
check('HTTP 429 is retried, never taken for "range too large"', count($rows429) === 4 && $count('eth_getLogs') === $clean, "getLogs {$count('eth_getLogs')} vs {$clean}");
[$seen, $requests] = [[], 0];
$threw = null;
try {
    $run(['transport' => $makeStub(5000, static fn (int $n): int => $n >= 5 ? 429 : 200)]);
} catch (RuntimeException $e) {
    $threw = $e;
}
check('always 429: an error after a few backed-off rounds', $threw !== null && str_contains($threw->getMessage(), '429') && $requests <= 5 + 4, "requests: {$requests}"); // 5 block reads, then 1 + 3 retries

// --- dates: no block time assumed; look-back: deploy-block floor, pruned nodes ---------------------
$fast = static fn (int $n): int => GENESIS + intdiv($n, 5); // 0.2 s a block: five blocks share a second
foreach (['0.2 s' => $fast, '2 s' => $tsOf] as $pace => $tsAt) {
    $exact = $run(['from' => $tsAt($B2), 'to' => $tsAt($B3), 'transport' => $makeStub(5000, null, $tsAt)]);
    $outside = $run(['from' => $tsAt($B2) + 1, 'to' => $tsAt($B3) - 1, 'transport' => $makeStub(5000, null, $tsAt)]);
    check("at {$pace} a block the window is exactly the first block >= from to the last <= to",
        array_column($exact, 'tx_hash') === [$hash('2'), $hash('3')] && $outside === [] && $exact[0]['date'] === gmdate('Y-m-d\TH:i:s.000\Z', $tsAt($B2)), json_encode(array_column($exact, 'tx_hash')));
}
$floor = min($net['splitter_deploy_block'], $net['sponsored_splitter_deploy_block'], $net['recurring_deploy_block']);
$seen = [];
$run($october);
$lowest = min(array_map(static fn (array $r): int => hexdec($r['params'][0]['fromBlock']), array_filter($seen, static fn (array $r): bool => $r['method'] === 'eth_getLogs')));
check('the look-back starts no lower than the deploy block', $lowest >= $floor, "{$lowest} < {$floor}");
$pruned = static function (int $earliest) use ($run, $october, $makeStub): array|string {
    try {
        return $run($october + ['transport' => $makeStub(5000, null, null, $earliest)]);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
};
check('a pruned node shortens the look-back: the refund of an older payment is unmatched, not an error', $pruned(46350000) === [], json_encode($pruned(46350000)));
check('kept far enough back, the look-back reaches the payment', is_array($pruned(46200000)) && count($pruned(46200000)) === 1);
check('the window itself beyond what the node keeps is an error, never a short statement', is_string($pruned($B6)) && str_contains($pruned($B6), 'pruned'));

 // --- contracts v2 beside v1 ----------------------------------------------------------------------
$v2Run = static fn (string $wallet): array => $run(['wallet' => $wallet, 'from' => $tsOf($C1 - 10), 'to' => $tsOf($C5 + 10), 'transport' => $makeStub(5000, null, null, 0, 63100000)]);
$v2 = $v2Run($W5);
check('v1 + v2: Recurring v1, RecurringV2 and PaymentsV2 (both entrances) each once, with their own fees',
    array_map(static fn (array $r): array => [$r['kind'], $r['tx_hash'], $r['payer'], $r['reference'], $r['gross'], $r['p2flux_fee'], $r['network_fee'], $r['net']], $v2) === [
        ['subscription', $V2_LOGS[0]['transactionHash'], $P6, $SUB1, '1.000000', '0.020000', '0.100000', '0.880000'],
        ['subscription', $V2_LOGS[1]['transactionHash'], $P6, $SUB2, '1.000000', '0.015000', '0.050000', '0.935000'],
        ['payment', $V2_LOGS[2]['transactionHash'], $P6, $REF7, '10.000000', '0.100000', '0.050000', '9.850000'],
        ['subscription', $V2_LOGS[3]['transactionHash'], $P6, $SUB1, '1.000000', '0.020000', '0.100000', '0.880000'],
        ['payment', $V2_LOGS[4]['transactionHash'], $P7, $REF8, '2.000000', '0.030000', '0.000000', '1.970000'],
        ['refund?', $V2_LOGS[5]['transactionHash'], $P7, $REF8, '-2.000000', '0.000000', '0.000000', '-2.000000'],
    ], json_encode($v2));
$sum = static fn (array $rows, string $k): int => array_sum(array_map(static fn (array $r): int => (int) str_replace('.', '', $r[$k]), $rows));
check('v1 + v2: totals exact (gross 13.00, fee 0.185, network fee 0.30, net 12.515; the buyer\'s gas reimbursement in none)',
    [$sum($v2, 'gross'), $sum($v2, 'p2flux_fee'), $sum($v2, 'network_fee'), $sum($v2, 'net')] === [13000000, 185000, 300000, 12515000]);
$dup = $v2Run($W6);
check('a log served twice is one row', array_column($dup, 'net') === ['0.935000', '9.850000'], json_encode($dup));

echo $failures === 0 ? "\nstatement OK\n" : "\n{$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
