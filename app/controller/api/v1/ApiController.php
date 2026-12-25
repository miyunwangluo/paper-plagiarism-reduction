<?php
declare(strict_types=1);

namespace app\controller\api\v1;

use app\BaseController;
use think\Response;

abstract class ApiController extends BaseController
{
    protected function success(mixed $data = null, string $message = 'ok', int $code = 200): Response
    {
        $response = json(['code' => $code, 'message' => $message, 'data' => $data]);
        if (is_array($data) && isset($data['access_token'])) {
            $response->header(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        }
        return $response;
    }

    protected function error(string $message, int $code, mixed $data = null): Response
    {
        return json(['code' => $code, 'message' => $message, 'data' => $data], $code);
    }

    protected function currentUserId(): int
    {
        return (int) $this->request->middleware('auth_user_id');
    }
}
