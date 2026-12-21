<?php
declare(strict_types=1);

namespace app\controller\api\admin;

use app\controller\api\v1\ApiController;
use app\service\AdminAuditService;
use app\service\PaymentCredentialStore;
use RuntimeException;

final class AdminPaymentController extends ApiController
{
    public function providers()
    {
        return $this->success(PaymentCredentialStore::summaries());
    }

    public function save(string $provider)
    {
        $body = $this->request->post();
        try {
            $summary = PaymentCredentialStore::save(
                $provider,
                is_array($body['config'] ?? null) ? $body['config'] : [],
                (bool) ($body['enabled'] ?? false),
                (bool) ($body['sandbox'] ?? true),
                (int) $this->request->middleware('admin_id'),
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }
        AdminAuditService::write((int) $this->request->middleware('admin_id'), 'payment.provider.update', 'payment_provider', $provider, '支付渠道配置已更新；Secret 不记录', $this->request->ip());
        return $this->success($summary);
    }
}
