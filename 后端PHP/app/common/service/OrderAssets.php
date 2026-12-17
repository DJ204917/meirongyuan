<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use think\facade\Db;

/** 在线订单先预留资产，支付成功才写会员资产流水。 */
final class OrderAssets
{
    public function hold(string $member, int $store, int $order, int $points, ?int $cardId, int $payableCents): array
    {
        Db::execute('INSERT INTO point_account (member_id) VALUES (?) ON DUPLICATE KEY UPDATE member_id=member_id', [$member]);
        $account = Db::name('point_account')->where('member_id', $member)->lock(true)->find();
        $heldPoints = (int) Db::name('order_asset_hold')->where(['member_id' => $member, 'status' => 0])->sum('points');
        if (!$account || $points < 0 || max(0, (int) $account['balance'] - $heldPoints) < $points) {
            throw new ApiError(409, 4001, '可用积分已变化，请重新试算');
        }

        $principal = 0;
        $gift = 0;
        if ($cardId !== null) {
            $card = Db::name('member_card')->where(['id' => $cardId, 'member_id' => $member])->lock(true)->find();
            if (!$card || (int) $card['card_type'] !== 1 || (int) $card['status'] !== 1
                || ($card['expire_at'] && $card['expire_at'] < date('Y-m-d'))
                || (!empty($card['store_scope']) && !in_array((string) $store, explode(',', $card['store_scope']), true))) {
                throw new ApiError(409, 3001, '请选择当前门店可用的储值卡');
            }
            $heldPrincipal = (int) round((float) Db::name('order_asset_hold')->where(['card_id' => $cardId, 'status' => 0])->sum('principal_amount') * 100);
            $heldGift = (int) round((float) Db::name('order_asset_hold')->where(['card_id' => $cardId, 'status' => 0])->sum('gift_amount') * 100);
            $availablePrincipal = max(0, $this->cents($card['balance']) - $heldPrincipal);
            $availableGift = max(0, $this->cents($card['gift_balance']) - $heldGift);
            $available = $availablePrincipal + $availableGift;
            if ($available < 1 || $payableCents < 1) {
                throw new ApiError(409, 3001, '储值卡暂无可用余额，请充值或选择微信支付');
            }
            $use = min($available, $payableCents);
            $gift = min($availableGift, $use);
            $principal = $use - $gift;
        }

        Db::name('order_asset_hold')->insert([
            'order_id' => $order, 'member_id' => $member, 'store_id' => $store, 'card_id' => $cardId,
            'points' => $points, 'principal_amount' => $this->money($principal), 'gift_amount' => $this->money($gift),
        ]);
        return ['card_amount' => $principal + $gift, 'wechat_amount' => max(0, $payableCents - $principal - $gift),
            'principal_amount' => $principal, 'gift_amount' => $gift];
    }

    public function commit(array $order): void
    {
        $hold = Db::name('order_asset_hold')->where('order_id', $order['id'])->lock(true)->find();
        if (!$hold) return; // 兼容迁移前已创建的订单。
        if ((int) $hold['status'] === 1) return;
        if ((int) $hold['status'] !== 0) throw new ApiError(409, 5002, '订单会员资产预留已失效，请联系门店');

        $points = (int) $hold['points'];
        if ($points > 0) {
            $account = Db::name('point_account')->where('member_id', $order['member_id'])->lock(true)->find();
            if (!$account || (int) $account['balance'] < $points) throw new ApiError(409, 4001, '积分余额已变化，请联系门店核对订单');
            $balance = (int) $account['balance'] - $points;
            Db::name('point_account')->where('id', $account['id'])->update(['balance' => $balance, 'version' => (int) $account['version'] + 1]);
            Db::name('point_log')->insert(['account_id' => $account['id'], 'store_id' => $order['store_id'], 'change_type' => 2,
                'points_delta' => -$points, 'balance_after' => $balance, 'ref_type' => 'order', 'ref_id' => $order['id'], 'remark' => '订单抵扣']);
        }

        if ($hold['card_id']) {
            $card = Db::name('member_card')->where(['id' => $hold['card_id'], 'member_id' => $order['member_id']])->lock(true)->find();
            if (!$card) throw new ApiError(409, 3001, '订单储值卡不存在，请联系门店');
            $principal = $this->cents($hold['principal_amount']);
            $gift = $this->cents($hold['gift_amount']);
            $balance = $this->cents($card['balance']) - $principal;
            $giftBalance = $this->cents($card['gift_balance']) - $gift;
            if ($balance < 0 || $giftBalance < 0) throw new ApiError(409, 3001, '储值卡余额已变化，请联系门店核对订单');
            Db::name('member_card')->where(['id' => $card['id'], 'version' => $card['version']])->update([
                'balance' => $this->money($balance), 'gift_balance' => $this->money($giftBalance), 'version' => (int) $card['version'] + 1,
            ]);
            Db::name('card_log')->insert(['card_id' => $card['id'], 'store_id' => $order['store_id'], 'change_type' => 4,
                'amount_delta' => $this->money(-$principal), 'gift_delta' => $this->money(-$gift),
                'balance_after' => $this->money($balance), 'gift_balance_after' => $this->money($giftBalance),
                'ref_type' => 'order', 'ref_id' => $order['id'], 'remark' => '线上订单支付扣款']);
        }
        Db::name('order_asset_hold')->where(['id' => $hold['id'], 'status' => 0])->update(['status' => 1]);
    }

    public function release(array $order): bool
    {
        $hold = Db::name('order_asset_hold')->where('order_id', $order['id'])->lock(true)->find();
        if (!$hold) return false;
        if ((int) $hold['status'] === 0) Db::name('order_asset_hold')->where(['id' => $hold['id'], 'status' => 0])->update(['status' => 2]);
        return true;
    }

    public function availablePoints(string $member, int $balance): int
    {
        $held = (int) Db::name('order_asset_hold')->where(['member_id' => $member, 'status' => 0])->sum('points');
        return max(0, $balance - $held);
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . sprintf('%d.%02d', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
