<?php
declare(strict_types=1);

namespace app\controller\api\v1;

use app\service\MemberService;
use RuntimeException;
use think\facade\Db;

final class AccountController extends ApiController
{
    public function me()
    {
        $user = Db::name('cnki_aigc_users')
            ->where('id', $this->currentUserId())
            ->field('id,username,email,balance,points_balance,referral_code,status,total_spent,total_calls,created_at')
            ->find();
        return $this->success($user);
    }

    public function usage()
    {
        $limit = min(100, max(1, (int) $this->request->get('limit', 20)));
        $rows = Db::name('cnki_aigc_api_usage_logs')
            ->where('user_id', $this->currentUserId())
            ->field('id,api_key_id,request_id,endpoint,service_code,status,upstream_task_id,units,amount,balance_before,balance_after,http_status,error_message,created_at,updated_at')
            ->order('id', 'desc')->limit($limit)->select()->toArray();
        return $this->success($rows);
    }

    public function wallet()
    {
        $limit = min(100, max(1, (int) $this->request->get('limit', 50)));
        $rows = Db::name('cnki_aigc_wallet_ledgers')
            ->where('user_id', $this->currentUserId())
            ->field('id,source_key,amount_delta,balance_before,balance_after,reason,created_at')
            ->order('id', 'desc')->limit($limit)->select()->toArray();
        return $this->success($rows);
    }

    public function packages()
    {
        $rows = Db::name('cnki_aigc_recharge_packages')
            ->where('is_active', 1)->order('sort_order', 'asc')->order('id', 'asc')->select()->toArray();
        return $this->success($rows);
    }

    public function rechargeOrders()
    {
        $rows = Db::name('cnki_aigc_recharge_orders')
            ->where('user_id', $this->currentUserId())
            ->field('order_no,amount,credited_amount,pay_method,provider,payment_scene,status,expires_at,paid_at,created_at')
            ->order('id', 'desc')->limit(100)->select()->toArray();
        return $this->success($rows);
    }

    public function signin()
    {
        try {
            return $this->success(MemberService::signIn($this->currentUserId()), '签到成功');
        } catch (RuntimeException $e) {
            $status = str_contains($e->getMessage(), '已签到') ? 409 : 422;
            return $this->error($e->getMessage(), $status);
        }
    }

    public function signins()
    {
        $rows = Db::name('cnki_aigc_signins')->where('user_id', $this->currentUserId())
            ->order('sign_date', 'desc')->limit(90)->select()->toArray();
        $today = date('Y-m-d');
        $already = Db::name('cnki_aigc_signins')->where('user_id', $this->currentUserId())->where('sign_date', $today)->find();
        return $this->success(['today_signed' => (bool) $already, 'records' => $rows]);
    }

    public function redeemCard()
    {
        try {
            return $this->success(MemberService::redeemCard($this->currentUserId(), (string) $this->request->post('code', '')), '余额卡兑换成功');
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    public function referral()
    {
        $userId = $this->currentUserId();
        $user = Db::name('cnki_aigc_users')->where('id', $userId)->field('referral_code,points_balance')->find();
        $rows = Db::name('cnki_aigc_referrals')->where('inviter_id', $userId)->order('id', 'desc')->limit(100)->select()->toArray();
        foreach ($rows as &$row) {
            $invitee = Db::name('cnki_aigc_users')->where('id', $row['invitee_id'])->field('username')->find();
            $row['invitee_username'] = $invitee['username'] ?? '';
            $row['status'] = $row['rewarded_at'] ? 'rewarded' : 'pending_first_recharge';
        }
        unset($row);
        $ledger = Db::name('cnki_aigc_points_ledgers')->where('user_id', $userId)->order('id', 'desc')->limit(100)->select()->toArray();
        return $this->success([
            'referral_code' => $user['referral_code'] ?? '',
            'points_balance' => (int) ($user['points_balance'] ?? 0),
            'invite_count' => count($rows),
            'rewarded_count' => count(array_filter($rows, static fn (array $item): bool => !empty($item['rewarded_at']))),
            'referrals' => $rows,
            'ledger' => $ledger,
            'reward_notice' => '邀请积分仅用于营销奖励展示，不能抵扣人民币 API 账单。',
        ]);
    }
}
