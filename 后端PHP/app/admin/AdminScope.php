<?php
declare(strict_types=1);

namespace app\admin;

use app\common\http\ApiError;
use app\common\service\AdminIdentity;
use think\db\Query;
use think\facade\Db;

final class AdminScope
{
    public const PERMISSIONS = [
        'manager' => ['staff','store','homepage','category','project','steps','product','step-product','recommend','script','member','cards','consume','point-ledger','scan','order','daily','reminder','goods','exchange','report','settings','log'],
        'front' => ['store','member','cards','consume','point-ledger','scan','order','reminder','exchange'],
        'beautician' => ['member','consume','scan','order','report','reminder'],
    ];

    public function __construct(public readonly array $user) {}

    public function can(string $resource): bool
    {
        return $this->boss() || in_array($resource, self::PERMISSIONS[$this->user['role']] ?? [], true);
    }

    public function boss(): bool { return $this->user['role'] === 'boss'; }
    public function manager(): bool { return $this->user['role'] === 'manager'; }
    public function beautician(): bool { return $this->user['role'] === 'beautician'; }
    public function owner(): int { return (int) $this->user['id']; }

    public function require(string $resource): void
    {
        if (!$this->can($resource)) self::denied();
    }

    public function store(int $store): void
    {
        if ($store <= 0 || !in_array($store, $this->user['store_ids'], true)) self::denied();
    }

    public function filter(Query $query, string $column = 'store_id', int $selected = 0): Query
    {
        if ($selected) {
            $this->store($selected);
            return $query->where($column, $selected);
        }
        if ($this->boss()) return $query;
        $stores = $this->user['store_ids'];
        return $stores ? $query->whereIn($column, $stores) : $query->whereRaw('1=0');
    }

    /** 会员档案跨店共享。美容师只能读取分配给自己或本人已有服务记录的会员。 */
    public function members(Query $query, string $key = 'm.id', string $beautician = 'm.beautician_id'): Query
    {
        if (!$this->boss() && !$this->user['store_ids']) return $query->whereRaw('1=0');
        if (!$this->beautician()) return $query;
        $own = $this->owner();
        return $query->where(function (Query $q) use ($key, $beautician, $own) {
            $q->where($beautician, $own)->whereExists(function (Query $visit) use ($key, $own) {
                $this->filter($visit->name('consume_log')->alias('served')
                    ->whereColumn('served.member_id', $key)->where('served.beautician_id', $own), 'served.store_id');
            }, 'OR');
        });
    }

    public function assignableStaffRoles(): array
    {
        $roles = match ($this->user['role']) {
            'boss' => ['manager', 'front', 'beautician'],
            'manager' => ['front', 'beautician'],
            default => [],
        };
        return array_intersect_key(AdminIdentity::ROLES, array_flip($roles));
    }

    /** 后台店长按归属或授权查看本店员工，写入仍使用 staff 的完整范围检查。 */
    public function visibleStaff(Query $query, int $store): Query
    {
        if ($store) $this->store($store);
        $ids = $store ? [$store] : $this->user['store_ids'];
        if (!$this->manager() || !$ids) return $query->whereRaw('1=0');
        return $query->whereIn('u.role', array_keys($this->assignableStaffRoles()))
            ->where(function (Query $q) use ($ids) {
                $q->whereIn('u.store_id', $ids)->whereExists(fn (Query $grants) => $grants
                    ->name('sys_user_store')->alias('g')->whereColumn('g.user_id', 'u.id')->whereIn('g.store_id', $ids), 'OR');
            });
    }

    /** 店长仅管理归属门店及全部门店授权均在其范围内的前台和美容师。 */
    public function staff(Query $query): Query
    {
        if ($this->boss()) return $query;
        $ids = $this->user['store_ids'];
        if (!$this->manager() || !$ids) return $query->whereRaw('1=0');
        return $query->whereIn('u.role', array_keys($this->assignableStaffRoles()))->whereIn('u.store_id', $ids)
            ->whereNotExists(fn (Query $q) => $q->name('sys_user_store')->alias('denied_grant')
                ->whereColumn('denied_grant.user_id', 'u.id')->whereNotIn('denied_grant.store_id', $ids));
    }

    public function audit(string $action, string $type, string $id, int $store, ?array $before, array $after, string $requestId): void
    {
        Db::name('sys_operation_log')->insert([
            'store_id' => $store ?: null, 'user_id' => $this->owner(), 'role' => $this->user['role'],
            'action' => $action, 'target_type' => $type, 'target_id' => $id,
            'request_id' => $requestId, 'ip' => $this->user['ip'] ?: null,
            'before_json' => $before === null ? null : json_encode($this->redact($before), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'after_json' => json_encode($this->redact($after), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function redact(array $record): array
    {
        return array_diff_key($record, array_flip(['phone','phone_hash','password','password_hash','wx_openid','wx_appid','verify_code','redeem_code','token']));
    }

    public static function denied(): never { throw new ApiError(403, 1003, '没有权限访问此项或目标不存在'); }

    public static function invalid(string $message): never { throw new ApiError(400, 1001, $message); }
}

