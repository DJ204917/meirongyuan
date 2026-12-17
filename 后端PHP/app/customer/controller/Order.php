<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiError;
use app\common\http\ApiResponse;
use app\common\library\CheckoutReplay;
use app\common\service\CheckoutService;
use app\common\service\OrderRefund;
use app\common\service\PaymentService;
use app\common\validate\CheckoutInput;
use think\Request;
use think\Response;

/** 当前顾客的订单接口。 */
final class Order
{
    public function __construct(private CheckoutInput $input, private CheckoutService $orders, private PaymentService $payments,
        private OrderRefund $refunds, private CheckoutReplay $replay)
    {
    }

    public function stores(Request $request): Response
    {
        return $this->reply($request, $this->orders->stores($request->middleware('customer_member')));
    }

    public function quote(Request $request): Response
    {
        $body = $this->input->body($request);
        return $this->reply($request, $this->orders->quote(
            $request->middleware('member_id'), $this->input->selection($body), $body['request_id']
        ));
    }

    public function create(Request $request): Response
    {
        $body = $this->input->body($request);
        $quote = $body['quote_id'] ?? null;
        $method = $body['pay_type'] ?? null;
        if (!is_string($quote) || !preg_match('/\A[a-f0-9]{48}\z/', $quote)) {
            throw new ApiError(400, 1001, '请先完成订单试算');
        }
        if (!in_array($method, [CheckoutService::WECHAT, CheckoutService::TIMES_CARD, CheckoutService::STORED_CARD,
            CheckoutService::IN_STORE, CheckoutService::CARD_WECHAT], true)) {
            throw new ApiError(400, 1001, '请选择已开放的支付方式');
        }
        $cardId = null;
        if ($method === CheckoutService::CARD_WECHAT
            || ($method === CheckoutService::STORED_CARD && ($body['pay_now'] ?? false) === true)) {
            $rawCard = $body['card_id'] ?? null;
            if ((!is_int($rawCard) && !is_string($rawCard)) || !preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $rawCard)) {
                throw new ApiError(400, 1001, '请选择一张储值卡');
            }
            $cardId = (int) $rawCard;
        }
        return $this->reply($request, $this->orders->create(
            $request->middleware('member_id'), $this->input->selection($body), $quote, $method, $body['request_id'], null, $cardId
        ));
    }

    public function list(Request $request): Response
    {
        $page = filter_var($request->get('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
        $size = filter_var($request->get('page_size', 20), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($page === false || $size === false) {
            throw new ApiError(400, 1001, '分页参数不正确');
        }
        $todo = $request->get('todo', '');
        $statuses = ['pending_payment' => 0, 'pending_verification' => 1];
        if (!is_string($todo) || ($todo !== '' && !array_key_exists($todo, $statuses))) {
            throw new ApiError(400, 1001, '订单筛选参数不正确');
        }
        return $this->reply($request, $this->orders->list($request->middleware('member_id'), $page, $size, $statuses[$todo] ?? null));
    }

    public function detail(Request $request): Response
    {
        return $this->reply($request, $this->orders->detail($request->middleware('member_id'), $this->no($request)));
    }

    public function pay(Request $request): Response
    {
        $body = $this->input->body($request);
        return $this->reply($request, $this->payments->start(
            $request->middleware('member_id'), $this->no($request), $body['request_id'], ($body['confirm_simulation'] ?? false) === true
        ));
    }

    public function sync(Request $request): Response
    {
        $body = $this->input->body($request);
        return $this->reply($request, $this->payments->refresh(
            $request->middleware('member_id'), $this->no($request), $body['request_id']
        ));
    }

    public function credential(Request $request): Response
    {
        $body = $this->input->body($request);
        return $this->reply($request, $this->orders->renew(
            $request->middleware('member_id'), $this->no($request), $body['request_id']
        ));
    }

    public function refund(Request $request): Response
    {
        $body = $this->input->body($request);
        $member = $request->middleware('member_id');
        $no = $this->no($request);
        $order = $this->orders->owned($member, $no);
        $status = (int) $order['status'];
        if ($status === 4) throw new ApiError(409, 5002, '退款处理中，请稍候');
        if ($status !== 1 || (int) $order['verify_status'] || !in_array((int) $order['pay_type'], [1, 3, 5], true)) {
            throw new ApiError(409, 5002, '仅已支付且未核销的线上支付订单可自助退款');
        }
        $reason = \app\admin\AdminInput::text($body['reason'] ?? '', 80, '退款原因', true);
        return $this->reply($request, $this->replay->once("refund:$member:$no", $body['request_id'], $reason,
            fn () => $this->refunds->refund((int) $order['id'], (int) $order['store_id'], $reason, $body['request_id'])));
    }

    private function no(Request $request): string
    {
        return $this->input->orderNo($request->route('no'));
    }

    private function reply(Request $request, array $data): Response
    {
        return ApiResponse::json($data, requestId: $request->middleware('validated_request_id'))
            ->header(['Cache-Control' => 'no-store']);
    }
}
