<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiResponse;
use app\common\http\ApiError;
use app\common\service\CustomerAssets;
use app\common\service\CustomerProfileService;
use app\common\service\CardRechargeService;
use app\common\service\CouponService;
use app\common\service\PhoneLoginService;
use app\common\validate\CheckoutInput;
use app\common\validate\PhoneLogin;
use think\facade\Db;
use think\Request;
use think\Response;

/** 当前顾客的个人中心。 */
final class Member
{
    /** P13 返回当前登录会员的个人资料。 */
    public function profile(Request $request, CustomerProfileService $profile): Response
    {
        return ApiResponse::json($profile->profile($request->middleware('customer_member')))
            ->header(['Cache-Control' => 'no-store']);
    }

    public function saveProfile(Request $request, CustomerProfileService $profile, CheckoutInput $input): Response
    {
        $data = $input->body($request, 1500000);
        return $this->reply($profile->save($request->middleware('member_id'), $data), $data['request_id']);
    }

    public function coupons(Request $request, CouponService $coupons): Response
    {
        return $this->reply($coupons->list($request->middleware('member_id')));
    }

    public function bindPhone(Request $request, PhoneLogin $validator, PhoneLoginService $login): Response
    {
        $input = $validator->read($request, true);
        return $this->reply($login->bind($request->middleware('member_id'), $input, (string) $request->server('REMOTE_ADDR')), $input['request_id']);
    }

    public function cards(Request $request, CustomerAssets $assets): Response
    {
        return $this->reply($assets->cards($request->middleware('member_id')));
    }

    public function recharge(Request $request, CardRechargeService $recharges, CheckoutInput $input): Response
    {
        $data = $input->body($request);
        $amount = $data['amount'] ?? null;
        if ((!is_string($amount) && !is_int($amount)) || !preg_match('/\A(?:[1-9][0-9]{0,3}|5000)(?:\.[0-9]{1,2})?\z/', (string) $amount)) {
            throw new ApiError(400, 1001, '充值金额须为 ¥1–¥5,000');
        }
        [$whole, $fraction] = array_pad(explode('.', (string) $amount, 2), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        $cardId = null;
        if (isset($data['card_id']) && $data['card_id'] !== '') {
            if ((!is_string($data['card_id']) && !is_int($data['card_id']))
                || filter_var($data['card_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new ApiError(400, 1001, '会员卡编号不正确');
            }
            $cardId = (int) $data['card_id'];
        }
        $store = isset($data['store_id']) && $data['store_id'] !== ''
            ? $this->integer($data['store_id'], 1, 4294967295) : null;
        return $this->reply($recharges->customer($request->middleware('member_id'), $cents, $cardId, $store, $data['request_id']), $data['request_id']);
    }

    public function consumption(Request $request, CustomerAssets $assets): Response
    {
        $page = $this->integer($request->get('page', '1'), 1, 100000);
        return $this->reply($assets->consumption($request->middleware('member_id'), $page));
    }

    public function mall(Request $request, CustomerAssets $assets): Response
    {
        $store = $this->integer($request->get('store_id', '0'), 0, 4294967295);
        return $this->reply($assets->mall($request->middleware('customer_member'), $store));
    }

    public function scans(Request $request, CustomerAssets $assets): Response
    {
        $id = $request->route('id', '');
        if ($id !== '') $this->scanId($id);
        return $this->reply($assets->scans($request->middleware('member_id'), is_string($id) ? $id : ''));
    }

    public function deleteScan(Request $request, CustomerAssets $assets): Response
    {
        return $this->reply($assets->deleteScan($request->middleware('member_id'), $this->scanId($request->route('id', ''))));
    }

    public function scanAppointment(Request $request, CustomerAssets $assets): Response
    {
        return $this->reply($assets->scanAppointment($request->middleware('member_id')));
    }

    public function messages(Request $request, \app\common\service\MemberMessages $messages): Response
    {
        return $this->reply($messages->list($request->middleware('member_id')));
    }

    public function benefit(Request $request, \app\common\service\CardPurchaseService $purchases): Response
    {
        return $this->reply($purchases->page($this->store($request), $request->middleware('customer_member')));
    }

    public function purchaseCard(Request $request, \app\common\service\CardPurchaseService $purchases, CheckoutInput $input): Response
    {
        $data = $input->body($request);
        return $this->reply($purchases->purchase($request->middleware('customer_member'), $this->store($request, $data),
            $this->integer($data['top'] ?? null, 1, 2), $this->integer($data['times'] ?? null, 1, 100), $data['request_id'],
            $this->integer($data['pay_type'] ?? 1, 1, 5)), $data['request_id']);
    }

    /** 卡包「去使用」：生成或刷新次卡扣次凭证。 */
    public function cardUse(Request $request, \app\common\service\CardUseService $uses, CheckoutInput $input): Response
    {
        $data = $input->body($request);
        $cardId = (string) $this->integer($data['card_id'] ?? null, 1, 4294967295);
        return $this->reply($uses->issue($request->middleware('customer_member'), $cardId), $data['request_id']);
    }

    public function visitAppointment(Request $request, \app\common\service\VisitAppointments $visits): Response
    {
        return $this->reply($visits->current($request->middleware('member_id')));
    }

    public function bookVisitAppointment(Request $request, \app\common\service\VisitAppointments $visits, CheckoutInput $input): Response
    {
        $data = $input->body($request);
        return $this->reply($visits->book($request->middleware('customer_member'), $this->store($request, $data),
            (string) ($data['visit_date'] ?? ''), $this->integer($data['time_slot'] ?? null, 1, 3),
            trim((string) ($data['note'] ?? '')), $data['request_id']), $data['request_id']);
    }

    public function cancelVisitAppointment(Request $request, \app\common\service\VisitAppointments $visits): Response
    {
        return $this->reply($visits->cancel($request->middleware('member_id'), (string) $this->integer($request->route('id'), 1, 4294967295)));
    }

    /** 服务门店：显式传入优先，否则会员归属门店，再否则第一家营业门店。 */
    private function store(Request $request, array $data = []): int
    {
        $raw = $data['store_id'] ?? $request->get('store_id', '0');
        $store = $this->integer($raw === '' ? 0 : $raw, 0, 4294967295);
        if ($store) return $store;
        $member = $request->middleware('customer_member');
        return (int) $member['store_id'] ?: (int) Db::name('sys_store')->where('status', 1)->order('sort,id')->value('id');
    }

    public function readMessage(Request $request, \app\common\service\MemberMessages $messages): Response
    {
        $messages->read($request->middleware('member_id'), $this->integer($request->route('id'), 1, 4294967295));
        return $this->reply(['read' => true]);
    }

    public function bookScanAppointment(Request $request, CustomerAssets $assets, CheckoutInput $input): Response
    {
        $data = $input->body($request);
        $store = isset($data['store_id']) && $data['store_id'] !== '' ? $this->integer($data['store_id'], 1, 4294967295) : 0;
        return $this->reply($assets->bookScanAppointment($request->middleware('customer_member'), $store, $data['request_id']), $data['request_id']);
    }

    public function cancelScanAppointment(Request $request, CustomerAssets $assets): Response
    {
        return $this->reply($assets->cancelScanAppointment($request->middleware('member_id'), $this->scanId($request->route('id', ''))));
    }

    private function scanId(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $id)
            || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
            throw new ApiError(400, 1001, '面诊报告编号不正确');
        }
        return $id;
    }

    public function exchange(Request $request, CustomerAssets $assets, CheckoutInput $input): Response
    {
        $data = $input->body($request);
        $store = $this->integer($data['store_id'] ?? null, 1, 4294967295);
        $goods = $this->integer($data['goods_id'] ?? null, 1, 4294967295);
        return $this->reply($assets->exchange($request->middleware('member_id'), $store, $goods, $data['request_id']), $data['request_id']);
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => $min, 'max_range' => $max],
            ]) === false) {
            throw new ApiError(400, 1001, '请求参数格式不正确');
        }
        return (int) $value;
    }

    private function reply(array $data, ?string $requestId = null): Response
    {
        return ApiResponse::json($data, requestId: $requestId)->header(['Cache-Control' => 'no-store']);
    }
}
