<?php
declare(strict_types=1);

namespace app\service\payment;

use Alipay\EasySDK\Kernel\Config;
use Alipay\EasySDK\Kernel\Factory;
use RuntimeException;

final class AlipayProvider implements PaymentProviderInterface
{
    public function create(array $config, array $order, array $context): array
    {
        $this->configure($config);
        $amount = number_format((float) $order['amount'], 2, '.', '');
        $subject = mb_substr((string) ($order['subject'] ?? '智检学术会员余额充值'), 0, 128);
        $returnUrl = (string) $config['return_url'];
        $remainingMinutes = max(1, min(21600, (int) ceil((strtotime((string) $order['expires_at']) - time()) / 60)));
        $payment = $order['payment_scene'] === 'wap'
            ? Factory::payment()->wap()->optional('timeout_express', $remainingMinutes . 'm')->pay($subject, $order['order_no'], $amount, (string) ($config['quit_url'] ?? $returnUrl), $returnUrl)
            : Factory::payment()->page()->optional('timeout_express', $remainingMinutes . 'm')->pay($subject, $order['order_no'], $amount, $returnUrl);
        $html = (string) ($payment->body ?? '');
        if ($html === '') throw new RuntimeException('支付宝未返回网页支付表单');
        return ['payment_form_html' => $html, 'payment_url' => null, 'payment_qr_data' => null];
    }

    public function verifyNotification(array $headers, string $rawBody, array $form): array
    {
        $config = \app\service\PaymentCredentialStore::load('alipay', false);
        $this->configure($config);
        if (!Factory::payment()->common()->verifyNotify($form)) throw new RuntimeException('支付宝异步通知签名验证失败');
        if (!hash_equals((string) $config['app_id'], (string) ($form['app_id'] ?? ''))) throw new RuntimeException('支付宝 App ID 不匹配');
        if (!empty($config['seller_id']) && !hash_equals((string) $config['seller_id'], (string) ($form['seller_id'] ?? ''))) throw new RuntimeException('支付宝卖家账号不匹配');
        $tradeStatus = (string) ($form['trade_status'] ?? '');
        if (!in_array($tradeStatus, ['TRADE_SUCCESS','TRADE_FINISHED'], true)) throw new RuntimeException('支付宝交易尚未成功');
        $tradeNo = trim((string) ($form['trade_no'] ?? ''));
        $orderNo = trim((string) ($form['out_trade_no'] ?? ''));
        $amount = (string) ($form['total_amount'] ?? '');
        if ($tradeNo === '' || $orderNo === '' || !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount)) throw new RuntimeException('支付宝通知字段不完整');
        return [
            'event_id' => $tradeNo,
            'event_type' => $tradeStatus,
            'order_no' => $orderNo,
            'provider_trade_no' => $tradeNo,
            'amount_minor' => (int) bcmul($amount, '100', 0),
            'currency' => 'CNY',
            'payload' => $form,
        ];
    }

    public function query(array $config, array $order): ?array
    {
        $this->configure($config);
        $result = Factory::payment()->common()->query((string) $order['order_no']);
        if ((string) ($result->code ?? '') !== '10000' || !in_array((string) ($result->tradeStatus ?? ''), ['TRADE_SUCCESS','TRADE_FINISHED'], true)) return null;
        $tradeNo = (string) ($result->tradeNo ?? '');
        return [
            'event_id' => $tradeNo,
            'event_type' => (string) $result->tradeStatus,
            'order_no' => (string) ($result->outTradeNo ?? $order['order_no']),
            'provider_trade_no' => $tradeNo,
            'amount_minor' => (int) bcmul((string) ($result->totalAmount ?? '0'), '100', 0),
            'currency' => 'CNY',
            'payload' => [],
        ];
    }

    private function configure(array $config): void
    {
        $options = new Config();
        $options->protocol = 'https';
        $options->gatewayHost = !empty($config['_sandbox']) ? 'openapi-sandbox.dl.alipaydev.com' : 'openapi.alipay.com';
        $options->signType = 'RSA2';
        $options->appId = (string) $config['app_id'];
        $options->merchantPrivateKey = self::normalizePem((string) $config['merchant_private_key']);
        $options->alipayPublicKey = self::normalizePem((string) $config['alipay_public_key']);
        $options->notifyUrl = (string) $config['notify_url'];
        Factory::setOptions($options);
    }

    private static function normalizePem(string $value): string
    {
        return str_replace(["\\r\\n", "\\n"], ["\r\n", "\n"], trim($value));
    }
}
