<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiResponse;
use app\common\http\ApiError;
use app\common\service\FaceScanService;
use think\Request;
use think\Response;

/** 顾客同意后提交面部照片，并读取仅属于自己的检测任务。 */
final class FaceScan
{
    public function submit(Request $request, FaceScanService $scans): Response
    {
        $fields = $request->post();
        if (!is_array($fields)) throw new ApiError(400, 1001, '面诊请求格式不正确');
        $result = $scans->submit($request->middleware('customer_member'), $request->file('image'), $fields);
        return ApiResponse::json($result, requestId: (string) ($fields['request_id'] ?? ''))
            ->header(['Cache-Control' => 'no-store']);
    }

    public function task(Request $request, FaceScanService $scans): Response
    {
        $id = $request->route('id', '');
        $result = $scans->task((string) $request->middleware('member_id'), is_string($id) ? $id : '');
        return ApiResponse::json($result)->header(['Cache-Control' => 'no-store']);
    }
}
