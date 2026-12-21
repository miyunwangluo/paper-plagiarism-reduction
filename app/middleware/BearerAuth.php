<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\facade\Db;
use think\Request;
use think\Response;

final class BearerAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return json(['code' => 401, 'message' => '请提供 Bearer Token', 'data' => null], 401);
        }

        $tokenHash = hash('sha256', trim($matches[1]));
        $token = Db::name('cnki_aigc_access_tokens')
            ->where('token_hash', $tokenHash)
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->find();

        if (!$token) {
            return json(['code' => 401, 'message' => '登录凭证无效或已过期', 'data' => null], 401);
        }

        $user = Db::name('cnki_aigc_users')->where('id', $token['user_id'])->where('status', 'active')->find();
        if (!$user) {
            return json(['code' => 403, 'message' => '账号不可用', 'data' => null], 403);
        }
        if (($user['role'] ?? 'user') !== 'user') {
            return json(['code' => 403, 'message' => '管理员不能使用会员门户会话', 'data' => null], 403);
        }

        Db::name('cnki_aigc_access_tokens')->where('id', $token['id'])->update(['last_used_at' => date('Y-m-d H:i:s')]);
        $request->withMiddleware([
            'auth_user_id' => (int) $user['id'],
            'auth_user' => $user,
            'access_token_id' => (int) $token['id'],
        ]);
        return $next($request);
    }
}
