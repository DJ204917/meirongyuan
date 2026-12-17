<?php
declare(strict_types=1);

namespace app\common\model;

use think\facade\Db;

/** 顾客端只读查询，金额使用 MySQL DECIMAL 汇总。 */
final class CustomerRead
{
    /** 读取顾客公开资料，不读取手机号密文或微信标识。 */
    public function member(string $id): ?array
    {
        return Db::name('member')->where('id', $id)
            ->fieldRaw('id, member_no, name, store_id, status, beautician_id, (phone_hash IS NOT NULL) AS phone_bound')->find();
    }

    /** 查询首次归属门店公开联系方式。 */
    public function store(int $id): ?array
    {
        if ($id === 0) {
            return null;
        }
        return Db::name('sys_store')->where('id', $id)->where('status', 1)
            ->field('id,name,phone')->find();
    }

    /** 有效期含当天。只汇总启用卡，区分本金、赠送和剩余次数。 */
    public function cardTotals(string $id): array
    {
        return Db::name('member_card')->where('member_id', $id)->where('status', 1)
            ->whereRaw('(expire_at IS NULL OR expire_at >= CURRENT_DATE())')
            ->fieldRaw(
                'COALESCE(SUM(CASE WHEN card_type = 1 THEN balance ELSE 0 END), 0) AS stored_balance, ' .
                'COALESCE(SUM(CASE WHEN card_type = 1 THEN gift_balance ELSE 0 END), 0) AS gift_balance, ' .
                'COALESCE(SUM(CASE WHEN card_type = 2 THEN remain_times ELSE 0 END), 0) AS remaining_times'
            )->find();
    }

    /** 返回积分账户余额，允许退款回滚后的负数。 */
    public function points(string $id): int
    {
        return (int) Db::name('point_account')->where('member_id', $id)->value('balance', 0);
    }

    /** 订单状态 0 为待支付，1 为已支付待核销。 */
    public function todoCounts(string $id): array
    {
        $orders = Db::name('order')->where('member_id', $id)->whereIn('status', [0, 1])
            ->fieldRaw('status, COUNT(*) AS total')->group('status')->select()->toArray();
        $totals = array_column($orders, 'total', 'status');
        return [
            'pending_payment' => (int) ($totals[0] ?? 0),
            'pending_verification' => (int) ($totals[1] ?? 0),
        ];
    }
}
