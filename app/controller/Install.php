<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\InstallService;
use RuntimeException;
use think\Response;
use think\facade\Session;

final class Install extends BaseController
{
    public function index(): Response
    {
        if (InstallService::hasInstallLock()) {
            $path = app()->getRootPath() . 'view/install/locked.html';
            $html = file_get_contents($path);
            if ($html === false) {
                return response('安装锁仍存在，请删除 runtime/install.lock 后刷新。', 423);
            }
            return response($html, 423, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        if (InstallService::isInstalled()) {
            return response('Not Found', 404);
        }
        $nonce = bin2hex(random_bytes(32));
        Session::set('install_nonce', $nonce);
        $path = app()->getRootPath() . 'view/install/index.html';
        $html = file_get_contents($path);
        if ($html === false) {
            return response('安装页面不可用', 500);
        }
        $html = str_replace('{$INSTALL_NONCE}', htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'), $html);
        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public function testConnection(): Response
    {
        if (!$this->validNonce()) {
            return $this->jsonError('安装页面已过期，请刷新后重试。', 403);
        }
        try {
            InstallService::testConnection($this->body());
            return json(['code' => 200, 'message' => 'MySQL 服务器连接成功。若目标库尚不存在，安装时会尝试创建。', 'data' => null]);
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 422);
        }
    }

    public function complete(): Response
    {
        if (!$this->validNonce()) {
            return $this->jsonError('安装页面已过期，请刷新后重试。', 403);
        }
        try {
            $result = InstallService::install($this->body());
            Session::delete('install_nonce');
            return json(['code' => 200, 'message' => '安装完成。请使用刚设置的 Admin 账号登录。', 'data' => $result]);
        } catch (RuntimeException $e) {
            return $this->jsonError($e->getMessage(), 422);
        } catch (\Throwable) {
            return $this->jsonError('安装未完成，请检查配置和目标数据库后重试。未安装的数据库不会被清空。', 500);
        }
    }

    private function validNonce(): bool
    {
        $expected = (string) Session::get('install_nonce', '');
        $provided = trim((string) $this->request->post('nonce', ''));
        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }

    private function body(): array
    {
        $body = $this->request->post();
        if (is_array($body) && $body) {
            return $body;
        }
        $raw = (string) $this->request->getInput();
        $json = json_decode($raw, true);
        return is_array($json) ? $json : [];
    }

    private function jsonError(string $message, int $status): Response
    {
        return json(['code' => $status, 'message' => $message, 'data' => null], $status);
    }
}
