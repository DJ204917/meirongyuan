<?php
declare(strict_types=1);

namespace app\admin;

use app\common\http\ApiError;
use app\common\library\CheckoutReplay;
use app\common\service\CheckoutService;
use app\common\service\CouponService;
use app\common\service\MemberLedger;
use app\common\service\OrderRefund;
use think\facade\Db;

final class AdminOperations
{
    public const TARGETS=['settle'=>'order','verify'=>'order','refund'=>'order','card'=>'member','points'=>'member',
        'recharge'=>'cards','adjust'=>'cards','member-recharge'=>'member','done'=>'reminder','notify'=>'reminder','redeem'=>'exchange'];

    public function __construct(private AdminWorkspace $workspace, private CheckoutReplay $replay,
        private MemberLedger $ledger, private OrderRefund $refunds, private CouponService $coupons) {}

    public function run(AdminScope $scope,string $action,array $input): array
    {
        $resource=self::TARGETS[$action] ?? '';
        if (!$resource) AdminScope::denied();
        $scope->require($resource);
        if (in_array($action,['refund','card','points','recharge','adjust'],true) && !$scope->boss() && !$scope->manager()) AdminScope::denied();
        if ($action==='member-recharge' && $scope->beautician()) AdminScope::denied();
        if (in_array($action,['settle','verify','redeem'],true) && $scope->beautician()) AdminScope::denied();
        $store=AdminInput::id($input['store_id'] ?? null,true);
        if ($store) $scope->store($store);
        $id=AdminInput::id($input['id'] ?? null);
        $row=$this->workspace->query($scope,$resource,$store)->where('m.id',$id)->find();
        if (!$row) AdminScope::denied();
        if (in_array($action,['card','points','adjust','recharge','member-recharge'],true) && !$store) AdminScope::invalid('请选择实际办理门店');
        $store=in_array($resource,['order','reminder','exchange'],true) ? (int)$row['store_id'] : $store;
        $scope->store($store);
        if ($action==='refund') return $this->refunds->refund($id,$store,AdminInput::text($input['note'] ?? '',80,'退款原因',true),
            $input['request_id'],fn(string $act,?array $b,array $a)=>$scope->audit($act,'order',(string)$id,$store,$b,$a,$input['request_id']),
            ($input['cash_returned'] ?? false)===true);
        return $this->replay->once('operation:'.$scope->owner(),$input['request_id'],hash('sha256',serialize([$action,$input])),
            fn()=>Db::transaction(fn()=>match($action) {
                'settle','verify'=>$this->order($scope,$action,$id,$store,$input),
                'card','adjust','recharge'=>$this->card($scope,$action,$id,$store,$input),
                'member-recharge'=>$this->memberRecharge($scope,$id,$store,$input),
                'points'=>$this->points($scope,$id,$store,$input),
                'done','redeem'=>$this->finish($scope,$action,$id,$store,$input),
                'notify'=>$this->notify($scope,$id,$store,$input),
            }));
    }

    private function order(AdminScope $scope,string $action,int $id,int $store,array $input): array
    {
        $order=Db::name('order')->where(['id'=>$id,'store_id'=>$store])->lock(true)->find();
        if (!$order) AdminScope::denied();
        $state=(int)$order['status'];
        $request=$input['request_id'];
        $time=date('Y-m-d H:i:s');
        if ($state===2) {
            $log=Db::name('verify_log')->alias('v')->leftJoin('sys_user u','u.id=v.operator_id')->where('v.order_id',$id)
                ->field('v.verified_at,u.name')->find();
            throw new ApiError(409,3004,'订单已核销' . ($log ? ' · '.$log['verified_at'].' '.$log['name'] : ''));
        }
        if (!empty($input['credential']) && (!hash_equals((string)$order['verify_code'], (string)$input['credential'])
            || strtotime((string)$order['verify_expires_at'])<=time())) throw new ApiError(409,5002,'到店凭证已失效，请顾客刷新');
        $cardId=AdminInput::id($input['card_id'] ?? null,true);
        $member=Db::name('member')->where('id',$order['member_id'])->lock(true)->find();
        if (!$member) AdminScope::denied();
        $paidType=(int)$order['pay_type'];
        $simulation=CheckoutService::isOnline($paidType) && CheckoutService::isSimulation($id);
        $amount=AdminInput::cents($order['pay_amount'],'订单金额');
        if ($paidType===CheckoutService::CARD_WECHAT && $state===1) {
            $savedCard=(int)($order['card_id'] ?? 0);
            if ($cardId && $cardId!==$savedCard) AdminScope::invalid('此订单已绑定原储值卡，请按订单记录核销');
            $cardId=$savedCard;
        }
        $checkoutPending=$state===0 && in_array((int)$order['requested_pay_type'],[2,3,4],true);
        if ($state===0 && $action==='settle' && $checkoutPending && (int)$order['requested_pay_type']===4) {
            $this->paid($scope,$order,4,$amount,$request,$time);
            return ['id'=>$id,'status'=>1];
        }
        $times=0;
        $consumeType=match($paidType){1,5=>5,2=>1,3=>2,default=>4};
        if ($action==='verify' && $checkoutPending && $cardId) {
            $card=Db::name('member_card')->where(['id'=>$cardId,'member_id'=>$order['member_id']])->lock(true)->find();
            $this->assertCard($card,$store);
            if ((int)$order['points_used']) AdminScope::invalid('积分抵扣订单请使用到店现金结算');
            $times=(int)$card['card_type']===2 ? 1 : 0;
            $paidType=$times ? 2 : 3;
            if (in_array((int)$order['requested_pay_type'],[2,3],true) && $paidType!==(int)$order['requested_pay_type']) {
                AdminScope::invalid('请选择订单对应类型的会员卡');
            }
            if ($times && (int)$card['project_id'] && (int)$card['project_id']!==(int)$order['project_id']) {
                throw new ApiError(409,3002,'此次数卡不适用于该项目');
            }
            if ($times && !(int)$card['project_id'] && (int)$card['top']
                && (int)$card['top']!==(int)Db::name('project')->where('id',$order['project_id'])->value('top')) {
                throw new ApiError(409,3002,'此次数卡不适用于该项目类别');
            }
            $balance=AdminInput::cents($card['balance'],'本金');
            $gift=AdminInput::cents($card['gift_balance'],'赠送余额');
            if (($times && (int)$card['remain_times']<1) || (!$times && $balance+$gift<$amount)) throw new ApiError(409,3001,'会员卡余额或次数不足');
            $giftFirst=$this->workspace->settings($store)['gift_first'];
            $giftUsed=$times ? 0 : ($giftFirst ? min($gift,$amount) : max(0,$amount-$balance));
            $baseUsed=$times ? 0 : $amount-$giftUsed;
            $before=$card;
            $this->ledger->changeCard($scope->owner(),$before,$store,-$baseUsed,-$giftUsed,-$times,$times?3:4,'订单核销',$id);
            $amount=$times ? 0 : $amount;
            $consumeType=$times ? 1 : 2;
            $this->paid($scope,$order,$paidType,$amount,$request,$time);
        } elseif ($state!==1 || $action!=='verify' || ($cardId && $paidType!==CheckoutService::CARD_WECHAT)) {
            throw new ApiError(409,5002,'请先确认收款，或选择适用的会员卡结算');
        }
        if ($simulation && $paidType===CheckoutService::CARD_WECHAT) {
            $amount=AdminInput::cents($order['card_amount'],'储值卡扣款');
            $consumeType=2;
        }
        $beautician=AdminInput::id($input['beautician_id'] ?? null,true);
        if ($beautician && !$this->isBeautician($beautician,$store)) AdminScope::denied();
        $beautician=$beautician ?: ((int)$member['beautician_id'] && $this->isBeautician((int)$member['beautician_id'],$store) ? (int)$member['beautician_id'] : null);
        if ($state === 1 && $paidType === CheckoutService::STORED_CARD) $cardId = (int) $order['card_id'];
        Db::name('verify_log')->insert(['store_id'=>$store,'order_id'=>$id,'card_id'=>$cardId ?: null,
            'beautician_id'=>$beautician,'operator_id'=>$scope->owner(),'request_id'=>$request,'verified_at'=>$time]);
        if ($simulation && $paidType!==CheckoutService::CARD_WECHAT) {
            Db::name('order')->where('id',$id)->update(['status'=>2,'verify_status'=>1,'settle_at'=>$time,'verify_code'=>null,'verify_expires_at'=>null]);
            $scope->audit('order.simulated_verify','order',(string)$id,$store,['status'=>1],['status'=>2],$request);
            return ['id'=>$id,'status'=>2,'payment_simulated'=>true];
        }
        Db::name('consume_log')->insert(['store_id'=>$store,'member_id'=>$order['member_id'],'order_id'=>$id,'card_id'=>$cardId ?: null,
            'consume_type'=>$consumeType,'times'=>$times,'amount'=>AdminInput::money($amount),'points'=>$order['points_used'],
            'beautician_id'=>$beautician,'operator_id'=>$scope->owner(),'verified_at'=>$time]);
        Db::name('order')->where('id',$id)->update(['status'=>2,'verify_status'=>1,'settle_at'=>$time,'verify_code'=>null,'verify_expires_at'=>null]);
        $daily=Db::name('verify_log')->alias('v')->join('order o','o.id=v.order_id')->where('o.member_id',$member['id'])
            ->leftJoin('pay_log pl','pl.order_id=o.id AND pl.action_type=1')->whereRaw('COALESCE(pl.is_simulated,0)=0')
            ->where('v.store_id',$store)->where('v.verified_at','>=',date('Y-m-d').' 00:00:00')->count();
        Db::name('member')->where('id',$order['member_id'])->update([
            'store_id'=>(int)$member['store_id'] ?: $store,'last_visit_at'=>$time,
            'visit_count'=>(int)$member['visit_count']+($daily===1 ? 1 : 0),
            'total_amount'=>AdminInput::money(AdminInput::cents($member['total_amount'],'累计消费')+$amount),
        ]);
        $points=intdiv($amount*(int)$this->workspace->settings($store)['points_earn_rate'],100);
        if ($points) $this->ledger->changePoints($scope->owner(),(int)$order['member_id'],$store,$points,'订单完成赠分',1,$id,'order');
        $scope->audit('order.verify','order',(string)$id,$store,['status'=>1],['status'=>2,'card_id'=>$cardId ?: null],$request);
        return ['id'=>$id,'status'=>2];
    }

    private function isBeautician(int $id,int $store): bool
    {
        return Db::name('sys_user')->alias('u')->join('sys_user_store s','s.user_id=u.id')
            ->where(['u.id'=>$id,'u.role'=>'beautician','u.status'=>1,'s.store_id'=>$store])->count() > 0;
    }

    private function paid(AdminScope $scope,array $order,int $type,int $amount,string $request,string $time): void
    {
        $id=$order['id'];
        (new \app\common\service\OrderAssets())->commit($order);
        Db::name('pay_log')->insert(['store_id'=>$order['store_id'],'order_id'=>$id,'request_id'=>$request,
            'merchant_trade_no'=>'OFF-'.$order['order_no'],'pay_type'=>$type,'amount'=>AdminInput::money($amount),'status'=>1,'confirmed_at'=>$time]);
        Db::name('order')->where('id',$id)->update(['status'=>1,'pay_type'=>$type,'pay_at'=>$time,'pay_amount'=>AdminInput::money($amount)]);
        $scope->audit('order.pay','order',(string)$id,(int)$order['store_id'],['status'=>0],['status'=>1,'pay_type'=>$type],$request);
    }

    private function assertCard(?array $card,int $store): void
    {
        if (!$card || (int)$card['status']!==1 || ($card['expire_at'] && $card['expire_at']<date('Y-m-d'))) {
            throw new ApiError(409,3003,'会员卡已停用、用完或过期');
        }
        if (!empty($card['store_scope']) && !in_array((string)$store,explode(',',$card['store_scope']),true)) AdminScope::denied();
    }

    private function card(AdminScope $scope,string $action,int $id,int $store,array $input): array
    {
        $request=$input['request_id'];
        $note=AdminInput::text($input['note'] ?? '',255,'备注',true);
        $amount=AdminInput::cents($input['amount'] ?? '0','本金',$action==='adjust');
        $gift=AdminInput::cents($input['gift'] ?? '0','赠送金额',$action==='adjust');
        $times=AdminInput::integer($input['times'] ?? 0,$action==='adjust'?-100000:0,100000,'次数');
        if ($action==='card') {
            $type=AdminInput::integer($input['card_type'] ?? 1,1,2,'卡类型');
            if ($type===2) {
                $defaults=$this->workspace->settings($store);
                $times=$times ?: (int)$defaults['card_times'];
                if (empty($input['project_id'])) $input['project_id']=$defaults['card_project'];
                if (empty($input['expire_at']) && $defaults['card_days']) {
                    $input['expire_at']=date('Y-m-d',strtotime('+'.((int)$defaults['card_days']-1).' days'));
                }
            }
            if (($type===1 && (!$amount || $times)) || ($type===2 && (!$times || $amount || $gift))) AdminScope::invalid('储值卡填写本金，次卡填写次数');
            $project=$type===2 ? AdminInput::id($input['project_id'] ?? null,true) : 0;
            if ($project && !Db::name('project')->whereIn('store_id',[0,$store])->where('id',$project)->find()) AdminScope::invalid('护理项目不存在');
            $top=$project ? (int)Db::name('project')->where('id',$project)->value('top') : 0;
            $expires=empty($input['expire_at']) ? null : AdminInput::date($input['expire_at'],'有效期');
            if ($expires && $expires<date('Y-m-d')) AdminScope::invalid('新卡有效期不能早于今天');
            $scopeIds=$input['store_scope'] ?? [];
            if (!is_array($scopeIds) || !array_is_list($scopeIds) || count($scopeIds)>50) AdminScope::invalid('适用门店格式不正确');
            $scopeIds=array_unique(array_map(fn($i)=>AdminInput::id($i),$scopeIds));
            foreach ($scopeIds as $sid) $scope->store($sid);
            if (!$scope->boss() && !$scopeIds) $scopeIds=[$store];
            if ($scopeIds && !in_array($store,$scopeIds,true)) AdminScope::invalid('适用门店须包含办理门店');
            $id=(int)Db::name('member_card')->insertGetId(['member_id'=>$id,'card_no'=>'TK'.strtoupper(bin2hex(random_bytes(10))),
                'card_type'=>$type,'project_id'=>$project,'top'=>$top,'expire_at'=>$expires,'store_scope'=>$scopeIds ? implode(',',$scopeIds) : null]);
            $this->ledger->changeCard($scope->owner(),Db::name('member_card')->where('id',$id)->lock(true)->find(),$store,$amount,$gift,$times,1,$note,null);
        } else {
            $card=Db::name('member_card')->where('id',$id)->lock(true)->find();
            $this->assertCard($card,$store);
            if ((!$amount && !$gift && !$times) || ((int)$card['card_type']===1 && $times) ||
                ((int)$card['card_type']===2 && ($amount || $gift || $action==='recharge'))) AdminScope::invalid('卡类型与调整项目不符');
            if ($action==='recharge') {
                (new \app\common\service\CardRechargeService())->assisted((string)$card['member_id'],$amount,$id,$store,
                    $request,$scope->owner(),$note);
            } else {
                $this->ledger->changeCard($scope->owner(),$card,$store,$amount,$gift,$times,6,$note,null);
            }
        }
        $scope->audit('card.'.$action,'card',(string)$id,$store,null,['amount'=>AdminInput::money($amount),'gift'=>AdminInput::money($gift),'times'=>$times,'remark'=>$note],$request);
        return ['id'=>$id];
    }

    private function memberRecharge(AdminScope $scope,int $id,int $store,array $input): array
    {
        $amount=AdminInput::cents($input['amount'] ?? null,'本金');
        $cardId=AdminInput::id($input['card_id'] ?? null,true);
        $note=AdminInput::text($input['note'] ?? '',255,'备注');
        $result=(new \app\common\service\CardRechargeService())->assisted((string)$id,$amount,$cardId ?: null,
            $store,$input['request_id'],$scope->owner(),$note ?: '后台协助模拟充值');
        $scope->audit('member.card_recharge','member',(string)$id,$store,null,
            ['card_id'=>$result['card_id'],'balance'=>$result['balance'],'simulated'=>true],$input['request_id']);
        return $result;
    }

    private function points(AdminScope $scope,int $id,int $store,array $input): array
    {
        $delta=AdminInput::integer($input['delta'] ?? 0,-100000000,100000000,'积分变动');
        if (!$delta) AdminScope::invalid('积分变动不可为 0');
        $text=AdminInput::text($input['note'] ?? '',255,'调整原因',true);
        $balance=$this->ledger->changePoints($scope->owner(),$id,$store,$delta,$text,5,null,'manual');
        $scope->audit('points.adjust','member',(string)$id,$store,['balance'=>$balance-$delta],['balance'=>$balance,'remark'=>$text],$input['request_id']);
        return ['balance'=>$balance];
    }

    private function finish(AdminScope $scope,string $action,int $id,int $store,array $input): array
    {
        $table=$action==='done'?'reminder':'point_exchange';
        $row=Db::name($table)->where(['id'=>$id,'store_id'=>$store])->lock(true)->find();
        if (!$row || ($scope->beautician() && (int)$row['owner_id']!==$scope->owner())) AdminScope::denied();
        if ((int)$row['status']!==0) throw new ApiError(409,5002,'此记录已处理');
        if ($action==='done') {
            $changes=['status'=>AdminInput::integer($input['status'] ?? 1,1,2,'处理状态'),'result_note'=>AdminInput::text($input['note'] ?? '',255,'跟进备注'),'done_at'=>date('Y-m-d H:i:s')];
        } else {
            $code=AdminInput::text($input['code'] ?? '',24,'领取码',true);
            if (!hash_equals($row['redeem_code'],$code)) AdminScope::invalid('领取码不正确');
            $changes=['status'=>1,'redeemed_at'=>date('Y-m-d H:i:s'),'operator_id'=>$scope->owner()];
        }
        Db::name($table)->where('id',$id)->update($changes);
        $scope->audit($action,$table,(string)$id,$store,['status'=>0],$changes,$input['request_id']);
        return ['id'=>$id,'status'=>$changes['status']];
    }

    private function notify(AdminScope $scope,int $id,int $store,array $input): array
    {
        $row=Db::name('reminder')->where(['id'=>$id,'store_id'=>$store])->lock(true)->find();
        if (!$row || ($scope->beautician() && (int)$row['owner_id']!==$scope->owner())) AdminScope::denied();
        if ((int)$row['status']!==0) throw new ApiError(409,5002,'此记录已处理');
        if ($row['notified_at'] && substr((string)$row['notified_at'],0,10)===date('Y-m-d')) {
            throw new ApiError(409,5003,'今日已提醒过该顾客，请明天再试');
        }
        $kind=[1=>'due',2=>'birthday',3=>'card',4=>'visit'][(int)$row['type']];
        $storeName=(string)Db::name('sys_store')->where('id',$store)->value('name');
        $titles=['due'=>'护理周期提醒','birthday'=>'生日祝福','card'=>'次卡余额提醒','visit'=>'到店预约提醒'];
        $bodies=[
            'due'=>'您的护理周期快到了，欢迎联系'.$storeName.'安排下次护理。',
            'birthday'=>'您的生日快到了，'.$storeName.'提前祝您生日快乐，欢迎联系我们了解生日护理活动。',
            'card'=>'您的护理次卡余量较少，到店时可以咨询'.$storeName.'续卡安排。',
            'visit'=>$row['content'].'，门店：'.$storeName.'。请按时到店；如需改期请先取消后重新预约。',
        ];
        if ($kind==='birthday') {
            $birthday=(string)Db::name('member')->where('id',$row['member_id'])->value('birthday');
            $grant=$this->coupons->autoGrant((string)$row['member_id']);
            $coupon=$grant['coupon'] ?? $this->coupons->held((string)$row['member_id'],$birthday);
            $face=CouponService::faceValue($coupon['amount'] ?? $this->coupons->configuredAmount());
            $due=$coupon ? date('Y-m-d',strtotime($coupon['expire_at'])) : date('Y-m-d',$this->coupons->window($birthday)['end'] ?? strtotime('today'));
            $bodies['birthday']='您的生日快到了，'.$storeName.'提前祝您生日快乐！您的'.$face.'元生日券已在卡包：'
                .$due.' 24:00（生日当天结束）前有效，无门槛抵减订单应付金额、不找零，与积分抵扣互斥、每单限用一张，可在「我的-卡包-优惠券」查看使用。';
        }
        $now=date('Y-m-d H:i:s');
        Db::name('member_message')->insert(['member_id'=>$row['member_id'],'store_id'=>$store,'reminder_id'=>$id,
            'type'=>$kind,'title'=>$titles[$kind],'body'=>$bodies[$kind]]);
        Db::name('reminder')->where('id',$id)->update(['notified_at'=>$now]);
        $scope->audit('notify','reminder',(string)$id,$store,['notified_at'=>$row['notified_at']],['notified_at'=>$now],$input['request_id']);
        return ['id'=>$id,'notified_at'=>$now];
    }
}

