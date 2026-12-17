<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;
use think\facade\Log;

/** 发送单条验证码。开发投递仅可写入本机非公开目录。 */
final class CustomerSms
{
    public function mode(string $phone, string $remoteIp): string
    {
        $driver = config('customer.sms_driver');
        if ($driver === 'local' && PHP_SAPI === 'cli-server'
            && $this->isLocalClient($remoteIp)
            && config('database.connections.mysql.hostname') === '127.0.0.1'
            && preg_match('/_(dev|test)\z/', config('database.connections.mysql.database'))) {
            if (!preg_match('/\A1990000\d{4}\z/', $phone)) {
                throw new ApiError(400, 1001, '本机演练请使用 1990000 开头的 11 位测试号码');
            }
            return 'local';
        }
        if ($driver === 'aliyun' && config('customer.sms_access_id') !== '' && config('customer.sms_access_secret') !== ''
            && config('customer.sms_sign_name') !== '' && config('customer.sms_template') !== '') {
            return 'aliyun';
        }
        throw new ApiError(503, 9001, '短信服务尚未配置，请联系门店');
    }

    private function isLocalClient(string $ip): bool
    {
        if ($ip === '127.0.0.1' || $ip === '::1') return true;
        // 开发版真机调试经局域网访问本机服务时，来源是私网 IPv4。
        return preg_match('/\A(?:10\.\d{1,3}\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3}|172\.(?:1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3})\z/', $ip) === 1;
    }

    public function send(string $mode, string $phone, string $code, string $challenge): void
    {
        if ($mode === 'local') {
            $masked = substr($phone, 0, 3) . '****' . substr($phone, -4);
            $file = root_path('runtime') . 'sms-preview.txt';
            if (file_put_contents($file, date('Y-m-d H:i:s') . "  $masked  $code  (5 min)\n", LOCK_EX) === false) {
                throw new ApiError(503, 9001, '无法生成本机开发验证码');
            }
            return;
        }

        $host = 'dysmsapi.aliyuncs.com';
        $params = [
            'PhoneNumbers' => $phone, 'SignName' => config('customer.sms_sign_name'),
            'TemplateCode' => config('customer.sms_template'),
            'TemplateParam' => json_encode(['code' => $code], JSON_THROW_ON_ERROR),
            'OutId' => $challenge,
        ];
        ksort($params, SORT_STRING);
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $payloadHash = hash('sha256', '');
        $headers = [
            'host' => $host, 'x-acs-action' => 'SendSms',
            'x-acs-content-sha256' => $payloadHash, 'x-acs-date' => gmdate('Y-m-d\TH:i:s\Z'),
            'x-acs-signature-nonce' => bin2hex(random_bytes(16)), 'x-acs-version' => '2017-05-25',
        ];
        $signed = implode(';', array_keys($headers));
        $lines = [];
        foreach ($headers as $key => $value) {
            $lines[] = "$key:$value";
        }
        $canonical = implode("\n", ['POST', '/', $query, implode("\n", $lines) . "\n", $signed, $payloadHash]);
        $algorithm = 'ACS3-HMAC-SHA256';
        $signature = hash_hmac('sha256', $algorithm . "\n" . hash('sha256', $canonical), config('customer.sms_access_secret'));
        $lines[] = 'Authorization: ' . $algorithm . ' Credential=' . config('customer.sms_access_id')
            . ",SignedHeaders=$signed,Signature=$signature";
        $curl = curl_init("https://$host/?$query");
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 2000, CURLOPT_TIMEOUT_MS => 6500, CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $reply = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || ($reply['Code'] ?? '') !== 'OK') {
            $providerCode = (string) ($reply['Code'] ?? '');
            $providerCode = preg_match('/\A[a-z0-9._-]{1,96}\z/i', $providerCode) ? $providerCode : 'unknown';
            Log::warning("短信发送失败 HTTP $status ($providerCode)");
            throw new ApiError(503, 9001, '验证码发送失败，请稍后重试');
        }
    }
}
