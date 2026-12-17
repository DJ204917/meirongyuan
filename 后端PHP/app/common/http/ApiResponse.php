<?php
declare(strict_types=1);

namespace app\common\http;

use think\Response;

final class ApiResponse
{
    /** 写操作回传已校验的请求编号，其余响应由服务端生成编号。 */
    public static function json(
        array $data = [],
        int $code = 0,
        string $message = 'ok',
        int $status = 200,
        ?string $requestId = null
    ): Response {
        return json([
            'code' => $code,
            'msg' => $message,
            'data' => (object) $data,
            'request_id' => $requestId ?? bin2hex(random_bytes(16)),
        ], $status);
    }
}
