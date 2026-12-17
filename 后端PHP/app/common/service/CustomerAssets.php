<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\model\CatalogRead;
use think\facade\Db;

final class CustomerAssets
{
    public function __construct(private CatalogRead $catalog, private \app\admin\AdminWorkspace $workspace) {}

    public function cards(string $member): array
    {
        $stores = Db::name('sys_store')->column('name', 'id');
        $home = (int) Db::name('member')->where('id', $member)->value('store_id');
        if (!$home) $home = (int) Db::name('sys_store')->where('status', 1)->order('sort,id')->value('id');
        $threshold = (int) $this->workspace->settings($home)['low_card_threshold'];
        $cards = Db::name('member_card')->alias('c')->leftJoin('project p', 'p.id=c.project_id')
            ->where('c.member_id', $member)
            ->field('c.id,c.card_no,c.card_type,c.top,c.balance,c.gift_balance,c.remain_times,c.total_times,c.expire_at,c.status,c.created_at,c.store_scope,p.name as project_name')
            ->order('c.card_type asc,c.id asc')->select()->toArray();
        foreach ($cards as &$card) {
            $scope = $card['store_scope'];
            $card['stores'] = $scope ? array_values(array_intersect_key($stores, array_flip(explode(',', $scope)))) : [];
            $card['all_stores'] = !$scope;
            $card['top'] = (int) $card['top'];
            $card['top_name'] = [1 => '面部护理', 2 => '身体护理'][$card['top']] ?? '';
            $card['low'] = (int) $card['card_type'] === 2 && (int) $card['status'] === 1
                && (int) $card['remain_times'] <= $threshold && (!$card['expire_at'] || $card['expire_at'] >= date('Y-m-d'));
            unset($card['store_scope']);
        }
        unset($card);
        return ['cards' => $cards];
    }

    public function consumption(string $member, int $page): array
    {
        $rows = Db::name('consume_log')->alias('c')->join('sys_store s', 's.id=c.store_id')
            ->leftJoin('sys_user u', 'u.id=c.beautician_id')->leftJoin('order o', 'o.id=c.order_id')
            ->leftJoin('member_card mc', 'mc.id=c.card_id')
            ->where('c.member_id', $member)
            ->field('c.id,c.amount,c.times,c.consume_type,c.verified_at,s.name as store_name,u.name as staff_name,o.project_name,mc.top as card_top')
            ->order('c.id desc')->limit(($page - 1) * 20, 21)->select()->toArray();
        foreach ($rows as &$row) {
            // 次卡扣次不关联订单，项目名取卡类别。
            $row['project_name'] = $row['project_name'] ?: ([1 => '面部护理', 2 => '身体护理'][(int) $row['card_top']] ?? '护理服务');
            unset($row['card_top']);
        }
        unset($row);
        return ['items' => array_slice($rows, 0, 20), 'page' => $page, 'has_more' => count($rows) > 20];
    }

    public function scans(string $member, string $scanId = ''): array
    {
        $query = Db::name('face_scan')->alias('f')->join('sys_store s', 's.id=f.store_id')
            ->leftJoin('project p', 'p.id=f.project_id')->where(['f.member_id' => $member, 'f.status' => 1])
            ->field('f.id,f.project_id,f.skin_type,f.skin_confidence,f.issue_json,f.metrics_json,f.script_snapshot,f.created_at,s.name as store_name,p.name as project_name');
        if ($scanId !== '') {
            $row = $query->where('f.id', $scanId)->find();
            if (!$row) throw new ApiError(404, 404, '未找到这份面诊报告');
            $row['issues'] = $this->issues($row['issue_json'] ?? '[]');
            $row['metrics'] = json_decode($row['metrics_json'] ?? '[]', true) ?: [];
            $row['guidance'] = json_decode($row['script_snapshot'] ?? '[]', true) ?: [];
            unset($row['issue_json'], $row['metrics_json'], $row['script_snapshot']);
            return ['report' => $row];
        }
        $reports = $query->removeOption('field')
            ->field('f.id,f.skin_type,f.issue_json,f.metrics_json,f.created_at,s.name as store_name,p.name as project_name')
            ->order('f.id desc')->limit(50)->select()->toArray();
        foreach ($reports as &$row) {
            $metrics = json_decode($row['metrics_json'] ?? '[]', true) ?: [];
            $row['water'] = (int) ($metrics['water_pct'] ?? 0);
            $row['issues'] = $this->issues($row['issue_json'] ?? '[]');
            unset($row['issue_json'], $row['metrics_json']);
        }
        unset($row);
        return ['reports' => $reports];
    }

    /** 置信度换算的护理参考分级，仅用于展示与对比。 */
    private function issues(string $json): array
    {
        $rows = json_decode($json, true) ?: [];
        $issues = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['key'])) continue;
            $confidence = (float) ($row['confidence'] ?? 0);
            $issues[] = ['key' => $row['key'], 'name' => $row['name'] ?? $row['key'],
                'severity' => $confidence < 0.2 ? '轻微' : ($confidence < 0.4 ? '轻度' : ($confidence < 0.7 ? '中度' : '重度'))];
        }
        return $issues;
    }

    public function deleteScan(string $member, string $scanId): array
    {
        $deleted = Db::name('face_scan')->where(['id' => $scanId, 'member_id' => $member])->delete();
        if (!$deleted) throw new ApiError(404, 404, '未找到这份面诊报告');
        return ['deleted' => true];
    }

    public function scanAppointment(string $member): array
    {
        $row = Db::name('scan_appointment')->alias('a')->join('sys_store s', 's.id=a.store_id')
            ->where(['a.member_id' => $member, 'a.status' => 1])
            ->field('a.id,a.due_date,a.store_id,s.name as store_name')->find();
        return [
            'appointment' => $row ? ['id' => (string) $row['id'], 'due_date' => $row['due_date'],
                'store_id' => (int) $row['store_id'], 'store_name' => $row['store_name'],
                'due' => strtotime($row['due_date']) <= strtotime('today')] : null,
            'suggested_date' => $this->suggestedDate($member),
        ];
    }

    public function bookScanAppointment(array $member, int $storeId, string $requestId): array
    {
        $storeId = $storeId > 0 ? $storeId : (int) $member['store_id'];
        if ($storeId <= 0) throw new ApiError(409, 1001, '请选择预约门店');
        $store = Db::name('sys_store')->where(['id' => $storeId, 'status' => 1])->field('id,name')->find();
        if (!$store) throw new ApiError(409, 1001, '请选择有效的预约门店');
        return Db::transaction(function () use ($member, $storeId, $requestId, $store) {
            $previous = Db::name('scan_appointment')->where(['member_id' => $member['id'], 'request_id' => $requestId])->find();
            if ($previous) return ['appointment' => ['id' => (string) $previous['id'], 'due_date' => $previous['due_date'],
                'store_id' => (int) $previous['store_id'], 'store_name' => $store['name'],
                'due' => strtotime($previous['due_date']) <= strtotime('today')]];
            $active = Db::name('scan_appointment')->where(['member_id' => $member['id'], 'status' => 1])->lock(true)->find();
            if ($active) throw new ApiError(409, 1001, '已有有效预约，可先取消再重新预约');
            $due = $this->suggestedDate((string) $member['id']);
            $id = Db::name('scan_appointment')->insertGetId([
                'member_id' => $member['id'], 'store_id' => $storeId, 'due_date' => $due,
                'status' => 1, 'request_id' => $requestId,
            ]);
            return ['appointment' => ['id' => (string) $id, 'due_date' => $due,
                'store_id' => $storeId, 'store_name' => $store['name'], 'due' => strtotime($due) <= strtotime('today')]];
        });
    }

    public function cancelScanAppointment(string $member, string $id): array
    {
        $updated = Db::name('scan_appointment')->where(['id' => $id, 'member_id' => $member, 'status' => 1])->update(['status' => 2]);
        if (!$updated) throw new ApiError(404, 404, '未找到可取消的预约');
        return ['cancelled' => true];
    }

    /** 最近报告 +3 个月；已过期或无报告时为今天 +3 个月。 */
    private function suggestedDate(string $member): string
    {
        $latest = Db::name('face_scan')->where(['member_id' => $member, 'status' => 1])->order('id desc')->value('created_at');
        $base = $latest ? strtotime((string) $latest) : time();
        $due = strtotime('+3 months', $base);
        if ($due <= strtotime('today')) $due = strtotime('+3 months', strtotime('today'));
        return date('Y-m-d', $due);
    }

    public function mall(array $member, int $storeId): array
    {
        $stores = Db::name('sys_store')->where('status', 1)->field('id,name')->order('sort,id')->select()->toArray();
        $ids = array_map('intval', array_column($stores, 'id'));
        $storeId = $this->store($storeId, (int) $member['store_id'], $ids);
        $enabled = $storeId > 0 && $this->enabled($storeId);
        $account = Db::name('point_account')->where('member_id', $member['id'])->field('id,balance')->find();
        $entries = $account ? Db::name('point_log')->alias('l')
            ->where('l.account_id', $account['id'])
            ->field('l.id,l.change_type,l.points_delta,l.remark,l.created_at,l.ref_type,l.ref_id')
            ->order('l.id desc')->limit(50)->select()->toArray() : [];
        $exchanges = Db::name('point_exchange')->alias('e')->join('sys_store s', 's.id=e.store_id')
            ->where('e.member_id', $member['id'])->field('e.id,e.goods_name,e.points_used,e.redeem_code,e.status,e.created_at,s.name as store_name')
            ->order('e.id desc')->limit(50)->select()->toArray();
        $goods = $enabled ? Db::name('point_goods')->where(['store_id' => $storeId, 'status' => 1])
            ->field('id,name,image,points_need,stock')->order('sort,id')->limit(100)->select()->toArray() : [];
        return ['stores' => $stores, 'store_id' => $storeId, 'enabled' => $enabled, 'balance' => (int) ($account['balance'] ?? 0),
            'entries' => $entries, 'goods' => $goods, 'exchanges' => $exchanges];
    }

    public function exchange(string $member, int $storeId, int $goodsId, string $requestId): array
    {
        return Db::transaction(function () use ($member, $storeId, $goodsId, $requestId) {
            $customer = Db::name('member')->where('id', $member)->lock(true)->find();
            if (!$customer || (int) $customer['status'] !== 1) throw new ApiError(403, 1003, '会员账号暂不可用');
            $previous = Db::name('point_exchange')->where(['member_id' => $member, 'request_id' => $requestId])->find();
            if ($previous) {
                if ((int) $previous['goods_id'] !== $goodsId || (int) $previous['store_id'] !== $storeId) {
                    throw new ApiError(409, 1001, '请求编号已用于另一笔兑换');
                }
                return $this->exchangeResult($previous);
            }
            if (!Db::name('sys_store')->where(['id' => $storeId, 'status' => 1])->value('id') || !$this->enabled($storeId)) {
                throw new ApiError(409, 4001, '该门店未开放积分兑换');
            }
            $goods = Db::name('point_goods')->where(['id' => $goodsId, 'store_id' => $storeId, 'status' => 1])->lock(true)->find();
            if (!$goods || (int) $goods['stock'] < 1 || (int) $goods['points_need'] < 1) {
                throw new ApiError(409, 4002, '商品不可兑换或库存不足');
            }
            $cost = (int) $goods['points_need'];
            $account = Db::name('point_account')->where('member_id', $member)->lock(true)->find();
            if (!$account || (new OrderAssets())->availablePoints($member, (int) $account['balance']) < $cost) {
                throw new ApiError(409, 4001, '可用积分不足');
            }
            $exchange = [
                'exchange_no' => 'PE' . date('Ymd') . strtoupper(bin2hex(random_bytes(8))), 'request_id' => $requestId,
                'member_id' => $member, 'store_id' => $storeId, 'goods_id' => $goodsId, 'goods_name' => $goods['name'],
                'points_used' => $cost, 'redeem_code' => strtoupper(bin2hex(random_bytes(8))), 'status' => 0,
            ];
            $id = Db::name('point_exchange')->insertGetId($exchange);
            $balance = (int) $account['balance'] - $cost;
            Db::name('point_account')->where('id', $account['id'])->update(['balance' => $balance, 'version' => (int) $account['version'] + 1]);
            Db::name('point_goods')->where('id', $goodsId)->update(['stock' => (int) $goods['stock'] - 1, 'version' => (int) $goods['version'] + 1]);
            Db::name('point_log')->insert(['account_id' => $account['id'], 'store_id' => $storeId, 'change_type' => 3,
                'points_delta' => -$cost, 'balance_after' => $balance, 'ref_type' => 'exchange', 'ref_id' => $id, 'remark' => '兑换 ' . $goods['name']]);
            return $this->exchangeResult($exchange);
        });
    }

    private function store(int $preferred, int $home, array $active): int
    {
        if ($preferred && !in_array($preferred, $active, true)) throw new ApiError(400, 1001, '请选择启用的办理门店');
        return $preferred ?: (in_array($home, $active, true) ? $home : 0);
    }

    private function enabled(int $store): bool
    {
        return (bool) ($this->catalog->homeSettings($store)['point_mall_enabled'] ?? false);
    }

    private function exchangeResult(array $row): array
    {
        return ['exchange_no' => $row['exchange_no'], 'store_id' => (int) $row['store_id'], 'status' => (int) $row['status'],
            'redeem_code' => (int) $row['status'] === 0 ? $row['redeem_code'] : null];
    }
}
