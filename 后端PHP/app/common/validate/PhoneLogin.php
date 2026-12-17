<?php
declare(strict_types=1);

namespace app\common\validate;

use app\common\http\ApiError;
use think\Request;

/** 手机号与验证码始终按字符串校验。 */
final class PhoneLogin
{
    public function read(Request $request, bool $verify = false): array
    {
        $raw = $request->getInput();
        $data = strtolower($request->contentType()) === 'application/json' && strlen($raw) <= 2048
            ? json_decode($raw, true, 4) : null;
        if (!is_array($data) || array_is_list($data)) {
            throw new ApiError(400, 1001, '请使用 JSON 提交登录请求');
        }
        $requestId = $this->field($data, 'request_id', '/\A[A-Za-z0-9_-]{1,64}\z/', '请求编号格式不正确');
        $request->withMiddleware(['validated_request_id' => $requestId]);
        $input = [
            'request_id' => $requestId,
            'phone' => $this->field($data, 'phone', '/\A1[3-9]\d{9}\z/', '请输入 11 位中国大陆手机号'),
        ];
        if ($verify) {
            $input['challenge'] = $this->field($data, 'challenge', '/\A[a-f0-9]{32}\z/', '请先获取验证码');
            $input['code'] = $this->field($data, 'code', '/\A\d{6}\z/', '请输入 6 位验证码');
            $input['wx_code'] = array_key_exists('wx_code', $data)
                ? $this->field($data, 'wx_code', '/\A[A-Za-z0-9_-]{1,256}\z/', '微信凭证格式不正确') : '';
        }
        return $input;
    }

    private function field(array $data, string $name, string $pattern, string $message): string
    {
        $value = $data[$name] ?? null;
        if (!is_string($value) || !preg_match($pattern, $value)) {
            throw new ApiError(400, 1001, $message);
        }
        return $value;
    }
}
