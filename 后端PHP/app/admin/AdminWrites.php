<?php
declare(strict_types=1);

namespace app\admin;

use app\common\library\CheckoutReplay;
use app\common\library\MemberPhone;
use app\common\model\CatalogRead;
use think\facade\Db;

final class AdminWrites
{
    public function __construct(private AdminWorkspace $workspace, private MemberPhone $phone, private CheckoutReplay $replay) {}

    public function save(AdminScope $scope, string $resource, array $input): array
    {
        $scope->require($resource);
        $store = AdminInput::id($input['store_id'] ?? null, true);
        if ($store) $scope->store($store);
        $id = $resource === 'homepage' ? AdminInput::homeId($input['id'] ?? null) : AdminInput::id($input['id'] ?? null, true);
        if ($resource === 'homepage' && ((!$store && !$scope->boss()) || !isset($input['id']) || $input['id']==='')) AdminScope::denied();
        $data = $input['fields'] ?? null;
        if (!is_array($data) || array_is_list($data)) AdminScope::invalid('缺少表单字段');
        $definitions = $this->workspace->fields($scope, $resource, $store, '');
        if ($resource==='store' && $store && $id!==$store) AdminScope::denied();
        if ($store && isset(AdminWorkspace::TABLES[$resource]) && (!$id ||
            Db::name(AdminWorkspace::TABLES[$resource])->where(['id'=>$id,'store_id'=>$store])->count())) {
            $definitions=AdminCatalog::fields()[$resource];
        }
        if (!$definitions || array_diff_key($data, $definitions)) AdminScope::denied();
        $data = AdminInput::fields($data, $definitions);
        return $this->replay->once('admin:' . $scope->owner(), $input['request_id'],
            hash('sha256', serialize([$resource,$store,$id,$data])),
            fn()=>Db::transaction(fn()=>$this->persist($scope,$resource,$store,$id,$data,$input['request_id'])));
    }

    public function importMember(AdminScope $scope,int $store,array $row,string $request): array
    {
        return $this->persist($scope,'member',$store,0,AdminInput::fields($row,AdminCatalog::fields()['member']),$request);
    }

    /** 清除门店对顶部横幅或轮播屏的覆盖，恢复跟随总部默认。 */
    public function resetHomepage(AdminScope $scope, array $input): array
    {
        $scope->require('homepage');
        $store = AdminInput::id($input['store_id'] ?? null);
        $scope->store($store);
        $id = AdminInput::homeId($input['id'] ?? null);
        if ($id < 0) AdminScope::invalid('推荐位与门店团队不支持恢复总部默认');
        if ($id > 0 && !in_array($id, array_map('intval', array_column((new CatalogRead())->topCategories($store), 'id')), true)) {
            AdminScope::denied();
        }
        $request = $input['request_id'];
        return $this->replay->once('admin:' . $scope->owner(), $request,
            hash('sha256', serialize(['homepage-reset', $store, $id])),
            fn () => Db::transaction(function () use ($scope, $store, $id, $request) {
                $key = $id ? 'home_card_' . $id : 'home_banner';
                $row = Db::name('sys_config')->where(['store_id' => $store, 'config_key' => $key])->lock(true)->find();
                $before = $row ? json_decode($row['config_value'], true, 8, JSON_THROW_ON_ERROR) : [];
                if ($row) Db::name('sys_config')->where('id', (int) $row['id'])->delete();
                $scope->audit('reset', 'homepage', $key, $store, $before, [], $request);
                return ['id' => $id];
            }));
    }

    public function deleteProduct(AdminScope $scope, array $input): array
    {
        $scope->require('product');
        $id = AdminInput::id($input['id'] ?? null);
        $store = AdminInput::id($input['store_id'] ?? null, true);
        if ($store) $scope->store($store);
        elseif (!$scope->boss()) AdminScope::denied();
        $request = $input['request_id'];
        return $this->replay->once('admin:' . $scope->owner(), $request,
            hash('sha256', serialize(['product-delete', $store, $id])),
            fn () => Db::transaction(function () use ($scope, $store, $id, $request) {
                Db::name('product')->where('id', $id)->lock(true)->value('id');
                $product = $this->workspace->query($scope, 'product', $store)->where('m.id', $id)->find();
                if (!$product) AdminScope::denied();
                if (Db::name('step_product')->where('product_id', $id)->find()) {
                    AdminScope::invalid('该产品已关联工序，无法删除。可在产品状态中选择下架。');
                }
                $status = ['status' => AdminCatalog::PRODUCT_DELETED];
                $before = $product;
                if ($store && !(int) $product['store_id']) {
                    $override = $this->updateCatalogOverride($store, 'product', $id, $status);
                    $before = array_replace($before, $override);
                } else {
                    Db::name('product')->where('id', $id)->update($status);
                }
                $scope->audit('delete', 'product', (string) $id, $store, $before, array_replace($before, $status), $request);
                return ['id' => $id];
            }));
    }

    /** 推荐位(-1..-4)与团队槽(-5..-8)：槽位 JSON 定长 4，改选保留覆盖图。 */
    private function persistHomeSlot(AdminScope $scope, int $store, int $id, array $data, string $request): array
    {
        $team = $id <= -5;
        $index = $team ? -$id - 5 : -$id - 1;
        $key = $team ? 'home_team' : 'home_feature';
        $data = array_intersect_key($data, array_flip($team ? ['user_id','intro','image'] : ['product_id','image']));
        if (!$data) AdminScope::invalid('缺少表单字段');
        if (!$team && isset($data['product_id']) && $data['product_id']) {
            if (!Db::name('product')->where('id', $data['product_id'])->where('status', 1)->count()) {
                AdminScope::invalid('推荐产品须为产品列表中的上架产品');
            }
        }
        if ($team && isset($data['user_id']) && $data['user_id']) {
            $role = ['manager','front','beautician','beautician'][$index];
            $user = Db::name('sys_user')->where('id', $data['user_id'])->where('status', 1)->find();
            $eligible = $user && $user['role'] === $role && ((int)$user['store_id'] === $store
                || Db::name('sys_user_store')->where('user_id', $data['user_id'])->where('store_id', $store)->count() > 0);
            if (!$eligible) AdminScope::invalid('员工账号须为本店对应角色的在职账号');
        }
        $catalog = new CatalogRead();
        $before = $catalog->homeSlots($store, $key, 4);
        $after = $before;
        $after[$index] = array_replace($before[$index], $data);
        Db::execute('INSERT INTO sys_config (store_id,config_key,config_value) VALUES (?,?,JSON_ARRAY()) ON DUPLICATE KEY UPDATE id=id', [$store,$key]);
        Db::name('sys_config')->where(['store_id'=>$store,'config_key'=>$key])
            ->update(['config_value'=>json_encode($after,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $scope->audit('update','homepage',$key . '_' . ($index + 1),$store,$before[$index],$after[$index],$request);
        return ['id'=>$id];
    }

    private function persist(AdminScope $scope,string $resource,int $store,int $id,array $data,string $request): array
    {
        if ($resource === 'homepage') {
            if ($id > 0 && !in_array($id, array_map('intval',array_column((new CatalogRead())->topCategories($store),'id')),true)) {
                AdminScope::denied();
            }
            if (!$store && !$scope->boss()) AdminScope::denied();
            if ($id >= -8 && $id <= -1) {
                if (!$store) AdminScope::invalid('推荐位与门店团队请选择门店后配置');
                return $this->persistHomeSlot($scope, $store, $id, $data, $request);
            }
            if ($id < -8) AdminScope::denied();
            $data = array_intersect_key($data, array_flip(['name','image','video','subtitle']));
            if (!$data || (isset($data['image']) && $data['image']==='')) AdminScope::invalid('请填写首页名称或选择图片');
            $key = $id ? 'home_card_' . $id : 'home_banner';
            if (!$id && isset($data['name'])) {
                $data['title'] = $data['name'];
                unset($data['name']);
            }
            Db::execute('INSERT INTO sys_config (store_id,config_key,config_value) VALUES (?,?,JSON_OBJECT()) ON DUPLICATE KEY UPDATE id=id', [$store,$key]);
            $config = Db::name('sys_config')->where(['store_id'=>$store,'config_key'=>$key]);
            $before = json_decode((clone $config)->lock(true)->value('config_value'),true,8,JSON_THROW_ON_ERROR) ?? [];
            $after = array_replace($before,$data);
            $config->update(['config_value'=>json_encode($after,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $scope->audit('update','homepage',$key,$store,$before,$after,$request);
            return ['id'=>$id];
        }
        if ($resource === 'settings') return $this->settings($scope,$store,$data,$request);
        $table = AdminWorkspace::TABLES[$resource] ?? match($resource) {
            'store'=>'sys_store','staff'=>'sys_user','member'=>'member','goods'=>'point_goods',default=>AdminScope::denied(),
        };
        if ($id && in_array($resource, ['staff', 'product'], true)) Db::name($table)->where('id', $id)->lock(true)->value('id');
        $old = $id ? $this->workspace->query($scope,$resource,$store)->where('m.id',$id)->find() : null;
        if ($id && !$old) AdminScope::denied();
        if (isset(AdminWorkspace::TABLES[$resource]) && $store && $old && !(int)$old['store_id']) {
            if ($resource==='project' && (int)$old['top']===2) $data['need_scan']=0;
            if ($resource==='steps' && isset($data['step_no']) && !$data['step_no']) AdminScope::invalid('工序序号从 1 开始');
            if ($resource==='step-product' && !empty($data['is_default'])) {
                $this->clearDefaults($store,(int)$old['step_id'],$id);
            }
            $before = $this->updateCatalogOverride($store, $resource, $id, $data);
            $scope->audit('override',$resource,(string)$id,$store,$before,array_replace($before,$data),$request);
            return ['id'=>$id];
        }

        $grants = null;
        if ($resource === 'staff') {
            [$data,$grants] = $this->staff($scope,$old,$data,$store);
        }
        if ($resource === 'member') {
            if (!$scope->boss() && !$store) AdminScope::denied();
            $data = $this->member($scope,$old,$data,$store);
        }
        if ($resource === 'goods') {
            if (!$store && !$old) AdminScope::invalid('请先选择领取门店');
            $data['store_id'] = $old['store_id'] ?? $store;
            if ((int)($data['points_need'] ?? $old['points_need'] ?? 0) <= 0) AdminScope::invalid('兑换积分必须大于零');
        }
        if (isset(AdminWorkspace::TABLES[$resource])) {
            if ($resource === 'product' && !$id) $data['product_code'] ??= 'prod-' . bin2hex(random_bytes(12));
            if ($resource === 'steps' && !$id) $data = $this->newStep($store, $data);
            $data = $this->catalog($resource,$old,$data,$store);
            $data['store_id']=$store;
        }
        $required = match($resource){
            'store'=>['store_code','name'],'staff'=>['username','name','role','password_hash'],
            'member'=>['name','member_no'],'goods'=>['name','points_need'],
            'category'=>['category_code','name','top'],'project'=>['project_code','name','category_id'],
            'steps'=>['project_id','name','step_no'],'product'=>['product_code','name','unit_price'],
            'step-product'=>['step_id','product_id','project_id'],'recommend'=>['step_id','product_id','rule_type','match_key'],
            'script'=>['tpl_type','match_key','content'],default=>[],
        };
        if (!$id && array_diff($required,array_keys($data))) AdminScope::invalid('请填写必填字段');
        if ($resource === 'step-product' && !empty($data['is_default'])) {
            $step = $data['step_id'] ?? $old['step_id'];
            $this->clearDefaults($store,(int)$step,$id);
        }
        if ($id) {
            if ($data) Db::name($table)->where('id',$id)->update($data);
        } else {
            $id = (int)Db::name($table)->insertGetId($data);
        }
        if ($grants !== null) {
            Db::name('sys_user_store')->where('user_id',$id)->delete();
            if ($grants) Db::name('sys_user_store')->insertAll(array_map(fn($s)=>['user_id'=>$id,'store_id'=>$s],$grants));
            $data['store_ids'] = $grants;
        }
        $auditStore = $store ?: (int)($data['store_id'] ?? $old['store_id'] ?? ($resource==='store' ? $id : 0));
        $scope->audit($old?'update':'create',$resource,(string)$id,$auditStore,$old,$data,$request);
        return ['id'=>$id];
    }

    private function newStep(int $store, array $data): array
    {
        if (empty($data['project_id'])) AdminScope::invalid('请选择所属护理项目');
        $project = Db::name('project')->whereIn('store_id', [0, $store])->where('id', $data['project_id'])->lock(true)->find();
        if (!$project) AdminScope::denied();
        $steps = Db::name('project_step')->where('project_id', $project['id'])->whereIn('store_id', [0, $store])->select()->toArray();
        $data['step_no'] ??= 1 + max([0, ...array_column($steps, 'step_no')]);
        if (!isset($data['sort']) && $steps) {
            $catalog = new \app\common\model\CatalogRead();
            $local = $catalog->overrides($store, 'steps', array_column($steps, 'id'));
            $sort = max(array_map(fn ($step) => $local[$step['id']]['sort'] ?? $step['sort'], $steps));
            $data['sort'] = min(999999, $sort + 10);
        }
        return $data;
    }

    private function updateCatalogOverride(int $store, string $resource, int $id, array $data): array
    {
        $where = ['store_id' => $store, 'resource' => $resource, 'record_id' => $id];
        $fields = Db::name('store_catalog_override')->where($where)->lock(true)->value('fields');
        $before = $fields ? json_decode($fields, true, 16, JSON_THROW_ON_ERROR) : [];
        Db::execute('INSERT INTO store_catalog_override (store_id,resource,record_id,fields) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE fields=VALUES(fields)',
            [$store, $resource, $id, json_encode(array_replace($before, $data), JSON_THROW_ON_ERROR)]);
        return $before;
    }

    private function staff(AdminScope $scope,?array $old,array $data,int $selected): array
    {
        if (!$scope->boss() && !$scope->manager()) AdminScope::denied();
        if ($scope->manager() && $old && $selected && (int)$old['store_id']!==$selected) AdminScope::denied();
        $data['role'] ??= $old['role'] ?? 'beautician';
        if ($old && ((int)$old['id']===$scope->owner() || $old['role']==='boss')
            && ($data['role']!==$old['role'] || (isset($data['status']) && $data['status']===0))) {
            AdminScope::invalid('此账号不能停用或更改角色');
        }
        if ($data['role']==='boss') {
            $data['store_id']=null;
            $grants=[];
        } else {
            $home=(int)($data['store_id'] ?? $old['store_id'] ?? $selected);
            $scope->store($home);
            $data['store_id']=$home;
            $grants=$data['store_ids'] ?? ($old ? array_map('intval',Db::name('sys_user_store')->where('user_id',$old['id'])->column('store_id')) : []);
            $grants=array_values(array_unique([$home,...$grants]));
            foreach ($grants as $id) $scope->store($id);
        }
        if (!empty($data['password'])) $data['password_hash']=password_hash($data['password'],PASSWORD_BCRYPT);
        unset($data['password'],$data['store_ids']);
        return [$data,$grants];
    }

    private function member(AdminScope $scope,?array $old,array $data,int $store): array
    {
        if (!$old) $data['member_no']='MB' . strtoupper(bin2hex(random_bytes(9)));
        if (!empty($data['phone'])) {
            if ($old && $old['phone'] && !$scope->boss() && !$scope->manager()) AdminScope::denied();
            $data['phone_hash']=hex2bin($this->phone->digest('phone-lookup',$data['phone']));
            $data['phone']=$this->phone->encrypt($data['phone']);
        } else unset($data['phone']);
        if (array_key_exists('beautician_id',$data)) {
            $id=$data['beautician_id'];
            if ($id) {
                $staff=Db::name('sys_user')->where(['id'=>$id,'role'=>'beautician','status'=>1])->find();
                if (!$staff || (!$scope->boss() && !in_array((int)$staff['store_id'],$scope->user['store_ids'],true))) AdminScope::denied();
                if ($store && !Db::name('sys_user_store')->where(['user_id'=>$id,'store_id'=>$store])->find()) AdminScope::denied();
            }
            $data['beautician_id']=$id ?: null;
        }
        return $data;
    }

    private function clearDefaults(int $store,int $step,int $id): void
    {
        Db::name('project_step')->where('id',$step)->lock(true)->find();
        Db::name('step_product')->where(['step_id'=>$step,'store_id'=>$store])->where('id','<>',$id)->update(['is_default'=>0]);
        if (!$store) return;
        $shared=Db::name('step_product')->where(['step_id'=>$step,'store_id'=>0])->where('id','<>',$id)->column('id');
        foreach ($shared as $other) {
            Db::execute("INSERT INTO store_catalog_override (store_id,resource,record_id,fields) VALUES (?,'step-product',?,JSON_OBJECT('is_default',0))
                ON DUPLICATE KEY UPDATE fields=JSON_SET(fields,'$.is_default',0)",[$store,$other]);
        }
    }

    private function catalog(string $resource,?array $old,array $data,int $store): array
    {
        $effective=$data+($old ?? []);
        foreach (['project_id'=>'project','step_id'=>'project_step'] as $key=>$table) {
            if (!empty($effective[$key]) && !Db::name($table)->whereIn('store_id',[0,$store])->where('id',$effective[$key])->count()) AdminScope::denied();
        }
        if (!empty($effective['product_id'])) {
            $product = Db::name('product')->whereIn('store_id', [0, $store])->where('id', $effective['product_id'])->lock(true)->find();
            if (!$product || (int) $product['status'] === AdminCatalog::PRODUCT_DELETED) AdminScope::denied();
            if ($store) {
                $fields = Db::name('store_catalog_override')->where(['store_id' => $store, 'resource' => 'product', 'record_id' => $product['id']])
                    ->lock(true)->value('fields');
                $override = $fields ? json_decode($fields, true, 16, JSON_THROW_ON_ERROR) : [];
                if (($override['status'] ?? null) === AdminCatalog::PRODUCT_DELETED) AdminScope::denied();
            }
        }
        if ($resource==='steps' && isset($effective['project_id'],$effective['step_no'])) {
            $taken=Db::name('project_step')->whereIn('store_id',[0,$store])->where('project_id',$effective['project_id'])
                ->where('step_no',$effective['step_no'])->where('id','<>',$old['id'] ?? 0)->count();
            if ($taken) AdminScope::invalid('该项目已有相同工序序号');
        }
        if ($resource==='step-product' && !$old && isset($data['step_id'],$data['product_id']) &&
            Db::name('step_product')->whereIn('store_id',[0,$store])->where(['step_id'=>$data['step_id'],'product_id'=>$data['product_id']])->count()) {
            AdminScope::invalid('该工序已关联此产品，请编辑现有步骤产品');
        }
        if ($resource==='category') {
            if ($store && empty($effective['parent_id'])) AdminScope::invalid('请选择上级分类，面部和身体板块可在列表直接编辑');
            $parent=(int)($effective['parent_id'] ?? 0);
            $data['parent_id']=$parent ?: null;
            if ($parent) {
                $root=Db::name('category')->whereIn('store_id',[0,$store])->where('id',$parent)->whereNull('parent_id')->find();
                if (!$root || ($old && (int)$old['id']===$parent)) AdminScope::invalid('请选择有效的一级分类');
                if ($old && Db::name('category')->where('parent_id',$old['id'])->count()) AdminScope::invalid('有子分类的一级分类不能降级');
                $data['top']=$root['top'];
            }
            if ($old && ((int)$old['top']!==(int)($data['top'] ?? $old['top']))) AdminScope::invalid('请保留已有分类的护理板块');
        }
        if ($resource==='project') {
            $category=Db::name('category')->whereIn('store_id',[0,$store])->where('id',$effective['category_id'] ?? 0)->whereNotNull('parent_id')->find();
            if (!$category) AdminScope::invalid('请选择二级分类');
            $data['top']=$category['top'];
            if ((int)$data['top']===2) $data['need_scan']=0;
        }
        if ($resource==='steps') {
            if ((int)($effective['step_no'] ?? 0)<1) AdminScope::invalid('工序序号从 1 开始');
            if ($old && (int)$effective['project_id']!==(int)$old['project_id']) AdminScope::invalid('已有工序须保留原项目');
        }
        if ($resource==='step-product') {
            $project=Db::name('project_step')->where('id',$effective['step_id'] ?? 0)->value('project_id');
            if (!$project || empty($effective['product_id'])) AdminScope::invalid('请选择工序和产品');
            if ($old && ((int)$effective['step_id']!==(int)$old['step_id'] || (int)$effective['product_id']!==(int)$old['product_id'])) {
                AdminScope::invalid('更换步骤产品时请新建关联，再下架原关联');
            }
            $data['project_id']=$project;
        }
        if ($resource==='recommend') {
            $keys=(int)($effective['rule_type'] ?? 0)===1 ? ['dry','oily','normal','mixed'] : ['acne','pore','spot','redness','blackhead','dull'];
            if (!in_array($effective['match_key'] ?? '',$keys,true)) AdminScope::invalid('匹配键与规则类型不符');
            if (!Db::name('step_product')->whereIn('store_id',[0,$store])->where(['step_id'=>$effective['step_id'] ?? 0,'product_id'=>$effective['product_id'] ?? 0])->find()) {
                AdminScope::invalid('请先将产品关联到指定工序');
            }
        }
        if ($old && $resource==='script') $data['version']=(int)$old['version']+1;
        return $data;
    }

    private function settings(AdminScope $scope,int $store,array $data,string $request): array
    {
        if (!$store && !$scope->boss()) AdminScope::denied();
        if ($store) unset($data['birthday_coupon_amount']);
        elseif (isset($data['birthday_coupon_amount'])) {
            $data['birthday_coupon_amount']=AdminInput::integer($data['birthday_coupon_amount'],1,500,'生日优惠券面额');
        }
        foreach (['card_price_face_5','card_price_face_10','card_price_body_5','card_price_body_10'] as $key) {
            if (isset($data[$key])) $data[$key]=AdminInput::integer($data[$key],1,20000,'次卡套餐价格');
        }
        $before=$this->workspace->settings($store);
        if (!empty($data['card_project']) && !Db::name('project')->whereIn('store_id',[0,$store])->where('id',$data['card_project'])->count()) {
            AdminScope::invalid('请选择本店可用项目');
        }
        if (isset($data['points_per_yuan']) && $data['points_per_yuan']===0) AdminScope::invalid('抵 1 元所需积分须大于零');
        $banner=array_intersect_key($data,array_flip(['banner_title','banner_subtitle','banner_image','banner_video']));
        if ($banner) {
            $existing=Db::name('sys_config')->where(['store_id'=>$store,'config_key'=>'home_banner'])->lock(true)->value('config_value');
            $data['home_banner']=$existing ? json_decode($existing,true,8,JSON_THROW_ON_ERROR) : [];
            foreach ($banner as $field=>$value) $data['home_banner'][substr($field,7)]=$value;
            $data=array_diff_key($data,$banner);
        }
        foreach ($data as $key=>$value) {
            if (in_array($key,['point_mall_enabled','show_duration','gift_first','ai_daily_cache'],true)) $value=(bool)$value;
            Db::execute('INSERT INTO sys_config (store_id,config_key,config_value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE config_value=VALUES(config_value)',
                [$store,$key,json_encode($value,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }
        $scope->audit('update','settings',(string)$store,$store,$before,$data,$request);
        return ['id'=>$store];
    }
}

