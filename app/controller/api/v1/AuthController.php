<?php
declare(strict_types=1);

namespace app\controller\api\v1;

use app\service\MemberService;
use RuntimeException;
use think\facade\Db;

final class AuthController extends ApiController
{
    public function register()
    {
        $data = $this->request->post();
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $email = trim((string) ($data['email'] ?? ''));
        $referralCode = strtoupper(trim((string) ($data['referral_code'] ?? '')));
        if (!preg_match('/^[A-Za-z0-9_]{3,32}$/', $username)) {
            return $this->error('用户名需为 3-32 位字母、数字或下划线', 422);
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            return $this->error('密码长度需为 8-72 位', 422);
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 128)) {
            return $this->error('邮箱格式不正确', 422);
        }

        try {
            $userId = Db::transaction(function () use ($username, $password, $email, $referralCode): int {
                if (Db::name('cnki_aigc_users')->where('username', $username)->find()) {
                    throw new RuntimeException('用户名已存在');
                }
                if ($email !== '' && Db::name('cnki_aigc_users')->where('email', $email)->find()) {
                    throw new RuntimeException('邮箱已被注册');
                }
                $inviter = null;
                if ($referralCode !== '') {
                    $inviter = Db::name('cnki_aigc_users')->where('referral_code', $referralCode)->where('status', 'active')->find();
                    if (!$inviter) {
                        throw new RuntimeException('邀请码无效');
                    }
                }
                $now = date('Y-m-d H:i:s');
                $id = Db::name('cnki_aigc_users')->insertGetId([
                    'username' => $username,
                    'email' => $email !== '' ? $email : null,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'balance' => env('CNKI_AIGC_REGISTER_BALANCE', '0.00'),
                    'points_balance' => 0,
                    'referral_code' => MemberService::makeReferralCode(),
                    'inviter_id' => $inviter ? (int) $inviter['id'] : null,
                    'status' => 'active',
                    'total_spent' => '0.00',
                    'total_calls' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($inviter) {
                    Db::name('cnki_aigc_referrals')->insert([
                        'inviter_id' => (int) $inviter['id'],
                        'invitee_id' => (int) $id,
                        'qualifying_recharge_order_id' => null,
                        'rewarded_at' => null,
                        'created_at' => $now,
                    ]);
                }
                return (int) $id;
            });
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 409);
        }

        return $this->success($this->issueToken($userId), '注册成功', 201);
    }

    public function login()
    {
        $data = $this->request->post();
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $user = Db::name('cnki_aigc_users')->where('username', $username)->find();
        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            return $this->error('用户名或密码错误', 401);
        }
        if ($user['status'] !== 'active') {
            return $this->error('账号已禁用', 403);
        }
        return $this->success($this->issueToken((int) $user['id']), '登录成功');
    }

    public function logout()
    {
        $tokenId = (int) $this->request->middleware('access_token_id', 0);
        if ($tokenId > 0) {
            Db::name('cnki_aigc_access_tokens')->where('id', $tokenId)->delete();
        }
        return $this->success(null, '已安全退出');
    }

    private function issueToken(int $userId): array
    {
        $rawToken = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + (int) env('TOKEN_TTL', 604800));
        Db::name('cnki_aigc_access_tokens')->insert([
            'user_id' => $userId,
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => $expiresAt,
            'last_used_at' => null,
            'created_at' => $now,
        ]);
        $user = Db::name('cnki_aigc_users')->where('id', $userId)
            ->field('id,username,email,balance,points_balance,referral_code,status,created_at')
            ->find();
        return ['access_token' => $rawToken, 'token_type' => 'Bearer', 'expires_at' => $expiresAt, 'user' => $user];
    }
}
