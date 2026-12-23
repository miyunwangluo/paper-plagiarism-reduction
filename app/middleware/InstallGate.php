<?php
declare(strict_types=1);

namespace app\middleware;

use app\service\InstallService;
use Closure;
use think\Request;
use think\Response;

final class InstallGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->pathinfo(), '/');
        $method = strtoupper($request->method());
        $installerRequest = ($path === 'install' && $method === 'GET')
            || (in_array($path, ['install/test-connection', 'install/complete'], true) && $method === 'POST');

        if (InstallService::hasInstallLock()) {
            if ($path === 'install' && $method === 'GET') {
                return $next($request);
            }
            if (str_starts_with($path, 'install/')) {
                return json(['code' => 423, 'message' => '安装锁仍存在，请删除 runtime/install.lock 后刷新安装页面。', 'data' => null], 423);
            }
        }

        if (InstallService::isInstalled()) {
            if ($path === 'install' || str_starts_with($path, 'install/')) {
                return response('Not Found', 404);
            }
            return $next($request);
        }

        if ($installerRequest) {
            return $next($request);
        }

        if (str_starts_with($path, 'api/') || str_contains(strtolower((string) $request->header('accept', '')), 'application/json')) {
            return json(['code' => 503, 'message' => '系统尚未安装，请先完成安装向导。', 'data' => null], 503);
        }

        return response('', 302, ['Location' => '/install', 'Cache-Control' => 'no-store']);
    }
}
