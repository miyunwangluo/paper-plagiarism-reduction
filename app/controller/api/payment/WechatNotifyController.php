<?php
declare(strict_types=1);

namespace app\controller\api\payment;

use app\service\PaymentService;
use think\Request;
use think\Response;

final class WechatNotifyController
{
    public function __invoke(Request $request): Response
    {
        $raw = (string) $request->getInput();
        $headers = [
            'wechatpay-timestamp' => (string) $request->header('wechatpay-timestamp', ''),
            'wechatpay-nonce' => (string) $request->header('wechatpay-nonce', ''),
            'wechatpay-signature' => (string) $request->header('wechatpay-signature', ''),
            'wechatpay-serial' => (string) $request->header('wechatpay-serial', ''),
        ];
        try {
            $result = PaymentService::callback('wechat', $headers, $raw, []);
            if (empty($result['accepted'])) {
                return json(['code' => 'FAIL', 'message' => '支付订单校验失败'], 500);
            }
            return json(['code' => 'SUCCESS', 'message' => '成功'], 200);
        } catch (\Throwable) {
            return json(['code' => 'FAIL', 'message' => '通知校验或处理失败'], 500);
        }
    }
}
