<?php
declare(strict_types=1);

namespace app\admin;

use app\common\http\ApiError;
use app\common\library\MemberPhone;
use app\common\model\CatalogRead;
use app\common\service\HomeService;
use think\db\Query;
use think\facade\Db;

final class AdminWorkspace
{
    public const TABLES = [
        'category'=>'category','project'=>'project','steps'=>'project_step','product'=>'product',
        'step-product'=>'step_product','recommend'=>'recommend_rule','script'=>'script_template',
    ];
    public const OVERRIDES = [
        'category'=>['name','cover_img','description','sort','status'],
        'project'=>['name','cover_img','intro','duration_total','cycle_days','need_scan','sort','status'],
        'steps'=>['name','description','show_duration','step_no','sort','status'],
        'product'=>['name','image','unit_price','duration_min','skin_types','efficacy','point_exchange','points_need','status'],
        'step-product'=>['price_override','duration_override','is_default','sort','status'],
        'recommend'=>['weight','status'], 'script'=>['title','content','images','priority','status'],
    ];
    private const SETTINGS = [
        'brand_name'=>'糖块美学','show_duration'=>true,'point_mall_enabled'=>false,'gift_first'=>true,
        'card_times'=>0,'card_days'=>0,'card_project'=>0,'cycle_days'=>0,'points_earn_rate'=>1,'points_per_yuan'=>100,'points_discount_pct'=>50,
        'cycle_lead_days'=>2,'low_card_threshold'=>2,'ai_month_limit'=>3000,'ai_daily_limit'=>10,'ai_daily_cache'=>true,
        'birthday_coupon_amount'=>80,
        'card_price_face_5'=>1050,'card_price_face_10'=>1980,
        'card_price_body_5'=>480,'card_price_body_10'=>900,
        'member_benefit_text'=>'会员权益说明：1. 储值余额与赠送余额可在适用门店抵扣护理消费，扣减顺序按门店设置执行。2. 次卡按次核销，每次到店护理扣 1 次，面部/身体类别限对应护理项目，有效期内未用完次数到期作废。3. 积分按消费赠分累积，可在积分商城兑换或按门店设置抵扣订单金额，与优惠券互斥。4. 生日窗口内系统自动发放生日优惠券一张，有效期至生日当天 24 点。5. 卡项与券限本人使用，适用门店以卡包展示为准；如有疑问请联系归属门店。',
    ];

    public function __construct(private MemberPhone $phone) {}

    public function session(AdminScope $scope): array
    {
        $stores = Db::name('sys_store')->field('id,name,status')->order('sort,id');
        if (!$scope->boss()) $scope->filter($stores, 'id');
        $allowed = array_filter(AdminCatalog::PAGES, fn ($page) => $scope->can($page[1]));
        return [
            'user'=>array_intersect_key($scope->user, array_flip(['id','name','username','role'])),
            'csrf'=>$scope->user['csrf'], 'stores'=>$stores->select()->toArray(),
            'menu'=>array_filter(array_map(fn(array $keys)=>array_values(array_intersect($keys, array_keys($allowed))), AdminCatalog::MENUS)),
            'pages'=>$allowed, 'api'=>AdminCatalog::API,
        ];
    }

    public function listing(AdminScope $scope, string $resource, array $params, bool $web = false): array
    {
        $scope->require($resource);
        $store = AdminInput::id($params['store_id'] ?? null, true);
        if ($store) $scope->store($store);
        if ($resource === 'homepage') {
            if (!$store && !$scope->boss()) AdminScope::invalid('请选择门店后再查看首页配置');
            return $this->homepageListing($store);
        }
        $sub = (string) ($params['view'] ?? '');
        if ($sub === 'refund' && !$scope->boss() && !$scope->manager()) AdminScope::denied();
        $search = AdminInput::text($params['q'] ?? '', 80, '搜索内容');
        $page = AdminInput::integer($params['page'] ?? 1, 1, 100000, '页码');
        $id = AdminInput::id($params['id'] ?? null, true);
        $definitions = $this->fields($scope, $resource, $store, $sub);
        if ($resource === 'settings') return $this->metadata($scope,$definitions,$store) + ['record'=>$this->settings($store)];
        if (in_array($resource,['daily','report'],true)) {
            return ['report'=>$this->report($scope,$store,$resource,$params)];
        }
        $query = $web && $resource === 'staff' && $scope->manager()
            ? $this->staffQuery($scope, $store, webView: true)
            : $this->query($scope, $resource, $store, $sub);
        if ($web && $resource === 'goods') $query->order('m.store_id,m.sort,m.id');
        $catalogView = $web && in_array($resource, ['category', 'project', 'steps', 'step-product'], true);
        $byProject = $web && in_array($resource, ['steps', 'step-product'], true);
        if ($catalogView) $this->configureCatalogList($query, $resource, $store, $search);
        if ($id) {
            $row = $query->where('m.id', $id)->find();
            if (!$row) AdminScope::denied();
            $row = $this->present($scope,$resource,$row,$store);
            if ($this->showsDisplayId($resource,$sub)) $row = $this->withDisplayIds([$row])[0];
            if ($byProject) $row = $this->withStepNumbers([$row], $resource, $store)[0];
            if ($resource === 'staff' && $row['role'] === 'boss') unset($definitions['role']);
            if ($resource === 'staff' && !empty($row['read_only'])) $definitions = [];
            if (isset(self::TABLES[$resource]) && $store && (int)$row['store_id']===$store) {
                $definitions=AdminCatalog::fields()[$resource];
                if ($resource==='steps') unset($definitions['project_id']);
                if ($resource==='step-product') unset($definitions['step_id'],$definitions['product_id']);
            }
            if ($resource === 'order') {
                $row['items'] = Db::name('order_item')->where('order_id',$id)->field('step_no,step_name,product_name,amount')
                    ->order('step_no')->select()->toArray();
            }
            return $this->metadata($scope,$definitions,$store) + ['record'=>$row,'actions'=>$this->actions($scope,$resource,$row)];
        }
        if (!$catalogView && $search !== '') $this->search($query,$resource,$search,$store);
        if ($byProject) {
            $project = AdminInput::id($params['project_id'] ?? null, true);
            if ($project) $query->where('m.project_id', $project);
        }
        if ($resource==='consume' && $sub==='today') $query->where('m.verified_at','>=',date('Y-m-d').' 00:00:00');
        if ($resource==='reminder' && $sub==='pending') $query->where('m.status',0)->order('m.ref_date,m.id');
        $total = ($resource==='consume' && $sub==='today') ? (clone $query)->count() : null;
        $member = AdminInput::id($params['member_id'] ?? null,true);
        if ($member && in_array($resource,['cards','consume','point-ledger','scan','order','exchange'],true)) {
            $query->where($resource === 'point-ledger' ? 'a.member_id' : 'm.member_id',$member);
        }
        $rows = $query->order('m.id','desc')->limit(($page-1)*20,21)->select()->toArray();
        $items = [];
        foreach (array_slice($rows,0,20) as $row) {
            $row = $this->present($scope,$resource,$row,$store);
            $row['actions'] = $this->actions($scope,$resource,$row);
            $items[] = $row;
        }
        if ($this->showsDisplayId($resource,$sub)) $items = $this->withDisplayIds($items);
        $result = [
            'rows'=>$byProject ? $this->withStepNumbers($items, $resource, $store) : $items,
            'total'=>$total,'page'=>$page,'has_more'=>count($rows)>20,'columns'=>$this->columns($resource, $web, $sub),
            'can_create'=>(bool)$definitions && !($resource==='store' && $store),
            'can_edit'=>(bool)$definitions,
        ];
        if ($byProject) $result['projects'] = $this->reference($scope, 'project', $store);
        return $result;
    }

    private function configureCatalogList(Query $query, string $resource, int $store, string $search): void
    {
        $column = $resource === 'step-product' ? 'sort' : 'name';
        $rowValue = $this->catalogField($query, $store, $resource, 'm', 'row_config', $column);
        $sort = $this->catalogValue($store, 'm.sort', 'row_config', 'sort', true);
        $searchFields = [$rowValue];
        if ($resource === 'category' || $resource === 'project') {
            $categoryId = $resource === 'category' ? 'm.parent_id' : 'm.category_id';
            $query->leftJoin('category c', "c.id=$categoryId");
            $category = $this->catalogField($query, $store, 'category', 'c', 'category_config', 'name');
            $query->fieldRaw("$category AS category_name")->orderRaw("m.top,$categoryId,$sort,m.id");
            $searchFields[] = $category;
        } else {
            $query->join('project p', 'p.id=m.project_id');
            $project = $this->catalogField($query, $store, 'project', 'p', 'project_config', 'name');
            $query->fieldRaw("$project AS project_name");
            $searchFields[] = $project;
            if ($resource === 'steps') {
                $stepNo = $this->catalogValue($store, 'm.step_no', 'row_config', 'step_no', true);
                $query->orderRaw("$project,m.project_id,$sort,$stepNo,m.id");
            } else {
                $query->join('project_step s', 's.id=m.step_id')->join('product d', 'd.id=m.product_id');
                $step = $this->catalogField($query, $store, 'steps', 's', 'step_config', 'name');
                $product = $this->catalogField($query, $store, 'product', 'd', 'product_config', 'name');
                $stepSort = $this->catalogValue($store, 's.sort', 'step_config', 'sort', true);
                $stepNo = $this->catalogValue($store, 's.step_no', 'step_config', 'step_no', true);
                $query->fieldRaw("$step AS step_name,$product AS product_name")
                    ->orderRaw("$project,m.project_id,$stepSort,$stepNo,m.step_id,$sort,m.id");
                $searchFields = [$project, $step, $product];
            }
        }
        if ($search !== '') {
            $conditions = array_map(fn ($field) => "$field LIKE ?", $searchFields);
            $query->whereRaw('(' . implode(' OR ', $conditions) . ')', array_fill(0, count($conditions), '%' . $search . '%'));
        }
    }

    private function catalogField(Query $query, int $store, string $resource, string $table, string $override, string $column): string
    {
        if ($store) {
            $query->leftJoin("store_catalog_override $override",
                "$override.record_id=$table.id AND $override.store_id=$store AND $override.resource='$resource'");
        }
        return $this->catalogValue($store, "$table.$column", $override, $column);
    }

    private function catalogValue(int $store, string $base, string $override, string $key, bool $numeric = false): string
    {
        if (!$store) return $base;
        $value = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($override.fields, '$.$key')), 'null')";
        if ($numeric) $value = "CAST($value AS SIGNED)";
        return "COALESCE($value, $base)";
    }

    private function withStepNumbers(array $rows, string $resource, int $store): array
    {
        $catalog = new CatalogRead();
        $numbers = [];
        foreach ($catalog->publishedStepsByProject(array_unique(array_column($rows, 'project_id')), $store) as $steps) {
            $numbers += array_column($steps, 'step_no', 'id');
        }
        $key = $resource === 'steps' ? 'id' : 'step_id';
        foreach ($rows as &$row) $row['customer_step_no'] = $numbers[$row[$key]] ?? null;
        unset($row);
        return $rows;
    }

    public function query(AdminScope $scope, string $resource, int $store = 0, string $sub = ''): Query
    {
        if ($resource === 'product') return $this->products($store)->field('m.*');
        if (isset(self::TABLES[$resource])) return Db::name(self::TABLES[$resource])->alias('m')->whereIn('m.store_id',[0,$store])->field('m.*');
        return match ($resource) {
            'store' => $scope->filter(Db::name('sys_store')->alias('m')->field('m.*'), 'm.id', $store),
            'staff' => $this->staffQuery($scope, $store),
            'member' => $scope->members(Db::name('member')->alias('m')->leftJoin('member_profile mp','mp.member_id=m.id')
                ->field('m.id,m.member_no,mp.display_id,m.name,m.gender,m.birthday,m.store_id,m.beautician_id,m.total_amount,m.visit_count,m.last_visit_at,m.source,m.remark,m.status,m.created_at,m.phone')),
            'cards' => $this->cardQuery($scope,$store),
            'consume' => $this->transactionQuery($scope,'consume_log',$store,'m.id,m.store_id,m.member_id,m.order_id,m.consume_type,m.times,m.amount,m.points,m.verified_at,m.beautician_id,m.operator_id,o.project_name,mc.top as card_top,u.name as operator_name,beauty.name as beautician_name')
                ->leftJoin('order o','o.id=m.order_id')->leftJoin('member_card mc','mc.id=m.card_id')->leftJoin('sys_user beauty','beauty.id=m.beautician_id')->leftJoin('sys_user u','u.id=m.operator_id'),
            'scan' => $this->transactionQuery($scope,'face_scan',$store,'m.id,m.store_id,m.member_id,m.project_id,m.skin_type,m.issue_json,m.metrics_json,m.script_snapshot,m.created_at,m.status'),
            'point-ledger' => $scope->filter(Db::name('point_log')->alias('m')->join('point_account a','a.id=m.account_id')
                ->join('member c','c.id=a.member_id')->field('m.id,a.member_id,c.name as member_name,m.store_id,m.change_type,m.points_delta,m.balance_after,m.remark,m.created_at'),'m.store_id',$store),
            'order' => $this->orderQuery($scope,$store,$sub),
            'reminder' => $this->reminderQuery($scope,$store,$sub),
            'goods' => $scope->filter(Db::name('point_goods')->alias('m')->field('m.*'),'m.store_id',$store),
            'exchange' => $this->transactionQuery($scope,'point_exchange',$store,'m.id,m.exchange_no,m.store_id,m.member_id,m.goods_name,m.points_used,m.status,m.created_at,m.redeemed_at'),
            'log' => $scope->filter(Db::name('sys_operation_log')->alias('m')->leftJoin('sys_user u','u.id=m.user_id')
                ->field('m.id,m.store_id,u.name as operator_name,m.role,m.action,m.target_type,m.target_id,m.before_json,m.after_json,m.created_at')
                ->where('m.created_at','>=',date('Y-m-d H:i:s',strtotime('-180 days'))),'m.store_id',$store),
            default => AdminScope::denied(),
        };
    }

    private function products(int $store): Query
    {
        $query = Db::name('product')->alias('m')->whereIn('m.store_id', [0, $store])->where('m.status', '<>', AdminCatalog::PRODUCT_DELETED);
        if ($store) {
            $query->whereNotExists(fn (Query $local) => $local->name('store_catalog_override')->alias('removed')
                ->whereColumn('removed.record_id', 'm.id')->where(['removed.store_id' => $store, 'removed.resource' => 'product'])
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(removed.fields, '$.status')) = ?", [(string) AdminCatalog::PRODUCT_DELETED]));
        }
        return $query;
    }

    private function staffQuery(AdminScope $scope, int $store, bool $webView = false): Query
    {
        $query = Db::name('sys_user')->alias('u')
            ->field('u.id,u.username,u.name,u.role,u.store_id,u.status,u.last_login_at,u.created_at');
        if ($webView) return Db::table($scope->visibleStaff($query, $store)->buildSql() . ' m');
        $scope->staff($query);
        if ($store && $scope->manager()) $query->where('u.store_id',$store);
        // 使用子查询保留列表统一的 m.id 别名。
        $from = $query->buildSql();
        $result = Db::table($from . ' m');
        if ($store) $result->whereExists(fn(Query $q)=>$q->name('sys_user_store')->whereColumn('user_id','m.id')->where('store_id',$store));
        return $result;
    }

    private function cardQuery(AdminScope $scope,int $store): Query
    {
        $query = Db::name('member_card')->alias('m')->join('member c','c.id=m.member_id')
            ->field('m.*,c.name as member_name');
        if ($scope->boss() && !$store) return $query;
        $ids = $store ? [$store] : $scope->user['store_ids'];
        if (!$ids) return $query->whereRaw('1=0');
        return $query->where(function(Query $q) use ($ids) {
            $q->whereNull('m.store_scope')->whereOr('m.store_scope','');
            foreach ($ids as $id) $q->whereOrRaw('FIND_IN_SET(?,m.store_scope)>0',[$id]);
        });
    }

    private function transactionQuery(AdminScope $scope,string $table,int $store,string $fields): Query
    {
        $query = $scope->filter(Db::name($table)->alias('m')->join('member c','c.id=m.member_id')
            ->field($fields . ',c.name as member_name'),'m.store_id',$store);
        if ($scope->beautician()) {
            if ($table === 'consume_log') return $query->where('m.beautician_id',$scope->owner());
            $scope->members($query,'c.id','c.beautician_id');
        }
        return $query;
    }

    private function orderQuery(AdminScope $scope,int $store,string $sub): Query
    {
        $query = $this->transactionQuery($scope,'order',$store,
            'm.id,m.order_no,m.store_id,m.member_id,m.project_id,m.project_name,m.status,m.total_amount,m.discount_amount,m.pay_amount,m.card_amount,m.wechat_amount,m.card_id,m.points_used,m.pay_type,m.requested_pay_type,m.verify_status,m.created_at,m.pay_at,m.settle_at,COALESCE(pl.is_simulated,0) as payment_simulated');
        $query->leftJoin('pay_log pl','pl.order_id=m.id AND pl.action_type=1');
        $query->leftJoin('member_profile mp','mp.member_id=m.member_id');
        if ($sub === 'today') $query->where('m.created_at','>=',date('Y-m-d').' 00:00:00');
        if ($sub === 'refund') $query->whereIn('m.status',[1,4,5]);
        if ($sub === 'settlement') $query->where('m.requested_pay_type',4);
        if ($sub === 'pending-visit') {
            $query->where(function (Query $pending) {
                $pending->where('m.status', 1)->whereOr(function (Query $offline) {
                    $offline->where('m.status', 0)->whereIn('m.requested_pay_type', [2, 3, 4]);
                });
            });
        }
        return $query;
    }

    private function reminderQuery(AdminScope $scope,int $store,string $sub): Query
    {
        $query = $this->transactionQuery($scope,'reminder',$store,'m.id,m.store_id,m.member_id,m.type,m.ref_date,m.content,m.owner_id,m.status,m.done_at,m.notified_at,m.result_note,u.name as owner_name')
            ->leftJoin('sys_user u','u.id=m.owner_id')->leftJoin('member_profile mp','mp.member_id=m.member_id');
        if ($scope->beautician()) $query->where('m.owner_id',$scope->owner());
        $type = ['visit'=>1,'birthday'=>2,'low-card'=>3,'appointment'=>4][$sub] ?? null;
        if ($type) $query->where('m.type',$type);
        return $query;
    }

    private function search(Query $query,string $resource,string $search,int $store): void
    {
        $columns = match($resource) {
            'store'=>['m.name','m.store_code'],'staff'=>['m.name','m.username'],
            'category','project','steps','product','goods'=>['m.name'],
            'script'=>['m.title','m.match_key'],'recommend'=>['m.match_key'],
            'member'=>['m.name','m.member_no','mp.display_id'],'cards'=>['m.card_no','c.name'],
            'order'=>['m.order_no','m.project_name','c.name','c.member_no','mp.display_id'],'exchange'=>['m.exchange_no','m.goods_name','c.name'],
            'reminder'=>['c.name','c.member_no','mp.display_id','m.content'],'scan','consume'=>['c.name'],'point-ledger'=>['c.name','m.remark'],
            'log'=>['m.action','m.target_id'], default=>[],
        };
        if (!$columns) return;
        $query->where(function(Query $q) use ($resource,$columns,$search,$store) {
            if ($resource==='member') {
                $cards=Db::name('member_card')->where('card_no',$search);
                if ($store) $cards->whereRaw("(store_scope IS NULL OR store_scope='' OR FIND_IN_SET(?,store_scope)>0)",[$store]);
                $match=$cards->value('member_id');
                if ($match) $q->where('m.id',$match);
            }
            if ($store && isset(self::TABLES[$resource])) {
                $overrides=Db::name('store_catalog_override')->where(['store_id'=>$store,'resource'=>$resource])
                    ->whereRaw("(JSON_UNQUOTE(JSON_EXTRACT(fields, '$.name')) LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(fields, '$.title')) LIKE ?)",['%'.$search.'%','%'.$search.'%'])
                    ->column('record_id');
                if ($overrides) $q->whereIn('m.id',$overrides);
            }
            foreach ($columns as $column) $q->whereLike($column, '%' . $search . '%', 'OR');
            if ($resource==='member' && preg_match('/\A1[3-9]\d{9}\z/',$search) && config('customer.phone_key')) {
                foreach (['phone-lookup','preview-phone-lookup'] as $purpose) {
                    $q->whereOr('m.phone_hash',hex2bin($this->phone->digest($purpose,$search)));
                }
            }
            if (in_array($resource,['order','reminder'],true)) {
                if (preg_match('/\A1[3-9]\d{9}\z/',$search) && config('customer.phone_key')) {
                    foreach (['phone-lookup','preview-phone-lookup'] as $purpose) {
                        $q->whereOr('c.phone_hash',hex2bin($this->phone->digest($purpose,$search)));
                    }
                }
                $maskedIds = $this->memberIdsByMaskedPhone($search);
                if ($maskedIds) $q->whereOr('m.member_id','in',$maskedIds);
            }
        });
    }

    private function present(AdminScope $scope,string $resource,array $row,int $store): array
    {
        if (isset(self::TABLES[$resource]) && $store) {
            $fields = Db::name('store_catalog_override')->where(['store_id'=>$store,'resource'=>$resource,'record_id'=>$row['id']])->value('fields');
            if ($fields) $row = array_replace($row,json_decode($fields,true,16,JSON_THROW_ON_ERROR));
        }
        if ($resource === 'staff') {
            $row['store_ids'] = array_map('intval',Db::name('sys_user_store')->where('user_id',$row['id'])->column('store_id'));
            if ($scope->manager()) {
                $home = (int)$row['store_id'];
                $allowed = $scope->user['store_ids'];
                $row['read_only'] = !in_array($home, $allowed, true) || array_diff($row['store_ids'], $allowed)
                    || ($store && ($home !== $store || !in_array($store, $row['store_ids'], true)));
                if (!in_array($home, $allowed, true)) $row['store_id'] = null;
                $row['store_ids'] = array_values(array_intersect($row['store_ids'], $store ? [$store] : $allowed));
            }
        }
        if ($resource === 'consume') {
            $row['project_name'] = $row['project_name'] ?: ([1=>'面部护理',2=>'身体护理'][(int)($row['card_top'] ?? 0)] ?? '护理服务');
            unset($row['card_top']);
        }
        if ($resource === 'member') {
            $row['phone_masked'] = $this->phone->masked($row['phone']);
            $row['display_id'] = $this->phone->displayId((string)$row['member_no'], (int)$row['source'], $row['phone'], $row['display_id'] ?? null);
            unset($row['phone']);
        }
        return $row;
    }

    private function showsDisplayId(string $resource, string $sub): bool
    {
        if ($resource === 'order') return !in_array($sub, ['refund','settlement'], true);
        return in_array($resource, ['reminder','consume'], true);
    }

    public function withDisplayIds(array $rows): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter(array_column($rows, 'member_id')))));
        if (!$ids) return $rows;
        $members = Db::name('member')->alias('m')->leftJoin('member_profile mp','mp.member_id=m.id')
            ->whereIn('m.id', $ids)->field('m.id,m.member_no,m.source,m.phone,mp.display_id')->select()->toArray();
        $map = [];
        foreach ($members as $member) {
            $map[(int)$member['id']] = $this->phone->displayId((string)$member['member_no'], (int)$member['source'],
                $member['phone'], $member['display_id'] ?? null);
        }
        foreach ($rows as &$row) {
            if (isset($row['member_id']) && isset($map[(int)$row['member_id']])) $row['display_id'] = $map[(int)$row['member_id']];
        }
        unset($row);
        return $rows;
    }

    private function memberIdsByMaskedPhone(string $masked): array
    {
        if (!preg_match('/\A\d{3}\*{4}\d{4}\z/', $masked) || !config('customer.phone_key')) return [];
        $ids = [];
        $rows = Db::name('member')->where('source', 2)->whereNotNull('phone')->field('id,phone')->select()->toArray();
        foreach ($rows as $row) {
            if ($this->phone->masked($row['phone']) === $masked) $ids[] = (int)$row['id'];
        }
        return $ids;
    }

    public function fields(AdminScope $scope,string $resource,int $store,string $sub): array
    {
        $defs = AdminCatalog::fields()[$resource] ?? [];
        if (isset(self::TABLES[$resource])) {
            if (!$scope->boss() && !$store) return [];
            if ($store) $defs = array_intersect_key($defs,array_flip(self::OVERRIDES[$resource] ?? []));
        }
        if ($resource === 'store' && !$scope->boss()) {
            if (!$store) return [];
            $defs=array_intersect_key($defs,array_flip(['name','address','phone','business_hours']));
        }
        if ($resource === 'staff') {
            $defs['role'][2] = $scope->assignableStaffRoles();
            if ($scope->manager()) unset($defs['store_id'], $defs['store_ids']);
        }
        if ($resource === 'member') {
            if ($scope->beautician()) return [];
            if (!$scope->boss() && !$scope->manager()) unset($defs['status']);
        }
        if ($resource === 'settings' && !$scope->boss() && !$store) return [];
        if ($resource === 'settings') {
            // 面额全局一份：仅总管理员全局视图可改，其余视图只读展示。
            if ($store || !$scope->boss()) $defs['birthday_coupon_amount'][3] = 'readonly';
        }
        $keys = match($sub) {
            'sort'=>['step_no','sort'],'duration'=>['show_duration'],
            'stock'=>['stock'],'staff-role'=>['role','status'],'staff-grants'=>['store_id','store_ids'], default=>null,
        };
        return $keys ? array_intersect_key($defs,array_flip($keys)) : $defs;
    }

    private function metadata(AdminScope $scope,array $fields,int $store): array
    {
        $options = [];
        foreach ($fields as $key=>$field) {
            if ($field[1] === 'stores') $options[$key] = $this->reference($scope,'store',$store);
            if ($field[1] === 'ref') $options[$key] = $this->reference($scope,$field[2],$store);
        }
        return ['fields'=>$fields,'options'=>$options];
    }

    /** 首页配置：总部默认与门店合并结果，门店行附带覆盖状态供商用化配置页使用。 */
    private function homepageListing(int $store): array
    {
        $headquarters = $store === 0;
        $home = (new HomeService())->getHome($store);
        $baseHome = $store ? (new HomeService())->getHome(0) : $home;
        $raw = [];
        foreach (Db::name('sys_config')->where('store_id', $store)->whereLike('config_key', 'home_%')
            ->field('config_key,config_value')->select() as $config) {
            $raw[$config['config_key']] = json_decode($config['config_value'], true, 16, JSON_THROW_ON_ERROR) ?? [];
        }
        $banner = $home['banner'] ?? [];
        $baseBanner = $baseHome['banner'] ?? [];
        $bannerRaw = $raw['home_banner'] ?? [];
        $bannerOverrides = $headquarters ? [] : [
            'name' => array_key_exists('title', $bannerRaw),
            'image' => array_key_exists('image', $bannerRaw),
            'subtitle' => array_key_exists('subtitle', $bannerRaw),
            'video' => array_key_exists('video', $bannerRaw),
        ];
        $bannerImage = static fn (array $value): string => ($value['image'] ?? '') ?: '/assets/photos/banner.jpg';
        $rows = [[
            'id' => 0, 'kind' => 'banner', 'position' => '顶部横幅',
            'name' => ($banner['title'] ?? '') ?: $home['brand_name'],
            'image' => $bannerImage($banner),
            'subtitle' => $banner['subtitle'] ?? '',
            'video' => $banner['video'] ?? '',
            'base' => [
                'name' => ($baseBanner['title'] ?? '') ?: $baseHome['brand_name'],
                'image' => $bannerImage($baseBanner),
                'subtitle' => $baseBanner['subtitle'] ?? '',
                'video' => $baseBanner['video'] ?? '',
            ],
            'overridden' => $bannerOverrides,
            'customized' => (bool) array_filter($bannerOverrides),
            'inherited' => !array_filter($bannerOverrides),
        ]];
        $pickSlides = static function (array $categories): array {
            $slides = [];
            foreach ($categories as $category) {
                $top = (int) ($category['top'] ?? 0);
                if (($top === 1 || $top === 2) && !isset($slides[$top])) $slides[$top] = $category;
            }
            ksort($slides);
            return $slides;
        };
        $slides = $pickSlides($home['categories'] ?? []);
        $baseSlides = $pickSlides($baseHome['categories'] ?? []);
        foreach ($slides as $top => $category) {
            $face = $top === 1;
            $id = (int) $category['id'];
            $cardRaw = $raw['home_card_' . $id] ?? [];
            $fallback = $face ? '/assets/photos/face.jpg' : '/assets/photos/body.jpg';
            $baseSlide = $baseSlides[$top] ?? [];
            $overrides = $headquarters ? [] : [
                'name' => array_key_exists('name', $cardRaw),
                'image' => array_key_exists('image', $cardRaw),
                'subtitle' => array_key_exists('subtitle', $cardRaw),
                'video' => array_key_exists('video', $cardRaw),
            ];
            $rows[] = [
                'id' => $id, 'kind' => 'category', 'top' => $face ? 'face' : 'body',
                'position' => $face ? '面部入口' : '身体入口',
                'name' => $category['name'],
                'image' => ($category['cover_img'] ?? '') ?: $fallback,
                'subtitle' => $category['subtitle'] ?? '',
                'description' => $category['description'] ?? '',
                'video' => $category['video'] ?? '',
                'base' => [
                    'name' => $baseSlide['name'] ?? $category['name'],
                    'image' => ($baseSlide['cover_img'] ?? '') ?: $fallback,
                    'subtitle' => $baseSlide['subtitle'] ?? '',
                    'video' => $baseSlide['video'] ?? '',
                ],
                'overridden' => $overrides,
                'customized' => (bool) array_filter($overrides),
                'inherited' => !array_filter($overrides),
            ];
        }
        if (!$headquarters) {
            $catalog = new CatalogRead();
            foreach ($catalog->homeSlots($store, 'home_feature', 4) as $i => $slot) {
                $pid = (int) ($slot['product_id'] ?? 0);
                $product = $pid ? Db::name('product')->where('id', $pid)->find() : null;
                $tag = $product ? ((int) $product['status'] === 1 ? '' : ((int) $product['status'] === 2 ? '（已删除）' : '（已下架）')) : '';
                $rows[] = ['id' => -($i + 1), 'kind' => 'feature', 'position' => '推荐位 ' . ($i + 1),
                    'name' => $product ? $product['name'] . $tag : '未配置',
                    'image' => ($slot['image'] ?? '') ?: ($product['image'] ?? ''), 'video' => '',
                    'product_id' => $pid, 'intro' => ''];
            }
            $positions = ['店长', '前台', '美容师 1', '美容师 2'];
            $roles = ['manager', 'front', 'beautician', 'beautician'];
            foreach ($catalog->homeSlots($store, 'home_team', 4) as $i => $slot) {
                $uid = (int) ($slot['user_id'] ?? 0);
                $user = $uid ? Db::name('sys_user')->where('id', $uid)->find() : null;
                $eligible = $user && ((int) $user['store_id'] === $store
                    || Db::name('sys_user_store')->where('user_id', $uid)->where('store_id', $store)->count() > 0);
                $tag = $user ? ((int) $user['status'] === 1 && $eligible && $user['role'] === $roles[$i] ? '' : '（账号已停用或已离店）') : '';
                $rows[] = ['id' => -($i + 5), 'kind' => 'team', 'position' => $positions[$i],
                    'name' => $user ? $user['name'] . $tag : '未配置',
                    'image' => ($slot['image'] ?? ''), 'video' => '',
                    'user_id' => $uid, 'intro' => ($slot['intro'] ?? '')];
            }
        }
        return ['mode' => $headquarters ? 'headquarters' : 'store', 'store_id' => $store, 'rows' => $rows,
            'columns' => ['position' => '首页位置', 'image' => '图片', 'video' => '宣传视频', 'name' => '标题 / 名称']];
    }

    public function form(AdminScope $scope,string $resource,array $params): array
    {        $scope->require($resource);
        $store = AdminInput::id($params['store_id'] ?? null,true);
        if ($store) $scope->store($store);
        $fields = $this->fields($scope,$resource,$store,(string)($params['view'] ?? ''));
        if ($store && isset(self::TABLES[$resource])) $fields=AdminCatalog::fields()[$resource];
        if (!$fields || ($resource==='store' && $store)) AdminScope::denied();
        return $this->metadata($scope,$fields,$store);
    }

    private function reference(AdminScope $scope,string $resource,int $store): array
    {
        $query = match ($resource) {
            'store'=>$scope->filter(Db::name('sys_store')->where('status',1),'id'),
            'root-category'=>Db::name('category')->whereNull('parent_id'),
            'sub-category'=>Db::name('category')->whereNotNull('parent_id'),
            'project'=>Db::name('project'),'product'=>$this->products($store),
            'steps'=>Db::name('project_step')->alias('s')->join('project p','p.id=s.project_id')
                ->field('s.id,s.project_id,p.name as project_name,s.name'),
            'beautician'=>$scope->filter(Db::name('sys_user')->where(['role'=>'beautician','status'=>1]),'store_id',$store),
        };
        if ($resource !== 'steps') $query->field('id,name');
        if ($resource==='steps') $query->whereIn('s.store_id',[0,$store])->whereIn('p.store_id',[0,$store])->order('s.project_id,s.sort,s.step_no,s.id');
        if (in_array($resource,['root-category','sub-category','project'],true)) $query->whereIn('store_id',[0,$store]);
        $rows=$query->limit(1000)->select()->toArray();
        if ($resource==='steps') return $this->stepReferences($rows, $store);
        if (!$store || !$rows || $resource==='store' || $resource==='beautician') return $rows;
        $kind=in_array($resource,['root-category','sub-category'],true) ? 'category' : $resource;
        $catalog = new CatalogRead();
        $local=$catalog->overrides($store,$kind,array_column($rows,'id'));
        foreach ($rows as &$row) $row['name']=$local[$row['id']]['name'] ?? $row['name'];
        return $rows;
    }

    private function stepReferences(array $rows, int $store): array
    {
        $catalog = new CatalogRead();
        $local = $catalog->overrides($store, 'steps', array_column($rows, 'id'));
        $projects = $catalog->overrides($store, 'project', array_column($rows, 'project_id'));
        foreach ($this->withStepNumbers($rows, 'steps', $store) as $i => $row) {
            $project = $projects[$row['project_id']]['name'] ?? $row['project_name'];
            $step = $local[$row['id']]['name'] ?? $row['name'];
            $number = $row['customer_step_no'] === null ? '已下架' : '第 ' . $row['customer_step_no'] . ' 步';
            $rows[$i] = ['id'=>$row['id'], 'name'=>"$project · $number · $step", 'project_id'=>$row['project_id']];
        }
        return $rows;
    }

    public function settings(int $store): array
    {
        $values = self::SETTINGS;
        $rows = Db::name('sys_config')->whereIn('store_id',$store ? [0,$store] : [0])->order('store_id')->select();
        foreach ($rows as $row) {
            if ($row['config_key']==='home_banner') {
                $values['home_banner'] = array_replace($values['home_banner'] ?? [], json_decode($row['config_value'],true,16,JSON_THROW_ON_ERROR) ?? []);
            } elseif (array_key_exists($row['config_key'],$values)) {
                $values[$row['config_key']] = json_decode($row['config_value'],true,16,JSON_THROW_ON_ERROR);
            }
        }
        $banner = $values['home_banner'] ?? [];
        unset($values['home_banner']);
        return $values + ['banner_title'=>$banner['title'] ?? '', 'banner_subtitle'=>$banner['subtitle'] ?? '', 'banner_image'=>$banner['image'] ?? '',
            'banner_video'=>$banner['video'] ?? ''];
    }

    public function actions(AdminScope $scope,string $resource,array $row): array
    {
        $owner = $scope->boss() || $scope->manager();
        return match($resource) {
            'order'=>array_filter([
                'settle'=>(int)$row['status']===0 && (int)$row['requested_pay_type']===4 && !$scope->beautician(),
                'verify'=>(int)$row['status']===1 && !$scope->beautician(),
                'refund'=>in_array((int)$row['status'],[1,4],true) && $owner,
            ]),
            'member'=>array_filter(['card'=>$owner,'member-recharge'=>!$scope->beautician(),'points'=>$owner]),
            'cards'=>array_filter(['adjust'=>$owner,'recharge'=>$owner && (int)$row['card_type']===1]),
            'reminder'=>array_filter(['done'=>(int)$row['status']===0]),
            'exchange'=>array_filter(['redeem'=>(int)$row['status']===0 && !$scope->beautician()]),
            default=>[],
        };
    }

    private function report(AdminScope $scope,int $store,string $resource,array $params): array
    {
        $from = AdminInput::date($params['from'] ?? date('Y-m-01'),'开始');
        $to = AdminInput::date($params['to'] ?? date('Y-m-d'),'结束');
        if ($to<$from || strtotime($to)-strtotime($from)>366*86400) AdminScope::invalid('报表日期最多查询一年');
        $start = $from . ' 00:00:00';
        $end = date('Y-m-d H:i:s',strtotime($to . ' +1 day'));
        if ($resource === 'daily') {
            $data = $scope->filter(Db::name('pay_log')->where('status',1)->where('is_simulated',0),'store_id',$store)
                ->where('confirmed_at','>=',$start)->where('confirmed_at','<',$end)
                ->fieldRaw('DATE(confirmed_at) AS day,pay_type,action_type,COUNT(*) AS count,SUM(amount) AS amount')
                ->group('DATE(confirmed_at),pay_type,action_type')->order('day','desc')->select()->toArray();
            return compact('from','to','data') + ['columns'=>['day'=>'日期','pay_type'=>'支付方式','action_type'=>'动作','count'=>'笔数','amount'=>'金额']];
        }
        $nonSimulatedRevenue = 'CASE WHEN COALESCE(pl.is_simulated,0)=1 AND o.pay_type=5 THEN o.card_amount
            WHEN COALESCE(pl.is_simulated,0)=0 AND o.pay_type IN (1,3,4,5) THEN o.pay_amount ELSE 0 END';
        $simulatedRevenue = 'CASE WHEN COALESCE(pl.is_simulated,0)=1 AND o.pay_type=1 THEN o.pay_amount
            WHEN COALESCE(pl.is_simulated,0)=1 AND o.pay_type=5 THEN o.wechat_amount ELSE 0 END';
        $totalRevenue = "($nonSimulatedRevenue + $simulatedRevenue)";
        // 营业额按到店确认日：线上支付取核销日，到店现金取登记已收现金日；现金单后续核销不重复计入。
        $eventQuery = function (string $begin, string $until) use ($scope, $store, $nonSimulatedRevenue, $simulatedRevenue): Query {
            $verify = $scope->filter(Db::name('verify_log')->alias('v')->join('order o','o.id=v.order_id')
                ->leftJoin('pay_log pl','pl.order_id=o.id AND pl.action_type=1')->where('o.status',2)
                ->where('v.verified_at','>=',$begin)->where('v.verified_at','<',$until),'v.store_id',$store);
            if ($scope->beautician()) $verify->where('v.beautician_id',$scope->owner());
            else $verify->where('o.pay_type','<>',4);
            $verify->where(function (Query $q) {
                $q->whereRaw('COALESCE(pl.is_simulated,0)=0')->whereOr(function (Query $sim) {
                    $sim->where('pl.is_simulated',1)->whereIn('o.pay_type',[1,5]);
                });
            });
            $verify->fieldRaw("v.verified_at AS event_at,v.store_id AS store_id,o.member_id AS member_id,o.project_name AS project_name,
                $nonSimulatedRevenue AS non_sim,$simulatedRevenue AS sim");
            if ($scope->beautician()) return Db::table('(' . $verify->buildSql() . ') e');
            $cash = $scope->filter(Db::name('order')->alias('o')->where('o.pay_type',4)->whereIn('o.status',[1,2])
                ->where('o.pay_at','>=',$begin)->where('o.pay_at','<',$until),'o.store_id',$store)
                ->fieldRaw('o.pay_at AS event_at,o.store_id AS store_id,o.member_id AS member_id,o.project_name AS project_name,o.pay_amount AS non_sim,0 AS sim');
            return Db::table('(' . $verify->buildSql() . ' UNION ALL ' . $cash->buildSql() . ') e');
        };
        $events = $eventQuery($start,$end);
        $metrics = (clone $events)->fieldRaw('COALESCE(SUM(e.non_sim + e.sim),0) AS revenue,
            COALESCE(SUM(e.non_sim),0) AS non_simulated_revenue,
            COALESCE(SUM(e.sim),0) AS simulated_revenue,COUNT(*) AS orders,
            COUNT(DISTINCT e.member_id,e.store_id,DATE(e.event_at)) AS visits')->select()[0];
        $sales = (clone $events)->fieldRaw('e.project_name,COUNT(*) AS count')->group('e.project_name')->order('count','desc')->limit(50)->select()->toArray();
        $storeSummary = [];
        $turnover = null;
        if (!$scope->beautician()) {
            // 已付款未核销的订单也能在本地看到；已退款的订单不再计入成交额。
            $paid = $scope->filter(Db::name('order')->alias('o')
                ->leftJoin('pay_log pl','pl.order_id=o.id AND pl.action_type=1')
                ->whereIn('o.status',[1,2,4])->whereIn('o.pay_type',[1,3,4,5])
                ->where('o.pay_at','>=',$start)->where('o.pay_at','<',$end),'o.store_id',$store);
            $paidFields = "COALESCE(SUM($totalRevenue),0) AS paid_amount,
                COALESCE(SUM($simulatedRevenue),0) AS paid_simulated_amount,COUNT(*) AS paid_orders";
            $turnover = (clone $paid)->fieldRaw($paidFields)->find();
        }
        if ($scope->boss() && !$store) {
            $verifiedByStore = (clone $events)
                ->fieldRaw('e.store_id,COALESCE(SUM(e.non_sim + e.sim),0) AS revenue,
                    COALESCE(SUM(e.non_sim),0) AS non_simulated_revenue,
                    COALESCE(SUM(e.sim),0) AS simulated_revenue,COUNT(*) AS orders,
                    COUNT(DISTINCT e.member_id,e.store_id,DATE(e.event_at)) AS visits')
                ->group('e.store_id')->select()->toArray();
            $paidByStore = (clone $paid)->fieldRaw("o.store_id,$paidFields")->group('o.store_id')->select()->toArray();
            $verifiedByStore = array_column($verifiedByStore,null,'store_id');
            $paidByStore = array_column($paidByStore,null,'store_id');
            foreach (Db::name('sys_store')->field('id,name,status')->order('sort,id')->select() as $branch) {
                $id = (int)$branch['id'];
                if (!(int)$branch['status'] && !isset($verifiedByStore[$id]) && !isset($paidByStore[$id])) continue;
                $storeSummary[] = ['store_id'=>$id,'store_name'=>$branch['name']]
                    + ($verifiedByStore[$id] ?? ['revenue'=>'0.00','non_simulated_revenue'=>'0.00','simulated_revenue'=>'0.00','orders'=>0,'visits'=>0])
                    + ($paidByStore[$id] ?? ['paid_amount'=>'0.00','paid_simulated_amount'=>'0.00','paid_orders'=>0]);
            }
        }
        if (!$scope->beautician()) {
            $metrics['new_members'] = $scope->filter(Db::name('member')->where('created_at','>=',$start)->where('created_at','<',$end),'store_id',$store)->count();
            $assets = $this->cardQuery($scope,$store)->where('m.status',1)->whereRaw('(m.expire_at IS NULL OR m.expire_at>=CURRENT_DATE())')
                ->removeOption('field')->fieldRaw('COALESCE(SUM(m.balance+m.gift_balance),0) AS card_balance, COALESCE(SUM(m.remain_times),0) AS card_times')->find();
            $metrics += $assets;
        }
        $trend = [];
        $growth = null;
        if (isset($params['range'])) {
            $today = $from === $to && $params['range'] === 'today';
            $slot = $today ? 'FLOOR(HOUR(e.event_at)/4)' : 'DAY(e.event_at)-1';
            $sum = 'COALESCE(SUM(e.non_sim + e.sim),0)';
            $series = (clone $events)->fieldRaw("$slot AS slot,$sum AS amount")->group('slot')->select()->toArray();
            $values = array_column($series,'amount','slot');
            $count = $today ? 6 : (int)substr($to,8);
            for ($i=0; $i<$count; $i++) {
                $trend[] = ['label'=>$today ? sprintf('%02d:00',$i*4) : substr($from,5,3).sprintf('%02d',$i+1),
                    'value'=>$values[$i] ?? '0.00'];
            }
            $previous = strtotime($from.($today ? ' -1 day' : ' -1 month'));
            $until = min(strtotime($start),strtotime('+'.$count.' days',$previous));
            $base = (float)$eventQuery(date('Y-m-d',$previous),date('Y-m-d',$until))
                ->fieldRaw("$sum AS revenue")->select()[0]['revenue'];
            if ($base>0) $growth=round(((float)$metrics['revenue']/$base-1)*100,1);
        }
        return compact('from','to','metrics','sales','trend','growth','storeSummary','turnover');
    }

    private function columns(string $r, bool $web = false, string $sub = ''): array
    {
        if ($web) {
            $catalog = match ($r) {
                'goods' => ['name'=>'商品','image'=>'图片','store_id'=>'门店','points_need'=>'兑换积分','stock'=>'库存','status'=>'状态'],
                'category' => ['name'=>'分类','category_name'=>'上级分类','top'=>'护理板块','sort'=>'展示排序','status'=>'状态'],
                'project' => ['name'=>'护理项目','category_name'=>'所属分类','cycle_days'=>'护理周期（天）','sort'=>'展示排序','status'=>'状态'],
                'steps' => ['project_name'=>'所属项目','customer_step_no'=>'工序序号','name'=>'工序','show_duration'=>'顾客时长','sort'=>'工序排序','status'=>'状态'],
                'step-product' => ['project_name'=>'所属项目','customer_step_no'=>'工序序号','step_name'=>'工序','product_name'=>'产品',
                    'price_override'=>'步骤价','duration_override'=>'步骤时长','is_default'=>'默认选中','sort'=>'产品排序','status'=>'状态'],
                default => null,
            };
            if ($catalog) return $catalog;
        }
        return match($r) {
            'store'=>['store_code'=>'编码','name'=>'门店','phone'=>'电话','address'=>'地址','status'=>'状态'],
            'staff'=>['username'=>'账号','name'=>'姓名','role'=>'角色','store_id'=>'归属门店','status'=>'状态'],
            'category'=>['name'=>'分类','parent_id'=>'上级','top'=>'板块','sort'=>'排序','status'=>'状态'],
            'project'=>['name'=>'项目','category_id'=>'分类','cycle_days'=>'周期（天）','sort'=>'排序','status'=>'状态'],
            'steps'=>['project_id'=>'项目','step_no'=>'工序序号','name'=>'工序','show_duration'=>'时长开关','sort'=>'排序','status'=>'状态'],
            'product'=>['name'=>'产品','image'=>'产品图','unit_price'=>'单价','duration_min'=>'时长（分钟）','skin_types'=>'适用肤质','efficacy'=>'功效特性','status'=>'状态'],
            'step-product'=>['step_id'=>'工序','product_id'=>'产品','price_override'=>'步骤价','duration_override'=>'步骤时长','is_default'=>'默认项','status'=>'状态'],
            'recommend'=>['step_id'=>'工序','product_id'=>'推荐产品','rule_type'=>'类型','match_key'=>'匹配键','weight'=>'权重','status'=>'状态'],
            'script'=>['title'=>'标题','tpl_type'=>'类型','match_key'=>'匹配键','version'=>'版本','status'=>'状态'],
            'member'=>['display_id'=>'顾客 ID','member_no'=>'会员号','name'=>'登记姓名','phone_masked'=>'手机号','visit_count'=>'到店次数','total_amount'=>'累计消费','status'=>'状态'],
            'cards'=>['card_no'=>'卡号','member_name'=>'会员','card_type'=>'类型','balance'=>'本金','gift_balance'=>'赠送余额','remain_times'=>'余次','expire_at'=>'到期'],
            'consume'=>['member_name'=>'会员','store_id'=>'门店','consume_type'=>'消耗方式','amount'=>'金额','times'=>'次数','verified_at'=>'核销时间'],
            'point-ledger'=>['member_name'=>'会员','store_id'=>'门店','change_type'=>'类型','points_delta'=>'变动','balance_after'=>'积分余额','created_at'=>'时间'],
            'scan'=>['member_name'=>'会员','store_id'=>'门店','skin_type'=>'肤质','created_at'=>'面诊时间','status'=>'状态'],
            'order'=>in_array($sub,['refund','settlement'],true)
                ? ['order_no'=>'订单号','member_name'=>'会员','store_id'=>'门店','project_name'=>'项目','pay_amount'=>'金额','status'=>'状态','payment_simulated'=>'模拟支付','created_at'=>'下单时间']
                : ['order_no'=>'订单号','display_id'=>'顾客 ID','store_id'=>'门店','project_name'=>'项目','pay_amount'=>'金额','status'=>'状态','payment_simulated'=>'模拟支付','created_at'=>'下单时间'],
            'reminder'=>['member_name'=>'会员','store_id'=>'门店','content'=>'提醒','ref_date'=>'触发日期','notified_at'=>'提醒发送','status'=>'处理状态'],
            'goods'=>['name'=>'商品','store_id'=>'门店','points_need'=>'兑换积分','stock'=>'库存','status'=>'状态'],
            'exchange'=>['exchange_no'=>'兑换号','member_name'=>'会员','goods_name'=>'商品','points_used'=>'积分','store_id'=>'领取门店','status'=>'状态'],
            'log'=>['created_at'=>'时间','operator_name'=>'操作人','store_id'=>'门店','action'=>'动作','target_type'=>'对象','target_id'=>'编号'],
        };
    }
}

