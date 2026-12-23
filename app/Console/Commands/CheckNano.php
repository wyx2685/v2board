<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\Nano;
use App\Services\OrderService;
use App\Utils\NanoPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CheckNano extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:nano';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '查询 Nano (XNO) 收款并完成待支付订单';

    public function handle()
    {
        $payments = Payment::where('payment', 'Nano')->where('enable', 1)->get();
        foreach ($payments as $payment) {
            try {
                $this->checkPayment($payment);
            } catch (\Throwable $e) {
                Log::warning('Nano payment check failed for payment ' . $payment->id . ': ' . $e->getMessage());
            }
        }
    }

    private function checkPayment(Payment $payment)
    {
        $config = is_array($payment->config) ? $payment->config : [];
        $address = trim((string)($config['nano_address'] ?? ''));
        if (!NanoPayment::isValidAddress($address)) {
            return;
        }
        $orders = Order::where('payment_id', $payment->id)->where('status', 0)->get();
        $quotes = [];
        foreach ($orders as $order) {
            $quote = Cache::get(Nano::quoteKey($payment->id, $order->trade_no));
            if (is_array($quote)) {
                $quotes[] = [$order, $quote];
            }
        }
        if (!$quotes) {
            return;
        }

        $rpc = trim((string)($config['rpc_url'] ?? '')) ?: Nano::DEFAULT_RPC;
        $found = NanoPayment::parseHistory($this->rpc($rpc, [
            'action' => 'account_history',
            'account' => $address,
            'count' => '100',
            'raw' => 'true'
        ]));
        $receivable = $this->rpc($rpc, [
            'action' => 'receivable',
            'account' => $address,
            'count' => '100',
            'source' => 'true'
        ]);
        $hashes = is_array($receivable['blocks'] ?? null) ? array_keys($receivable['blocks']) : [];
        if ($hashes) {
            $blocksInfo = $this->rpc($rpc, ['action' => 'blocks_info', 'hashes' => $hashes]);
            $found = array_merge($found, NanoPayment::parseReceivable($receivable, $blocksInfo));
        }
        if (!$found) {
            return;
        }

        $used = Order::whereIn('callback_no', array_column($found, 'hash'))->pluck('callback_no')->all();
        foreach ($quotes as $item) {
            list($order, $quote) = $item;
            // 60 s of slack between this server's clock and the node's
            $match = NanoPayment::findPayment($found, (int)$quote['micro'], (int)$quote['since'] - 60, $used);
            if (!$match) {
                continue;
            }
            if ((new OrderService($order))->paid($match['hash'])) {
                $used[] = $match['hash'];
                Log::info('Nano payment ' . $match['hash'] . ' paid order ' . $order->trade_no
                    . ' (' . NanoPayment::microToXno($match['micro']) . ' XNO), https://nanexplorer.com/nano/blocks/' . $match['hash']);
            }
        }
    }

    private function rpc(string $url, array $body): array
    {
        $response = Http::timeout(15)->acceptJson()->post($url, $body);
        if (!$response->successful()) {
            throw new \RuntimeException('RPC ' . $body['action'] . ' answered HTTP ' . $response->status());
        }
        $data = $response->json();
        if (!is_array($data) || isset($data['error'])) {
            throw new \RuntimeException('RPC ' . $body['action'] . ' failed: ' . (is_array($data) ? $data['error'] : 'not JSON'));
        }
        return $data;
    }
}
