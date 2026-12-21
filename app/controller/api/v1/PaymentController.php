<?php
declare(strict_types=1);

namespace app\controller\api\v1;

use app\service\PaymentCredentialStore;
use app\service\PaymentService;
use RuntimeException;

final class PaymentController extends ApiController
{
    public function methods()
    {
        return $this->success(['methods' => PaymentCredentialStore::enabledMethods()]);
    }

    public function createRecharge()
    {
        $requestId = trim((string) $this->request->header('x-request-id', ''));
        if ($requestId === '' || strlen($requestId) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $requestId)) {
            return $this->error('请提供合法的 X-Request-Id', 422);
        }
        try {
            $result = PaymentService::createOrder(
                $this->currentUserId(),
                (int) $this->request->post('package_id', 0),
                $requestId,
                (string) $this->request->post('provider', ''),
                (string) $this->request->post('scene', ''),
                (string) $this->request->ip(),
                (string) $this->request->domain(),
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }
        return $this->success($result, '待支付订单已创建', 201);
    }

    public function orderStatus(string $orderNo)
    {
        try {
            return $this->success(PaymentService::status($this->currentUserId(), $orderNo));
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }
}
