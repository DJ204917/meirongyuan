<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use think\facade\Db;

/** 到店预约：与面诊预约分离；成功即落门店待跟进（type 4），取消/过期自动关闭跟进（业务规则 §31）。 */
final class VisitAppointments
{
    public const SLOTS = [1 => '上午 09:00-12:00', 2 => '下午 12:00-18:00', 3 => '晚间 18:00-21:00'];
    public const WINDOW_DAYS = 30;

    public static function content(string $date, int $slot, string $note = ''): string
    {
        return '到店预约 ' . substr($date, 5) . ' ' . (self::SLOTS[$slot] ?? '') . ($note !== '' ? '（' . $note . '）' : '');
    }

    public function current(string $member): array
    {
        $row = Db::name('visit_appointment')->alias('a')->join('sys_store s', 's.id=a.store_id')
            ->where(['a.member_id' => $member, 'a.status' => 1])->field('a.id,a.visit_date,a.time_slot,a.note,a.store_id,s.name as store_name')->find();
        return ['appointment' => $row ? $this->view($row) : null];
    }

    public function book(array $member, int $storeId, string $date, int $slot, string $note, string $requestId): array
    {
        $store = Db::name('sys_store')->where(['id' => $storeId, 'status' => 1])->field('id,name')->find();
        if (!$store) throw new ApiError(409, 1001, '请选择有效的预约门店');
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) || strtotime($date) === false) throw new ApiError(400, 1001, '预约日期格式不正确');
        $today = strtotime('today');
        if (strtotime($date) < $today || strtotime($date) > strtotime('+' . self::WINDOW_DAYS . ' days', $today)) {
            throw new ApiError(400, 1001, '预约日期须在今天起 30 天内');
        }
        if (!isset(self::SLOTS[$slot])) throw new ApiError(400, 1001, '请选择预约时段');
        if (mb_strlen($note) > 100) throw new ApiError(400, 1001, '备注不能超过 100 字');
        return Db::transaction(function () use ($member, $storeId, $date, $slot, $note, $requestId, $store) {
            $previous = Db::name('visit_appointment')->where(['member_id' => $member['id'], 'request_id' => $requestId])->find();
            if ($previous) return ['appointment' => $this->view($previous + ['store_name' => $store['name']])];
            $active = Db::name('visit_appointment')->where(['member_id' => $member['id'], 'status' => 1])
                ->where('visit_date', '>=', date('Y-m-d'))->lock(true)->find();
            if ($active) throw new ApiError(409, 1001, '已有有效预约，可先取消再重新预约');
            $id = (int) Db::name('visit_appointment')->insertGetId([
                'member_id' => $member['id'], 'store_id' => $storeId, 'visit_date' => $date,
                'time_slot' => $slot, 'note' => $note !== '' ? $note : null, 'status' => 1, 'request_id' => $requestId,
            ]);
            $this->followup($member, $storeId, $date, $slot, $note);
            return ['appointment' => $this->view(['id' => $id, 'visit_date' => $date, 'time_slot' => $slot,
                'note' => $note, 'store_id' => $storeId, 'store_name' => $store['name']])];
        });
    }

    public function cancel(string $member, string $id): array
    {
        return Db::transaction(function () use ($member, $id) {
            $row = Db::name('visit_appointment')->where(['id' => $id, 'member_id' => $member, 'status' => 1])->lock(true)->find();
            if (!$row) throw new ApiError(404, 404, '未找到可取消的预约');
            Db::name('visit_appointment')->where('id', $id)->update(['status' => 2]);
            Db::name('reminder')->where(['type' => 4, 'member_id' => $member, 'ref_date' => $row['visit_date'], 'status' => 0])
                ->update(['status' => 2, 'result_note' => '顾客取消预约', 'done_at' => date('Y-m-d H:i:s')]);
            return ['cancelled' => true];
        });
    }

    /** 预约成功即写待跟进；同键已关闭/已联系行复活为待处理（取消后重约同日期）。 */
    private function followup(array $member, int $store, string $date, int $slot, string $note): void
    {
        $staff = StoreReminders::ownerMap($store);
        $owner = StoreReminders::pickOwner($member, $staff);
        $content = self::content($date, $slot, $note);
        $existing = Db::name('reminder')->where(['type' => 4, 'member_id' => $member['id'], 'ref_date' => $date])->lock(true)->find();
        if ($existing) {
            Db::name('reminder')->where('id', $existing['id'])->update([
                'store_id' => $store, 'status' => 0, 'content' => $content, 'owner_id' => $owner, 'result_note' => null, 'done_at' => null,
            ]);
        } else {
            Db::name('reminder')->insert(['store_id' => $store, 'member_id' => $member['id'], 'type' => 4,
                'ref_date' => $date, 'content' => $content, 'owner_id' => $owner]);
        }
    }

    private function view(array $row): array
    {
        return ['id' => (string) $row['id'], 'visit_date' => $row['visit_date'], 'time_slot' => (int) $row['time_slot'],
            'slot_name' => self::SLOTS[(int) $row['time_slot']] ?? '', 'note' => (string) ($row['note'] ?? ''),
            'store_id' => (int) $row['store_id'], 'store_name' => (string) $row['store_name'],
            'past' => strtotime($row['visit_date']) < strtotime('today')];
    }
}