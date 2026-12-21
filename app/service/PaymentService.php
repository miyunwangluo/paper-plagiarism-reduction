<?php
declare(strict_types=1);

namespace app\service;

use app\service\payment\AlipayProvider;
use app\service\payment\WechatPayProvider;
use RuntimeException;
use think\facade\Db;

final class PaymentService
{
    public static function createOrder(int $userId, int $packageId, string $requestId, string $provider, string $scene, string $clientIp, string $baseUrl): array
    {
        $method = null;
        foreach (PaymentCredentialStore::enabledMethods() as $candidate) {
            if ($candidate['provider'] === $provider && $candidate['scene'] === $scene) $method = $candidate;
        }
        if (!$method) throw new RuntimeException('此支付方式当前未启用');
        $config = PaymentCredentialStore::load($provider, true);
        $providerClass = self::provider($provider);
        $providerClient = new $providerClass();
        $requestHash = hash('sha256', json_encode(['package_id' => $packageId, 'provider' => $provider, 'scene' => $scene], JSON_UNESCAPED_SLASHES));
        $ttl = max(60, min(86400, (int) env('PAYMENT_ORDER_TTL', 1800)));
        $order = Db::transaction(function () use ($userId, $packageId, $requestId, $provider, $scene, $requestHash, $ttl): array {
            $existing = Db::name('cnki_aigc_recharge_orders')->where('user_id', $userId)->where('request_id', $requestId)->lock(true)->find();
            if ($existing) {
                if (!empty($existing['payment_request_hash']) && !hash_equals((string) $existing['payment_request_hash'], $requestHash)) {
                    throw new RuntimeException('同一请求号不能更换套餐或支付方式');
                }
                return $existing;
            }
            $package = Db::name('cnki_aigc_recharge_packages')->where('id', $packageId)->where('is_active', 1)->find();
            if (!$package) throw new RuntimeException('充值套餐不存在或已下架');
            $user = Db::name('cnki_aigc_users')->where('id', $userId)->where('status', 'active')->lock(true)->find();
            if (!$user) throw new RuntimeException('会员账户不可用');
            $now = date('Y-m-d H:i:s');
            $orderNo = \app\service\MemberService::orderNo('PAY');
            $credited = bcadd((string) $package['amount'], (string) $package['bonus_amount'], 2);
            $id = Db::name('cnki_aigc_recharge_orders')->insertGetId([
                'order_no' => $orderNo,
                'user_id' => $userId,
                'package_id' => $packageId,
                'request_id' => $requestId,
                'payment_request_hash' => $requestHash,
                'amount' => $package['amount'],
                'credited_amount' => $credited,
                'status' => 'pending',
                'pay_method' => $provider,
                'provider' => $provider,
                'payment_scene' => $scene,
                'provider_trade_no' => null,
                'payment_url' => null,
                'payment_qr_data' => null,
                'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
                'credited_at' => null,
                'paid_at' => null,
                'refunded_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            return Db::name('cnki_aigc_recharge_orders')->where('id', $id)->find();
        });

        if ($order['status'] === 'completed') return self::present($order, true);
        if ($order['status'] !== 'pending') throw new RuntimeException('该订单已不能继续支付');
        if (!empty($order['expires_at']) && strtotime($order['expires_at']) <= time()) {
            throw new RuntimeException('订单已过期，请先查询支付状态；若已扣款，将由服务端通知核验入账');
        }
        if (!empty($order['payment_url']) || !empty($order['payment_qr_data'])) return self::present($order, true);

        $notifyUrl = (string) ($config['notify_url'] ?? '');
        $returnUrl = (string) ($config['return_url'] ?? rtrim($baseUrl, '/') . '/portal?payment=return');
        if ($notifyUrl === '') throw new RuntimeException('Admin 尚未配置支付异步通知 URL');
        $config['notify_url'] = $notifyUrl;
        $config['return_url'] = $returnUrl;
        try {
            $payment = $providerClient->create($config, [
                'order_no' => $order['order_no'],
                'amount' => (string) $order['amount'],
                'subject' => '智检学术会员余额充值',
                'payment_scene' => $scene,
            ], ['client_ip' => $clientIp, 'return_url' => $returnUrl]);
        } catch (\Throwable $e) {
            // Network failure can be ambiguous: leave pending and require same order/request ID reconciliation.
            throw new RuntimeException('支付订单已创建但支付参数暂不可用。请在充值记录中查询状态或使用原请求号重试。');
        }
        Db::name('cnki_aigc_recharge_orders')->where('id', $order['id'])->where('status', 'pending')->update([
            'payment_url' => $payment['payment_form_html'] ?? $payment['payment_url'] ?? null,
            'payment_qr_data' => $payment['payment_qr_data'] ?? null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $fresh = Db::name('cnki_aigc_recharge_orders')->where('id', $order['id'])->find();
        return self::present($fresh ?: $order, false);
    }

    public static function status(int $userId, string $orderNo): array
    {
        $order = Db::name('cnki_aigc_recharge_orders')->where('user_id', $userId)->where('order_no', $orderNo)->find();
        if (!$order) throw new RuntimeException('充值订单不存在');
        if ($order['status'] === 'pending' && !empty($order['provider'])) {
            try {
                $config = PaymentCredentialStore::load((string) $order['provider'], false);
                $query = self::provider((string) $order['provider']);
                $payment = (new $query())->query($config, $order);
                if ($payment) {
                    $hash = hash('sha256', json_encode($payment['payload'] ?? $payment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    PaymentSettlementService::settleVerified((string) $order['provider'], $payment, $hash);
                    $order = Db::name('cnki_aigc_recharge_orders')->where('id', $order['id'])->find();
                }
            } catch (\Throwable) {
                // Query is best-effort; never credit from a browser return or query failure.
            }
        }
        return self::present($order, $order['status'] !== 'pending');
    }

    public static function callback(string $provider, array $headers, string $rawBody, array $form = []): array
    {
        $client = self::provider($provider);
        $payloadHash = hash('sha256', $rawBody);
        try {
            $payment = (new $client())->verifyNotification($headers, $rawBody, $form);
        } catch (\Throwable $e) {
            $eventId = 'invalid-' . substr($payloadHash, 0, 40);
            try {
                PaymentSettlementService::recordRejected($provider, $eventId, 'NOTIFICATION', $payloadHash, self::safeFailure($e));
            } catch (\Throwable) {
                // Keep callback error response non-sensitive even if audit storage is unavailable.
            }
            throw new RuntimeException(self::safeFailure($e));
        }
        return PaymentSettlementService::settleVerified($provider, $payment, $payloadHash);
    }

    private static function provider(string $provider): string
    {
        return match ($provider) {
            'alipay' => AlipayProvider::class,
            'wechat' => WechatPayProvider::class,
            default => throw new RuntimeException('不支持的支付渠道'),
        };
    }

    private static function present(array $order, bool $reuse): array
    {
        return [
            'order_no' => $order['order_no'],
            'status' => $order['status'],
            'provider' => $order['provider'],
            'payment_scene' => $order['payment_scene'],
            'amount' => (string) $order['amount'],
            'credited_amount' => (string) $order['credited_amount'],
            'expires_at' => $order['expires_at'],
            'payment_form_html' => $order['status'] === 'pending' && $order['provider'] === 'alipay' ? ($order['payment_url'] ?? null) : null,
            'payment_url' => $order['status'] === 'pending' && $order['payment_scene'] === 'h5' ? ($order['payment_url'] ?? null) : null,
            'payment_qr_data' => $order['status'] === 'pending' && $order['payment_scene'] === 'native' ? ($order['payment_qr_data'] ?? null) : null,
            'idempotent' => $reuse,
            'notice' => '仅在支付平台服务端通知验签成功后到账；浏览器返回不代表付款完成。',
        ];
    }

    private static function safeFailure(\Throwable $e): string
    {
        return '支付通知校验失败';
    }
}
