<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

final class PaymentCredentialStore
{
    private const CIPHER = 'aes-256-gcm';

    public static function save(string $provider, array $input, bool $enabled, bool $sandbox, ?int $adminId): array
    {
        self::assertProvider($provider);
        $existing = Db::name('cnki_aigc_payment_provider_configs')->where('provider', $provider)->find();
        $previous = $existing && !empty($existing['config_ciphertext']) ? self::decryptRow($provider, $existing) : [];
        $config = array_replace($previous, self::clean($provider, $input));
        self::validate($provider, $config, $enabled);
        $plain = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($plain === false) throw new RuntimeException('支付配置编码失败');
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $nonce, $tag, $provider, 16);
        if ($encrypted === false) throw new RuntimeException('支付凭据加密失败');
        $now = date('Y-m-d H:i:s');
        $values = [
            'enabled' => $enabled ? 1 : 0,
            'sandbox' => $sandbox ? 1 : 0,
            'config_ciphertext' => $encrypted,
            'config_nonce' => $nonce,
            'config_tag' => $tag,
            'public_config_json' => json_encode(self::publicConfig($provider, $config), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_by_admin_id' => $adminId,
            'updated_at' => $now,
        ];
        if ($existing) {
            Db::name('cnki_aigc_payment_provider_configs')->where('id', $existing['id'])->update($values);
        } else {
            $values['provider'] = $provider;
            Db::name('cnki_aigc_payment_provider_configs')->insert($values);
        }
        return self::summary($provider);
    }

    public static function load(string $provider, bool $requireEnabled = true): array
    {
        self::assertProvider($provider);
        $row = Db::name('cnki_aigc_payment_provider_configs')->where('provider', $provider)->find();
        if (!$row || empty($row['config_ciphertext'])) throw new RuntimeException($provider . ' 尚未配置');
        if ($requireEnabled && !(int) $row['enabled']) throw new RuntimeException($provider . ' 支付暂未开放');
        $config = self::decryptRow($provider, $row);
        $config['_sandbox'] = (bool) $row['sandbox'];
        return $config;
    }

    public static function summary(string $provider): array
    {
        self::assertProvider($provider);
        $row = Db::name('cnki_aigc_payment_provider_configs')->where('provider', $provider)->find();
        if (!$row) return ['provider' => $provider, 'enabled' => false, 'configured' => false, 'sandbox' => true, 'public' => [], 'updated_at' => null];
        $public = $row['public_config_json'] ? json_decode($row['public_config_json'], true) : [];
        $config = [];
        try {
            $config = self::decryptRow($provider, $row);
        } catch (RuntimeException) {
            // Keep admin status readable without exposing decryption details.
        }
        $required = $provider === 'alipay'
            ? ['app_id','merchant_private_key','alipay_public_key','notify_url','return_url']
            : ['app_id','merchant_id','merchant_serial','merchant_private_key','api_v3_key','notify_url'];
        $configured = !empty($config) && count(array_filter($required, static fn (string $field): bool => !empty($config[$field]))) === count($required);
        if ($provider === 'wechat') $configured = $configured && !empty($config['platform_certificates']) && is_array($config['platform_certificates']);
        return [
            'provider' => $provider,
            'enabled' => (bool) $row['enabled'],
            'configured' => $configured,
            'sandbox' => (bool) $row['sandbox'],
            'public' => is_array($public) ? $public : [],
            'updated_at' => $row['updated_at'],
        ];
    }

    public static function summaries(): array
    {
        return [self::summary('alipay'), self::summary('wechat')];
    }

    public static function enabledMethods(): array
    {
        $methods = [];
        foreach (self::summaries() as $summary) {
            if (!$summary['enabled'] || !$summary['configured']) continue;
            $cfg = $summary['public'];
            if ($summary['provider'] === 'wechat' && $summary['sandbox']) continue;
            if ($summary['provider'] === 'alipay') {
                if (!empty($cfg['page_enabled'])) $methods[] = ['provider' => 'alipay', 'scene' => 'page', 'label' => '支付宝'];
                if (!empty($cfg['wap_enabled'])) $methods[] = ['provider' => 'alipay', 'scene' => 'wap', 'label' => '支付宝手机网页'];
            } else {
                if (!empty($cfg['native_enabled'])) $methods[] = ['provider' => 'wechat', 'scene' => 'native', 'label' => '微信扫码支付'];
                if (!empty($cfg['h5_enabled'])) $methods[] = ['provider' => 'wechat', 'scene' => 'h5', 'label' => '微信手机网页'];
            }
        }
        return $methods;
    }

    private static function clean(string $provider, array $input): array
    {
        $fields = $provider === 'alipay'
            ? ['app_id','merchant_private_key','alipay_public_key','gateway','page_enabled','wap_enabled','seller_id','notify_url','return_url','quit_url']
            : ['app_id','merchant_id','merchant_serial','merchant_private_key','api_v3_key','platform_certificates','native_enabled','h5_enabled','h5_app_name','h5_app_url','notify_url'];
        $secretFields = ['merchant_private_key','alipay_public_key','api_v3_key','platform_certificates'];
        $out = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $input)) continue;
            if (in_array($field, $secretFields, true) && (($field === 'platform_certificates' && empty($input[$field])) || ($field !== 'platform_certificates' && trim((string) $input[$field]) === ''))) continue;
            if (in_array($field, ['page_enabled','wap_enabled','native_enabled','h5_enabled'], true)) {
                $out[$field] = filter_var($input[$field], FILTER_VALIDATE_BOOLEAN);
            } elseif ($field === 'platform_certificates') {
                $value = $input[$field];
                if (is_string($value)) $value = json_decode($value, true);
                if (!is_array($value)) throw new RuntimeException('微信平台证书字段需为序列号到 PEM 的 JSON 对象');
                $out[$field] = $value;
            } else {
                $out[$field] = trim((string) $input[$field]);
            }
        }
        return $out;
    }

    private static function validate(string $provider, array $config, bool $enabled): void
    {
        if (!$enabled) return;
        if ($provider === 'alipay') {
            foreach (['app_id','merchant_private_key','alipay_public_key','notify_url','return_url'] as $field) {
                if (empty($config[$field])) throw new RuntimeException('启用支付宝前必须配置 ' . $field);
            }
            self::assertHttpsUrl((string) $config['notify_url'], '支付宝通知 URL');
            self::assertHttpsUrl((string) $config['return_url'], '支付宝返回 URL');
            if (empty($config['page_enabled']) && empty($config['wap_enabled'])) throw new RuntimeException('请至少启用支付宝网页或手机网页支付');
            if (!in_array($config['gateway'] ?? 'production', ['sandbox','production'], true)) throw new RuntimeException('支付宝环境选择无效');
            return;
        }
        foreach (['app_id','merchant_id','merchant_serial','merchant_private_key','api_v3_key','notify_url'] as $field) {
            if (empty($config[$field])) throw new RuntimeException('启用微信支付前必须配置 ' . $field);
        }
        self::assertHttpsUrl((string) $config['notify_url'], '微信通知 URL');
        if (strlen((string) $config['api_v3_key']) !== 32) throw new RuntimeException('微信 API v3 Key 必须恰为 32 字节');
        if (empty($config['platform_certificates']) || !is_array($config['platform_certificates'])) throw new RuntimeException('微信平台证书配置缺失');
        if (empty($config['native_enabled']) && empty($config['h5_enabled'])) throw new RuntimeException('请至少启用微信扫码或手机网页支付');
        if (!empty($config['h5_enabled']) && (empty($config['h5_app_name']) || empty($config['h5_app_url']))) throw new RuntimeException('微信 H5 支付需填写商户平台备案的应用名和网站 URL');
        if (!empty($config['h5_enabled'])) self::assertHttpsUrl((string) $config['h5_app_url'], '微信 H5 网站 URL');
    }

    private static function assertHttpsUrl(string $url, string $label): void
    {
        $parts = parse_url($url);
        if (!$parts || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException($label . ' 必须是无凭据的 HTTPS 公网 URL');
        }
    }

    private static function publicConfig(string $provider, array $config): array
    {
        if ($provider === 'alipay') return [
            'app_id' => $config['app_id'] ?? '',
            'gateway' => $config['gateway'] ?? 'production',
            'seller_id' => $config['seller_id'] ?? '',
            'notify_url' => $config['notify_url'] ?? '',
            'return_url' => $config['return_url'] ?? '',
            'quit_url' => $config['quit_url'] ?? '',
            'page_enabled' => (bool) ($config['page_enabled'] ?? false),
            'wap_enabled' => (bool) ($config['wap_enabled'] ?? false),
            'merchant_private_key_configured' => !empty($config['merchant_private_key']),
            'alipay_public_key_configured' => !empty($config['alipay_public_key']),
        ];
        return [
            'app_id' => $config['app_id'] ?? '',
            'merchant_id' => $config['merchant_id'] ?? '',
            'merchant_serial' => $config['merchant_serial'] ?? '',
            'notify_url' => $config['notify_url'] ?? '',
            'h5_app_name' => $config['h5_app_name'] ?? '',
            'h5_app_url' => $config['h5_app_url'] ?? '',
            'native_enabled' => (bool) ($config['native_enabled'] ?? false),
            'h5_enabled' => (bool) ($config['h5_enabled'] ?? false),
            'merchant_private_key_configured' => !empty($config['merchant_private_key']),
            'api_v3_key_configured' => !empty($config['api_v3_key']),
            'platform_certificates_configured' => !empty($config['platform_certificates']),
        ];
    }

    private static function decryptRow(string $provider, array $row): array
    {
        if (empty($row['config_ciphertext']) || empty($row['config_nonce']) || empty($row['config_tag'])) throw new RuntimeException('支付凭据不完整');
        $plain = openssl_decrypt($row['config_ciphertext'], self::CIPHER, self::key(), OPENSSL_RAW_DATA, $row['config_nonce'], $row['config_tag'], $provider);
        if ($plain === false) throw new RuntimeException('支付凭据无法解密，请核对 PAYMENT_CREDENTIALS_KEY');
        $config = json_decode($plain, true);
        if (!is_array($config)) throw new RuntimeException('支付渠道配置无效');
        return $config;
    }

    private static function key(): string
    {
        $key = trim((string) env('PAYMENT_CREDENTIALS_KEY', ''));
        if (strlen($key) < 32 || str_contains(strtolower($key), 'replace-with')) throw new RuntimeException('请配置独立 PAYMENT_CREDENTIALS_KEY（至少 32 字符）');
        return hash('sha256', $key, true);
    }

    private static function assertProvider(string $provider): void
    {
        if (!in_array($provider, ['alipay','wechat'], true)) throw new RuntimeException('不支持的支付渠道');
    }
}
