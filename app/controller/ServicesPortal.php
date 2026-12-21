<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use think\Response;

final class ServicesPortal extends BaseController
{
    public function aigcCheck(): Response
    {
        return $this->page();
    }

    public function reduceAigc(): Response
    {
        return $this->page();
    }

    public function rewritePaper(): Response
    {
        return $this->page();
    }

    private function page(): Response
    {
        $path = app()->getRootPath() . 'view/services/index.html';
        $html = file_get_contents($path);
        if ($html === false) {
            return response('服务页面暂不可用', 500);
        }
        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
