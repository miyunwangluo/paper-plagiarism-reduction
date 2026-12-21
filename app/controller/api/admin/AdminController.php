<?php
declare(strict_types=1);

namespace app\controller\api\admin;

use app\controller\api\v1\ApiController;
use app\service\AdminAuditService;
use app\service\AigcUpstreamService;
use app\service\PaymentCredentialStore;
use RuntimeException;
use think\facade\Db;

final class AdminController extends ApiController
{
    private function adminId(): int
    {
        return (int) $this->request->middleware('admin_id');
    }

    private function data(): array
    {
        $data = $this->request->post();
        return is_array($data) ? $data : [];
    }

    public function dashboard()
    {
        $today = date('Y-m-d 00:00:00');
        $users = (int) Db::name('cnki_aigc_users')->count();
        $newUsers = (int) Db::name('cnki_aigc_users')->where('created_at', '>=', $today)->count();
        $usage = Db::name('cnki_aigc_api_usage_logs')->where('created_at', '>=', $today);
        $calls = (int) (clone $usage)->count();
        $failed = (int) (clone $usage)->where('status', 'failed')->count();
        $revenue = (string) Db::name('cnki_aigc_api_usage_logs')->where('status', 'completed')->where('created_at', '>=', $today)->sum('amount');
        $upstream = Db::name('cnki_aigc_gateway_settings')->where('id', 1)->find();
        return $this->success([
            'users' => $users,
            'new_users_today' => $newUsers,
            'calls_today' => $calls,
            'failed_calls_today' => $failed,
            'revenue_today' => $revenue,
            'balance_total' => (string) Db::name('cnki_aigc_users')->sum('balance'),
            'unused_cards' => (int) Db::name('cnki_aigc_cards')->where('status', 'unused')->count(),
            'upstream_enabled' => $upstream ? (bool) $upstream['upstream_enabled'] && AigcUpstreamService::enabled() : AigcUpstreamService::enabled(),
            'recent' => $this->recentActivity(),
        ]);
    }

    private function recentActivity(): array
    {
        $usage = Db::name('cnki_aigc_api_usage_logs')->alias('u')
            ->leftJoin('cnki_aigc_users m', 'm.id=u.user_id')
            ->field("'service' AS kind,m.username,u.request_id AS ref,u.status,u.amount,u.created_at")
            ->order('u.id', 'desc')->limit(6)->select()->toArray();
        $recharges = Db::name('cnki_aigc_recharge_orders')->alias('r')
            ->leftJoin('cnki_aigc_users m', 'm.id=r.user_id')
            ->field("'recharge' AS kind,m.username,r.order_no AS ref,r.status,r.credited_amount AS amount,r.created_at")
            ->order('r.id', 'desc')->limit(6)->select()->toArray();
        $rows = array_merge($usage, $recharges);
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return array_slice($rows, 0, 8);
    }

    public function users()
    {
        $page = max(1, (int) $this->request->get('page', 1));
        $limit = min(100, max(1, (int) $this->request->get('limit', 30)));
        $query = trim((string) $this->request->get('q', ''));
        $select = Db::name('cnki_aigc_users')->field('id,username,email,balance,points_balance,status,total_spent,total_calls,referral_code,inviter_id,created_at');
        if ($query !== '') {
            $select->whereLike('username|email', '%' . addcslashes($query, '%_') . '%');
        }
        $rows = $select->order('id', 'desc')->page($page, $limit)->select()->toArray();
        $totalQuery = Db::name('cnki_aigc_users');
        if ($query !== '') {
            $totalQuery->whereLike('username|email', '%' . addcslashes($query, '%_') . '%');
        }
        return $this->success(['items' => $rows, 'total' => (int) $totalQuery->count(), 'page' => $page, 'limit' => $limit]);
    }

    public function updateUser(int $id)
    {
        $data = $this->data();
        $adminId = $this->adminId();
        try {
            $result = Db::transaction(function () use ($id, $data, $adminId): array {
                $user = Db::name('cnki_aigc_users')->where('id', $id)->lock(true)->find();
                if (!$user) {
                    throw new RuntimeException('会员不存在');
                }
                $now = date('Y-m-d H:i:s');
                if (isset($data['status'])) {
                    if (!in_array($data['status'], ['active', 'disabled'], true)) {
                        throw new RuntimeException('会员状态不正确');
                    }
                    Db::name('cnki_aigc_users')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => $now]);
                    AdminAuditService::write($adminId, 'user.status', 'user', $id, '会员状态设置为 ' . $data['status'], $this->request->ip());
                }
                foreach (['balance_delta' => 'balance', 'points_delta' => 'points_balance'] as $input => $field) {
                    if (!isset($data[$input]) || (string) $data[$input] === '0' || (string) $data[$input] === '0.00') {
                        continue;
                    }
                    $delta = (string) $data[$input];
                    if ($field === 'balance') {
                        if (!preg_match('/^-?\d{1,10}(\.\d{1,2})?$/', $delta)) {
                            throw new RuntimeException('余额变动金额格式不正确');
                        }
                        $before = (string) $user['balance'];
                        $after = bcadd($before, $delta, 2);
                        if (bccomp($after, '0.00', 2) < 0) {
                            throw new RuntimeException('会员余额不能小于零');
                        }
                        Db::name('cnki_aigc_users')->where('id', $id)->update(['balance' => $after, 'updated_at' => $now]);
                        Db::name('cnki_aigc_wallet_ledgers')->insert([
                            'user_id' => $id,
                            'usage_log_id' => null,
                            'source_key' => 'admin-adjust:' . $adminId . ':' . $id . ':' . bin2hex(random_bytes(8)),
                            'amount_delta' => $delta,
                            'balance_before' => $before,
                            'balance_after' => $after,
                            'reason' => mb_substr(trim((string) ($data['remark'] ?? '管理员余额调整')), 0, 255),
                            'created_at' => $now,
                        ]);
                        AdminAuditService::write($adminId, 'user.balance', 'user', $id, '余额调整 ' . $delta . '，' . $before . ' → ' . $after, $this->request->ip());
                    } else {
                        if (!preg_match('/^-?\d{1,9}$/', $delta)) {
                            throw new RuntimeException('积分变动必须是整数');
                        }
                        $before = (int) $user['points_balance'];
                        $after = $before + (int) $delta;
                        if ($after < 0) {
                            throw new RuntimeException('积分余额不能小于零');
                        }
                        Db::name('cnki_aigc_users')->where('id', $id)->update(['points_balance' => $after, 'updated_at' => $now]);
                        Db::name('cnki_aigc_points_ledgers')->insert([
                            'user_id' => $id,
                            'referral_id' => null,
                            'source_key' => 'admin-adjust:' . $adminId . ':' . $id . ':' . bin2hex(random_bytes(8)),
                            'points_delta' => (int) $delta,
                            'reason' => mb_substr(trim((string) ($data['remark'] ?? '管理员积分调整')), 0, 64),
                            'created_at' => $now,
                        ]);
                        AdminAuditService::write($adminId, 'user.points', 'user', $id, '积分调整 ' . $delta, $this->request->ip());
                    }
                }
                return Db::name('cnki_aigc_users')->where('id', $id)->field('id,username,email,balance,points_balance,status,total_spent,total_calls,referral_code,inviter_id,created_at')->find();
            });
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }
        return $this->success($result);
    }

    public function orders()
    {
        $limit = min(200, max(1, (int) $this->request->get('limit', 50)));
        $items = Db::name('cnki_aigc_api_usage_logs')->alias('u')
            ->leftJoin('cnki_aigc_users m', 'm.id=u.user_id')
            ->field('u.id,u.user_id,m.username,u.request_id,u.endpoint,u.service_code,u.status,u.upstream_task_id,u.units,u.amount,u.balance_before,u.balance_after,u.http_status,u.error_message,u.created_at,u.updated_at')
            ->order('u.id', 'desc')->limit($limit)->select()->toArray();
        $recharges = Db::name('cnki_aigc_recharge_orders')->alias('r')
            ->leftJoin('cnki_aigc_users m', 'm.id=r.user_id')
            ->field('r.id,r.order_no,r.user_id,m.username,r.amount,r.credited_amount,r.status,r.pay_method,r.request_id,r.created_at')
            ->order('r.id', 'desc')->limit($limit)->select()->toArray();
        return $this->success(['service_orders' => $items, 'recharge_orders' => $recharges]);
    }

    public function prices()
    {
        return $this->success(Db::name('cnki_aigc_api_prices')->order('id')->select()->toArray());
    }

    public function updatePrice(int $id)
    {
        $data = $this->data();
        $price = filter_var($data['unit_price'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($price === false || $price < 0 || $price > 100000) {
            return $this->error('价格必须是 0 到 100000 之间的金额', 422);
        }
        $row = Db::name('cnki_aigc_api_prices')->where('id', $id)->find();
        if (!$row) {
            return $this->error('服务价格不存在', 404);
        }
        $enabled = isset($data['is_active']) ? (int) (bool) $data['is_active'] : (int) $row['is_active'];
        Db::name('cnki_aigc_api_prices')->where('id', $id)->update([
            'unit_price' => number_format((float) $price, 4, '.', ''),
            'is_active' => $enabled,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        AdminAuditService::write($this->adminId(), 'price.update', 'service_price', $id, '服务价格/状态已更新', $this->request->ip());
        return $this->success(Db::name('cnki_aigc_api_prices')->where('id', $id)->find());
    }

    public function packages()
    {
        return $this->success(Db::name('cnki_aigc_recharge_packages')->order('sort_order')->order('id')->select()->toArray());
    }

    public function savePackage(?int $id = null)
    {
        $data = $this->data();
        $name = trim((string) ($data['name'] ?? ''));
        $amount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $bonus = filter_var($data['bonus_amount'] ?? 0, FILTER_VALIDATE_FLOAT);
        if ($name === '' || mb_strlen($name) > 64 || $amount === false || $amount <= 0 || $bonus === false || $bonus < 0) {
            return $this->error('套餐名称或金额不正确', 422);
        }
        $row = [
            'name' => $name,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'bonus_amount' => number_format((float) $bonus, 2, '.', ''),
            'is_active' => isset($data['is_active']) ? (int) (bool) $data['is_active'] : 1,
            'sort_order' => max(0, min(10000, (int) ($data['sort_order'] ?? 10))),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($id) {
            Db::name('cnki_aigc_recharge_packages')->where('id', $id)->update($row);
            $targetId = $id;
            $action = 'package.update';
        } else {
            $row['created_at'] = date('Y-m-d H:i:s');
            $targetId = Db::name('cnki_aigc_recharge_packages')->insertGetId($row);
            $action = 'package.create';
        }
        AdminAuditService::write($this->adminId(), $action, 'recharge_package', $targetId, '充值套餐已保存：' . $name, $this->request->ip());
        return $this->success(Db::name('cnki_aigc_recharge_packages')->where('id', $targetId)->find());
    }

    public function paymentProviders()
    {
        return $this->success(PaymentCredentialStore::summaries());
    }

    public function updatePaymentProvider(string $provider)
    {
        $data = $this->data();
        try {
            $summary = PaymentCredentialStore::save(
                $provider,
                $data['config'] ?? [],
                (bool) ($data['enabled'] ?? false),
                (bool) ($data['sandbox'] ?? true),
                $this->adminId(),
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }
        AdminAuditService::write($this->adminId(), 'payment.provider.update', 'payment_provider', $provider, '支付渠道设置已更新；敏感字段未写入审计日志', $this->request->ip());
        return $this->success($summary);
    }
    public function upstream()
    {
        $settings = Db::name('cnki_aigc_gateway_settings')->where('id', 1)->find();
        return $this->success([
            'upstream_enabled' => (bool) ($settings['upstream_enabled'] ?? false),
            'upstream_base_url' => $settings['upstream_base_url'] ?? env('AIGC_UPSTREAM_BASE_URL', ''),
            'upstream_timeout' => (int) ($settings['upstream_timeout'] ?? env('AIGC_UPSTREAM_TIMEOUT', 120)),
            'api_key_configured' => trim((string) env('AIGC_UPSTREAM_API_KEY', '')) !== '',
            'api_key_masked' => trim((string) env('AIGC_UPSTREAM_API_KEY', '')) !== '' ? '已配置（不回显）' : '未配置',
            'rewrite_routes_ready' => (bool) env('AIGC_REWRITE_ROUTES_READY', false),
        ]);
    }

    public function updateUpstream()
    {
        $data = $this->data();
        $baseUrl = rtrim(trim((string) ($data['upstream_base_url'] ?? '')), '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)) !== 'https') {
            return $this->error('上游地址必须为 HTTPS URL', 422);
        }
        $timeout = max(15, min(300, (int) ($data['upstream_timeout'] ?? 120)));
        $enabled = (int) (bool) ($data['upstream_enabled'] ?? false);
        $now = date('Y-m-d H:i:s');
        Db::name('cnki_aigc_gateway_settings')->where('id', 1)->find()
            ? Db::name('cnki_aigc_gateway_settings')->where('id', 1)->update(['upstream_enabled' => $enabled, 'upstream_base_url' => $baseUrl, 'upstream_timeout' => $timeout, 'updated_by_admin_id' => $this->adminId(), 'updated_at' => $now])
            : Db::name('cnki_aigc_gateway_settings')->insert(['id' => 1, 'upstream_enabled' => $enabled, 'upstream_base_url' => $baseUrl, 'upstream_timeout' => $timeout, 'updated_by_admin_id' => $this->adminId(), 'updated_at' => $now]);
        AdminAuditService::write($this->adminId(), 'upstream.update', 'gateway_settings', 1, '更新上游地址/启用状态/超时；凭据仅来自部署 Secret', $this->request->ip());
        return $this->upstream();
    }

    public function testUpstream()
    {
        $settings = AigcUpstreamService::settings();
        $baseUrl = rtrim((string) ($settings['upstream_base_url'] ?? ''), '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https') {
            return $this->error('上游 HTTPS 地址尚未配置', 422);
        }
        if (!function_exists('curl_init')) {
            return $this->error('PHP cURL 扩展不可用', 503);
        }
        $ch = curl_init($baseUrl . '/api/health');
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 12, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
        $caBundle = trim((string) env('AIGC_UPSTREAM_CA_BUNDLE', ''));
        if ($caBundle !== '' && is_file($caBundle) && is_readable($caBundle)) {
            $options[CURLOPT_CAINFO] = $caBundle;
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $ok = $body !== false && $status >= 200 && $status < 300;
        AdminAuditService::write($this->adminId(), 'upstream.healthcheck', 'gateway', null, '健康检查状态 ' . $status . ($ok ? ' 成功' : ' 失败'), $this->request->ip());
        return $ok ? $this->success(['status' => $status, 'response' => json_decode((string) $body, true)]) : $this->error('上游连接失败：' . ($error ?: 'HTTP ' . $status), 502);
    }

    public function marketing()
    {
        return $this->success(Db::name('cnki_aigc_marketing_config')->where('id', 1)->find());
    }

    public function updateMarketing()
    {
        $data = $this->data();
        $inviter = max(0, min(1000000, (int) ($data['inviter_points'] ?? 100)));
        $invitee = max(0, min(1000000, (int) ($data['invitee_points'] ?? 50)));
        $enabled = (int) (bool) ($data['referral_enabled'] ?? false);
        $now = date('Y-m-d H:i:s');
        Db::name('cnki_aigc_marketing_config')->where('id', 1)->update([
            'referral_enabled' => $enabled,
            'inviter_points' => $inviter,
            'invitee_points' => $invitee,
            'updated_at' => $now,
        ]);
        AdminAuditService::write($this->adminId(), 'marketing.referral.update', 'marketing_config', 1, '更新首次充值邀请积分奖励配置', $this->request->ip());
        return $this->marketing();
    }

    public function signinConfig()
    {
        return $this->success(Db::name('cnki_aigc_signin_configs')->where('id', 1)->find());
    }

    public function updateSigninConfig()
    {
        $data = $this->data();
        $row = [
            'enabled' => (int) (bool) ($data['enabled'] ?? false),
            'daily_points' => max(0, min(100000, (int) ($data['daily_points'] ?? 10))),
            'streak_days' => max(1, min(365, (int) ($data['streak_days'] ?? 7))),
            'streak_bonus_points' => max(0, min(1000000, (int) ($data['streak_bonus_points'] ?? 30))),
            'updated_by_admin_id' => $this->adminId(),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        Db::name('cnki_aigc_signin_configs')->where('id', 1)->update($row);
        AdminAuditService::write($this->adminId(), 'signin.config.update', 'signin_config', 1, '更新每日签到奖励配置', $this->request->ip());
        return $this->signinConfig();
    }

    public function signins()
    {
        $limit = min(200, max(1, (int) $this->request->get('limit', 100)));
        return $this->success(Db::name('cnki_aigc_signins')->alias('s')->leftJoin('cnki_aigc_users u', 'u.id=s.user_id')
            ->field('s.id,s.user_id,u.username,s.sign_date,s.streak_days,s.points_awarded,s.created_at')
            ->order('s.id', 'desc')->limit($limit)->select()->toArray());
    }

    public function cards()
    {
        $limit = min(200, max(1, (int) $this->request->get('limit', 100)));
        return $this->success(Db::name('cnki_aigc_cards')->alias('c')->leftJoin('cnki_aigc_users u', 'u.id=c.used_by_user_id')
            ->field('c.id,c.batch_no,c.code_prefix,c.face_value,c.status,c.expires_at,c.used_by_user_id,u.username,c.used_at,c.created_at')
            ->order('c.id', 'desc')->limit($limit)->select()->toArray());
    }

    public function createCards()
    {
        $data = $this->data();
        $count = max(1, min(500, (int) ($data['count'] ?? 0)));
        $face = filter_var($data['face_value'] ?? null, FILTER_VALIDATE_FLOAT);
        $expiresDays = isset($data['expires_days']) ? max(1, min(3650, (int) $data['expires_days'])) : null;
        if ($face === false || $face <= 0 || $face > 10000000) {
            return $this->error('卡密面值必须大于零', 422);
        }
        $batch = 'B' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
        $now = date('Y-m-d H:i:s');
        $expiresAt = $expiresDays ? date('Y-m-d H:i:s', time() + $expiresDays * 86400) : null;
        $codes = [];
        Db::transaction(function () use ($count, $face, $batch, $now, $expiresAt, &$codes): void {
            for ($i = 0; $i < $count; $i++) {
                $code = 'CNA-' . strtoupper(bin2hex(random_bytes(3))) . '-' . strtoupper(bin2hex(random_bytes(3))) . '-' . strtoupper(bin2hex(random_bytes(3)));
                $codes[] = $code;
                Db::name('cnki_aigc_cards')->insert([
                    'batch_no' => $batch,
                    'code_hash' => hash('sha256', preg_replace('/[^A-Z0-9]/', '', $code) ?? $code),
                    'code_prefix' => substr($code, 0, 8),
                    'face_value' => number_format((float) $face, 2, '.', ''),
                    'status' => 'unused',
                    'expires_at' => $expiresAt,
                    'used_by_user_id' => null,
                    'used_at' => null,
                    'created_by_admin_id' => $this->adminId(),
                    'created_at' => $now,
                ]);
            }
        });
        AdminAuditService::write($this->adminId(), 'cards.create', 'card_batch', $batch, '生成 ' . $count . ' 张余额卡，面值 ' . number_format((float) $face, 2), $this->request->ip());
        return $this->success(['batch_no' => $batch, 'cards' => $codes, 'warning' => '卡密明文仅显示这一次，请立即下载并安全保存。'], '卡密已生成', 201);
    }

    public function auditLogs()
    {
        $limit = min(200, max(1, (int) $this->request->get('limit', 100)));
        return $this->success(Db::name('cnki_aigc_admin_audit_logs')->alias('a')->leftJoin('cnki_aigc_admins m', 'm.id=a.admin_id')
            ->field('a.id,a.admin_id,m.username,a.action,a.target_type,a.target_id,a.summary,a.ip_address,a.created_at')
            ->order('a.id', 'desc')->limit($limit)->select()->toArray());
    }
}
