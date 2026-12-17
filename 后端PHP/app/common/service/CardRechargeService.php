<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use think\facade\Db;

/** 本地模拟会员储值卡充值；每笔流水均带模拟标记且不进入实收统计。 */
final class CardRechargeService
{
    public function customer(string $member, int $amountCents, ?int $cardId, ?int $store, string $requestId): array
    {
        return $this->recharge($member, $amountCents, $cardId, $store, $requestId, null, '顾客小程序模拟充值');
    }

    public function assisted(string $member, int $amountCents, ?int $cardId, int $store, string $requestId, int $operator, string $note = ''): array
    {
        return $this->recharge($member, $amountCents, $cardId, $store, $requestId, $operator, $note ?: '门店协助模拟充值');
    }

    private function recharge(string $member, int $amountCents, ?int $cardId, ?int $store, string $requestId, ?int $operator, string $note): array
    {
        if (!config('payment.simulation_enabled')) throw new ApiError(503, 5001, '模拟充值仅在本地开发环境开放');
        if ($amountCents < 100 || $amountCents > 500000) throw new ApiError(400, 1001, '充值金额须为 ¥1–¥5,000');
        return Db::transaction(function () use ($member, $amountCents, $cardId, $store, $requestId, $operator, $note) {
            $customer = Db::name('member')->where(['id' => $member, 'status' => 1])->lock(true)->find();
            if (!$customer) throw new ApiError(403, 1003, '会员账号暂不可用');
            if ($store !== null && !Db::name('sys_store')->where(['id' => $store, 'status' => 1])->value('id')) {
                throw new ApiError(409, 1001, '请选择有效的办理门店');
            }
            $previous = Db::name('card_recharge')->where(['member_id' => $member, 'request_id' => $requestId])->find();
            if ($previous) {
                if ($this->cents($previous['amount']) !== $amountCents
                    || ($cardId && (string) $cardId !== (string) $previous['card_id'])
                    || ($store === null ? $previous['store_id'] !== null : (int) $previous['store_id'] !== $store)) {
                    throw new ApiError(409, 1001, '充值请求编号已用于其他操作');
                }
                $card = Db::name('member_card')->where('id', $previous['card_id'])->find();
                return $this->result($previous, $card);
            }

            if ($cardId !== null) {
                $card = Db::name('member_card')->where(['id' => $cardId, 'member_id' => $member])->lock(true)->find();
                $this->assertCard($card, $store);
            } else {
                $query = Db::name('member_card')->where(['member_id' => $member, 'card_type' => 1, 'status' => 1])
                    ->whereRaw('(expire_at IS NULL OR expire_at>=CURRENT_DATE())');
                if ($store !== null) $query->whereRaw("(store_scope IS NULL OR store_scope='' OR FIND_IN_SET(?,store_scope)>0)", [$store]);
                $cards = $query->order('id')->lock(true)->select()->toArray();
                if (count($cards) > 1) throw new ApiError(409, 3001, '请选择要充值的储值卡');
                $card = $cards[0] ?? null;
                if ($card) $this->assertCard($card, $store);
            }

            if (!$card) {
                $cardId = (int) Db::name('member_card')->insertGetId([
                    'card_no' => 'TK' . strtoupper(bin2hex(random_bytes(10))), 'member_id' => $member,
                    'card_type' => 1, 'project_id' => 0, 'store_scope' => null, 'expire_at' => null, 'status' => 1,
                ]);
                $card = Db::name('member_card')->where('id', $cardId)->lock(true)->find();
            }

            $balance = $this->cents($card['balance']) + $amountCents;
            if ($balance > 9999999999) throw new ApiError(409, 3001, '储值卡余额超出上限');
            $rechargeNo = 'RC' . date('ymd') . strtoupper(bin2hex(random_bytes(8)));
            $rechargeId = Db::name('card_recharge')->insertGetId([
                'recharge_no' => $rechargeNo, 'request_id' => $requestId,
                'member_id' => $member, 'card_id' => $card['id'], 'store_id' => $store,
                'amount' => $this->money($amountCents), 'is_simulated' => 1, 'status' => 1, 'operator_id' => $operator,
            ]);
            $changed = Db::name('member_card')->where(['id' => $card['id'], 'version' => $card['version']])->update([
                'balance' => $this->money($balance), 'version' => (int) $card['version'] + 1,
            ]);
            if ($changed !== 1) throw new ApiError(409, 3001, '储值卡刚刚发生变动，请重新办理');
            Db::name('card_log')->insert([
                'card_id' => $card['id'], 'store_id' => $store, 'change_type' => 2,
                'amount_delta' => $this->money($amountCents), 'gift_delta' => '0.00',
                'balance_after' => $this->money($balance), 'gift_balance_after' => $card['gift_balance'],
                'times_after' => $card['remain_times'], 'ref_type' => 'recharge', 'ref_id' => $rechargeId,
                'operator_id' => $operator, 'remark' => mb_substr($note, 0, 255),
            ]);
            return $this->result(['id' => $rechargeId, 'recharge_no' => $rechargeNo], [
                'id' => $card['id'], 'balance' => $this->money($balance), 'gift_balance' => $card['gift_balance'],
            ]);
        });
    }

    private function assertCard(?array $card, ?int $store): void
    {
        if (!$card || (int) $card['card_type'] !== 1 || (int) $card['status'] !== 1
            || ($card['expire_at'] && $card['expire_at'] < date('Y-m-d'))) {
            throw new ApiError(409, 3001, '请选择有效的储值卡');
        }
        if ($store !== null && !empty($card['store_scope']) && !in_array((string) $store, explode(',', $card['store_scope']), true)) {
            throw new ApiError(403, 1003, '这张储值卡不适用于当前门店');
        }
    }

    private function result(array $recharge, ?array $card): array
    {
        return ['recharge_no' => $recharge['recharge_no'] ?? null, 'card_id' => (int) ($card['id'] ?? 0),
            'balance' => $card['balance'] ?? '0.00', 'gift_balance' => $card['gift_balance'] ?? '0.00',
            'simulated' => true, 'status' => 'success'];
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . sprintf('%02d', $cents % 100);
    }
}
