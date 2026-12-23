<?php

namespace App\Payments;

use App\Utils\NanoPayment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Nano (XNO) paid straight to the admin's own account, with no payment provider.
 *
 * Nano has no memo field, so each order asks for its own exact amount: the price in
 * XNO rounded up to 0.001 XNO plus a tag in the last three micro-XNO digits. Nano has
 * no fees, so the account receives exactly that amount. `php artisan check:nano`
 * (scheduled every minute) reads the account from a node and marks the order paid.
 * There is no callback, so notify() never accepts anything.
 */
class Nano {
    public const DEFAULT_RPC = 'https://node.somenano.com/proxy';

    /** Pending orders are cancelled after 2 hours (OrderHandleJob); keep the quote a bit longer. */
    public const QUOTE_TTL = 3 * 3600;

    public function __construct($config)
    {
        $this->config = $config;
    }

    public function form()
    {
        return [
            'nano_address' => [
                'label' => '收款地址',
                'description' => '你自己的 Nano 账户地址（nano_ 开头），用户直接付款到这个地址',
                'type' => 'input',
            ],
            'xno_price' => [
                'label' => 'XNO 价格',
                'description' => '1 XNO 等于多少站点货币，留空则每 5 分钟从 CoinGecko 获取（按站点货币设置）',
                'type' => 'input',
            ],
            'rpc_url' => [
                'label' => '节点 RPC 地址',
                'description' => '用于查账的 Nano 节点 RPC，留空使用公共节点 ' . self::DEFAULT_RPC,
                'type' => 'input',
            ]
        ];
    }

    public function pay($order)
    {
        $address = trim((string)($this->config['nano_address'] ?? ''));
        if (!NanoPayment::isValidAddress($address)) {
            abort(500, 'Nano 收款地址无效');
        }
        $key = self::quoteKey((int)$this->config['id'], $order['trade_no']);
        $quote = Cache::get($key);
        if (!is_array($quote) || ($quote['total'] ?? null) !== (int)$order['total_amount']) {
            $price = $this->price();
            if ($price <= 0) {
                abort(500, '暂时无法获取 XNO 价格，请稍后再试');
            }
            $quote = [
                'total' => (int)$order['total_amount'],
                'micro' => NanoPayment::expectedMicro((int)$order['total_amount'], $price, $order['trade_no']),
                'since' => time()
            ];
            Cache::put($key, $quote, self::QUOTE_TTL);
        }

        return [
            'type' => 0, // 0:qrcode 1:url
            'data' => NanoPayment::paymentUri($address, $quote['micro'])
        ];
    }

    public function notify($params)
    {
        // No provider calls back: payments are found by `check:nano`.
        return false;
    }

    public static function quoteKey(int $paymentId, string $tradeNo): string
    {
        return 'nano_payment_quote:' . $paymentId . ':' . $tradeNo;
    }

    private function price(): float
    {
        $fixed = trim((string)($this->config['xno_price'] ?? ''));
        if ($fixed !== '') {
            return is_numeric($fixed) ? (float)$fixed : 0.0;
        }
        $currency = strtolower((string)config('v2board.currency', 'CNY'));
        $key = 'nano_xno_price_' . $currency;
        $cached = Cache::get($key);
        if (is_numeric($cached) && $cached > 0) {
            return (float)$cached;
        }
        $response = Http::timeout(10)->acceptJson()->get('https://api.coingecko.com/api/v3/simple/price', [
            'ids' => 'nano',
            'vs_currencies' => $currency
        ]);
        $price = $response->successful() ? (float)($response->json('nano.' . $currency) ?? 0) : 0.0;
        if ($price > 0) {
            Cache::put($key, $price, 300);
        }
        return $price;
    }
}
