<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiResponse;
use app\common\service\CustomerLoginService;
use app\common\service\PhoneLoginService;
use app\common\validate\PhoneLogin;
use app\common\validate\WechatLogin;
use think\Request;
use think\Response;

/** 顾客微信登录入口。 */
final class Login
{
    /** 校验登录凭证并返回本次请求对应的会话。 */
    public function wechat(Request $request, WechatLogin $validator, CustomerLoginService $login): Response
    {
        $input = $validator->read($request);
        return ApiResponse::json($login->login($input['code'], $input['request_id']), requestId: $input['request_id'])
            ->header(['Cache-Control' => 'no-store']);
    }

    public function sendCode(Request $request, PhoneLogin $validator, PhoneLoginService $login): Response
    {
        $input = $validator->read($request);
        return ApiResponse::json($login->send($input, (string) $request->server('REMOTE_ADDR')), requestId: $input['request_id'])
            ->header(['Cache-Control' => 'no-store']);
    }

    public function phone(Request $request, PhoneLogin $validator, PhoneLoginService $login): Response
    {
        $input = $validator->read($request, true);
        return ApiResponse::json($login->login($input, (string) $request->server('REMOTE_ADDR')), requestId: $input['request_id'])
            ->header(['Cache-Control' => 'no-store']);
    }
}
