<?php
declare(strict_types=1);

namespace app\api\controller;

use app\common\http\ApiError;
use app\common\library\WechatPay;
use app\common\service\PaymentService;
use think\Request;
use think\Response;

/** 微信支付系统通知。成功应答只在订单事务完成后发送。 */
final class PaymentNotify
{
    public function wechat(Request $request, WechatPay $wechat, PaymentService $payments): Response
    {
        try {
            $payments->confirm($wechat->notification($request->getInput(), $request->header()));
            return response('', 204);
        } catch (ApiError $error) {
            return json(['code' => 'FAIL', 'message' => $error->getMessage()], $error->getStatusCode());
        }
    }
}
