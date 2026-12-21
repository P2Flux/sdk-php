<?php

declare(strict_types=1);

namespace P2Flux;

/**
 * An accounting statement for one receiving wallet, read straight from the chain - the same rows and
 * CSV formats as the JS SDK's `@p2flux/sdk/statement`.
 *
 *   $rows = Statement::statement(['wallet' => '0xYourWallet', 'from' => strtotime('2026-10-01'), 'to' => strtotime('2026-11-01')]);
 *   file_put_contents('october.csv', Statement::toCsv($rows, 'xero'));
 *
 * No API call, no key, no dependency: raw JSON-RPC to public endpoints (or your own), so the numbers do
 * not depend on P2Flux being up - or honest. One row per settlement to the wallet (one-time payments
 * through the splitter, the sponsored splitter and PaymentsV2; subscription charges on Recurring v1 and
 * RecurringV2) and per probable refund: a
 * USDC transfer from the wallet back to a payer, after their payment and no larger than what is left
 * of it (each payment is refunded at most up to its gross) (`kind` 'refund?' - a transfer cannot say why it was sent). The payment may be up to lookback_days (default
 * 90) before `from`: a September payment refunded in October is on the October statement as a refund,
 * without the September payment as a row. Amounts are decimal USDC; a refund is negative. `merchant_ref` is filled from the intents you pass, decoded locally.
 *
 * Row keys: date (ISO 8601 UTC), tx_hash, kind (payment|subscription|refund?), payer, reference,
 * merchant_ref, gross, p2flux_fee, network_fee (merchant-funded), net (what reached the wallet).
 *
 * currencies ['EUR', 'GBP'] adds value_usd (net, USDC booked as USD 1:1), value_eur, value_gbp (2
 * decimals) and rate_date: the ECB euro reference rate of the row's day (UTC), the last published day
 * before a weekend or holiday. Rates from the P2Flux API's /v1/rates (api_url); only dates are sent.
 */
final class Statement
{
    /**
     * Addresses and deploy blocks (the floor of every log search), as pinned in the P2Flux checkout and
     * the API's registry. `retired_*` list settlement contracts replaced by a rotation (none yet).
     */
    public const NETWORKS = [
        'base' => [
            'chain_id' => 8453,
            'rpc_urls' => ['https://mainnet.base.org', 'https://base-rpc.publicnode.com'],
            'usdc' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
            'splitter' => '0x5A3bD0945cd0C80B124870881dE49a717D20E0D0',
            'splitter_deploy_block' => 50362015,
            'sponsored_splitter' => '0x95E18ec05D4282acB3aab7aD60325bA4EEeEa8df',
            'sponsored_splitter_deploy_block' => 50966621,
            'recurring' => '0xb415A9910Ef627e3bEF10F5Cb9DC92a3271e0975',
            'recurring_deploy_block' => 50362127,
            // contracts v2, core manifests/base-mainnet-v2.json
            'payments_v2' => '0x5915dc4808d0b04588cec96c186c71777f5523b6',
            'payments_v2_deploy_block' => 62901336,
            'recurring_v2' => '0x5ca68e8df8409df35434b35e93fcbc81d9de7919',
            'recurring_v2_deploy_block' => 62901346,
            'retired_splitters' => [],
            'retired_sponsored_splitters' => [],
        ],
        'base-sepolia' => [
            'chain_id' => 84532,
            'rpc_urls' => ['https://sepolia.base.org', 'https://base-sepolia-rpc.publicnode.com'],
            'usdc' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
            'splitter' => '0x3120aa022437db5c6d0439ac7f7852ce8b38e70f',
            'splitter_deploy_block' => 45512197,
            'sponsored_splitter' => '0x876f7b98e8c06291ec916a3223a92038b0a8774f',
            'sponsored_splitter_deploy_block' => 46433064,
            'recurring' => '0x394c3fe285168f333ebf29e8f3585039328f2a73',
            'recurring_deploy_block' => 45635698,
            // contracts v2, core manifests/base-sepolia-v2.json
            'payments_v2' => '0xec2ffaa31fb6ae9d2fcd48119c8c5c2c4e1df780',
            'payments_v2_deploy_block' => 63018199,
            'recurring_v2' => '0xfbc650689fea1dbc23113841d8fd0be4992faca3',
            'recurring_v2_deploy_block' => 63018202,
            'retired_splitters' => [],
            'retired_sponsored_splitters' => [],
        ],
    ];

    /** keccak256 of each event signature (checked against the signatures in tests/statement.php). */
    public const TOPICS = [
        'paid' => '0xa35447e6a2d0a89ecfb9d70336046be4a4ab0c579634503abd6ae7b4891dfc3c',
        'sponsored_paid' => '0x416cb67c4e5d87dd0e97ed23f9840596617678f78a7476b9c32f6d5521124ff6',
        'subscription_charged' => '0x5b2b67b5b5878335a49150eeee6843fb39976a9d48ab7015c6dc3d0136795ff3', // Recurring v1 and RecurringV2
        // PaymentSettled(bytes32 indexed id, bytes32 indexed ref, address indexed recipient, payer, amount, fee, fixedFee, gasReimbursement, uint8 entrance) - PaymentsV2
        'payment_settled' => '0x39fadd808d57968a215c96e3766767a28e547bd3895eb4cbf663f36aa815eb29',
        'transfer' => '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
    ];

    private const LOG_SPAN = 10000; // mainnet.base.org serves 10,000 blocks per eth_getLogs
    private const BATCH = 20;
    /** A node's refusal to serve blocks it no longer keeps (its "earliest available" block, when it says). */
    private const PRUNED = '/prun|earliest available|history (is )?(not |un)available/i';
    private const RETRIES = 3; // rounds after every URL answered HTTP 429
    private const BACKOFF_MS = 200; // doubled each round: 200, 400, 800
    private const COLUMNS = ['date', 'tx_hash', 'kind', 'payer', 'reference', 'merchant_ref', 'gross', 'p2flux_fee', 'network_fee', 'net'];
    private const VALUE_COLUMNS = ['value_usd', 'value_eur', 'value_gbp', 'rate_date'];
    private const AMOUNTS = ['gross', 'p2flux_fee', 'network_fee', 'net', 'value_usd', 'value_eur', 'value_gbp'];

    /** @var callable(string, array<int|string, mixed>, int): array{0: int, 1: array<int|string, mixed>} */
    private $transport;

    /** @param list<string> $urls */
    private function __construct(private readonly array $urls, ?callable $transport, private readonly int $timeout)
    {
        $this->transport = $transport ?? new CurlTransport($timeout);
    }

    /**
     * The statement rows for a wallet between two times, oldest first.
     *
     * @param array{wallet: string, from: int|\DateTimeInterface, to: int|\DateTimeInterface, network?: 'base'|'base-sepolia', rpc_urls?: list<string>, intents?: list<string>, lookback_days?: int, currencies?: list<'EUR'|'GBP'>, api_url?: string, transport?: callable, timeout?: int} $options
     *        from/to are inclusive (unix seconds or a DateTime). network defaults to 'base'; rpc_urls to
     *        its public keyless endpoints, tried in order. intents (from createPayment) fill merchant_ref.
     *        lookback_days (default 90, 0 = only the window): how far before `from` to look for the payment
     *        a refund in the window returns; read only when the wallet sent USDC in the window, never rows.
     *        currencies (default none) adds value_usd/value_eur/value_gbp and rate_date, rates from
     *        api_url (default https://api.p2flux.com) /v1/rates.
     *        transport has the client's signature: (url, payload, timeout) => [httpStatus, decodedBody].
     * @return list<array{date: string, tx_hash: string, kind: string, payer: string, reference: string, merchant_ref: string, gross: string, p2flux_fee: string, network_fee: string, net: string}>
     */
    public static function statement(array $options): array
    {
        $net = self::NETWORKS[$options['network'] ?? 'base'] ?? null;
        if ($net === null) {
            throw new \InvalidArgumentException('unknown network: ' . (string) ($options['network'] ?? ''));
        }
        $wallet = (string) ($options['wallet'] ?? '');
        if (preg_match('/^0x[0-9a-fA-F]{40}$/', $wallet) !== 1) {
            throw new \InvalidArgumentException('wallet must be a 0x address');
        }
        $seconds = static fn (mixed $t): ?int => $t instanceof \DateTimeInterface ? $t->getTimestamp() : (is_int($t) ? $t : null);
        $fromTs = $seconds($options['from'] ?? null);
        $toTs = $seconds($options['to'] ?? null);
        if ($fromTs === null || $toTs === null || $fromTs > $toTs) {
            throw new \InvalidArgumentException('from must be a time before to');
        }
        $lookbackDays = $options['lookback_days'] ?? 90;
        if (!is_int($lookbackDays) || $lookbackDays < 0) {
            throw new \InvalidArgumentException('lookback_days must be a whole number of days, 0 or more');
        }
        $currencies = $options['currencies'] ?? [];
        if (!is_array($currencies) || array_diff($currencies, ['EUR', 'GBP']) !== []) {
            throw new \InvalidArgumentException("currencies may name 'EUR' and 'GBP'");
        }
        $self = new self($options['rpc_urls'] ?? $net['rpc_urls'], $options['transport'] ?? null, $options['timeout'] ?? 60);
        $rows = $self->rows($net, strtolower($wallet), $fromTs, $toTs, $lookbackDays, self::merchantRefs($options['intents'] ?? []));

        return $currencies === [] ? $rows : $self->withValues($rows, $currencies, rtrim($options['api_url'] ?? 'https://api.p2flux.com', '/'));
    }

    /**
     * The rows with value_usd/eur/gbp and rate_date, rates from the API in chunks of at most 366 days.
     * Same integers and rounding (half away from zero) as the JS SDK, so the CSV bytes match.
     *
     * @param list<array<string, string>> $rows
     * @param list<string> $currencies
     * @return list<array<string, string>>
     */
    private function withValues(array $rows, array $currencies, string $apiUrl): array
    {
        if ($rows === []) {
            return $rows;
        }
        $days = [];
        $first = strtotime(substr($rows[0]['date'], 0, 10) . 'T00:00:00Z');
        $last = strtotime(substr($rows[count($rows) - 1]['date'], 0, 10) . 'T00:00:00Z');
        for ($a = $first; $a <= $last; $a += 366 * 86400) {
            $range = ['from' => gmdate('Y-m-d', $a), 'to' => gmdate('Y-m-d', min($last, $a + 365 * 86400))];
            [$status, $body] = ($this->transport)($apiUrl . '/v1/rates', $range, $this->timeout);
            if ($status >= 400 || !is_array($body['rates'] ?? null)) {
                throw new \RuntimeException('P2Flux /v1/rates: ' . (string) ($body['error'] ?? "HTTP {$status}"));
            }
            $days = $body['rates'] + $days;
        }
        $rate5 = static function (mixed $r): int {
            if (!is_int($r) && !is_float($r) || $r <= 0) {
                throw new \RuntimeException('P2Flux /v1/rates: not a rate');
            }

            return (int) round($r * 100000);
        };

        return array_map(static function (array $r) use ($days, $currencies, $rate5): array {
            $day = $days[substr($r['date'], 0, 10)] ?? null;
            if (!is_array($day)) {
                throw new \RuntimeException('no ECB rate for ' . substr($r['date'], 0, 10));
            }
            $usd = $rate5($day['USD'] ?? null);
            $units = (int) str_replace('.', '', $r['net']);
            $r['value_usd'] = self::cents(self::roundDiv($units, 10000));
            if (in_array('EUR', $currencies, true)) {
                $r['value_eur'] = self::cents(self::roundDiv(self::mul($units, 100000), $usd * 10000));
            }
            if (in_array('GBP', $currencies, true)) {
                $r['value_gbp'] = self::cents(self::roundDiv(self::mul($units, $rate5($day['GBP'] ?? null)), $usd * 10000));
            }
            $r['rate_date'] = (string) $day['rate_date'];

            return $r;
        }, $rows);
    }

    /** a * b, or a RuntimeException when it would overflow PHP's int (it turns into a float). */
    private static function mul(int $a, int $b): int
    {
        $p = $a * $b;
        if (!is_int($p)) {
            throw new \RuntimeException('amount too large for a currency value');
        }

        return $p;
    }

    /** n / d rounded half away from zero; d > 0. */
    private static function roundDiv(int $n, int $d): int
    {
        // ponytail: native ints - exact up to ~46M USDC in one row (2*|n| < PHP_INT_MAX); refuse beyond rather than round wrong.
        if (abs($n) > intdiv(PHP_INT_MAX, 2) - $d) {
            throw new \RuntimeException('amount too large for a currency value');
        }
        $q = intdiv(abs($n) * 2 + $d, 2 * $d);

        return $n < 0 ? -$q : $q;
    }

    private static function cents(int $c): string
    {
        $a = str_pad((string) abs($c), 3, '0', STR_PAD_LEFT);

        return ($c < 0 ? '-' : '') . substr($a, 0, -2) . '.' . substr($a, -2);
    }

    /**
     * The rows as CSV (CRLF line ends).
     *
     * - generic: every column, as in the rows.
     * - xero: a bank-statement import - Date (dd/mm/yyyy), Amount (net), Payee, Description, Reference
     *   (merchant_ref, else the on-chain reference).
     * - quickbooks: the 3-column bank upload - Date (mm/dd/yyyy), Description, Amount (net).
     *
     * The amount booked is net, what reached the wallet: 6 decimals in generic; Xero and QuickBooks take 2,
     * so their Amount is net rounded to cents (half away from zero, as the currency columns) and the
     * description keeps the exact 6-decimal gross, fees and net. Rows
     * with currencies values: generic adds the value columns; xero and quickbooks keep their layout
     * (amount in USD) and name the EUR/GBP values and the ECB day in the description.
     *
     * @param list<array<string, string>> $rows
     */
    public static function toCsv(array $rows, string $format = 'generic'): string
    {
        $fx = static fn (array $r): string => isset($r['rate_date'])
            ? (isset($r['value_eur']) ? ", EUR {$r['value_eur']}" : '') . (isset($r['value_gbp']) ? ", GBP {$r['value_gbp']}" : '') . " (ECB {$r['rate_date']})"
            : '';
        $describe = static fn (array $r): string => "{$r['tx_hash']}: gross {$r['gross']}, P2Flux fee {$r['p2flux_fee']}, network fee {$r['network_fee']}, net {$r['net']}" . $fx($r);
        // net to cents, half away from zero, as the currency columns.
        $amount = static fn (array $r): string => self::cents(self::roundDiv((int) str_replace('.', '', $r['net']), 10000));
        $date = static fn (array $r, bool $us): string => $us
            ? substr($r['date'], 5, 2) . '/' . substr($r['date'], 8, 2) . '/' . substr($r['date'], 0, 4)
            : substr($r['date'], 8, 2) . '/' . substr($r['date'], 5, 2) . '/' . substr($r['date'], 0, 4);
        if ($format === 'generic') {
            $columns = [...self::COLUMNS, ...array_values(array_filter(self::VALUE_COLUMNS, static fn (string $c): bool => isset($rows[0][$c])))];
            $lines = [implode(',', $columns)];
            foreach ($rows as $r) {
                $lines[] = implode(',', array_map(static fn (string $c): string => self::cell($r[$c] ?? '', !in_array($c, self::AMOUNTS, true)), $columns));
            }
        } elseif ($format === 'xero') {
            $lines = ['Date,Amount,Payee,Description,Reference'];
            foreach ($rows as $r) {
                $lines[] = implode(',', [$date($r, false), $amount($r), self::cell($r['payer']), self::cell("P2Flux {$r['kind']} " . $describe($r)), self::cell($r['merchant_ref'] !== '' ? $r['merchant_ref'] : $r['reference'])]);
            }
        } elseif ($format === 'quickbooks') {
            $lines = ['Date,Description,Amount'];
            foreach ($rows as $r) {
                $ref = $r['merchant_ref'] !== '' ? $r['merchant_ref'] : $r['reference'];
                $lines[] = implode(',', [$date($r, true), self::cell("P2Flux {$r['kind']} {$ref} " . $describe($r)), $amount($r)]);
            }
        } else {
            throw new \InvalidArgumentException("unknown CSV format: {$format}");
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    /** A CSV cell: quoted when needed; a text cell a spreadsheet would run as a formula gets a leading '. */
    private static function cell(string $value, bool $text = true): string
    {
        $v = $text && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'{$value}" : $value;

        return preg_match('/[",\r\n]/', $v) === 1 ? '"' . str_replace('"', '""', $v) . '"' : $v;
    }

    /**
     * @param array<string, mixed> $net
     * @param array<string, string> $refs
     * @return list<array<string, string>>
     */
    private function rows(array $net, string $wallet, int $fromTs, int $toTs, int $lookbackDays, array $refs): array
    {
        $walletTopic = self::topicOf($wallet);
        $latest = $this->block('latest');
        // Nothing settles below the oldest contract's deploy block: no search or scan goes there.
        $floor = min($net['splitter_deploy_block'], $net['sponsored_splitter_deploy_block'], $net['recurring_deploy_block'],
            ...array_values(array_filter([$net['payments_v2_deploy_block'] ?? null, $net['recurring_v2_deploy_block'] ?? null], 'is_int')),
            ...array_column(array_merge($net['retired_splitters'], $net['retired_sponsored_splitters']), 'deploy_block'));
        $back = min(10000, $latest['n'] - $floor);
        $recent = $back > 0 ? $this->block($latest['n'] - $back) : $latest;
        $pace = $recent['ts'] < $latest['ts'] ? ($latest['ts'] - $recent['ts']) / $back : 1.0;
        $fromBlock = $this->firstBlockAt($fromTs, $latest, $pace, $floor);
        $toBlock = $this->firstBlockAt($toTs + 1, $latest, $pace, $floor) - 1;
        $entries = [];
        $row = static function (array $l, string $kind, string $payer, string $reference, int $gross, int $fee, int $networkFee, int $netUnits) use ($refs): array {
            return [
                'block' => hexdec($l['blockNumber']),
                'index' => hexdec($l['logIndex']),
                'gross' => $gross,
                'row' => [
                    'tx_hash' => $l['transactionHash'],
                    'kind' => $kind,
                    'payer' => strtolower($payer),
                    'reference' => strtolower($reference),
                    'merchant_ref' => $refs[strtolower($reference)] ?? '',
                    'gross' => self::usdc($gross),
                    'p2flux_fee' => self::usdc($fee),
                    'network_fee' => self::usdc($networkFee),
                    'net' => self::usdc($netUnits),
                ],
            ];
        };

        // Payments and subscription charges to the wallet in blocks [lo, hi].
        $settlements = function (int $lo, int $hi) use (&$entries, $row, $net, $wallet, $walletTopic): void {
            $scan = function (string $address, int $deployBlock, array $topics) use ($lo, $hi): array {
                $a = max($lo, $deployBlock);

                return $a > $hi ? [] : $this->getLogs($address, $topics, $a, $hi);
            };

            // One-time payments through the splitter: the payer is whoever's USDC reached the wallet in that transaction.
            $paid = [];
            foreach (array_merge([['address' => $net['splitter'], 'deploy_block' => $net['splitter_deploy_block']]], $net['retired_splitters']) as $c) {
                array_push($paid, ...$scan($c['address'], $c['deploy_block'], [self::TOPICS['paid'], null, $walletTopic]));
            }
            /* The payer: the sender of the USDC transfer of net to the wallet in that transaction - one Transfer
             * scan over the payments' blocks; a transaction without one (none seen yet) falls back to its receipt. */
            $payerIn = static function (array $logs, int $netUnits) use ($net, $wallet): ?string {
                foreach ($logs as $r) {
                    if (strtolower($r['address']) === strtolower($net['usdc']) && ($r['topics'][0] ?? '') === self::TOPICS['transfer']
                        && self::addressOf($r['topics'][2] ?? '') === $wallet && (self::words($r['data'])[0] ?? -1) === $netUnits) {
                        return self::addressOf($r['topics'][1]);
                    }
                }

                return null;
            };
            $byTx = [];
            if ($paid !== []) {
                $blocks = array_map(static fn (array $l): int => hexdec($l['blockNumber']), $paid);
                foreach ($this->getLogs($net['usdc'], [self::TOPICS['transfer'], null, $walletTopic], min($blocks), max($blocks)) as $t) {
                    $byTx[strtolower($t['transactionHash'])][] = $t;
                }
            }
            $unmatched = array_values(array_filter($paid, static fn (array $l): bool => $payerIn($byTx[strtolower($l['transactionHash'])] ?? [], self::words($l['data'])[0] ?? 0) === null));
            $receipts = $this->rpc(array_map(static fn (array $l): array => ['eth_getTransactionReceipt', [$l['transactionHash']]], $unmatched));
            $receiptOf = [];
            foreach ($unmatched as $i => $l) {
                $receiptOf[strtolower($l['transactionHash'])] = $receipts[$i];
            }
            foreach ($paid as $l) {
                [$netUnits, $fee] = self::words($l['data']) + [0, 0];
                $tx = strtolower($l['transactionHash']);
                $payer = array_key_exists($tx, $receiptOf)
                    ? ($payerIn($receiptOf[$tx]['logs'] ?? [], $netUnits) ?? (string) ($receiptOf[$tx]['from'] ?? ''))
                    : $payerIn($byTx[$tx], $netUnits);
                $entries[] = $row($l, 'payment', (string) $payer, $l['topics'][1], $netUnits + $fee, $fee, 0, $netUnits);
            }

            // Sponsored: the merchant funds the fee and the fixed network fee out of the amount; the buyer's quoted network fee is on top.
            foreach (array_merge([['address' => $net['sponsored_splitter'], 'deploy_block' => $net['sponsored_splitter_deploy_block']]], $net['retired_sponsored_splitters']) as $c) {
                foreach ($scan($c['address'], $c['deploy_block'], [self::TOPICS['sponsored_paid'], null, $walletTopic]) as $l) {
                    [$netUnits, $fee, , $fixed] = self::words($l['data']) + [0, 0, 0, 0];
                    $entries[] = $row($l, 'payment', self::addressOf($l['topics'][3]), $l['topics'][1], $netUnits + $fee + $fixed, $fee, $fixed, $netUnits);
                }
            }

            /* PaymentsV2, both entrances: the merchant gets amount - fee - fixedFee (fixedFee 0 on self-pay); the
             * buyer's signed gas reimbursement is on top, not in the amount. The first data word is the payer. */
            foreach ($scan($net['payments_v2'], $net['payments_v2_deploy_block'], [self::TOPICS['payment_settled'], null, null, $walletTopic]) as $l) {
                [$amount, $fee, $fixed] = self::words('0x' . substr($l['data'], 66)) + [0, 0, 0];
                $entries[] = $row($l, 'payment', self::addressOf(substr($l['data'], 0, 66)), $l['topics'][2], $amount, $fee, $fixed, $amount - $fee - $fixed);
            }

            /* Subscription charges, Recurring v1 and RecurringV2 (the same event; on v2 networkFee is the registry's
             * fixed fee): net + fee + networkFee is the amount; the payer's gas reimbursement is on top. */
            foreach ([[$net['recurring'], $net['recurring_deploy_block']], [$net['recurring_v2'], $net['recurring_v2_deploy_block']]] as [$address, $deployBlock]) {
                foreach ($scan($address, $deployBlock, [self::TOPICS['subscription_charged'], null, null, $walletTopic]) as $l) {
                    [, $netUnits, $fee, $networkFee] = self::words($l['data']) + [0, 0, 0, 0];
                    $entries[] = $row($l, 'subscription', self::addressOf($l['topics'][2]), $l['topics'][1], $netUnits + $fee + $networkFee, $fee, $networkFee, $netUnits);
                }
            }
        };
        $settlements($fromBlock, $toBlock);

        // Probable refunds: USDC from the wallet in the window to a payer, later than one of their payments and no
        // larger. Only when the wallet sent anything are the look-back's payments read (they match, they are not rows).
        $sent = $this->getLogs($net['usdc'], [self::TOPICS['transfer'], $walletTopic], $fromBlock, $toBlock);
        if ($sent !== [] && $lookbackDays > 0) {
            /* A node that no longer keeps the look-back's oldest blocks shortens it to what it has (its "earliest
             * available" block; without one, no look-back): a refund of a payment older than that is unmatched -
             * not a row - instead of failing the statement. */
            $lookFrom = $this->firstBlockAt($fromTs - $lookbackDays * 86400, $latest, $pace, $floor);
            $kept = count($entries);
            while ($lookFrom < $fromBlock) {
                try {
                    $settlements($lookFrom, $fromBlock - 1);
                    break;
                } catch (\RuntimeException $e) {
                    if (preg_match(self::PRUNED, $e->getMessage()) !== 1) {
                        throw $e;
                    }
                    $entries = array_slice($entries, 0, $kept);
                    $earliest = preg_match('/earliest available:? *(\d+)/i', $e->getMessage(), $m) === 1 ? (int) $m[1] : 0;
                    $lookFrom = $earliest > $lookFrom ? $earliest : $fromBlock;
                }
            }
        }
        /* Each payment can be refunded up to its gross, once: a transfer matches only a payment with that much
         * left (the one with exactly that much left first, else the most recent with room), and uses it up. */
        $room = array_column($entries, 'gross');
        $settled = $entries;
        usort($sent, static fn (array $x, array $y): int => [hexdec($x['blockNumber']), hexdec($x['logIndex'])] <=> [hexdec($y['blockNumber']), hexdec($y['logIndex'])]);
        foreach ($sent as $l) {
            $to = self::addressOf($l['topics'][2]);
            $amount = self::words($l['data'])[0] ?? 0;
            $b = hexdec($l['blockNumber']);
            $index = hexdec($l['logIndex']);
            $original = null;
            foreach ($settled as $i => $e) {
                if ($e['row']['payer'] !== $to || !($e['block'] < $b || ($e['block'] === $b && $e['index'] < $index)) || $room[$i] < $amount) {
                    continue;
                }
                $exact = $room[$i] === $amount;
                $newer = $original === null || [$e['block'], $e['index']] > [$settled[$original]['block'], $settled[$original]['index']];
                $wasExact = $original !== null && $room[$original] === $amount;
                if ($original === null || ($exact && !$wasExact) || ($exact === $wasExact && $newer)) {
                    $original = $i;
                }
            }
            if ($original !== null) {
                $room[$original] -= $amount;
                $entries[] = $row($l, 'refund?', $to, $settled[$original]['row']['reference'], -$amount, 0, 0, -$amount);
            }
        }

        // Dates, one batched read per distinct block (the look-back's payments are below the window: no rows).
        $entries = array_values(array_filter($entries, static fn (array $e): bool => $e['block'] >= $fromBlock));
        $blocks = array_values(array_unique(array_column($entries, 'block')));
        $times = $this->rpc(array_map(static fn (int $n): array => ['eth_getBlockByNumber', ['0x' . dechex($n), false]], $blocks));
        $tsByBlock = [];
        foreach ($blocks as $i => $n) {
            $tsByBlock[$n] = hexdec($times[$i]['timestamp']);
        }

        $entries = array_values(array_filter($entries, static fn (array $e): bool => $tsByBlock[$e['block']] >= $fromTs && $tsByBlock[$e['block']] <= $toTs));
        usort($entries, static fn (array $x, array $y): int => [$x['block'], $x['index']] <=> [$y['block'], $y['index']]);

        return array_map(
            static fn (array $e): array => ['date' => gmdate('Y-m-d\TH:i:s.000\Z', $tsByBlock[$e['block']])] + $e['row'],
            $entries
        );
    }

    /**
     * Batched JSON-RPC over the URLs (20 calls a batch), the next URL on any failure; an error inside a
     * batch fails the batch - unless $each, where a call's own JSON-RPC error comes back in its place as a
     * RuntimeException. When every URL answered HTTP 429 the round is retried after a backoff.
     *
     * @param list<array{0: string, 1: list<mixed>}> $calls
     * @return list<mixed>
     */
    private function rpc(array $calls, bool $each = false): array
    {
        $out = [];
        foreach (array_chunk($calls, self::BATCH) as $chunk) {
            $batch = [];
            foreach ($chunk as $id => [$method, $params]) {
                $batch[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
            }
            $answers = null;
            $last = new \RuntimeException('no RPC URL');
            for ($round = 0; $answers === null; $round++) {
                $limited = false;
                foreach ($this->urls as $url) {
                    try {
                        [$status, $replies] = ($this->transport)($url, $batch, $this->timeout);
                        if ($status >= 400 || !array_is_list($replies)) {
                            $limited = $limited || $status === 429;
                            throw new \RuntimeException("RPC {$url}: HTTP {$status}");
                        }
                        $byId = array_column($replies, null, 'id');
                        $answers = [];
                        foreach (array_keys($chunk) as $id) {
                            $r = $byId[$id] ?? null;
                            if (!is_array($r) || isset($r['error']) || !array_key_exists('result', $r)) {
                                $error = new \RuntimeException("RPC {$url}: " . (string) ($r['error']['message'] ?? 'no answer'));
                                if (!$each) {
                                    throw $error;
                                }
                                $answers[] = $error;
                                continue;
                            }
                            $answers[] = $r['result'];
                        }
                        break;
                    } catch (\RuntimeException $e) { // P2FluxException (NETWORK_ERROR, curl timeout) is one too
                        $answers = null;
                        $last = $e;
                    }
                }
                if ($answers === null) {
                    if (!$limited || $round >= self::RETRIES) {
                        throw $last;
                    }
                    usleep(self::BACKOFF_MS * 1000 * 2 ** $round);
                }
            }
            array_push($out, ...$answers);
        }

        return $out;
    }

    /**
     * Every log matching $topics on $address in [from, to], oldest first: LOG_SPAN-block spans, 20 to a
     * batch; a span the node refuses (its own JSON-RPC error, e.g. range too large) is halved and asked again.
     *
     * @param list<mixed> $topics
     * @return list<array<string, mixed>>
     */
    private function getLogs(string $address, array $topics, int $from, int $to): array
    {
        $out = [];
        $spans = [];
        for ($a = $from; $a <= $to; $a += self::LOG_SPAN) {
            $spans[] = [$a, min($to, $a + self::LOG_SPAN - 1)];
        }
        while ($spans !== []) {
            $answers = $this->rpc(array_map(static fn (array $s): array => ['eth_getLogs', [['address' => $address, 'topics' => $topics, 'fromBlock' => '0x' . dechex($s[0]), 'toBlock' => '0x' . dechex($s[1])]]], $spans), true);
            $refused = [];
            foreach ($answers as $i => $logs) {
                [$a, $b] = $spans[$i];
                if (!$logs instanceof \RuntimeException) {
                    array_push($out, ...$logs);
                } elseif ($a === $b || preg_match(self::PRUNED, $logs->getMessage()) === 1) {
                    throw $logs; // pruned history: no half of it is served either
                } else {
                    $mid = intdiv($a + $b, 2);
                    array_push($refused, [$a, $mid], [$mid + 1, $b]);
                }
            }
            $spans = $refused;
        }
        // One row per log, even if a node repeats one: (tx, logIndex) is the log's identity.
        $once = [];
        foreach ($out as $l) {
            $once[strtolower($l['transactionHash']) . ':' . hexdec($l['logIndex'])] ??= $l;
        }
        $out = array_values($once);
        usort($out, static fn (array $x, array $y): int => [hexdec($x['blockNumber']), hexdec($x['logIndex'])] <=> [hexdec($y['blockNumber']), hexdec($y['logIndex'])]);

        return $out;
    }

    /** @return array{n: int, ts: int} */
    private function block(int|string $tag): array
    {
        [$b] = $this->rpc([['eth_getBlockByNumber', [$tag === 'latest' ? $tag : '0x' . dechex((int) $tag), false]]]);

        return ['n' => hexdec($b['number']), 'ts' => hexdec($b['timestamp'])];
    }

    /**
     * The first block at or after $ts ($latest['n'] + 1 when none), never below $floor. No block time is
     * assumed (Base Sepolia went from 2 s to 0.2 s a block): an estimate from the chain's own recent pace
     * ($pace, seconds a block), then galloped and bisected until two neighbouring blocks bracket $ts.
     *
     * @param array{n: int, ts: int} $latest
     */
    private function firstBlockAt(int $ts, array $latest, float $pace, int $floor): int
    {
        if ($ts > $latest['ts']) {
            return $latest['n'] + 1;
        }
        $at = fn (int $n): int => $this->block($n)['ts'];
        $lo = $floor - 1; // invariant: block lo is before $ts (floor - 1: below what may be read), block hi at or after it
        $hi = $latest['n'];
        $est = min($latest['n'], max($floor, $latest['n'] - (int) floor(($latest['ts'] - $ts) / $pace)));
        if ($at($est) >= $ts) {
            $hi = $est;
            for ($step = 1; $hi > $floor; $step *= 2) {
                $n = max($floor, $hi - $step);
                if ($at($n) < $ts) {
                    $lo = $n;
                    break;
                }
                $hi = $n;
            }
        } else {
            $lo = $est;
            for ($step = 1; ; $step *= 2) {
                $n = min($latest['n'], $lo + $step);
                if ($n === $latest['n'] || $at($n) >= $ts) {
                    $hi = $n;
                    break;
                }
                $lo = $n;
            }
        }
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if ($at($mid) >= $ts) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return $hi;
    }

    /**
     * reference (lowercase) => merchant_ref, read from the intents' own payloads.
     *
     * @param list<string> $intents
     * @return array<string, string>
     */
    private static function merchantRefs(array $intents): array
    {
        $map = [];
        foreach ($intents as $intent) {
            $json = base64_decode(strtr(explode('.', (string) $intent)[2] ?? '', '-_', '+/'), true);
            $p = is_string($json) ? json_decode($json, true) : null;
            // Decoded without the signature: only a value the API itself could have signed (MERCHANT_REF) is kept.
            if (is_array($p) && is_string($p['reference'] ?? null) && is_string($p['mr'] ?? null) && preg_match('~^[A-Za-z0-9._:/#-]{1,64}$~D', $p['mr']) === 1) {
                $map[strtolower($p['reference'])] = $p['mr'];
            }
        }

        return $map;
    }

    private static function topicOf(string $address): string
    {
        return '0x' . str_pad(strtolower(substr($address, 2)), 64, '0', STR_PAD_LEFT);
    }

    private static function addressOf(string $topic): string
    {
        return '0x' . strtolower(substr($topic, -40));
    }

    /**
     * The data's 32-byte words as ints. ponytail: int64 - USDC amounts fit by twelve orders of magnitude.
     *
     * @return list<int>
     */
    private static function words(string $data): array
    {
        $words = [];
        foreach ($data === '0x' ? [] : str_split(substr($data, 2), 64) as $w) {
            if (strlen($w) !== 64 || ltrim(substr($w, 0, 49), '0') !== '') {
                throw new \UnexpectedValueException('log value out of range');
            }
            $words[] = (int) hexdec(substr($w, 49));
        }

        return $words;
    }

    private static function usdc(int $units): string
    {
        $s = str_pad((string) abs($units), 7, '0', STR_PAD_LEFT);

        return ($units < 0 ? '-' : '') . substr($s, 0, -6) . '.' . substr($s, -6);
    }
}
