<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

final class GatewayService
{
    private const SERVICES = [
        'aigc_check' => [
            'endpoint' => '/api/v1/aigc/check',
            'path' => '/api/open/aigc/check',
            'min_chars' => 50,
        ],
        'reduce_aigc' => [
            'endpoint' => '/api/v1/aigc/reduce',
            'path' => '/api/open/aigc/reduce',
            'min_chars' => 30,
        ],
        'reduce_plag' => [
            'endpoint' => '/api/v1/paper/rewrite',
            'path' => '/api/open/paper/rewrite',
            'min_chars' => 30,
        ],
    ];

    public static function execute(int $userId, ?int $apiKeyId, string $serviceCode, array $payload, string $requestId, ?array $document = null): array
    {
        $service = self::SERVICES[$serviceCode] ?? null;
        if (!$service) {
            throw new GatewayException('不支持的服务类型', 404);
        }
        $documentHash = null;
        if ($document !== null) {
            try {
                $extracted = AigcUpstreamService::extractDocument(
                    $document,
                    'te' . substr(hash('sha256', $userId . ':' . $requestId), 0, 48),
                );
            } catch (\Throwable $e) {
                if ($e instanceof GatewayException) {
                    throw $e;
                }
                throw new GatewayException($e->getMessage(), 502);
            }
            $payload['text'] = trim((string) ($extracted['text'] ?? ''));
            $documentHash = hash_file('sha256', (string) $document['path']);
            if (!is_string($documentHash)) {
                throw new GatewayException('无法校验上传文档内容', 422);
            }
        }
        $text = trim((string) ($payload['text'] ?? ''));
        $chars = mb_strlen(preg_replace('/\s+/u', '', $text) ?? $text);
        if ($chars < $service['min_chars']) {
            throw new GatewayException('文本内容过短，至少需要 ' . $service['min_chars'] . ' 个有效字符', 422);
        }
        if ($chars > 100000) {
            throw new GatewayException('单次请求最多支持 100000 个有效字符', 413);
        }

        $canonical = [
            'service_code' => $serviceCode,
            'payload' => $payload,
        ];
        if ($documentHash !== null) {
            $canonical['document'] = [
                'sha256' => $documentHash,
                'filename' => (string) ($document['filename'] ?? ''),
            ];
        }
        $requestHash = hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $reservation = self::reserve($userId, $apiKeyId, $serviceCode, $service['endpoint'], $requestId, $requestHash, $chars);
        if ($reservation['cached'] !== null) {
            return ['data' => $reservation['cached'], 'idempotent' => true];
        }

        try {
            $upstreamRequestId = $document === null
                ? 'tp' . $userId . '-' . $requestId
                : 'tp' . substr(hash('sha256', $userId . ':' . $requestId), 0, 48);
            $upstream = AigcUpstreamService::request($serviceCode, $payload, $upstreamRequestId);
            $final = self::settle($reservation['log_id'], $userId, $apiKeyId, $requestId, $serviceCode, $upstream);
            return ['data' => $final, 'idempotent' => false];
        } catch (GatewayException $e) {
            self::release($reservation['log_id'], $userId, $requestId, $e->getMessage(), $e->httpStatus);
            throw $e;
        } catch (RuntimeException $e) {
            self::release($reservation['log_id'], $userId, $requestId, $e->getMessage(), 502);
            throw new GatewayException($e->getMessage(), 502);
        } catch (\Throwable $e) {
            self::release($reservation['log_id'], $userId, $requestId, '上游处理失败', 502);
            throw new GatewayException('AIGC 上游服务暂时不可用，请稍后重试', 502);
        }
    }

    private static function reserve(int $userId, ?int $apiKeyId, string $serviceCode, string $endpoint, string $requestId, string $requestHash, int $chars): array
    {
        return Db::transaction(function () use ($userId, $apiKeyId, $serviceCode, $endpoint, $requestId, $requestHash, $chars): array {
            $existing = Db::name('cnki_aigc_api_usage_logs')
                ->where('user_id', $userId)
                ->where('request_id', $requestId)
                ->lock(true)
                ->find();
            if ($existing) {
                if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                    throw new GatewayException('此 X-Request-Id 已用于不同请求内容', 409);
                }
                if ($existing['status'] === 'completed' && !empty($existing['response_json'])) {
                    return ['log_id' => (int) $existing['id'], 'cached' => json_decode($existing['response_json'], true)];
                }
                if ($existing['status'] === 'processing') {
                    throw new GatewayException('此请求仍在处理中，请稍后重试同一个请求号', 409);
                }
                throw new GatewayException('此请求已失败，请更换 X-Request-Id 再提交', 409);
            }

            $price = Db::name('cnki_aigc_api_prices')->where('service_code', $serviceCode)->where('is_active', 1)->find();
            if (!$price) {
                throw new GatewayException('该服务当前未开放', 503);
            }
            $units = max(1, (int) ceil($chars / 1000));
            $amount = bcadd('0', bcmul((string) $units, (string) $price['unit_price'], 4), 2);
            $user = Db::name('cnki_aigc_users')->where('id', $userId)->lock(true)->find();
            if (!$user || $user['status'] !== 'active') {
                throw new GatewayException('会员账户不可用', 403);
            }
            $before = (string) $user['balance'];
            if (bccomp($before, $amount, 2) < 0) {
                throw new GatewayException('余额不足，请先充值', 402);
            }
            $now = date('Y-m-d H:i:s');
            $after = bcsub($before, $amount, 2);
            Db::name('cnki_aigc_users')->where('id', $userId)->update(['balance' => $after, 'updated_at' => $now]);
            $logId = Db::name('cnki_aigc_api_usage_logs')->insertGetId([
                'user_id' => $userId,
                'api_key_id' => $apiKeyId,
                'request_id' => $requestId,
                'endpoint' => $endpoint,
                'service_code' => $serviceCode,
                'request_hash' => $requestHash,
                'status' => 'processing',
                'units' => $units,
                'amount' => $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'http_status' => 0,
                'duration_ms' => 0,
                'error_message' => null,
                'response_json' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('cnki_aigc_wallet_ledgers')->insert([
                'user_id' => $userId,
                'usage_log_id' => $logId,
                'source_key' => 'reserve:' . $userId . ':' . $requestId,
                'amount_delta' => '-' . $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'reason' => '预留 API 调用费用：' . $serviceCode,
                'created_at' => $now,
            ]);
            return ['log_id' => (int) $logId, 'cached' => null];
        });
    }

    private static function settle(int $logId, int $userId, ?int $apiKeyId, string $requestId, string $serviceCode, array $upstream): array
    {
        return Db::transaction(function () use ($logId, $userId, $apiKeyId, $requestId, $serviceCode, $upstream): array {
            $log = Db::name('cnki_aigc_api_usage_logs')->where('id', $logId)->lock(true)->find();
            if (!$log) {
                throw new GatewayException('本地调用账单丢失，需人工核对', 500);
            }
            if ($log['status'] === 'completed' && !empty($log['response_json'])) {
                return json_decode($log['response_json'], true) ?: [];
            }
            $now = date('Y-m-d H:i:s');
            $taskId = $upstream['id'] ?? $upstream['task_id'] ?? null;
            $response = [
                'service_code' => $serviceCode,
                'upstream' => 'xueshu.51hots.com',
                'upstream_result' => $upstream,
                'request_id' => $requestId,
                'billed_units' => (int) $log['units'],
                'charged_amount' => (string) $log['amount'],
                'balance_after' => (string) $log['balance_after'],
            ];
            Db::name('cnki_aigc_api_usage_logs')->where('id', $logId)->update([
                'status' => 'completed',
                'upstream_task_id' => $taskId ? (string) $taskId : null,
                'http_status' => 200,
                'response_json' => json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
            ]);
            Db::name('cnki_aigc_wallet_ledgers')->where('usage_log_id', $logId)->where('source_key', 'like', 'reserve:%')->update([
                'reason' => 'API 调用成功结算：' . $serviceCode,
            ]);
            Db::name('cnki_aigc_users')->where('id', $userId)->update([
                'total_spent' => Db::raw('total_spent + ' . (string) $log['amount']),
                'total_calls' => Db::raw('total_calls + 1'),
                'updated_at' => $now,
            ]);
            if ($apiKeyId !== null) {
                Db::name('cnki_aigc_api_keys')->where('id', $apiKeyId)->update([
                    'last_used_at' => $now,
                    'total_calls' => Db::raw('total_calls + 1'),
                    'updated_at' => $now,
                ]);
            }
            return $response;
        });
    }

    private static function release(int $logId, int $userId, string $requestId, string $message, int $httpStatus): void
    {
        Db::transaction(function () use ($logId, $userId, $requestId, $message, $httpStatus): void {
            $log = Db::name('cnki_aigc_api_usage_logs')->where('id', $logId)->lock(true)->find();
            if (!$log || $log['status'] !== 'processing') {
                return;
            }
            $user = Db::name('cnki_aigc_users')->where('id', $userId)->lock(true)->find();
            if (!$user) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $beforeRefund = (string) $user['balance'];
            $afterRefund = bcadd($beforeRefund, (string) $log['amount'], 2);
            Db::name('cnki_aigc_users')->where('id', $userId)->update(['balance' => $afterRefund, 'updated_at' => $now]);
            Db::name('cnki_aigc_wallet_ledgers')->insert([
                'user_id' => $userId,
                'usage_log_id' => $logId,
                'source_key' => 'release:' . $userId . ':' . $requestId,
                'amount_delta' => (string) $log['amount'],
                'balance_before' => $beforeRefund,
                'balance_after' => $afterRefund,
                'reason' => '上游失败，释放 API 费用预留',
                'created_at' => $now,
            ]);
            Db::name('cnki_aigc_api_usage_logs')->where('id', $logId)->update([
                'status' => 'failed',
                'http_status' => $httpStatus,
                'error_message' => mb_substr($message, 0, 500),
                'updated_at' => $now,
            ]);
        });
    }
}
