<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

final class AdminAuditService
{
    public static function write(int $adminId, string $action, string $targetType, string|int|null $targetId, string $summary, ?string $ip = null): void
    {
        Db::name('cnki_aigc_admin_audit_logs')->insert([
            'admin_id' => $adminId,
            'action' => mb_substr($action, 0, 64),
            'target_type' => mb_substr($targetType, 0, 64),
            'target_id' => $targetId !== null ? (string) $targetId : null,
            'summary' => mb_substr($summary, 0, 500),
            'ip_address' => $ip ? mb_substr($ip, 0, 64) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
