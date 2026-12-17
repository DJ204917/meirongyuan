<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;
use think\facade\Log;

/** 只向微信服务端发送凭证，返回建档所需的两个标识。 */
class WechatLoginClient
{
    /** @return array{appid: string, openid: string} */
    public function exchange(string $code): array
    {
        $appid = (string) config('customer.wx_appid');
        $secret = (string) config('customer.wx_secret');
        if (!preg_match('/\Awx[a-f0-9]{16}\z/', $appid) || $secret === '') {
            throw new ApiError(503, 9001, '微信登录尚未配置，请联系门店');
        }

        $query = http_build_query([
            'appid' => $appid, 'secret' => $secret, 'js_code' => $code, 'grant_type' => 'authorization_code',
        ], '', '&', PHP_QUERY_RFC3986);
        $curl = curl_init('https://api.weixin.qq.com/sns/jscode2session?' . $query);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($body) || $status !== 200) {
            Log::warning('微信登录上游连接失败，HTTP ' . $status . '，cURL ' . curl_errno($curl));
            throw new ApiError(503, 9001, '微信登录暂不可用，请稍后重试');
        }

        $reply = json_decode($body, true);
        $error = (int) ($reply['errcode'] ?? 0);
        if (in_array($error, [40029, 40163, 42007], true)) {
            throw new ApiError(401, 1002, '微信登录凭证已失效，请重新登录');
        }
        $openid = $reply['openid'] ?? null;
        if ($error !== 0 || !is_string($openid) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $openid)) {
            Log::warning('微信登录上游返回失败，错误码 ' . $error);
            throw new ApiError(503, 9001, '微信登录暂不可用，请稍后重试');
        }

        return ['appid' => $appid, 'openid' => $openid];
    }
}
