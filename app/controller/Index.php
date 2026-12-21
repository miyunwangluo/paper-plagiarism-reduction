<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\AigcUpstreamService;
use think\Response;

class Index extends BaseController
{
    public function index(): Response
    {
        $path = app()->getRootPath() . 'view/index/index.html';
        $html = file_get_contents($path);
        if ($html === false) {
            return response('首页模板读取失败', 500);
        }
        $html = str_replace('{$apiBase}', htmlspecialchars($this->request->domain(), ENT_QUOTES, 'UTF-8'), $html);
        $status = AigcUpstreamService::enabled()
            ? '当前已配置上游检测平台，可提交检测与改写任务。'
            : '上游服务暂未配置；请由运维在服务端设置上游地址和密钥。';
        $html = str_replace('{$upstreamStatus}', htmlspecialchars($status, ENT_QUOTES, 'UTF-8'), $html);
        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function hello($name = 'ThinkPHP8')
    {
        return 'hello,' . $name;
    }
}
