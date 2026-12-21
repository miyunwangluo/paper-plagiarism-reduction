<?php
declare(strict_types=1);

namespace app\service\payment;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use RuntimeException;
use WeChatPay\Builder as WechatBuilder;
use WeChatPay\Crypto\AesGcm;
use WeChatPay\Crypto\Rsa;
use WeChatPay\Formatter;

final class WechatPayProvider implements PaymentProviderInterface
{
    public function create(array $config, array $order, array $context): array
    {
        if (!empty($config['_sandbox'])) {
            throw new RuntimeException('微信支付 SDK 当前配置为安全测试模式，禁止发送真实扣款请求；确认商户配置后由 Admin 关闭沙箱再启用。');
        }
        $client = $this->client($config);
        $request = [
            'appid' => (string) $config['app_id'],
            'mchid' => (string) $config['merchant_id'],
            'description' => mb_substr((string) ($order['subject'] ?? '智检学术会员余额充值'), 0, 120),
            'out_trade_no' => (string) $order['order_no'],
            'notify_url' => (string) $config['notify_url'],
            'time_expire' => date('c', strtotime((string) $order['expires_at'])),
            'amount' => ['total' => self::toMinor((string) $order['amount']), 'currency' => 'CNY'],
        ];
        if ($order['payment_scene'] === 'h5') {
            $request['scene_info'] = [
                'payer_client_ip' => (string) ($context['client_ip'] ?? ''),
                'h5_info' => [
                    'type' => 'Wap',
                    'app_name' => (string) $config['h5_app_name'],
                    'app_url' => (string) $config['h5_app_url'],
                ],
            ];
            $response = $client->chain('v3/pay/transactions/h5')->post(['json' => $request]);
            $data = json_decode((string) $response->getBody(), true);
            if (empty($data['h5_url'])) throw new RuntimeException('微信未返回 H5 支付地址');
            return ['payment_form_html' => null, 'payment_url' => $data['h5_url'], 'payment_qr_data' => null];
        }
        $response = $client->chain('v3/pay/transactions/native')->post(['json' => $request]);
        $data = json_decode((string) $response->getBody(), true);
        if (empty($data['code_url'])) throw new RuntimeException('微信未返回扫码支付内容');
        $qr = Builder::create()->writer(new SvgWriter())->data((string) $data['code_url'])->size(260)->margin(8)->build();
        return ['payment_form_html' => null, 'payment_url' => null, 'payment_qr_data' => $qr->getDataUri()];
    }

    public function verifyNotification(array $headers, string $rawBody, array $unusedForm): array
    {
        $config = \app\service\PaymentCredentialStore::load('wechat', false);
        $timestamp = (string) ($headers['wechatpay-timestamp'] ?? '');
        $nonce = (string) ($headers['wechatpay-nonce'] ?? '');
        $signature = (string) ($headers['wechatpay-signature'] ?? '');
        $serial = (string) ($headers['wechatpay-serial'] ?? '');
        if ($timestamp === '' || $nonce === '' || $signature === '' || $serial === '') throw new RuntimeException('微信支付通知签名头不完整');
        if (abs(time() - (int) $timestamp) > 300) throw new RuntimeException('微信支付通知时间超出允许范围');
        $pem = $config['platform_certificates'][$serial] ?? null;
        if (!is_string($pem) || $pem === '') throw new RuntimeException('未配置此序列号的微信平台证书');
        $message = Formatter::joinedByLineFeed($timestamp, $nonce, $rawBody);
        if (!Rsa::verify($message, $signature, Rsa::from(self::normalizePem($pem), Rsa::KEY_TYPE_PUBLIC))) throw new RuntimeException('微信支付通知签名验证失败');
        $outer = json_decode($rawBody, true);
        $resource = $outer['resource'] ?? null;
        if (!is_array($resource) || empty($resource['ciphertext']) || empty($resource['nonce'])) throw new RuntimeException('微信支付通知资源缺失');
        $plain = AesGcm::decrypt((string) $resource['ciphertext'], (string) $config['api_v3_key'], (string) $resource['nonce'], (string) ($resource['associated_data'] ?? ''));
        $transaction = json_decode($plain, true);
        if (!is_array($transaction) || ($transaction['trade_state'] ?? '') !== 'SUCCESS') throw new RuntimeException('微信支付交易尚未成功');
        if (!hash_equals((string) $config['merchant_id'], (string) ($transaction['mchid'] ?? ''))) throw new RuntimeException('微信支付商户号不匹配');
        if (!hash_equals((string) $config['app_id'], (string) ($transaction['appid'] ?? ''))) throw new RuntimeException('微信支付 AppID 不匹配');
        return [
            'event_id' => (string) ($outer['id'] ?? $transaction['transaction_id'] ?? ''),
            'event_type' => (string) ($outer['event_type'] ?? 'TRANSACTION.SUCCESS'),
            'order_no' => (string) ($transaction['out_trade_no'] ?? ''),
            'provider_trade_no' => (string) ($transaction['transaction_id'] ?? ''),
            'amount_minor' => (int) ($transaction['amount']['total'] ?? -1),
            'currency' => (string) ($transaction['amount']['currency'] ?? ''),
            'payload' => ['transaction' => $transaction],
        ];
    }

    public function query(array $config, array $order): ?array
    {
        if (!empty($config['_sandbox'])) throw new RuntimeException('微信安全测试模式不执行在线查单');
        $client = $this->client($config);
        $path = 'v3/pay/transactions/out-trade-no/' . rawurlencode((string) $order['order_no']) . '?mchid=' . rawurlencode((string) $config['merchant_id']);
        $response = $client->chain($path)->get();
        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data) || ($data['trade_state'] ?? '') !== 'SUCCESS') return null;
        if (($data['mchid'] ?? '') !== $config['merchant_id'] || ($data['appid'] ?? '') !== $config['app_id']) throw new RuntimeException('微信查单商户信息不匹配');
        return [
            'event_id' => (string) ($data['transaction_id'] ?? ''),
            'event_type' => 'TRANSACTION.SUCCESS',
            'order_no' => (string) ($data['out_trade_no'] ?? ''),
            'provider_trade_no' => (string) ($data['transaction_id'] ?? ''),
            'amount_minor' => (int) ($data['amount']['total'] ?? -1),
            'currency' => (string) ($data['amount']['currency'] ?? ''),
            'payload' => ['transaction' => $data],
        ];
    }

    private function client(array $config): object
    {
        $privateKey = Rsa::from(self::normalizePem((string) $config['merchant_private_key']), Rsa::KEY_TYPE_PRIVATE);
        $certs = [];
        foreach ((array) ($config['platform_certificates'] ?? []) as $serial => $pem) {
            if (is_string($pem) && $pem !== '') $certs[(string) $serial] = Rsa::from(self::normalizePem($pem), Rsa::KEY_TYPE_PUBLIC);
        }
        if (!$certs) throw new RuntimeException('微信支付平台证书未配置');
        return WechatBuilder::factory([
            'mchid' => (string) $config['merchant_id'],
            'serial' => (string) $config['merchant_serial'],
            'privateKey' => $privateKey,
            'certs' => $certs,
        ]);
    }

    private static function normalizePem(string $pem): string
    {
        return str_replace(["\\r\\n", "\\n"], ["\r\n", "\n"], trim($pem));
    }

    private static function toMinor(string $amount): int
    {
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount)) throw new RuntimeException('订单金额格式无效');
        return (int) bcmul($amount, '100', 0);
    }
}
