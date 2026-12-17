<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\CatalogRead;
use think\facade\Db;

final class HomeService
{
    /** 组装顾客端首页所需的公开配置。 */
    public function getHome(int $store=0): array
    {
        $catalog = new CatalogRead();
        $config = $catalog->homeSettings($store);
        $categories = $catalog->topCategories($store);
        $keys = [];
        foreach ($categories as $i => $category) $keys['home_card_' . $category['id']] = $i;
        if ($keys) {
            $rows = Db::name('sys_config')->whereIn('store_id', [0, $store])->whereIn('config_key', array_keys($keys))
                ->field('config_key,config_value')->order('store_id')->select();
            foreach ($rows as $row) {
                $index = $keys[$row['config_key']];
                $card = json_decode($row['config_value'], true, 8, JSON_THROW_ON_ERROR);
                if (isset($card['name'])) $categories[$index]['name'] = $card['name'];
                if (isset($card['image'])) $categories[$index]['cover_img'] = $card['image'];
                if (isset($card['video'])) $categories[$index]['video'] = $card['video'];
                if (isset($card['subtitle'])) $categories[$index]['subtitle'] = $card['subtitle'];
            }
        }
        return [
            'brand_name' => $config['brand_name'] ?? '糖块美学',
            'banner' => $config['home_banner'] ?? null,
            'tags' => $config['home_tags'] ?? [],
            'categories' => $categories,
            'features' => $this->features($store),
            'team' => $this->team($store),
            'point_mall_enabled' => (bool) ($config['point_mall_enabled'] ?? false),
            'show_duration' => (bool) ($config['show_duration'] ?? true),
            'benefit_text' => (string) app()->make(\app\admin\AdminWorkspace::class)->settings($store)['member_benefit_text'],
        ];
    }

    /** 首页推荐位：仅下发上架产品槽位，附首个含该产品的上架项目供选配直达。 */
    private function features(int $store): array
    {
        $out = [];
        foreach ((new CatalogRead())->homeSlots($store, 'home_feature', 4) as $slot) {
            $pid = (int) ($slot['product_id'] ?? 0);
            if (!$pid) continue;
            $product = Db::name('product')->where('id', $pid)->where('status', 1)->find();
            if (!$product) continue;
            $project = Db::name('step_product')->alias('sp')
                ->join('project_step ps', 'ps.id = sp.step_id')
                ->join('project p', 'p.id = sp.project_id')
                ->where('sp.product_id', $pid)->where('sp.status', 1)
                ->where('ps.status', 1)->where('p.status', 1)
                ->order('p.sort')->order('p.id')
                ->field('p.id, p.name, p.project_code')->find();
            $out[] = [
                'product_id' => $pid,
                'name' => $product['name'],
                'image' => ($slot['image'] ?? '') ?: $product['image'],
                'unit_price' => $product['unit_price'],
                'duration_min' => (int) $product['duration_min'],
                'efficacy' => $product['efficacy'] ?? '',
                'skin_types' => $product['skin_types'] ?? '',
                'project_id' => $project ? (int) $project['id'] : 0,
                'project_code' => $project['project_code'] ?? '',
                'project_name' => $project['name'] ?? '',
            ];
        }
        return $out;
    }

    /** 门店团队：仅下发在职且归属/授权本店的账号槽位，简介与形象照回落角色默认。 */
    private function team(int $store): array
    {
        $roles = ['manager', 'front', 'beautician', 'beautician'];
        $avatars = ['/assets/photos/staff-manager.jpg', '/assets/photos/staff-front.jpg',
            '/assets/photos/staff-beautician-1.jpg', '/assets/photos/staff-beautician-2.jpg'];
        $intros = ['manager' => '统筹门店服务与品质把关', 'front' => '到店接待与结算安排', 'beautician' => '手法护理与肌肤管理'];
        $out = [];
        foreach ((new CatalogRead())->homeSlots($store, 'home_team', 4) as $i => $slot) {
            $uid = (int) ($slot['user_id'] ?? 0);
            if (!$uid) continue;
            $user = Db::name('sys_user')->where('id', $uid)->where('status', 1)->find();
            if (!$user || $user['role'] !== $roles[$i]) continue;
            $eligible = (int) $user['store_id'] === $store
                || Db::name('sys_user_store')->where('user_id', $uid)->where('store_id', $store)->count() > 0;
            if (!$eligible) continue;
            $out[] = [
                'user_id' => $uid,
                'name' => $user['name'],
                'role' => $user['role'],
                'role_name' => AdminIdentity::ROLES[$user['role']],
                'intro' => ($slot['intro'] ?? '') ?: $intros[$user['role']],
                'image' => ($slot['image'] ?? '') ?: $avatars[$i],
            ];
        }
        return $out;
    }
}
