<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\CheckoutReplay;
use app\common\library\WechatPay;
use app\common\model\CatalogRead;
use think\facade\Db;

/** 负责顾客订单试算、快照保存与凭证。 */
final class CheckoutService
{
    public const WECHAT = 1;
    public const TIMES_CARD = 2;
    public const STORED_CARD = 3;
    public const IN_STORE = 4;
    public const CARD_WECHAT = 5;
    public const ONLINE_MINUTES = 30;
    private const CODE_MINUTES = 8;

    public function __construct(
        private CatalogService $catalog, private CatalogRead $read,
        private CheckoutReplay $replay, private WechatPay $wechat, private OrderPoints $points = new OrderPoints(),
        private CouponService $coupons = new CouponService()
    ) {
    }

    public function stores(array $member): array
    {
        $stores = Db::name('sys_store')->where('status', 1)->field('id,name,address,phone,business_hours')
            ->order('sort,id')->select()->toArray();
        $ids = array_map('intval', array_column($stores, 'id'));
        $home = (int) $member['store_id'];
        return [
            'stores' => $stores,
            'preferred_store_id' => in_array($home, $ids, true) ? $home : ($ids[0] ?? 0),
            'wechat_enabled' => $this->wechatEnabled(),
            'wechat_simulation_enabled' => (bool) config('payment.simulation_enabled'),
        ];
    }

    public function quote(string $member, array $selection, string $requestId): array
    {
        return $this->replay->once("$member:quote", $requestId, $this->fingerprint($selection), function () use ($member, $selection) {
            $quote = $this->price($member, $selection);
            $quote['quote_id'] = $this->replay->saveQuote($this->quoteFingerprint($member, $selection, $quote));
            return $quote;
        });
    }

    /** 先锁同一会员，再检查永久订单唯一键。重复提交可在试算过期后安全恢复。 */
    public function create(string $member, array $selection, string $quoteId, int $method, string $requestId, ?array $staff = null, ?int $cardId = null): array
    {
        $fingerprintParts = [$selection, $method];
        if ($staff !== null) $fingerprintParts[] = (int) $staff['id'];
        $payNow = $method === self::STORED_CARD && !empty($selection['pay_now']);
        if ($method === self::CARD_WECHAT || $payNow) $fingerprintParts[] = $cardId;
        $fingerprint = $this->fingerprint($fingerprintParts);
        return $this->replay->once("$member:create", $requestId, $fingerprint, fn () => Db::transaction(
            function () use ($member, $selection, $quoteId, $method, $requestId, $fingerprint, $staff, $cardId, $payNow) {
                $owner = Db::name('member')->where('id', $member)->field('status')->lock(true)->find();
                if (!$owner || (int) $owner['status'] !== 1) {
                    throw new ApiError(403, 1003, '会员账号暂不可用');
                }
                $previous = Db::name('order')->where(['member_id' => $member, 'request_id' => $requestId])->find();
                if ($previous) {
                    if (!hash_equals($previous['checkout_fingerprint'] ?? '', $fingerprint)) {
                        throw new ApiError(409, 1001, '请求编号已用于其他订单');
                    }
                    return $this->createdOrder($previous);
                }
                if ($method === self::WECHAT && !$this->wechatEnabled()) {
                    throw new ApiError(503, 5001, '微信支付暂未开通，请选择到店结算');
                }
                if (in_array($method, [self::TIMES_CARD, self::STORED_CARD], true) && !empty($selection['use_points'])) {
                    throw new ApiError(409, 4001, '次卡或储值卡单独结算不能叠加积分抵扣');
                }
                if ($method === self::TIMES_CARD && !empty($selection['coupon_id'])) {
                    throw new ApiError(409, 4001, '次卡单独结算不能使用优惠券');
                }
                if (($method === self::CARD_WECHAT || $payNow) !== ($cardId !== null)) {
                    throw new ApiError(400, 1001, '请选择储值卡，或改用其他支付方式');
                }
                $quote = $this->price($member, $selection);
                if (!$this->replay->matchesQuote($quoteId, $this->quoteFingerprint($member, $selection, $quote))) {
                    throw new ApiError(409, 2003, '价格已更新或试算已过期，请重新确认金额');
                }
                if (in_array($method, [self::TIMES_CARD, self::STORED_CARD], true)
                    && !in_array($method === self::TIMES_CARD ? 2 : 1, array_column($quote['usable_cards'], 'card_type'), true)) {
                    throw new ApiError(409, 3001, '没有可用于此订单的会员卡，请选择其他结算方式');
                }
                $order = [
                    'order_no' => 'TK' . date('Ymd') . strtoupper(bin2hex(random_bytes(8))),
                    'request_id' => $requestId, 'checkout_fingerprint' => $fingerprint,
                    'member_id' => $member, 'project_id' => $selection['project_id'],
                    'project_name' => $quote['project']['name'], 'store_id' => $selection['store_id'],
                    'requested_pay_type' => $method, 'total_amount' => $quote['total'],
                    'discount_amount' => $quote['discount'], 'pay_amount' => $quote['pay_amount'], 'points_used' => $selection['use_points'] ?? 0,
                    'coupon_id' => $selection['coupon_id'] ?? null, 'coupon_amount' => $quote['coupon_deduct'],
                    'scan_id' => $selection['scan_id'] ?: null, 'scan_skipped' => (int) $selection['scan_skipped'],
                    'status' => 0,
                ];
                if (!self::isOnline($method)) {
                    $order += $this->newCredential();
                }
                if ($staff !== null) $order += ['source' => 2, 'operator_id' => $staff['id']];
                $id = Db::name('order')->insertGetId($order);
                if (!empty($order['coupon_id'])) {
                    $this->coupons->reserve($member, (int) $order['coupon_id'], (int) $id);
                }
                if ($payNow) {
                    // 线上储值卡：下单即扣卡余额并记收款，核销时不再重复扣卡。
                    $payCents = (int) str_replace('.', '', $order['pay_amount']);
                    $hold = (new OrderAssets())->hold($member, (int) $selection['store_id'], (int) $id, 0, $cardId, $payCents);
                    if ($hold['wechat_amount'] > 0) {
                        throw new ApiError(409, 3001, '储值卡余额不足，请用微信补差或到店付款');
                    }
                    $order['card_id'] = $cardId;
                    $order['card_amount'] = $this->money($hold['card_amount']);
                    $order['wechat_amount'] = '0.00';
                    $order['pay_at'] = date('Y-m-d H:i:s');
                    Db::name('order')->where('id', $id)->update([
                        'card_id' => $cardId, 'card_amount' => $order['card_amount'], 'wechat_amount' => '0.00',
                        'status' => 1, 'pay_type' => $method, 'pay_at' => $order['pay_at'],
                    ]);
                    (new OrderAssets())->commit($order + ['id' => $id]);
                    Db::name('pay_log')->insert([
                        'store_id' => $order['store_id'], 'order_id' => $id, 'request_id' => $requestId,
                        'merchant_trade_no' => 'OFF-' . $order['order_no'], 'pay_type' => $method,
                        'amount' => $order['pay_amount'], 'status' => 1, 'confirmed_at' => $order['pay_at'],
                    ]);
                } elseif (self::isOnline($method)) {
                    $hold = (new OrderAssets())->hold($member, (int) $selection['store_id'], (int) $id,
                        (int) $order['points_used'], $cardId,
                        (int) str_replace('.', '', $order['pay_amount']));
                    if ($hold['wechat_amount'] > 0 && !$this->wechatEnabled()) {
                        throw new ApiError(503, 5001, '微信支付暂未开通，请充值储值卡或到店结算');
                    }
                    $order['card_id'] = $cardId;
                    $order['card_amount'] = $this->money($hold['card_amount']);
                    $order['wechat_amount'] = $this->money($hold['wechat_amount']);
                    Db::name('order')->where('id', $id)->update([
                        'card_id' => $cardId, 'card_amount' => $order['card_amount'], 'wechat_amount' => $order['wechat_amount'],
                    ]);
                    if (config('payment.simulation_enabled')) {
                        // 下单时固定本地模拟标记，模拟流水不进入实收。
                        Db::name('pay_log')->insert([
                            'store_id'=>$order['store_id'], 'order_id'=>$id, 'merchant_trade_no'=>$order['order_no'],
                            'pay_type'=>self::WECHAT, 'amount'=>$order['wechat_amount'], 'is_simulated'=>1,
                        ]);
                    }
                } else {
                    // 到店现金单沿用原规则：下单时扣积分，后续退款时按流水恢复。
                    $this->points->reserve($member, $selection['store_id'], (int) $id, $order['points_used']);
                }
                $items = [];
                foreach ($quote['items'] as $item) {
                    $items[] = [
                        'order_id' => $id, 'step_id' => $item['step_id'], 'step_no' => $item['step_no'],
                        'step_name' => $item['step_name'], 'product_id' => $item['product_id'],
                        'product_name' => $item['product_name'], 'unit_price' => $item['price'],
                        'duration_min' => $item['duration'], 'qty' => 1, 'amount' => $item['price'],
                    ];
                }
                Db::name('order_item')->insertAll($items);
                $this->audit((string) $id, $selection['store_id'], 'order.create', null, 0, $staff, $requestId);
                return $this->createdOrder($order);
            }
        ));
    }

    public function owned(string $member, string $no, bool $lock = false): array
    {
        $order = Db::name('order')->where(['member_id' => $member, 'order_no' => $no])->lock($lock)->find();
        return $order ?? throw new ApiError(404, 404, '未找到这笔订单');
    }

    public function list(string $member, int $page, int $size, ?int $status = null): array
    {
        $query = Db::name('order')->alias('o')->join('sys_store s', 's.id=o.store_id')
            ->leftJoin('pay_log pl', 'pl.merchant_trade_no=o.order_no AND pl.action_type=1')
            ->where('o.member_id', $member);
        if ($status !== null) $query->where('o.status', $status);
        $rows = $query->field('o.order_no,o.project_name,o.status,o.requested_pay_type,
                o.pay_type,o.pay_amount,o.created_at,o.pay_at,o.verify_status,s.name as store_name,pl.is_simulated as payment_simulated')
            ->order('o.id desc')->limit(($page - 1) * $size, $size + 1)->select()->toArray();
        return ['orders' => array_map($this->view(...), array_slice($rows, 0, $size)),
            'page' => $page, 'page_size' => $size, 'has_more' => count($rows) > $size];
    }

    public function detail(string $member, string $no): array
    {
        $order = $this->owned($member, $no);
        $store = Db::name('sys_store')->where('id', $order['store_id'])->field('name,address')->find();
        $items = Db::name('order_item')->where('order_id', $order['id'])
            ->field('step_no,step_name,product_name,amount,duration_min')->order('step_no')->select()->toArray();
        $payment = Db::name('pay_log')->where(['merchant_trade_no' => $no, 'action_type' => 1])->field('is_simulated')->find();
        return $this->view($order + ['store_name' => $store['name'] ?? '', 'payment_simulated' => $payment['is_simulated'] ?? 0]) + [
            'store_address' => $store['address'] ?? null, 'items' => $items,
            'credential' => $this->showsCredential($order) ? $this->credential($order) : null,
        ];
    }

    public function renew(string $member, string $no, string $requestId): array
    {
        return $this->replay->once("$member:credential:$no", $requestId, $no, fn () => Db::transaction(function () use ($member, $no) {
            $order = $this->owned($member, $no, true);
            if (!$this->showsCredential($order)) {
                throw new ApiError(409, 5002, '当前订单无法生成到店凭证');
            }
            if (!$order['verify_expires_at'] || strtotime($order['verify_expires_at']) <= time()) {
                $new = $this->newCredential();
                Db::name('order')->where('id', $order['id'])->update($new);
                $order = array_replace($order, $new);
            }
            return ['credential' => $this->credential($order)];
        }));
    }

    public function audit(string $id, int $store, string $action, ?int $before, int $after, ?array $staff = null, ?string $requestId = null): void
    {
        Db::name('sys_operation_log')->insert([
            'store_id' => $store, 'action' => $action, 'target_type' => 'order', 'target_id' => $id,
            'user_id' => $staff['id'] ?? null, 'role' => $staff['role'] ?? null, 'request_id' => $requestId,
            'before_json' => $before === null ? null : json_encode(['status' => $before], JSON_THROW_ON_ERROR),
            'after_json' => json_encode(['status' => $after], JSON_THROW_ON_ERROR),
        ]);
    }

    public function newCredential(): array
    {
        return ['verify_code' => strtoupper(bin2hex(random_bytes(8))),
            'verify_expires_at' => date('Y-m-d H:i:s', time() + self::CODE_MINUTES * 60)];
    }

    /** 微信回调或本地模拟成功后，原子提交预留资产并发放到店凭证。 */
    public function completeOnlinePayment(array $order, string $paidAt): void
    {
        (new OrderAssets())->commit($order);
        Db::name('order')->where('id', $order['id'])->update([
            'status' => 1, 'pay_type' => (int) $order['requested_pay_type'], 'pay_at' => $paidAt,
        ] + $this->newCredential());
    }

    public function releaseOnlineAssets(array $order): void
    {
        $this->coupons->release($order);
        if (!(new OrderAssets())->release($order)) $this->points->release($order);
    }

    public static function isOnline(int $method): bool
    {
        return in_array($method, [self::WECHAT, self::CARD_WECHAT], true);
    }

    public static function isSimulation(int $id): bool
    {
        $simulated = (bool) Db::name('pay_log')->where(['order_id' => $id, 'action_type' => 1, 'is_simulated' => 1])->find();
        if ($simulated && !config('payment.simulation_enabled')) {
            throw new ApiError(409, 5002, '模拟订单仅可在本地模拟支付环境处理');
        }
        return $simulated;
    }

    private function price(string $member, array $selection): array
    {
        $store = Db::name('sys_store')->where(['id' => $selection['store_id'], 'status' => 1])->field('id,name,address,phone,business_hours')->find();
        if (!$store) {
            throw new ApiError(409, 1001, '该门店暂不可下单，请重新选择');
        }
        $detail = $this->catalog->detail($selection['project_id'], (int) $store['id']);
        $scanId = $selection['scan_id'];
        if ($scanId !== '' && ((int) $detail['project']['top'] !== 1 || !$this->read->scan($scanId, $member))) {
            throw new ApiError(403, 1003, '无法使用该面诊记录');
        }
        $items = $selection['items'];
        $count = count($items);
        if (array_column($items, 'step_id') !== array_column($detail['steps'], 'id')) {
            throw new ApiError(409, 2002, '请按顺序完成全部护理工序');
        }
        $products = array_column($items, 'product_id');
        $step = $this->catalog->step($selection['project_id'], $count, array_slice($products, 0, -1),
            $products[$count - 1], '', $member, (int) $store['id']);
        if (!$step['nav']['is_last']) {
            throw new ApiError(409, 2002, '请按顺序完成全部护理工序');
        }
        $rows = $step['cart'];
        $last = $step['step'];
        $option = array_column($step['products'], null, 'id')[$products[$count - 1]];
        $rows[] = ['step_id' => $last['id'], 'step_no' => $last['no'], 'step_name' => $last['name'],
            'product_id' => $option['id'], 'product_name' => $option['name'], 'price' => $option['price'],
            'duration' => $option['duration'], 'show_duration' => $last['show_duration']];
        $amount = $step['amount']['total'];
        foreach ($rows as $row) {
            if (!preg_match('/\A\d{1,8}\.\d{2}\z/', $row['price'])) {
                throw new ApiError(409, 1001, '产品价格配置有误，请咨询门店');
            }
        }
        if (!preg_match('/\A\d{1,8}\.\d{2}\z/', $amount) || $amount === '0.00') {
            throw new ApiError(409, 1001, '当前方案金额暂不可下单，请咨询门店');
        }
        $cents = (int) str_replace('.', '', $amount);
        $couponId = (int) ($selection['coupon_id'] ?? 0);
        if ($couponId && !empty($selection['use_points'])) {
            throw new ApiError(409, 4001, '优惠券与积分抵扣不可同时使用');
        }
        $coupon = $couponId ? $this->coupons->applied($member, $couponId, $cents) : null;
        $couponCents = $coupon['cents'] ?? 0;
        $discount = $this->points->discount($member, (int) $store['id'], $cents, $selection['use_points'] ?? 0);
        $payCents = $cents - $couponCents - $discount['cents'];
        $cards = $this->usableCards($member, (int) $store['id'], $selection['project_id'], $this->money($payCents));
        return ['project' => $step['project'], 'store' => $store, 'items' => $rows, 'total' => $amount,
            'coupon' => $coupon ? ['id' => $coupon['id'], 'amount' => $this->money($couponCents)] : null,
            'coupon_deduct' => $this->money($couponCents), 'usable_coupon' => $this->coupons->usable($member),
            'usable_coupons' => $this->coupons->usableList($member),
            'discount' => $this->money($discount['cents']), 'pay_amount' => $this->money($payCents), 'usable_cards' => $cards,
            'points_deduct_max' => $discount['max'], 'points_retained' => $discount['retained'], 'price_changed' => false];
    }

    private function quoteFingerprint(string $member, array $selection, array $quote): string
    {
        return $this->fingerprint([$member, array_diff_key($selection, ['pay_now' => true]), $quote['project']['name'], $quote['discount'], $quote['coupon_deduct'],
            array_map(static fn (array $row) => array_diff_key($row, ['show_duration' => true]), $quote['items'])]);
    }

    private function fingerprint(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function usableCards(string $member, int $store, int $project, string $amount): array
    {
        $top = (int) Db::name('project')->where('id', $project)->value('top');
        $rows = Db::name('member_card')->where(['member_id' => $member, 'status' => 1])
            ->whereRaw('(expire_at IS NULL OR expire_at>=CURRENT_DATE())')
            ->whereRaw("(store_scope IS NULL OR store_scope='' OR FIND_IN_SET(?,store_scope)>0)", [$store])
            ->whereRaw('((card_type=2 AND remain_times>0 AND (project_id=? OR (project_id=0 AND (top=0 OR top=?)))) OR (card_type=1 AND balance+gift_balance>0))', [$project, $top])
            ->field('id,card_no,card_type,project_id,remain_times,balance,gift_balance,expire_at')
            ->order('card_type desc,project_id desc,id')->select()->toArray();
        return array_values(array_filter(array_map(function (array $card) use ($amount): array {
            $card['card_type'] = (int) $card['card_type'];
            $heldPrincipal = (float) Db::name('order_asset_hold')->where(['card_id' => $card['id'], 'status' => 0])->sum('principal_amount');
            $heldGift = (float) Db::name('order_asset_hold')->where(['card_id' => $card['id'], 'status' => 0])->sum('gift_amount');
            $available = max(0, (float) $card['balance'] + (float) $card['gift_balance'] - $heldPrincipal - $heldGift);
            $card['available_balance'] = number_format($available, 2, '.', '');
            $card['can_cover'] = $card['card_type'] === 2 || $available >= (float) $amount;
            return $card;
        }, $rows), static fn (array $card): bool => $card['card_type'] !== 1 || (float) $card['available_balance'] > 0));
    }

    private function createdOrder(array $order): array
    {
        return ['order_no' => $order['order_no'], 'status' => 0, 'pay_amount' => $order['pay_amount'],
            'coupon_amount' => $order['coupon_amount'] ?? '0.00',
            'card_amount' => $order['card_amount'] ?? '0.00', 'wechat_amount' => $order['wechat_amount'] ?? '0.00',
            'payment_method' => (int) $order['requested_pay_type'], 'pay_params' => null,
            'verify_code' => $order['verify_code'] ?? null];
    }

    private function showsCredential(array $order): bool
    {
        return (int) $order['verify_status'] === 0 && ((int) $order['status'] === 1
            || ((int) $order['status'] === 0 && in_array((int) $order['requested_pay_type'],
                [self::TIMES_CARD, self::STORED_CARD, self::IN_STORE], true)));
    }

    private function credential(array $order): ?array
    {
        return $order['verify_code'] ? ['code' => $order['verify_code'],
            'expires_at' => (strtotime($order['verify_expires_at'] ?? '') ?: 0)] : null;
    }

    private function view(array $order): array
    {
        $method = (int) ($order['pay_type'] ?: $order['requested_pay_type']);
        $state = (int) $order['status'];
        $expires = self::isOnline($method) && $state === 0
            ? (strtotime($order['created_at']) + self::ONLINE_MINUTES * 60) : null;
        return [
            'order_no' => $order['order_no'], 'project_name' => $order['project_name'],
            'store_name' => $order['store_name'], 'status' => $state, 'payment_method' => $method,
            'pay_amount' => $order['pay_amount'], 'created_at' => $order['created_at'], 'paid_at' => $order['pay_at'],
            'expires_at' => $expires, 'can_pay' => $expires !== null && $expires > time()
                && ((float) ($order['wechat_amount'] ?? 0) === 0.0 || $this->wechatEnabled())
                && (bool) ($order['payment_simulated'] ?? false) === (bool) config('payment.simulation_enabled'),
            'payment_simulated' => (bool) ($order['payment_simulated'] ?? false),
            'can_refund' => $state === 1 && !(int) ($order['verify_status'] ?? 0) && in_array($method, [self::WECHAT, self::STORED_CARD, self::CARD_WECHAT], true),
            'wechat_simulation_enabled' => $expires !== null && (bool) ($order['payment_simulated'] ?? false),
        ];
    }

    private function wechatEnabled(): bool
    {
        return $this->wechat->configured() || (bool) config('payment.simulation_enabled');
    }
}
