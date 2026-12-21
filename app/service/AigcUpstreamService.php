<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

final class AigcUpstreamService
{
    private const PATHS = [
        'aigc_check' => '/api/open/aigc/check',
        'reduce_aigc' => '/api/open/aigc/reduce',
        'reduce_plag' => '/api/open/paper/rewrite',
    ];

    public static function enabled(): bool
    {
        if (trim((string) env('AIGC_UPSTREAM_API_KEY', '')) === '') {
            return false;
        }
        $settings = self::settings();
        return (bool) ($settings['upstream_enabled'] ?? filter_var(env('AIGC_UPSTREAM_ENABLED', false), FILTER_VALIDATE_BOOLEAN));
    }

    public static function settings(): array
    {
        try {
            $row = Db::name('cnki_aigc_gateway_settings')->where('id', 1)->find();
            if ($row) {
                return $row;
            }
        } catch (\Throwable) {
            // Fall back to environment values before the gateway settings table is migrated.
        }
        return [
            'upstream_enabled' => filter_var(env('AIGC_UPSTREAM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'upstream_base_url' => (string) env('AIGC_UPSTREAM_BASE_URL', ''),
            'upstream_timeout' => (int) env('AIGC_UPSTREAM_TIMEOUT', 120),
        ];
    }

    public static function check(array $payload, string $requestId): array
    {
        return self::request('aigc_check', $payload, $requestId);
    }

    public static function request(string $serviceCode, array $payload, string $requestId): array
    {
        $path = self::PATHS[$serviceCode] ?? null;
        if (!$path) {
            throw new RuntimeException('不支持的上游服务类型');
        }
        $settings = self::settings();
        $baseUrl = rtrim((string) ($settings['upstream_base_url'] ?? env('AIGC_UPSTREAM_BASE_URL', '')), '/');
        $apiKey = trim((string) env('AIGC_UPSTREAM_API_KEY', ''));
        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('AIGC 上游服务未配置');
        }
        $parsed = parse_url($baseUrl);
        if (!is_array($parsed) || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https' || empty($parsed['host'])) {
            throw new RuntimeException('上游地址必须是有效的 HTTPS URL');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL 扩展未安装');
        }

        $ch = curl_init($baseUrl . $path);
        if ($ch === false) {
            throw new RuntimeException('无法初始化 AIGC 上游请求');
        }
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new RuntimeException('AIGC 请求内容编码失败');
        }

        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-API-Key: ' . $apiKey,
                'X-Request-Id: ' . $requestId,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(15, min(300, (int) ($settings['upstream_timeout'] ?? env('AIGC_UPSTREAM_TIMEOUT', 120)))),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        $caBundle = trim((string) env('AIGC_UPSTREAM_CA_BUNDLE', ''));
        if ($caBundle !== '') {
            if (!is_file($caBundle) || !is_readable($caBundle)) {
                curl_close($ch);
                throw new RuntimeException('AIGC 上游 CA 证书文件不可读');
            }
            $options[CURLOPT_CAINFO] = $caBundle;
        }
        curl_setopt_array($ch, $options);

        $responseBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($responseBody === false) {
            throw new RuntimeException('AIGC 上游请求失败：' . ($curlError ?: '网络错误'));
        }
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('AIGC 上游返回了无法解析的响应');
        }
        if ($status >= 400) {
            $detail = $decoded['detail'] ?? $decoded['message'] ?? '上游接口返回错误';
            throw new RuntimeException('AIGC 上游请求失败：' . (string) $detail);
        }

        return $decoded;
    }

    public static function extractDocument(array $document, string $requestId): array
    {
        $path = (string) ($document['path'] ?? '');
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('上传文档临时文件不可读');
        }
        $settings = self::settings();
        $baseUrl = rtrim((string) ($settings['upstream_base_url'] ?? env('AIGC_UPSTREAM_BASE_URL', '')), '/');
        $apiKey = trim((string) env('AIGC_UPSTREAM_API_KEY', ''));
        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('AIGC 上游服务未配置');
        }
        $parsed = parse_url($baseUrl);
        if (!is_array($parsed) || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https' || empty($parsed['host'])) {
            throw new RuntimeException('上游地址必须是有效的 HTTPS URL');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL 扩展未安装');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path) ?: 'application/octet-stream';
        $file = new \CURLFile($path, $mime, (string) ($document['filename'] ?? 'upload.bin'));
        $ch = curl_init($baseUrl . '/api/open/document/extract');
        if ($ch === false) {
            throw new RuntimeException('无法初始化 AIGC 文档解析请求');
        }
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'file' => $file,
                'platform_code' => (string) ($document['platform_code'] ?? 'cnki'),
                'cnki_layout' => !empty($document['cnki_layout']) ? 'true' : 'false',
            ],
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-API-Key: ' . $apiKey,
                'X-Request-Id: ' . $requestId,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(15, min(300, (int) ($settings['upstream_timeout'] ?? env('AIGC_UPSTREAM_TIMEOUT', 120)))),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        $caBundle = trim((string) env('AIGC_UPSTREAM_CA_BUNDLE', ''));
        if ($caBundle !== '') {
            if (!is_file($caBundle) || !is_readable($caBundle)) {
                curl_close($ch);
                throw new RuntimeException('AIGC 上游 CA 证书文件不可读');
            }
            $options[CURLOPT_CAINFO] = $caBundle;
        }
        curl_setopt_array($ch, $options);
        $responseBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($responseBody === false) {
            throw new RuntimeException('AIGC 文档解析请求失败：' . ($curlError ?: '网络错误'));
        }
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('AIGC 文档解析接口返回了无法解析的响应');
        }
        if ($status >= 400) {
            $detail = $decoded['detail'] ?? $decoded['message'] ?? '上游接口返回错误';
            if (in_array($status, [400, 413, 422], true)) {
                throw new GatewayException('文档解析失败：' . (string) $detail, $status);
            }
            throw new RuntimeException('AIGC 文档解析失败：' . (string) $detail);
        }
        if (!isset($decoded['text']) || !is_string($decoded['text'])) {
            throw new RuntimeException('AIGC 文档解析接口没有返回文本内容');
        }
        return $decoded;
    }
}
