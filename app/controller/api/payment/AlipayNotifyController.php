<?php
declare(strict_types=1);

namespace app\controller\api\payment;

use app\service\PaymentService;
use RuntimeException;
use think\Request;
use think\Response;

final class AlipayNotifyController
{
    public function __invoke(Request $request): Response
    {
        $form = $request->post();
        $raw = (string) $request->getInput();
        try {
            $result = PaymentService::callback('alipay', [], $raw, is_array($form) ? $form : []);
            if (empty($result['accepted'])) return response('failure', 500, ['Content-Type' => 'text/plain; charset=utf-8']);
            return response('success', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        } catch (RuntimeException) {
            return response('failure', 500, ['Content-Type' => 'text/plain; charset=utf-8']);
        } catch (\Throwable) {
            return response('failure', 500, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
    }
}
