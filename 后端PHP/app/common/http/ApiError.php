<?php
declare(strict_types=1);

namespace app\common\http;

use think\exception\HttpException;

/** 携带 HTTP 状态、业务码和可直接展示的中文提示。 */
final class ApiError extends HttpException
{
    public function __construct(int $status, int $code, string $message)
    {
        parent::__construct($status, $message, null, [], $code);
    }
}
