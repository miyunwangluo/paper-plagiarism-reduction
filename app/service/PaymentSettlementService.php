<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

final class PaymentSettlementService
{
    public static function settleVerified(string $provider, array $payment, string $payloadHash): array
    {
        $eventId = trim((string) ($payment['event_id'] ?? ''));
        if ($eventId === '') throw new RuntimeException('支付通知缺少事件标识');
        return Db::transaction(function () use ($provider, $payment, $payloadHash, $eventId): array {
            $existingEvent = Db::name('cnki_aigc_payment_events')->where('provider', $provider)->where('event_id', $eventId)->lock(true)->find();
            if ($existingEvent) {
                return ['accepted' => in_array($existingEvent['process_status'], ['processed','duplicate'], true), 'duplicate' => true, 'status' => $existingEvent['process_status']];
            }
            $now = date('Y-m-d H:i:s');
            $eventIdRow = Db::name('cnki_aigc_payment_events')->insertGetId([
                'provider' => $provider,
                'event_id' => $eventId,
                'order_no' => (string) ($payment['order_no'] ?? ''),
                'event_type' => (string) ($payment['event_type'] ?? 'PAYMENT_SUCCESS'),
                'verify_status' => 'verified',
                'process_status' => 'received',
                'amount_minor' => isset($payment['amount_minor']) ? (int) $payment['amount_minor'] : null,
                'payload_hash' => $payloadHash,
                'safe_message' => null,
                'created_at' => $now,
                'processed_at' => null,
            ]);

            $orderNo = trim((string) ($payment['order_no'] ?? ''));
            $order = Db::name('cnki_aigc_recharge_orders')->where('order_no', $orderNo)->lock(true)->find();
            $problem = self::validatePayment($order, $provider, $payment);
            if ($problem !== null) {
                Db::name('cnki_aigc_payment_events')->where('id', $eventIdRow)->update([
                    'process_status' => 'rejected',
                    'safe_message' => $problem,
                    'processed_at' => $now,
                ]);
                return ['accepted' => false, 'duplicate' => false, 'status' => 'rejected', 'message' => $problem];
            }

            if ($order['status'] === 'completed') {
                Db::name('cnki_aigc_payment_events')->where('id', $eventIdRow)->update([
                    'process_status' => 'duplicate',
                    'safe_message' => '订单已完成；不重复增加余额',
                    'processed_at' => $now,
                ]);
                return ['accepted' => true, 'duplicate' => true, 'status' => 'duplicate'];
            }

            $user = Db::name('cnki_aigc_users')->where('id', $order['user_id'])->lock(true)->find();
            if (!$user || $user['status'] !== 'active') {
                Db::name('cnki_aigc_payment_events')->where('id', $eventIdRow)->update([
                    'process_status' => 'error',
                    'safe_message' => '订单会员账户不可用',
                    'processed_at' => $now,
                ]);
                return ['accepted' => false, 'duplicate' => false, 'status' => 'error', 'message' => '订单会员账户不可用'];
            }

            $before = (string) $user['balance'];
            $credit = (string) $order['credited_amount'];
            $after = bcadd($before, $credit, 2);
            Db::name('cnki_aigc_users')->where('id', $user['id'])->update(['balance' => $after, 'updated_at' => $now]);
            Db::name('cnki_aigc_recharge_orders')->where('id', $order['id'])->update([
                'status' => 'completed',
                'provider_trade_no' => (string) $payment['provider_trade_no'],
                'pay_method' => $provider,
                'provider' => $provider,
                'paid_at' => $now,
                'credited_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('cnki_aigc_wallet_ledgers')->insert([
                'user_id' => (int) $user['id'],
                'usage_log_id' => null,
                'source_key' => 'recharge:' . $order['order_no'],
                'amount_delta' => $credit,
                'balance_before' => $before,
                'balance_after' => $after,
                'reason' => '在线充值到账：' . $provider,
                'created_at' => $now,
            ]);
            MemberService::rewardReferralOnFirstRecharge((int) $user['id'], (int) $order['id'], $now);
            Db::name('cnki_aigc_payment_events')->where('id', $eventIdRow)->update([
                'process_status' => 'processed',
                'safe_message' => '支付已验签并完成余额入账',
                'processed_at' => $now,
            ]);
            return ['accepted' => true, 'duplicate' => false, 'status' => 'processed', 'order_no' => $order['order_no']];
        });
    }

    public static function recordRejected(string $provider, string $eventId, string $eventType, string $payloadHash, string $safeMessage): void
    {
        $eventId = $eventId !== '' ? mb_substr($eventId, 0, 128) : 'invalid-' . substr($payloadHash, 0, 40);
        $existing = Db::name('cnki_aigc_payment_events')->where('provider', $provider)->where('event_id', $eventId)->find();
        if ($existing) return;
        Db::name('cnki_aigc_payment_events')->insert([
            'provider' => $provider,
            'event_id' => $eventId,
            'order_no' => null,
            'event_type' => mb_substr($eventType, 0, 64),
            'verify_status' => 'rejected',
            'process_status' => 'rejected',
            'amount_minor' => null,
            'payload_hash' => $payloadHash,
            'safe_message' => mb_substr($safeMessage, 0, 500),
            'created_at' => date('Y-m-d H:i:s'),
            'processed_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function validatePayment(?array $order, string $provider, array $payment): ?string
    {
        if (!$order) return '本地充值订单不存在';
        if (($order['provider'] ?? '') !== $provider || ($order['pay_method'] ?? '') !== $provider) return '支付渠道与本地订单不匹配';
        if (!in_array($order['status'], ['pending','completed'], true)) return '订单当前状态不允许支付入账';
        if (strtoupper((string) ($payment['currency'] ?? '')) !== 'CNY') return '支付币种不匹配';
        if (!preg_match('/^\d{1,12}\.\d{2}$/', (string) $order['amount'])) {
            $expectedMinor = (int) bcmul(number_format((float) $order['amount'], 2, '.', ''), '100', 0);
        } else {
            $expectedMinor = (int) bcmul((string) $order['amount'], '100', 0);
        }
        if ((int) ($payment['amount_minor'] ?? -1) !== $expectedMinor) return '支付金额与订单金额不一致';
        if (empty($payment['provider_trade_no'])) return '支付渠道交易号缺失';
        return null;
    }
}
