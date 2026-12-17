<?php
declare(strict_types=1);

namespace app\common\service;

use app\admin\AdminInput;
use app\admin\AdminScope;
use app\common\http\ApiError;
use app\common\library\WechatPay;
use think\facade\Db;

/** 原路退款：员工后台与顾客自助共用同一链路（申请→渠道退款→资产回补→结果消息）。 */
final class OrderRefund
{
    public function __construct(private WechatPay $wechat, private MemberLedger $ledger, private CheckoutService $checkout) {}

    /** @param callable|null $audit fn(string $action, ?array $before, array $after): void */
    public function refund(int $id, int $store, string $reason, string $request, ?callable $audit = null, bool $cashReturned = false): array
    {
        $refund=Db::transaction(function() use($id,$store,$reason,$request,$audit,$cashReturned) {
            $order=Db::name('order')->where(['id'=>$id,'store_id'=>$store])->lock(true)->find();
            if (!$order || !in_array((int)$order['status'],[1,4],true) || (int)$order['verify_status']) {
                throw new ApiError(409,5002,'仅已支付且尚未完成的订单可退款');
            }
            $type=(int)$order['pay_type'];
            $order['simulated']=CheckoutService::isOnline($type) && CheckoutService::isSimulation($id);
            $wechatCents=CheckoutService::isOnline($type)
                ? AdminInput::cents($order['wechat_amount'] ?? $order['pay_amount'],'微信补差') : 0;
            if (CheckoutService::isOnline($type) && $wechatCents>0 && !$order['simulated'] && !$this->wechat->configured()) {
                throw new ApiError(503,5001,'微信退款配置尚未就绪');
            }
            if ($type===4 && !$cashReturned) AdminScope::invalid('请先向顾客退回现金，再确认退款');
            $old=Db::name('pay_log')->where(['order_id'=>$id,'action_type'=>2,'status'=>0])->lock(true)->find();
            if ($old) return [$order,$old['merchant_trade_no']];
            $no='R'.strtoupper(bin2hex(random_bytes(15)));
            Db::name('pay_log')->insert(['store_id'=>$store,'order_id'=>$id,'request_id'=>$request,'merchant_trade_no'=>$no,
                'action_type'=>2,'pay_type'=>$type,'amount'=>CheckoutService::isOnline($type)
                    ? ($order['wechat_amount'] ?? $order['pay_amount']) : $order['pay_amount'],
                'status'=>0,'is_simulated'=>(int)$order['simulated'],'reason'=>$reason]);
            Db::name('order')->where('id',$id)->update(['status'=>4]);
            $this->audit($audit,'order.refund.apply',$id,$store,['status'=>1],['status'=>4,'reason'=>$reason,'refund_no'=>$no],$request);
            return [$order,$no];
        });
        [$order,$refundNo]=$refund;
        $type=(int)$order['pay_type'];
        $state='SUCCESS';
        $wechatCents=CheckoutService::isOnline($type)
            ? AdminInput::cents($order['wechat_amount'] ?? $order['pay_amount'],'微信补差') : 0;
        if (CheckoutService::isOnline($type) && !$order['simulated'] && $wechatCents>0) {
            $wechatOrder=$order;
            $wechatOrder['pay_amount']=AdminInput::money($wechatCents);
            $result=$this->wechat->refund($wechatOrder,$refundNo,$reason);
            if (($result['out_refund_no'] ?? '')!==$refundNo || ($result['out_trade_no'] ?? '')!==$order['order_no']
                || ($result['amount']['refund'] ?? null)!==$wechatCents) {
                throw new ApiError(409,5001,'付款渠道退款信息仍待核对');
            }
            $state=$result['status'] ?? 'PROCESSING';
        }
        if (!in_array($state,['SUCCESS','CLOSED','ABNORMAL'],true)) return ['id'=>$id,'status'=>4];
        return Db::transaction(function() use($id,$store,$request,$order,$refundNo,$state,$audit,$type) {
            $current=Db::name('order')->where('id',$id)->lock(true)->find();
            if ((int)$current['status']!==4) return ['id'=>$id,'status'=>(int)$current['status']];
            $success=$state==='SUCCESS';
            $next=$success?5:1;
            if ($success) {
                (new CouponService())->release($current);
                $account=Db::name('point_account')->where('member_id',$order['member_id'])->value('id');
                $points=$account ? (int)Db::name('point_log')->where(['account_id'=>$account,'ref_id'=>$id,'ref_type'=>'order'])->sum('points_delta') : 0;
                if ($points) $this->ledger->changePoints(null,(int)$order['member_id'],$store,-$points,'订单退款恢复积分',4,$id,'order');
                foreach (Db::name('card_log')->where(['ref_id'=>$id,'ref_type'=>'order'])->whereIn('change_type',[3,4])->select() as $debit) {
                    $card=Db::name('member_card')->where('id',$debit['card_id'])->lock(true)->find();
                    $this->ledger->changeCard(null,$card,$store,-AdminInput::cents($debit['amount_delta'],'本金',true),
                        -AdminInput::cents($debit['gift_delta'],'赠送余额',true),-(int)$debit['times_delta'],5,'订单退款回补',$id);
                }
            }
            $amount=CheckoutService::isOnline($type) ? ($order['wechat_amount'] ?? $order['pay_amount']) : $order['pay_amount'];
            Db::name('member_message')->insert(['member_id'=>$order['member_id'],'store_id'=>$store,'reminder_id'=>null,
                'type'=>'refund','title'=>$success?'退款成功':'退款失败',
                'body'=>$success
                    ? '您的订单「'.$order['project_name'].'」退款 ¥'.$amount.' 已原路退回。'
                    : '您的订单「'.$order['project_name'].'」退款未成功，请联系门店处理。']);
            Db::name('pay_log')->where('merchant_trade_no',$refundNo)->update(['status'=>$success?1:2,'confirmed_at'=>date('Y-m-d H:i:s')]);
            Db::name('order')->where('id',$id)->update(['status'=>$next,
                'verify_code'=>$success?null:$current['verify_code'],'verify_expires_at'=>$success?null:$current['verify_expires_at']]);
            $this->audit($audit,'order.refund.result',$id,$store,['status'=>4],['status'=>$next,'provider_status'=>$state],$request);
            return ['id'=>$id,'status'=>$next];
        });
    }

    private function audit(?callable $audit, string $action, int $id, int $store, ?array $before, array $after, string $request): void
    {
        if ($audit) { $audit($action,$before,$after); return; }
        $this->checkout->audit((string)$id,$store,$action,$before['status'] ?? null,(int)$after['status'],null,$request);
    }
}