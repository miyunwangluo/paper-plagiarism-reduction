<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\facade\Db;
use think\Request;
use think\Response;

final class AdminAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return json(['code' => 401, 'message' => '请先登录管理员账户', 'data' => null], 401);
        }
        $hash = hash('sha256', trim($matches[1]));
        $token = Db::name('cnki_aigc_admin_tokens')->where('token_hash', $hash)->where('expires_at', '>', date('Y-m-d H:i:s'))->find();
        if (!$token) {
            $memberToken = Db::name('cnki_aigc_access_tokens')->where('token_hash', $hash)->where('expires_at', '>', date('Y-m-d H:i:s'))->find();
            if ($memberToken) {
                return json(['code' => 403, 'message' => '会员令牌不能访问 Admin 后台', 'data' => null], 403);
            }
            return json(['code' => 401, 'message' => '管理员登录凭证无效或已过期', 'data' => null], 401);
        }
        $admin = Db::name('cnki_aigc_admins')->where('id', $token['admin_id'])->where('status', 'active')->find();
        if (!$admin) {
            return json(['code' => 403, 'message' => '管理员账户不可用', 'data' => null], 403);
        }
        $request->withMiddleware(['admin_id' => (int) $admin['id'], 'admin' => $admin, 'admin_token_id' => (int) $token['id']]);
        return $next($request);
    }
}
