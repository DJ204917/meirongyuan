<?php
declare(strict_types=1);

namespace app\common\model;

use think\facade\Db;
use think\db\Query;

final class CatalogRead
{
    /** 首页推荐位/门店团队槽位配置，定长补齐空槽。 */
    public function homeSlots(int $store, string $key, int $count): array
    {
        $value = Db::name('sys_config')->where('store_id', $store)->where('config_key', $key)->value('config_value');
        $slots = $value ? json_decode($value, true, 8, JSON_THROW_ON_ERROR) : [];
        if (!is_array($slots)) $slots = [];
        return array_pad(array_slice(array_values($slots), 0, $count), $count, []);
    }

    /** 查询公开的全局首页配置。门店开关在后续选择门店时覆盖。 */
    public function homeSettings(int $store = 0): array
    {
        $rows = Db::name('sys_config')->whereIn('store_id', $store ? [0,$store] : [0])->order('store_id')
            ->whereIn('config_key', ['brand_name', 'home_banner', 'home_tags', 'point_mall_enabled', 'show_duration'])
            ->field('config_key,config_value')->select();
        $settings = [];
        foreach ($rows as $row) {
            $key = $row['config_key'];
            $value = json_decode($row['config_value'], true, 512, JSON_THROW_ON_ERROR);
            $settings[$key] = $key === 'home_banner' ? array_replace($settings[$key] ?? [], $value ?? []) : $value;
        }
        return $settings;
    }

    public function topCategories(int $store = 0): array
    {
        return $this->categories(Db::name('category')->whereNull('parent_id'),$store);
    }

    public function subcategories(int $parentId, int $top, int $store = 0): array
    {
        return $this->categories(Db::name('category')->where('parent_id',$parentId)->where('top',$top),$store);
    }

    private function categories(Query $query,int $store): array
    {
        $rows=$query->whereIn('store_id',[0,$store])->where('status',1)
            ->field('id,category_code,top,name,cover_img,description,sort')->select()->toArray();
        $local=$this->overrides($store,'category',array_column($rows,'id'));
        $out=[];
        foreach ($rows as $row) {
            $row=array_replace($row,$local[$row['id']] ?? []);
            if ((int)($row['status'] ?? 1)) $out[]=$row;
        }
        usort($out,fn($a,$b)=>[$a['sort'],$a['id']]<=>[$b['sort'],$b['id']]);
        return $out;
    }

    private function publishedProjects(int $store): Query
    {
        return Db::name('project')->alias('p')->join('category c', 'c.id=p.category_id')
            ->join('category t', 't.id=c.parent_id')->whereNull('t.parent_id')
            ->whereIn('p.store_id',[0,$store])->whereIn('c.store_id',[0,$store])->whereIn('t.store_id',[0,$store])
            ->whereColumn('c.top', 'p.top')->whereColumn('t.top', 'p.top')
            ->where(['p.status' => 1, 'c.status' => 1, 't.status' => 1])
            ->field('p.id,p.project_code,p.category_id,p.top,p.name,p.cover_img,p.intro,p.cycle_days,p.need_scan,p.duration_total,p.sort');
    }

    public function projects(array $categoryIds,int $store=0): array
    {
        return $this->publishedProjects($store)->whereIn('p.category_id', $categoryIds)
            ->order('p.sort,p.id')->select()->toArray();
    }

    public function project(int $id,int $store=0): ?array
    {
        $row=$this->publishedProjects($store)->where('p.id', $id)->field('t.id as parent_id')->find();
        if (!$row) return null;
        $local=$this->overrides($store,'category',[$row['category_id'],$row['parent_id']]);
        foreach ($local as $fields) if (!(int)($fields['status'] ?? 1)) return null;
        unset($row['parent_id']);
        return $row;
    }

    public function steps(array $projectIds,int $store=0): array
    {
        return Db::name('project_step')->whereIn('store_id',[0,$store])->whereIn('project_id', $projectIds)->where('status', 1)
            ->field('id,project_id,step_no,name,description,show_duration,sort')
            ->order('step_no,id')->select()->toArray();
    }

    public function publishedStepsByProject(array $projectIds, int $store = 0): array
    {
        if (!$projectIds) return [];
        $rows = $this->steps($projectIds, $store);
        $local = $this->overrides($store, 'steps', array_column($rows, 'id'));
        $grouped = [];
        foreach ($rows as $row) {
            $row = array_replace($row, $local[$row['id']] ?? []);
            if ((int) ($row['status'] ?? 1) === 1) $grouped[$row['project_id']][] = $row;
        }
        foreach ($grouped as &$group) {
            usort($group, fn ($a, $b) => [$a['sort'], $a['step_no'], $a['id']] <=> [$b['sort'], $b['step_no'], $b['id']]);
            foreach ($group as $index => &$step) $step['step_no'] = $index + 1;
            unset($step);
        }
        unset($group);
        return $grouped;
    }

    private function publishedOptions(int $store=0): Query
    {
        return Db::name('step_product')->alias('o')->join('product p', 'p.id=o.product_id')
            ->whereIn('o.store_id',[0,$store])->whereIn('p.store_id',[0,$store])->where(['o.status' => 1, 'p.status' => 1]);
    }

    public function optionStats(array $stepIds): array
    {
        return $this->publishedOptions()->whereIn('o.step_id', $stepIds)->group('o.step_id')
            ->fieldRaw('o.step_id,COUNT(*) AS product_count,MIN(COALESCE(o.price_override,p.unit_price)) AS min_price')
            ->select()->toArray();
    }

    public function options(int $currentStep, array $earlierSteps, array $earlierProducts): array
    {
        return $this->publishedOptions()->where(function (Query $query) use ($currentStep, $earlierSteps, $earlierProducts) {
            $query->where('o.step_id', $currentStep);
            if ($earlierSteps) {
                $query->whereOr(function (Query $prior) use ($earlierSteps, $earlierProducts) {
                    $prior->whereIn('o.step_id', $earlierSteps)->whereIn('o.product_id', $earlierProducts);
                });
            }
        })->field('o.step_id,o.is_default,p.id,p.product_code,p.name,p.image,p.skin_types,p.efficacy,p.point_exchange')
            ->fieldRaw('COALESCE(o.price_override,p.unit_price) AS price,COALESCE(o.duration_override,p.duration_min) AS duration')
            ->order('o.sort,o.id')->select()->toArray();
    }

    public function overrides(int $store, string $resource, array $ids): array
    {
        if (!$store || !$ids) return [];
        $rows = Db::name('store_catalog_override')->where(['store_id'=>$store,'resource'=>$resource])
            ->whereIn('record_id',array_unique($ids))->column('fields','record_id');
        return array_map(static fn(string $value)=>json_decode($value,true,16,JSON_THROW_ON_ERROR),$rows);
    }

    public function storeOptions(array $stepIds,int $store): array
    {
        if (!$stepIds) return [];
        $rows = $this->publishedOptions($store)->whereIn('o.step_id',$stepIds)
            ->field('o.id as link_id,o.store_id as link_store,o.step_id,o.is_default,o.sort,o.price_override,o.duration_override,p.id,p.product_code,p.name,p.image,p.skin_types,p.efficacy,p.point_exchange,p.unit_price,p.duration_min')
            ->select()->toArray();
        $links=$this->overrides($store,'step-product',array_column($rows,'link_id'));
        $products=$this->overrides($store,'product',array_column($rows,'id'));
        $result=[];
        $chosen=[];
        foreach ($rows as $row) {
            $link=$links[$row['link_id']] ?? [];
            $product=$products[$row['id']] ?? [];
            if ((int)($link['status'] ?? 1)!==1 || (int)($product['status'] ?? 1)!==1) continue;
            $row=array_replace($row,$product,$link);
            $row['price']=$row['price_override'] ?? $row['unit_price'];
            $row['duration']=$row['duration_override'] ?? $row['duration_min'];
            if (!empty($link['is_default']) || ($row['link_store'] && $row['is_default'])) $chosen[$row['step_id']]=$row['link_id'];
            $result[]=$row;
        }
        foreach ($result as &$row) {
            if (isset($chosen[$row['step_id']])) $row['is_default']=(int)($chosen[$row['step_id']]===$row['link_id']);
        }
        unset($row);
        usort($result, fn($a,$b)=>[$a['sort'],$a['link_id']]<=>[$b['sort'],$b['link_id']]);
        return $result;
    }

    public function scan(string $id, string $memberId): ?array
    {
        return Db::name('face_scan')->where(['id' => $id, 'member_id' => $memberId, 'status' => 1])
            ->field('skin_type,issue_json,metrics_json')->find();
    }

    public function recommendationRules(int $stepId,int $store=0): array
    {
        return Db::name('recommend_rule')->whereIn('store_id',[0,$store])->where(['step_id' => $stepId, 'status' => 1])
->field('id,product_id,rule_type,match_key,weight,status')->order('weight desc,id asc')->select()->toArray();
    }
}
