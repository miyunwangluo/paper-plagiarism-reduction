<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

final class MemberService
{
    public static function makeReferralCode(): string
    {
        return strtoupper(bin2hex(random_bytes(4)));
    }

    public static function rewardReferralOnFirstRecharge(int $inviteeId, int $orderId, string $now): void
    {
        $referral = Db::name('cnki_aigc_referrals')->where('invitee_id', $inviteeId)->lock(true)->find();
        if (!$referral || $referral['rewarded_at']) {
            return;
        }
        $config = Db::name('cnki_aigc_marketing_config')->where('id', 1)->find();
        if (!$config || !(int) $config['referral_enabled']) {
            return;
        }

        foreach ([
            [(int) $referral['inviter_id'], (int) $config['inviter_points'], 'referral_inviter'],
            [$inviteeId, (int) $config['invitee_points'], 'referral_invitee'],
        ] as [$userId, $points, $reason]) {
            if ($points <= 0) {
                continue;
            }
            Db::name('cnki_aigc_users')->where('id', $userId)->lock(true)->find();
            Db::name('cnki_aigc_users')->where('id', $userId)->update([
                'points_balance' => Db::raw('points_balance + ' . $points),
                'updated_at' => $now,
            ]);
            Db::name('cnki_aigc_points_ledgers')->insert([
                'user_id' => $userId,
                'referral_id' => $referral['id'],
                'source_key' => 'referral:' . $referral['id'] . ':' . $reason,
                'points_delta' => $points,
                'reason' => $reason,
                'created_at' => $now,
            ]);
        }

        Db::name('cnki_aigc_referrals')->where('id', $referral['id'])->update([
            'qualifying_recharge_order_id' => $orderId,
            'rewarded_at' => $now,
        ]);
    }

    public static function signIn(int $userId): array
    {
        return Db::transaction(function () use ($userId): array {
            $user = Db::name('cnki_aigc_users')->where('id', $userId)->lock(true)->find();
            if (!$user || $user['status'] !== 'active') {
                throw new RuntimeException('账号不可用');
            }
            $config = Db::name('cnki_aigc_signin_configs')->where('id', 1)->find();
            if (!$config || !(int) $config['enabled']) {
                throw new RuntimeException('签到活动暂未开放');
            }
            $today = date('Y-m-d');
            $existing = Db::name('cnki_aigc_signins')->where('user_id', $userId)->where('sign_date', $today)->find();
            if ($existing) {
                return ['signed' => true, 'already_signed' => true, 'streak_days' => (int) $existing['streak_days'], 'points_awarded' => (int) $existing['points_awarded']];
            }

            $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
            $previous = Db::name('cnki_aigc_signins')->where('user_id', $userId)->where('sign_date', $yesterday)->find();
            $streak = $previous ? ((int) $previous['streak_days'] + 1) : 1;
            $points = (int) $config['daily_points'];
            if ($streak % max(1, (int) $config['streak_days']) === 0) {
                $points += (int) $config['streak_bonus_points'];
            }
            $now = date('Y-m-d H:i:s');
            Db::name('cnki_aigc_signins')->insert([
                'user_id' => $userId,
                'sign_date' => $today,
                'streak_days' => $streak,
                'points_awarded' => $points,
                'created_at' => $now,
            ]);
            if ($points > 0) {
                Db::name('cnki_aigc_users')->where('id', $userId)->update([
                    'points_balance' => Db::raw('points_balance + ' . $points),
                    'updated_at' => $now,
                ]);
                Db::name('cnki_aigc_points_ledgers')->insert([
                    'user_id' => $userId,
                    'referral_id' => null,
                    'source_key' => 'signin:' . $userId . ':' . $today,
                    'points_delta' => $points,
                    'reason' => 'daily_signin',
                    'created_at' => $now,
                ]);
            }
            return ['signed' => true, 'already_signed' => false, 'streak_days' => $streak, 'points_awarded' => $points, 'sign_date' => $today];
        });
    }

    public static function redeemCard(int $userId, string $rawCode): array
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/', '', $rawCode) ?? '');
        if (strlen($code) < 12 || strlen($code) > 64) {
            throw new RuntimeException('卡密格式不正确');
        }
        return Db::transaction(function () use ($userId, $code): array {
            $user = Db::name('cnki_aigc_users')->where('id', $userId)->lock(true)->find();
            if (!$user || $user['status'] !== 'active') {
                throw new RuntimeException('账号不可用');
            }
            $card = Db::name('cnki_aigc_cards')->where('code_hash', hash('sha256', $code))->lock(true)->find();
            if (!$card) {
                throw new RuntimeException('卡密无效');
            }
            if ($card['status'] !== 'unused') {
                throw new RuntimeException('卡密已使用或已作废');
            }
            if ($card['expires_at'] && strtotime($card['expires_at']) <= time()) {
                throw new RuntimeException('卡密已过期');
            }
            $now = date('Y-m-d H:i:s');
            $before = (string) $user['balance'];
            $amount = (string) $card['face_value'];
            $after = bcadd($before, $amount, 2);
            Db::name('cnki_aigc_users')->where('id', $userId)->update(['balance' => $after, 'updated_at' => $now]);
            Db::name('cnki_aigc_cards')->where('id', $card['id'])->update(['status' => 'used', 'used_by_user_id' => $userId, 'used_at' => $now]);
            Db::name('cnki_aigc_wallet_ledgers')->insert([
                'user_id' => $userId,
                'usage_log_id' => null,
                'source_key' => 'card:' . $card['id'],
                'amount_delta' => $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'reason' => '余额卡兑换：' . $card['code_prefix'],
                'created_at' => $now,
            ]);
            return ['card_prefix' => $card['code_prefix'], 'credited_amount' => $amount, 'new_balance' => $after];
        });
    }

    public static function orderNo(string $prefix): string
    {
        return $prefix . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
    }
}
