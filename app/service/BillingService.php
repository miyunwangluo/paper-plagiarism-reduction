<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

final class BillingService
{
    public static function assertCanCharge(int $userId, string $endpoint, int $units): void
    {
        $price = Db::name('cnki_aigc_api_prices')
            ->where('endpoint', $endpoint)
            ->where('is_active', 1)
            ->find();
        if (!$price) {
            throw new RuntimeException('接口未配置或已下线');
        }
        $amount = bcadd('0', bcmul((string) max(1, $units), (string) $price['unit_price'], 4), 2);
        $user = Db::name('cnki_aigc_users')->where('id', $userId)->find();
        if (!$user || $user['status'] !== 'active') {
            throw new RuntimeException('账号不可用');
        }
        if (bccomp((string) $user['balance'], $amount, 2) < 0) {
            throw new RuntimeException('余额不足');
        }
    }

    public static function charge(
        int $userId,
        int $apiKeyId,
        string $endpoint,
        string $requestId,
        int $units,
        int $httpStatus,
        int $durationMs,
        ?string $errorMessage = null,
    ): array {
        return Db::transaction(function () use ($userId, $apiKeyId, $endpoint, $requestId, $units, $httpStatus, $durationMs, $errorMessage): array {
            $existing = Db::name('cnki_aigc_api_usage_logs')
                ->where('api_key_id', $apiKeyId)
                ->where('request_id', $requestId)
                ->find();
            if ($existing) {
                return ['duplicate' => true, 'log' => $existing];
            }

            $price = Db::name('cnki_aigc_api_prices')
                ->where('endpoint', $endpoint)
                ->where('is_active', 1)
                ->find();
            if (!$price) {
                throw new RuntimeException('接口未配置或已下线');
            }

            $unitPrice = (string) $price['unit_price'];
            $amount = bcadd('0', bcmul((string) $units, $unitPrice, 4), 2);
            $now = date('Y-m-d H:i:s');
            $user = Db::name('cnki_aigc_users')->where('id', $userId)->lock(true)->find();
            if (!$user || $user['status'] !== 'active') {
                throw new RuntimeException('账号不可用');
            }

            $balance = (string) $user['balance'];
            if ($httpStatus >= 400) {
                $amount = '0.00';
            } elseif (bccomp($balance, $amount, 2) < 0) {
                throw new RuntimeException('余额不足');
            }

            $balanceAfter = $balance;
            if ($amount !== '0.00') {
                $balanceAfter = bcsub($balance, $amount, 2);
                Db::name('cnki_aigc_users')->where('id', $userId)->update([
                    'balance' => $balanceAfter,
                    'total_spent' => Db::raw('total_spent + ' . $amount),
                    'total_calls' => Db::raw('total_calls + 1'),
                    'updated_at' => $now,
                ]);
            } else {
                Db::name('cnki_aigc_users')->where('id', $userId)->update([
                    'total_calls' => Db::raw('total_calls + 1'),
                    'updated_at' => $now,
                ]);
            }

            $logId = Db::name('cnki_aigc_api_usage_logs')->insertGetId([
                'user_id' => $userId,
                'api_key_id' => $apiKeyId,
                'request_id' => $requestId,
                'endpoint' => $endpoint,
                'units' => $units,
                'amount' => $amount,
                'balance_before' => $balance,
                'balance_after' => $balanceAfter,
                'http_status' => $httpStatus,
                'duration_ms' => $durationMs,
                'error_message' => $errorMessage,
                'created_at' => $now,
            ]);

            Db::name('cnki_aigc_api_keys')->where('id', $apiKeyId)->update([
                'last_used_at' => $now,
                'total_calls' => Db::raw('total_calls + 1'),
                'updated_at' => $now,
            ]);

            if ($amount !== '0.00') {
                Db::name('cnki_aigc_wallet_ledgers')->insert([
                    'user_id' => $userId,
                    'usage_log_id' => $logId,
                    'source_key' => 'usage:' . $apiKeyId . ':' . $requestId,
                    'amount_delta' => '-' . $amount,
                    'balance_before' => $balance,
                    'balance_after' => $balanceAfter,
                    'reason' => 'API 调用计费：' . $endpoint,
                    'created_at' => $now,
                ]);
            }

            return ['duplicate' => false, 'log' => Db::name('cnki_aigc_api_usage_logs')->where('id', $logId)->find()];
        });
    }
}
