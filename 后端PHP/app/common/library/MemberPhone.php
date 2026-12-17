<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;

/** 使用独立派生密钥做手机号检索、加密和验证码摘要。 */
final class MemberPhone
{
    private function key(string $purpose): string
    {
        $key = (string) config('customer.phone_key');
        if (!preg_match('/\A[a-fA-F0-9]{64}\z/', $key)) {
            throw new ApiError(503, 9001, '手机号登录尚未配置，请联系门店');
        }
        return hash_hmac('sha256', $purpose, hex2bin($key), true);
    }

    public function digest(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $value, $this->key($purpose));
    }

    public function encrypt(string $phone): string
    {
        $nonce = random_bytes(12);
        $cipher = openssl_encrypt($phone, 'aes-256-gcm', $this->key('phone-encryption'),
            OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new ApiError(503, 9001, '暂时无法保存手机号，请稍后重试');
        }
        return "\x01" . $nonce . $tag . $cipher;
    }

    public function masked(?string $value): string
    {
        if (!$value) return '';
        $plain = $this->forOwner($value);
        return $plain !== null ? substr($plain,0,3) . '****' . substr($plain,-4) : '已保存';
    }

    public function displayId(string $memberNo, int $source, ?string $phone, ?string $custom): string
    {
        $custom = trim((string) $custom);
        if ($custom !== '') return $custom;
        if ($source === 2) {
            $masked = $this->masked($phone);
            if ($masked !== '') return $masked;
        }
        return $memberNo;
    }

    /** 仅在顾客本人资料中使用完整号码。门店及后台使用 masked。 */
    public function forOwner(?string $value): ?string
    {
        if (strlen((string) $value)!==40 || $value[0]!=="\x01" || !config('customer.phone_key')) return null;
        $plain = openssl_decrypt(substr($value,29),'aes-256-gcm',$this->key('phone-encryption'),
            OPENSSL_RAW_DATA,substr($value,1,12),substr($value,13,16));
        return is_string($plain) && preg_match('/\A1[3-9][0-9]{9}\z/', $plain) ? $plain : null;
    }
}
