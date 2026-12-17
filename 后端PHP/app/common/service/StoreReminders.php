<?php
declare(strict_types=1);

namespace app\common\service;

use app\admin\AdminWorkspace;
use app\common\model\CatalogRead;
use DateTimeImmutable;
use think\facade\Db;

final class StoreReminders
{
    public function __construct(private AdminWorkspace $workspace, private CatalogRead $catalog, private CouponService $coupons) {}

    /** 门店在职员工角色表；跟进服务人优先归属美容师，否则落店长。 */
    public static function ownerMap(int $store): array
    {
        return Db::name('sys_user')->alias('u')->join('sys_user_store g','g.user_id=u.id')
            ->where(['g.store_id'=>$store,'u.status'=>1])->order('u.id')->column('u.role','u.id');
    }

    public static function pickOwner(array $member, array $staff): ?int
    {
        $owner = $member['beautician_id'];
        if (($staff[(int)$owner] ?? '') !== 'beautician') $owner = array_search('manager',$staff,true) ?: null;
        return $owner ? (int)$owner : null;
    }

    /** 一次仅处理一家门店。生日/次卡优先归属建档门店，无归属会员落第一家营业门店；周期沿用最后服务门店。 */
    public function generate(int $store, DateTimeImmutable $today): int
    {
        $config = $this->workspace->settings($store);
        $staff = self::ownerMap($store);
        $date = $today->format('Y-m-d');
        // 生日窗口结束（生日当天过完）自动关闭遗留生日跟进，不计入本周联系数。
        Db::name('reminder')->where(['store_id' => $store, 'type' => 2, 'status' => 0])->where('ref_date', '<', $date)
            ->update(['status' => 2, 'result_note' => '生日窗口结束', 'done_at' => $date . ' 00:00:00']);
        // 预约日过后自动关闭到店预约跟进，预约本身到期完结，顾客可再约。
        Db::name('reminder')->where(['store_id' => $store, 'type' => 4, 'status' => 0])->where('ref_date', '<', $date)
            ->update(['status' => 2, 'result_note' => '预约日已过', 'done_at' => $date . ' 00:00:00']);
        Db::name('visit_appointment')->where(['store_id' => $store, 'status' => 1])->where('visit_date', '<', $date)->update(['status' => 3]);
        $first = (int) Db::name('sys_store')->where('status',1)->order('sort,id')->value('id');
        $window = [];
        for ($offset = 0; $offset <= 30; $offset++) $window[$today->modify("+$offset days")->format('m-d')] = $offset;
        $count = 0;
        $after = 0;
        do {
            $members = Db::name('member')->alias('m')->where('m.status',1)->where('m.id','>',$after)
                ->whereRaw('(m.store_id=? OR (m.store_id=0 AND ?=?) OR EXISTS (SELECT 1 FROM consume_log c WHERE c.member_id=m.id AND c.store_id=? AND c.verified_at=m.last_visit_at))',[$store,$store,$first,$store])
                ->field('m.id,m.store_id,m.birthday,m.last_visit_at,m.beautician_id')->order('m.id')->limit(300)->select()->toArray();
            if (!$members) break;
            $ids = array_column($members,'id');
            $low = Db::name('member_card')->whereIn('member_id',$ids)->where(['card_type'=>2,'status'=>1])
                ->where('remain_times','<=',(int)$config['low_card_threshold'])
                ->whereRaw('(expire_at IS NULL OR expire_at>=?) AND (store_scope IS NULL OR store_scope=? OR FIND_IN_SET(?,store_scope)>0)',[$date,'',$store])
                ->fieldRaw('member_id,MIN(remain_times) AS remaining')->group('member_id')->select()->toArray();
            $cards = array_column($low,'remaining','member_id');
            $visits = Db::name('consume_log')->alias('c')->join('member m','m.id=c.member_id AND m.last_visit_at=c.verified_at')
                ->leftJoin('order o','o.id=c.order_id')->leftJoin('project p','p.id=o.project_id')
                ->whereIn('c.member_id',$ids)->where('c.store_id',$store)->order('c.id')
                ->field('c.member_id,o.project_id,o.project_name,p.cycle_days')->select()->toArray();
            $latest = array_column($visits,null,'member_id');
            $local = $this->catalog->overrides($store,'project',array_filter(array_column($visits,'project_id')));
            // 待处理不重复生成；已忽略 30 天内不再打扰；已联系后条件仍满足次日可再生成。
            $guard = Db::name('reminder')->whereIn('member_id',$ids)
                ->whereRaw('(status=0 OR (status=2 AND done_at>=?))',[$today->modify('-30 days')->format('Y-m-d 00:00:00')])
                ->field('member_id,type')->select()->toArray();
            $blocked = array_fill_keys(array_map(fn($row)=>$row['member_id'].':'.$row['type'],$guard),true);
            foreach ($members as $member) {
                $after = $id = $member['id'];
                $owner = self::pickOwner($member, $staff);
                $messages = [];
                $visit = $latest[$id] ?? null;
                $home = (int)$member['store_id'] === $store || ((int)$member['store_id'] === 0 && $store === $first);
                if ($visit || ($home && $member['last_visit_at'] && !Db::name('consume_log')->where('member_id',$id)->count())) {
                    $days = (int)($local[$visit['project_id'] ?? 0]['cycle_days'] ?? $visit['cycle_days'] ?? $config['cycle_days']);
                    $delay = max(0,$days-(int)$config['cycle_lead_days']);
                    $last = new DateTimeImmutable($member['last_visit_at']);
                    if ($days>0 && $last->modify("+$delay days")->format('Y-m-d')===$date) {
                        $name = $visit['project_name'] ?? '护理';
                        $messages[1] = [$date,$last->format('m-d')." 做过{$name}，护理周期 {$days} 天，建议联系顾客预约。"];
                    }
                }
                $md = substr((string)$member['birthday'],5);
                if ($md !== '' && isset($window[$md])) $this->coupons->autoGrant((string)$id);
                if ($home && $md !== '' && isset($window[$md])) {
                    $offset = $window[$md];
                    $occurrence = $today->modify("+$offset days")->format('Y-m-d');
                    $messages[2] = [$occurrence,$offset === 0 ? '今天是顾客生日，可发送祝福。'
                        : "$offset 天后（".substr($occurrence,5)."）是顾客生日，可发送祝福。"];
                }
                if ($home && isset($cards[$id])) $messages[3] = [$date,"次卡剩余 {$cards[$id]} 次，可联系顾客安排续卡。"];
                foreach ($messages as $type=>[$ref,$content]) {
                    if (isset($blocked[$id.':'.$type])) continue;
                    $count += Db::execute('INSERT INTO reminder (store_id,member_id,type,ref_date,content,owner_id)
                        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',[$store,$id,$type,$ref,$content,$owner]);
                }
            }
        } while (count($members)===300);
        // 到店预约补建：预约成功时已即写，这里兜底每日生成（幂等，不复活已关闭行）。
        $appointments = Db::name('visit_appointment')->alias('a')->join('member m','m.id=a.member_id')
            ->where(['a.store_id'=>$store,'a.status'=>1])->where('a.visit_date','>=',$date)
            ->field('a.member_id,a.visit_date,a.time_slot,a.note,m.beautician_id')->select()->toArray();
        foreach ($appointments as $appointment) {
            $count += Db::execute('INSERT INTO reminder (store_id,member_id,type,ref_date,content,owner_id)
                VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',[$store,$appointment['member_id'],4,$appointment['visit_date'],
                VisitAppointments::content($appointment['visit_date'],(int)$appointment['time_slot'],(string)($appointment['note'] ?? '')),
                self::pickOwner($appointment,$staff)]);
        }
        return $count;
    }
}