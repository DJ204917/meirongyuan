<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use think\facade\Db;

final class OrderPoints
{
    public function __construct(private OrderAssets $assets = new OrderAssets()) {}

    public function discount(string $member, int $store, int $total, int $requested): array
    {
        $settings = ['point_mall_enabled' => false, 'points_per_yuan' => 100, 'points_discount_pct' => 50];
        $rows = Db::name('sys_config')->whereIn('store_id', [0, $store])->whereIn('config_key', array_keys($settings))
            ->field('config_key,config_value')->order('store_id')->select();
        foreach ($rows as $row) $settings[$row['config_key']] = json_decode($row['config_value'], true, 8, JSON_THROW_ON_ERROR);
        $rate = max(1, (int) $settings['points_per_yuan']);
        $max = 0;
        $balance = 0;
        if ($settings['point_mall_enabled']) {
            $balance = max(0, (int) Db::name('point_account')->where('member_id', $member)->value('balance'));
            $balance = $this->assets->availablePoints($member, $balance);
            $capCents = intdiv($total * max(0, min(50, (int) $settings['points_discount_pct'])), 100);
            // 整元抵扣：积分须为换算率整数倍，不足 1 元的零头保留不可用。
            $limit = min($balance, intdiv($capCents * $rate, 100));
            $max = intdiv($limit, $rate) * $rate;
            if ($requested && ($requested > $max || $requested % $rate !== 0)) {
                throw new ApiError(409, 4001, '超出可用积分，请重新试算');
            }
        } elseif ($requested) {
            throw new ApiError(409, 4001, '该门店未开放积分抵扣');
        }
        return ['max' => $max, 'cents' => intdiv($requested * 100, $rate), 'retained' => $balance % $rate];
    }

    /** 随订单事务预扣，未付款微信单关单或未核销订单成功退款时恢复。 */
    public function reserve(string $member, int $store, int $order, int $points): void
    {
        if (!$points) return;
        $account = Db::name('point_account')->where('member_id', $member)->lock(true)->find();
        if (!$account || $this->assets->availablePoints($member, (int) $account['balance']) < $points) {
            throw new ApiError(409, 4001, '可用积分不足，请重新试算');
        }
        $this->write($account, $store, $order, -$points, 2, '订单抵扣');
    }

    public function release(array $order): void
    {
        if (!(int) $order['points_used']) return;
        $account = Db::name('point_account')->where('member_id', $order['member_id'])->lock(true)->find();
        if (!$account) throw new \LogicException('订单积分流水缺少积分账户');
        $filters = ['account_id' => $account['id'], 'ref_type' => 'order', 'ref_id' => $order['id']];
        $points = (int) Db::name('point_log')->where($filters + ['change_type' => 2])->value('points_delta');
        if ($points < 0 && !Db::name('point_log')->where($filters + ['change_type' => 4])->find()) {
            $this->write($account, (int) $order['store_id'], (int) $order['id'], -$points, 4, '订单取消恢复积分');
        }
    }

    private function write(array $account, int $store, int $order, int $delta, int $type, string $note): void
    {
        $balance = (int) $account['balance'] + $delta;
        if ($balance > 2147483647) throw new ApiError(409, 4001, '积分余额超出范围');
        Db::name('point_account')->where('id', $account['id'])->update(['balance' => $balance, 'version' => (int) $account['version'] + 1]);
        Db::name('point_log')->insert(['account_id' => $account['id'], 'store_id' => $store, 'change_type' => $type,
            'points_delta' => $delta, 'balance_after' => $balance, 'ref_type' => 'order', 'ref_id' => $order, 'remark' => $note]);
    }
}
