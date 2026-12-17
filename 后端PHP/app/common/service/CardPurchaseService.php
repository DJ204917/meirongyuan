<?php
declare(strict_types=1);

namespace app\common\service;

use app\admin\AdminInput;
use app\admin\AdminWorkspace;
use app\common\http\ApiError;
use think\facade\Db;

/** 次卡自助购买：四档套餐价格可配置；线上支付方式（微信/储值卡/组合）沿用结算页口径（业务规则 §31、§33、§34）。 */
final class CardPurchaseService
{
    public const TIMES = [5, 10];
    public const TOPS = [1 => '面部护理', 2 => '身体护理'];
    private const PRICE_KEYS = [1 => 'card_price_face_', 2 => 'card_price_body_'];
    private const PAY_TYPES = [CheckoutService::WECHAT, CheckoutService::STORED_CARD, CheckoutService::CARD_WECHAT];

    public function __construct(private AdminWorkspace $workspace, private MemberLedger $ledger) {}

    /** 权益页：可配置规则正文 + 四档套餐 + 会员可用储值卡余额（供组合支付判定）。 */
    public function page(int $store, ?array $member = null): array
    {
        $config = $this->workspace->settings($store);
        $offers = [];
        foreach (self::TOPS as $top => $name) {
            foreach (self::TIMES as $times) {
                $offers[] = ['top' => $top, 'top_name' => $name, 'times' => $times,
                    'name' => $name . '次卡 · ' . $times . ' 次',
                    'price' => $this->money((int) $config[self::PRICE_KEYS[$top] . $times] * 100),
                    'expire_days' => (int) $config['card_days']];
            }
        }
        $stored = null;
        if ($member !== null) {
            $card = $this->storedCard((int) $member['id'], $store, false);
            if ($card !== null) {
                $stored = ['id' => (string) $card['id'], 'balance' => $card['balance'], 'gift_balance' => $card['gift_balance']];
            }
        }
        return ['benefit_text' => (string) $config['member_benefit_text'], 'offers' => $offers,
            'card_days' => (int) $config['card_days'], 'stored_card' => $stored];
    }

    public function purchase(array $member, int $store, int $top, int $times, string $requestId,
        int $payType = CheckoutService::WECHAT): array
    {
        if (!isset(self::TOPS[$top]) || !in_array($times, self::TIMES, true)) throw new ApiError(400, 1001, '请选择有效的次卡套餐');
        if (!in_array($payType, self::PAY_TYPES, true)) throw new ApiError(400, 1001, '请选择有效的支付方式');
        if (!Db::name('sys_store')->where(['id' => $store, 'status' => 1])->value('id')) throw new ApiError(409, 1001, '请选择有效的购买门店');
        $config = $this->workspace->settings($store);
        $cents = (int) $config[self::PRICE_KEYS[$top] . $times] * 100;
        return Db::transaction(function () use ($member, $store, $top, $times, $requestId, $config, $cents, $payType) {
            $previous = Db::name('card_purchase')->where(['member_id' => $member['id'], 'request_id' => $requestId])->find();
            if ($previous) {
                if ((int) $previous['top'] !== $top || (int) $previous['times'] !== $times || (int) $previous['pay_type'] !== $payType) {
                    throw new ApiError(409, 1001, '购买请求编号已用于其他套餐');
                }
                return $this->result($previous, Db::name('member_card')->where('id', $previous['card_id'])->find());
            }
            // 同类别仅一张有效卡，与次数档位无关；用完或过期不拦截，保留续卡闭环。
            $held = Db::name('member_card')->where(['member_id' => $member['id'], 'card_type' => 2, 'top' => $top,
                'status' => 1])->where('remain_times', '>', 0)
                ->where(function ($q) { $q->whereNull('expire_at')->whereOr('expire_at', '>=', date('Y-m-d')); })->value('id');
            if ($held) throw new ApiError(409, 4005, '卡包已有此类卡');

            $usesWechat = $payType !== CheckoutService::STORED_CARD;
            if ($usesWechat && !config('payment.simulation_enabled')) {
                throw new ApiError(503, 5001, '微信支付暂未开通，请选择储值卡支付或到店办理');
            }
            $stored = null;
            $principalUse = 0;
            $giftUse = 0;
            if ($payType !== CheckoutService::WECHAT) {
                $stored = $this->storedCard((int) $member['id'], $store, true);
                if ($stored === null) throw new ApiError(409, 3001, '未开通可用储值卡，请选择其他支付方式');
                $gift = AdminInput::cents($stored['gift_balance'], '赠送余额');
                $available = AdminInput::cents($stored['balance'], '本金') + $gift;
                if ($payType === CheckoutService::STORED_CARD) {
                    if ($available < $cents) throw new ApiError(409, 3001, '储值卡余额不足，请用微信补差或更换支付方式');
                    $use = $cents;
                } else {
                    if ($available < 1) throw new ApiError(409, 3001, '储值卡暂无可用余额，请充值或选择微信支付');
                    $use = min($available, $cents);
                }
                $giftUse = min($gift, $use);
                $principalUse = $use - $giftUse;
            }

            $expire = (int) $config['card_days'] ? date('Y-m-d', strtotime('+' . ((int) $config['card_days'] - 1) . ' days')) : null;
            $cardId = (int) Db::name('member_card')->insertGetId([
                'card_no' => 'TK' . strtoupper(bin2hex(random_bytes(10))), 'member_id' => $member['id'],
                'card_type' => 2, 'project_id' => 0, 'top' => $top, 'store_scope' => null, 'expire_at' => $expire, 'status' => 1,
            ]);
            $purchaseId = (int) Db::name('card_purchase')->insertGetId([
                'purchase_no' => 'CP' . strtoupper(bin2hex(random_bytes(10))), 'request_id' => $requestId,
                'member_id' => $member['id'], 'card_id' => $cardId, 'store_id' => $store,
                'top' => $top, 'times' => $times, 'amount' => $this->money($cents),
                'pay_type' => $payType, 'is_simulated' => $usesWechat ? 1 : 0, 'status' => 1,
            ]);
            $card = Db::name('member_card')->where('id', $cardId)->lock(true)->find();
            $this->ledger->changeCard(null, $card, $store, 0, 0, $times, 7, '次卡购买', null, 'purchase', $purchaseId);
            if ($principalUse + $giftUse > 0) {
                $this->ledger->changeCard(null, $stored, $store, -$principalUse, -$giftUse, 0, 4, '次卡购买扣款', null, 'purchase', $purchaseId);
            }
            return $this->result(Db::name('card_purchase')->where('id', $purchaseId)->find(),
                Db::name('member_card')->where('id', $cardId)->find());
        });
    }

    /** 会员当前门店可用的储值卡（启用、未过期、门店范围匹配）；无卡返回 null。 */
    private function storedCard(int $memberId, int $store, bool $lock): ?array
    {
        $query = Db::name('member_card')->where(['member_id' => $memberId, 'card_type' => 1, 'status' => 1]);
        if ($lock) $query->lock(true);
        foreach ($query->order('id')->select()->toArray() as $card) {
            if ($card['expire_at'] && $card['expire_at'] < date('Y-m-d')) continue;
            if (!empty($card['store_scope']) && !in_array((string) $store, explode(',', (string) $card['store_scope']), true)) continue;
            return $card;
        }
        return null;
    }

    private function result(array $purchase, array $card): array
    {
        return ['purchase_id' => (string) $purchase['id'], 'card_id' => (string) $card['id'], 'card_no' => $card['card_no'],
            'top' => (int) $card['top'], 'top_name' => self::TOPS[(int) $card['top']] ?? '', 'times' => (int) $purchase['times'],
            'remain_times' => (int) $card['remain_times'], 'amount' => $purchase['amount'],
            'pay_type' => (int) $purchase['pay_type'],
            'expire_at' => $card['expire_at'], 'simulated' => (bool) $purchase['is_simulated']];
    }

    private function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
