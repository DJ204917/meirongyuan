<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;
use think\facade\Log;

/** 普通商户微信支付 API v3，使用微信支付公钥验签。 */
class WechatPay
{
    public function configured(): bool
    {
        $url = parse_url(config('wechatpay.notify_url'));
        return extension_loaded('openssl') && extension_loaded('curl')
            && preg_match('/\Awx[a-f0-9]{16}\z/', $this->appId())
            && preg_match('/\A\d{8,32}\z/', $this->merchant())
            && preg_match('/\A[A-Fa-f0-9]{1,64}\z/', config('wechatpay.merchant_serial'))
            && strlen(config('wechatpay.api_v3_key')) === 32
            && preg_match('/\APUB_KEY_ID_[A-Za-z0-9_-]+\z/', config('wechatpay.public_key_id'))
            && ($url['scheme'] ?? '') === 'https' && isset($url['host']) && !isset($url['user']) && !isset($url['pass'])
            && is_readable(config('wechatpay.merchant_key_path')) && is_readable(config('wechatpay.public_key_path'));
    }

    public function appId(): string
    {
        return config('customer.wx_appid');
    }

    public function merchant(): string
    {
        return config('wechatpay.merchant_id');
    }

    public function prepay(array $order, string $openId, int $expires): string
    {
        $result = $this->call('POST', '/v3/pay/transactions/jsapi', [
            'appid' => $this->appId(), 'mchid' => $this->merchant(), 'description' => $order['project_name'],
            'out_trade_no' => $order['order_no'], 'time_expire' => date(DATE_RFC3339, $expires),
            'notify_url' => config('wechatpay.notify_url'), 'amount' => [
                'total' => (int) str_replace('.', '', $order['pay_amount']), 'currency' => 'CNY',
            ],
            'payer' => ['openid' => $openId],
        ]);
        $id = $result['prepay_id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)) {
            throw new ApiError(503, 5001, '暂时无法发起微信支付，请稍后重试');
        }
        return $id;
    }

    public function paymentParameters(string $prepay): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $package = 'prepay_id=' . $prepay;
        return ['timeStamp' => $timestamp, 'nonceStr' => $nonce, 'package' => $package, 'signType' => 'RSA',
            'paySign' => $this->sign($this->appId() . "\n$timestamp\n$nonce\n$package\n")];
    }

    public function query(string $orderNo): ?array
    {
        return $this->call('GET', '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderNo)
            . '?mchid=' . $this->merchant(), allowMissing: true);
    }

    public function close(string $orderNo): void
    {
        $this->call('POST', '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderNo) . '/close',
            ['mchid' => $this->merchant()]);
    }

    /** 先按原始报文验签，再解密 AES-256-GCM 的支付通知。 */
    public function notification(string $body, array $headers): array
    {
        if (strlen($body) > 65536 || !$this->validSignature($body, $headers)) {
            throw new ApiError(401, 5001, '支付通知验签失败');
        }
        $event = json_decode($body, true, 16);
        $resource = $event['resource'] ?? [];
        $content = $resource['ciphertext'] ?? null;
        $nonce = $resource['nonce'] ?? null;
        $associated = $resource['associated_data'] ?? '';
        $key = config('wechatpay.api_v3_key');
        $decoded = is_string($content) ? base64_decode($content, true) : false;
        if (($event['event_type'] ?? '') !== 'TRANSACTION.SUCCESS'
            || ($resource['algorithm'] ?? '') !== 'AEAD_AES_256_GCM' || strlen($key) !== 32
            || !is_string($nonce) || strlen($nonce) !== 12 || !is_string($associated)
            || $decoded === false || strlen($decoded) <= 16) {
            throw new ApiError(400, 5001, '支付通知格式不正确');
        }
        $plain = openssl_decrypt(substr($decoded, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            $nonce, substr($decoded, -16), $associated);
        $payment = $plain === false ? null : json_decode($plain, true, 16);
        if (!is_array($payment)) {
            throw new ApiError(400, 5001, '支付通知解密失败');
        }
        return $payment;
    }

    /** 使用同一商户退款单号重试，按微信响应确认退款结果。 */
    public function refund(array $order, string $refundNo, string $reason): array
    {
        $amount = (int)str_replace('.', '', $order['pay_amount']);
        return $this->call('POST', '/v3/refund/domestic/refunds', [
            'out_trade_no'=>$order['order_no'],'out_refund_no'=>$refundNo,'reason'=>$reason,
            'amount'=>['refund'=>$amount,'total'=>$amount,'currency'=>'CNY'],
        ]);
    }

    private function call(string $method, string $path, ?array $payload = null, bool $allowMissing = false): ?array
    {
        if (!$this->configured()) {
            throw new ApiError(503, 5001, '微信支付暂未配置');
        }
        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $time = time();
        $nonce = bin2hex(random_bytes(16));
        $signature = $this->sign("$method\n$path\n$time\n$nonce\n$body\n");
        $authorization = sprintf('WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
            $this->merchant(), $nonce, $time, config('wechatpay.merchant_serial'), $signature);
        $headers = [];
        $curl = curl_init('https://api.mch.weixin.qq.com' . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 1800, CURLOPT_TIMEOUT_MS => 5500, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: ' . $authorization,
                'Wechatpay-Serial: ' . config('wechatpay.public_key_id')],
            CURLOPT_USERAGENT => 'Tangkuai-Checkout/1.0',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                }
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower($name)] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($raw) || !$this->validSignature($raw, $headers)) {
            Log::warning('微信支付请求失败或响应未通过验签，HTTP ' . $status);
            throw new ApiError(503, 5001, '暂时无法确认微信支付结果，请稍后重试');
        }
        $result = json_decode($raw, true);
        if ($status === 204 && $raw === '') {
            return [];
        }
        if ($status >= 200 && $status < 300 && is_array($result)) {
            return $result;
        }
        if ($allowMissing && $status === 404 && ($result['code'] ?? '') === 'ORDER_NOT_EXIST') {
            return null;
        }
        $code = $result['code'] ?? '';
        Log::warning('微信支付请求未通过，HTTP ' . $status . '，错误码 ' . preg_replace('/[^A-Z0-9_]/', '', (string) $code));
        $message = match ($code) {
            'ORDERPAID' => '微信已收到付款，请刷新订单',
            'BANKERROR' => '银行处理异常，请稍后重试',
            'OUT_TRADE_NO_USED' => '微信正在处理这笔订单，请刷新支付状态',
            default => '微信支付暂不可用，请稍后重试',
        };
        throw new ApiError(502, 5001, $message);
    }

    private function sign(string $text): string
    {
        $path = config('wechatpay.merchant_key_path');
        $pem = $path !== '' && is_readable($path) ? file_get_contents($path) : false;
        $key = $pem !== false ? openssl_pkey_get_private($pem) : false;
        if ($key === false || !openssl_sign($text, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new ApiError(503, 5001, '微信支付签名配置不可用');
        }
        return base64_encode($signature);
    }

    private function validSignature(string $body, array $headers): bool
    {
        if (!extension_loaded('openssl')) {
            return false;
        }
        $serial = $headers['wechatpay-serial'] ?? '';
        $expected = config('wechatpay.public_key_id');
        $nonce = $headers['wechatpay-nonce'] ?? '';
        $timestamp = $headers['wechatpay-timestamp'] ?? '';
        $signature = base64_decode($headers['wechatpay-signature'] ?? '', true);
        if ($expected === '' || !hash_equals($expected, $serial) || $nonce === '' || !preg_match('/\A\d{10}\z/', $timestamp)
            || abs(time() - (int) $timestamp) > 300 || $signature === false || $signature === '') {
            return false;
        }
        $path = config('wechatpay.public_key_path');
        $pem = $path !== '' && is_readable($path) ? file_get_contents($path) : false;
        $key = $pem !== false ? openssl_pkey_get_public($pem) : false;
        return $key !== false && openssl_verify("$timestamp\n$nonce\n$body\n", $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
