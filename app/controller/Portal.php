<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use think\Response;

final class Portal extends BaseController
{
    public function index(): Response
    {
        $path = app()->getRootPath() . 'view/portal/index.html';
        $html = file_get_contents($path);
        if ($html === false) {
            return response('会员门户页面不可用', 500);
        }
        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
