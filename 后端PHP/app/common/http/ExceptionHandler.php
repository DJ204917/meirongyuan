<?php
declare(strict_types=1);

namespace app\common\http;

use think\exception\Handle;
use think\exception\HttpException;
use think\Request;
use think\Response;
use Throwable;

final class ExceptionHandler extends Handle
{
    /** 向 API 调用方返回中文错误，详细异常由框架记录。 */
    public function render(Request $request, Throwable $e): Response
    {
        if ($e instanceof ApiError) {
            return ApiResponse::json([], $e->getCode(), $e->getMessage(), $e->getStatusCode(), $request->middleware('validated_request_id'))
                ->header(['Cache-Control' => 'no-store']);
        }
        $status = $e instanceof HttpException ? $e->getStatusCode() : 500;
        [$code, $message] = match ($status) {
            400, 422 => [1001, '请求参数无效'],
            401 => [1002, '请先登录'],
            403 => [1003, '没有访问权限'],
            404 => [404, '接口不存在'],
            405 => [405, '请求方法不支持'],
            503 => [9001, '数据库暂未就绪'],
            default => [9001, '系统繁忙，请稍后重试'],
        };
        return ApiResponse::json([], $code, $message, $status, $request->middleware('validated_request_id'))
            ->header(['Cache-Control' => 'no-store']);
    }
}
