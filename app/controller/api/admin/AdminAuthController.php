<?php
declare(strict_types=1);

namespace app\controller\api\admin;

use app\controller\api\v1\ApiController;
use think\facade\Db;

final class AdminAuthController extends ApiController
{
    public function login()
    {
        $username = trim((string) $this->request->post('username', ''));
        $password = (string) $this->request->post('password', '');
        $admin = Db::name('cnki_aigc_admins')->where('username', $username)->find();
        if (!$admin || $admin['status'] !== 'active' || !password_verify($password, (string) $admin['password_hash'])) {
            return $this->error('管理员账号或密码错误', 401);
        }
        $raw = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + (int) env('ADMIN_TOKEN_TTL', 28800));
        Db::name('cnki_aigc_admin_tokens')->insert([
            'admin_id' => $admin['id'],
            'token_hash' => hash('sha256', $raw),
            'expires_at' => $expires,
            'created_at' => $now,
        ]);
        Db::name('cnki_aigc_admins')->where('id', $admin['id'])->update(['last_login_at' => $now, 'updated_at' => $now]);
        return $this->success([
            'access_token' => $raw,
            'token_type' => 'Bearer',
            'expires_at' => $expires,
            'admin' => ['id' => (int) $admin['id'], 'username' => $admin['username']],
        ], '管理员登录成功');
    }

    public function logout()
    {
        Db::name('cnki_aigc_admin_tokens')->where('id', (int) $this->request->middleware('admin_token_id'))->delete();
        return $this->success(null, '管理员已安全退出');
    }

    public function me()
    {
        $admin = $this->request->middleware('admin');
        return $this->success(['id' => (int) $admin['id'], 'username' => $admin['username'], 'last_login_at' => $admin['last_login_at']]);
    }
}
