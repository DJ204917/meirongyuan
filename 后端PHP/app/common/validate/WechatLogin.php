<?php
declare(strict_types=1);

namespace app\common\validate;

use app\common\http\ApiError;
use think\Request;

/** 仅从 JSON 请求体读取微信临时凭证和同一次提交的唯一编号。 */
final class WechatLogin
{
    /** @return array{code: string, request_id: string} */
    public function read(Request $request): array
    {
        if (strtolower($request->contentType()) !== 'application/json') {
            throw new ApiError(400, 1001, '请使用 JSON 提交登录请求');
        }
        $input = $request->getInput();
        $data = strlen($input) <= 2048 ? json_decode($input, true, 4) : null;
        if (!is_array($data)) {
            throw new ApiError(400, 1001, '登录请求内容格式不正确');
        }
        $code = $data['code'] ?? null;
        $requestId = $data['request_id'] ?? null;
        if (!is_string($code) || !preg_match('/\A[A-Za-z0-9_-]{1,256}\z/', $code)) {
            throw new ApiError(400, 1001, '微信登录凭证缺失或格式不正确');
        }
        if (!is_string($requestId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $requestId)) {
            throw new ApiError(400, 1001, '请求编号 request_id 缺失或格式不正确');
        }
        $request->withMiddleware(['validated_request_id' => $requestId]);
        return ['code' => $code, 'request_id' => $requestId];
    }
}
