<?php
declare(strict_types=1);

namespace app\store;

use app\admin\AdminInput;
use app\admin\AdminOperations;
use app\admin\AdminScope;
use app\admin\AdminWorkspace;
use app\admin\AdminWrites;
use app\common\http\ApiError;
use app\common\http\ApiResponse;
use app\common\service\AdminIdentity;
use app\common\service\CheckoutService;
use app\common\service\CatalogService;
use app\common\service\CardRechargeService;
use app\common\service\CardUseService;
use app\common\library\CheckoutReplay;
use app\common\service\CouponService;
use app\common\service\StoreReminders;
use DateTimeImmutable;
use think\facade\Db;
use think\Request;
use think\Response;

final class StoreController
{
    public function __construct(private AdminWorkspace $workspace,private AdminOperations $operations,private AdminWrites $writes,
        private CheckoutService $checkout,private CatalogService $catalog,private StoreReminders $reminders,
        private CouponService $coupons) {}

    public function workbench(Request $request): Response
    {
        [$scope,$store]=$this->context($request);
        $today=date('Y-m-d');
        $this->reminders->generate($store,new DateTimeImmutable('today'));
        $orders=$this->workspace->query($scope,'order',$store)->where('m.created_at','>=',$today.' 00:00:00');
        $studios=Db::name('sys_store')->whereIn('id',$scope->user['store_ids'])->field('id,name')->order('sort,id')->select()->toArray();
        $metrics=null;
        if ($scope->can('report')) {
            $report=$this->workspace->listing($scope,'report',['store_id'=>$store,'from'=>$today,'to'=>$today])['report'];
            $metrics=$report['metrics'];
        }
        $orderRows=$this->workspace->withDisplayIds($orders->order('m.id desc')->limit(20)->select()->toArray());
        $reminderRows=$this->workspace->withDisplayIds($this->workspace->query($scope,'reminder',$store)->where('m.status',0)->order('m.ref_date')->limit(3)->select()->toArray());
        return $this->reply($request,[
            'stores'=>$studios,'store'=>Db::name('sys_store')->where('id',$store)->field('id,name')->find(),
            'brand'=>$this->workspace->settings($store)['brand_name'],
            'waiting'=>$this->workspace->query($scope,'order',$store,'pending-visit')->count(),
            'staff'=>$scope->user['name'],'role'=>AdminIdentity::ROLES[$scope->user['role']],'date'=>$today,'metrics'=>$metrics,
            'order_count'=>(clone $orders)->count(),'orders'=>$orderRows,
            'pending'=>$this->workspace->query($scope,'reminder',$store)->where('m.status',0)->count(),
            'reminders'=>$reminderRows,
            'can_verify'=>!$scope->beautician(),'can_report'=>$scope->can('report'),'can_config'=>$scope->can('settings'),
        ]);
    }

    public function listing(Request $request): Response
    {
        [$scope,$store]=$this->context($request);
        $resource=(string)$request->route('resource');
        $params=$request->get();
        $params['store_id']=$store;
        if ($resource==='reminder') $this->reminders->generate($store,new DateTimeImmutable('today'));
        if ($resource==='report') {
            $range=($params['range'] ?? '')==='today' ? 'today' : 'month';
            if (($params['all'] ?? '')==='1') {
                if (!$scope->boss()) AdminScope::denied();
                $store=0;
            }
            $params=['store_id'=>$store,'range'=>$range,'from'=>$range==='today' ? date('Y-m-d') : date('Y-m-01'),'to'=>date('Y-m-d')];
        }
        $config=in_array($resource,['staff','store','goods','settings'],true) || isset(AdminWorkspace::TABLES[$resource]);
        if ($config) {
            $scope->require('settings');
            if (($params['form'] ?? '')==='1') {
                $form=$this->workspace->form($scope,$resource,$params);
                $form['store']=Db::name('sys_store')->where('id',$store)->field('id,name')->find();
                return $this->reply($request,$form);
            }
            if ($resource==='store') $params['id']=$store;
        }
        if (isset($params['kw'])) $params['q']=$params['kw'];
        if ($resource==='member' && $request->route('id')) $params['id']=$request->route('id');
        $result = $this->workspace->listing($scope,$resource,$params);
        if ($config) {
            $result['store']=Db::name('sys_store')->where('id',$store)->field('id,name')->find();
            $result['boss']=$scope->boss();
            if ($resource==='store') $result['fields']=array_intersect_key($result['fields'],array_flip(['name','address','phone','business_hours']));
            if (isset($result['rows']) && in_array($resource,['steps','step-product','recommend'],true)) {
                $this->describeRows($result['rows'],$store,$resource);
            }
        }
        if ($resource==='report') {
            $result['store']=$store ? Db::name('sys_store')->where('id',$store)->field('id,name')->find() : ['id'=>0,'name'=>'全部门店'];
            $result['stores']=Db::name('sys_store')->whereIn('id',$scope->user['store_ids'])->field('id,name')->order('sort,id')->select()->toArray();
            if ($scope->boss()) array_unshift($result['stores'],['id'=>0,'name'=>'全部门店']);
        }
        if ($resource==='reminder' && isset($result['rows'])) {
            $ids=array_column($result['rows'],'member_id');
            $birthdays=$ids ? Db::name('member')->whereIn('id',$ids)->column('birthday','id') : [];
            foreach ($result['rows'] as &$row) {
                if ((int)$row['type']!==2) continue;
                $held=$this->coupons->held((string)$row['member_id'],(string)($birthdays[$row['member_id']] ?? ''));
                $row['coupon_held']=$held!==null;
                $row['coupon_amount']=$held['amount'] ?? null;
            }
            unset($row);
        }
        if ($resource==='reminder' && ($params['view'] ?? '')==='pending' && $result['page']===1) {
            $result['week']=$this->weekly($scope,$store);
        }
        if ($resource === 'member' && isset($result['record'])) {
            $id = $result['record']['id'];
            $history = $this->workspace->listing($scope, 'consume', ['store_id' => $store, 'member_id' => $id]);
            $result['history']=$history['rows'];
            $result['has_history']=$history['has_more'];
            $result['can_verify']=!$scope->beautician();
            $result['can_recharge']=$scope->can('cards') && !$scope->beautician();
            if ($scope->can('cards')) {
                $result['stored_cards']=$this->workspace->query($scope,'cards',$store)->where('m.member_id',$id)->where('m.card_type',1)
                    ->where('m.status',1)->whereRaw('(m.expire_at IS NULL OR m.expire_at>=CURRENT_DATE())')
                    ->field('m.id,m.card_no,m.balance,m.gift_balance')->order('m.id')->select()->toArray();
            } else $result['stored_cards']=[];
            $result['scan']=$this->workspace->query($scope,'scan',$store)->where('m.member_id',$id)
                ->where('m.status',1)->order('m.created_at','desc')->find();
            $result['assets'] = null;
            if ($scope->can('cards')) {
                $assets = $this->workspace->query($scope, 'cards', $store)->where('m.member_id', $id)
                    ->where('m.status', 1)->whereRaw('(m.expire_at IS NULL OR m.expire_at>=CURRENT_DATE())')
                    ->removeOption('field')
                    ->fieldRaw('COALESCE(SUM(m.balance+m.gift_balance),0) AS balance,COALESCE(SUM(m.remain_times),0) AS times')->find();
                $assets['points'] = $scope->can('point-ledger') ? Db::name('point_account')->where('member_id', $id)->value('balance') ?? 0 : null;
                $result['assets'] = $assets;
            }
        }
        return $this->reply($request,$result);
    }

    private function describeRows(array &$rows,int $store,string $resource): void
    {
        if (!$rows) return;
        $steps=$resource==='steps' ? $rows : Db::name('project_step')->whereIn('id',array_column($rows,'step_id'))->select()->toArray();
        $steps=array_column($steps,null,'id');
        $projects=Db::name('project')->whereIn('id',array_column($steps,'project_id'))->column('name','id');
        $products=$resource==='steps' ? [] : Db::name('product')->whereIn('id',array_column($rows,'product_id'))->column('name','id');
        $catalog=new \app\common\model\CatalogRead();
        $labels=$catalog->overrides($store,'project',array_keys($projects));
        $names=$catalog->overrides($store,'product',array_keys($products));
        $local=$catalog->overrides($store,'steps',array_keys($steps));
        foreach ($rows as &$row) {
            $step=$steps[$row['step_id'] ?? $row['id']];
            $project=$step['project_id'];
            $row['context']=($labels[$project]['name'] ?? $projects[$project]).' · '.($local[$step['id']]['name'] ?? $step['name']);
            if (isset($row['product_id'])) $row['product_name']=$names[$row['product_id']]['name'] ?? $products[$row['product_id']];
        }
    }

    private function weekly(AdminScope $scope,int $store): array
    {
        $start=date('Y-m-d',strtotime('monday this week'));
        $contacts=$this->workspace->query($scope,'reminder',$store)->where('m.status',1)->where('m.done_at','>=',$start)
            ->removeOption('field')->fieldRaw('m.member_id, MIN(m.done_at) AS contacted')->group('m.member_id')->buildSql();
        $visited=Db::table($contacts.' t')->join('consume_log l','l.member_id=t.member_id AND l.verified_at>=t.contacted')
            ->where('l.store_id',$store);
        if ($scope->beautician()) $visited->where('l.beautician_id',$scope->owner());
        $week=['contacted'=>Db::table($contacts.' t')->count(),'visits'=>(int)$visited->fieldRaw('COUNT(DISTINCT t.member_id) AS visits')->find()['visits']];
        if ($scope->can('cards')) {
            $week['cards']=Db::table($contacts.' t')->join('member_card mc','mc.member_id=t.member_id AND mc.created_at>=t.contacted')
                ->join('card_log l','l.card_id=mc.id')->where(['mc.card_type'=>2,'l.store_id'=>$store])->whereIn('l.change_type',[1,7])->count();
        }
        return $week;
    }

    public function parse(Request $request, CardUseService $cardUses): Response
    {
        $data=AdminInput::body($request);
        [$scope,$store]=$this->context($request,$data);
        if ($scope->beautician()) AdminScope::denied();
        $memberId=AdminInput::id($data['member_id'] ?? null,true);
        $key=AdminInput::text($data['code'] ?? '',32,'核销码或卡号',!$memberId);
        if (str_starts_with($key,'KU-')) {
            return $this->reply($request,['orders'=>[],'matched_credential'=>false,'card_use'=>$cardUses->parse($store,$key)]);
        }
        $order=$memberId ? null : Db::name('order')->where('store_id',$store)->where('verify_code',$key)
            ->field('id,verify_expires_at')->find();
        if ($order && strtotime($order['verify_expires_at'] ?? '')<=time()) {
            throw new ApiError(409,5002,'凭证已过期，请顾客刷新二维码');
        }
        $query=$this->workspace->query($scope,'order',$store);
        if ($order) $query->where('m.id',$order['id']);
        else {
            $member=$memberId ?: $this->workspace->query($scope,'cards',$store)->where('m.card_no',$key)->value('m.member_id');
            if (!$member && preg_match('/^1[3-9][0-9]{9}$/D',$key)) {
                $phone=new \app\common\library\MemberPhone();
                $hashes=array_map(fn($purpose)=>hex2bin($phone->digest($purpose,$key)),['phone-lookup','preview-phone-lookup']);
                $ids=Db::name('member')->whereIn('phone_hash',$hashes)->column('id');
                if (count($ids)>1) AdminScope::invalid('该手机号对应多条档案，请从会员档案核销');
                $member=$ids[0] ?? null;
            }
            if ($member) $query=$this->workspace->query($scope,'order',$store,'pending-visit')->where('m.member_id',$member);
            else $query->where('m.order_no',$key);
        }
        $rows=$query->order('m.id desc')->limit(20)->select()->toArray();
        foreach ($rows as &$row) {
            $row['actions']=$this->workspace->actions($scope,'order',$row);
            $top=(int)Db::name('project')->where('id',$row['project_id'])->value('top');
            $row['cards']= ((int)$row['status']===0 && in_array((int)$row['requested_pay_type'],[2,3,4],true) && !(int)$row['points_used'])
                ? $this->workspace->query($scope,'cards',$store)->where('m.member_id',$row['member_id'])->where('m.status',1)
                    ->whereRaw('(m.expire_at IS NULL OR m.expire_at>=CURRENT_DATE())')->removeOption('field')
                    ->field('m.id,m.card_no,m.card_type,m.balance,m.gift_balance,m.remain_times,m.project_id,m.top')
                    ->whereRaw('((m.card_type=2 AND m.remain_times>0 AND (m.project_id=? OR (m.project_id=0 AND (m.top=0 OR m.top=?)))) OR (m.card_type=1 AND m.balance+m.gift_balance>=?))',[$row['project_id'],$top,$row['pay_amount']])
                    ->whereIn('m.card_type', match ((int) $row['requested_pay_type']) {2 => [2], 3 => [1], default => [1,2]})
                    ->order('m.card_type desc,m.project_id desc,m.id')
                    ->limit(20)->select()->toArray() : [];
        }
        unset($row);
        return $this->reply($request,['orders'=>$this->workspace->withDisplayIds($rows),'matched_credential'=>(bool)$order]);
    }

    /** 次卡扣次：确认 KU- 凭证后扣 1 次并写消耗记录，不新建订单。 */
    public function cardUse(Request $request, CardUseService $cardUses, CheckoutReplay $replay): Response
    {
        $data=AdminInput::body($request);
        [$scope,$store]=$this->context($request,$data);
        if ($scope->beautician()) AdminScope::denied();
        $scope->require('cards');
        $code=AdminInput::text($data['code'] ?? '',32,'扣次凭证码',true);
        return $this->reply($request,$replay->once('card-use:'.$scope->owner(),$data['request_id'],
            hash('sha256',serialize([$store,$code])),fn()=>$cardUses->redeem($scope,$store,$code,$data['request_id'])));
    }

    public function action(Request $request): Response
    {
        $data=AdminInput::body($request);
        [$scope,$store]=$this->context($request,$data);
        $data['store_id']=$store;
        if ($request->route('id')) $data['id']=$request->route('id');
        return $this->reply($request,$this->operations->run($scope,(string)$request->route('operation'),$data));
    }

    public function memberRecharge(Request $request, CardRechargeService $recharges): Response
    {
        $data=AdminInput::body($request);
        [$scope,$store]=$this->context($request,$data);
        $scope->require('cards');
        if ($scope->beautician()) AdminScope::denied();
        $member=AdminInput::id($request->route('id'));
        if (!$this->workspace->query($scope,'member',$store)->where('m.id',$member)->find()) AdminScope::denied();
        $amount=AdminInput::cents($data['amount'] ?? null,'充值金额');
        $cardId=AdminInput::id($data['card_id'] ?? null,true);
        $note=AdminInput::text($data['note'] ?? '',255,'备注');
        $result=$recharges->assisted((string)$member,$amount,$cardId ?: null,$store,$data['request_id'],$scope->owner(),$note);
        $scope->audit('member.card_recharge','member',(string)$member,$store,null,
            ['card_id'=>$result['card_id'],'balance'=>$result['balance'],'simulated'=>true],$data['request_id']);
        return $this->reply($request,$result);
    }

    public function configSave(Request $request): Response
    {
        $data=AdminInput::body($request);
        [$scope,$store]=$this->context($request,$data);
        $data['store_id']=$store;
        $resource=(string)$request->route('resource');
        $scope->require('settings');
        if ($resource==='store') {
            $data['id']=$store;
            if (array_diff(array_keys((array)($data['fields'] ?? [])),['name','address','phone','business_hours'])) AdminScope::denied();
        }
        return $this->reply($request,$this->writes->save($scope,$resource,$data));
    }

    public function createOrder(Request $request): Response
    {
        $data=AdminInput::body($request);
        [$scope,$store]=$this->context($request,$data);
        $member=AdminInput::id($data['member_id'] ?? null);
        if (!$this->workspace->query($scope,'member',$store)->where('m.id',$member)->find()) AdminScope::denied();
        $selection=(new \app\common\validate\CheckoutInput())->selection($data+['store_id'=>$store]);
        $selection['store_id']=$store;
        if (!empty($selection['use_points'])) AdminScope::invalid('请由顾客在小程序确认积分抵扣');
        if (($data['quote_only'] ?? false)===true) {
            return $this->reply($request,$this->checkout->quote((string)$member,$selection,$data['request_id']));
        }
        $quote=AdminInput::text($data['quote_id'] ?? '',64,'试算编号',true);
        return $this->reply($request,$this->checkout->create((string)$member,$selection,$quote,CheckoutService::IN_STORE,$data['request_id'],$scope->user));
    }

    public function catalog(Request $request): Response
    {
        [, $store]=$this->context($request);
        $id=AdminInput::id($request->get('id'),true);
        if ($id) {
            $step=AdminInput::id($request->get('step'),true);
            if (!$step) return $this->reply($request,$this->catalog->detail($id,$store));
            $items=(string)$request->get('items','');
            $chosen=$items==='' ? [] : array_map(fn($item)=>AdminInput::id($item),explode(',',$items));
            $candidate=AdminInput::id($request->get('candidate'),true);
            return $this->reply($request,$this->catalog->step($id,$step,$chosen,$candidate ?: null,'','0',$store));
        }
        $projects=[];
        foreach (['face','body'] as $top) {
            foreach ($this->catalog->categories($top,$store)['categories'] as $category) array_push($projects,...$category['projects']);
        }
        return $this->reply($request,['projects'=>$projects]);
    }

    private function context(Request $request,array $data=[]): array
    {
        $scope=new AdminScope($request->middleware('admin'));
        $store=AdminInput::id($data['store_id'] ?? $request->get('store_id') ?? ($scope->user['store_ids'][0] ?? 0));
        $scope->store($store);
        return [$scope,$store];
    }

    private function reply(Request $request,array $data): Response
    {
        return ApiResponse::json($data,requestId:$request->middleware('validated_request_id'))->header(['Cache-Control'=>'no-store']);
    }
}

