<?php
declare(strict_types=1);

namespace app\common\service;

use app\admin\AdminInput;
use app\admin\AdminScope;
use app\common\http\ApiError;
use think\facade\Db;

/** 会员卡与积分台账：员工操作与退款回补共用同一套乐观锁记账。 */
final class MemberLedger
{
    public function changeCard(?int $operator, array $card, int $store, int $principal, int $gift, int $times, int $type, string $note, ?int $order, ?string $refKind = null, ?int $refId = null): void
    {
        $balance=AdminInput::cents($card['balance'],'本金')+$principal;
        $bonus=AdminInput::cents($card['gift_balance'],'赠送余额')+$gift;
        $remaining=(int)$card['remain_times']+$times;
        if ($balance<0 || $bonus<0 || $remaining<0 || max($balance,$bonus)>9999999999 || $remaining>100000000) {
            throw new ApiError(409,3001,'调整后余额或次数超出范围');
        }
        $changed=Db::name('member_card')->where(['id'=>$card['id'],'version'=>$card['version']])->update([
            'balance'=>AdminInput::money($balance),'gift_balance'=>AdminInput::money($bonus),'remain_times'=>$remaining,
            'total_times'=>(int)$card['total_times']+max(0,$times),'version'=>(int)$card['version']+1,
        ]);
        if ($changed!==1) throw new ApiError(409,3001,'会员卡刚刚发生变动，请重试');
        Db::name('card_log')->insert(['card_id'=>$card['id'],'store_id'=>$store,'change_type'=>$type,
            'times_delta'=>$times,'amount_delta'=>AdminInput::money($principal),'gift_delta'=>AdminInput::money($gift),
            'balance_after'=>AdminInput::money($balance),'gift_balance_after'=>AdminInput::money($bonus),'times_after'=>$remaining,
            'ref_type'=>$refKind ?? ($order?'order':'manual'),'ref_id'=>$refId ?? $order,'operator_id'=>$operator,'remark'=>$note]);
    }

    public function changePoints(?int $operator, int $id, int $store, int $delta, string $text, int $type, ?int $ref, string $kind): int
    {
        Db::execute('INSERT INTO point_account (member_id) VALUES (?) ON DUPLICATE KEY UPDATE member_id=member_id',[$id]);
        $account=Db::name('point_account')->where('member_id',$id)->lock(true)->find();
        $balance=(int)$account['balance']+$delta;
        if ($balance<-2147483648 || $balance>2147483647 || ($type===5 && $delta<0 && $balance<0)) AdminScope::invalid('积分余额超出范围');
        Db::name('point_account')->where('id',$account['id'])->update(['balance'=>$balance,'version'=>(int)$account['version']+1]);
        Db::name('point_log')->insert(['account_id'=>$account['id'],'store_id'=>$store,'change_type'=>$type,
            'points_delta'=>$delta,'balance_after'=>$balance,'ref_type'=>$kind,'ref_id'=>$ref,'operator_id'=>$operator,'remark'=>$text]);
        return $balance;
    }
}