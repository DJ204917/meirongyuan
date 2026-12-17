<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\CheckoutReplay;
use app\common\library\MemberPhone;
use app\common\model\CustomerRead;
use app\common\model\CatalogRead;
use think\facade\Db;

/** P13 会员资料与可用资产汇总。 */
final class CustomerProfileService
{
    public function __construct(
        private CustomerRead $customers,
        private MemberPhone $phones,
        private CheckoutReplay $replay,
        private CatalogRead $catalog
    )
    {
    }

    /** 只使用鉴权中间件提供的会员记录，金额以两位小数字符串返回。 */
    public function profile(array $member): array
    {
        $id = (string) $member['id'];
        $personal = Db::name('member_profile')->where('member_id', $id)->field('display_id,avatar')->find();
        $displayId = $personal['display_id'] ?? $this->defaultId($id);
        $cards = $this->customers->cardTotals($id);
        $store = $this->customers->store((int) $member['store_id']);
        $row = Db::name('member')->where('id', $id)->field('birthday,phone')->find();
        $points = $this->customers->points($id);
        $coupons = new CouponService();
        return [
            'member' => [
                'id' => $id,
                'member_no' => $member['member_no'],
                'display_id' => $displayId,
                'avatar' => empty($personal['avatar']) ? '' : 'data:image/jpeg;base64,' . base64_encode($personal['avatar']),
                'name' => $member['name'],
                'phone_bound' => (bool) $member['phone_bound'],
                'phone_masked' => $member['phone_bound'] ? $this->phones->masked($row['phone'] ?? null) : '',
                'birthday' => (string) ($row['birthday'] ?? ''),
            ],
            'store' => $store ? ['id' => (int) $store['id'], 'name' => $store['name'], 'phone' => $store['phone']] : null,
            'stored_balance' => $this->amount((string) $cards['stored_balance']),
            'gift_balance' => $this->amount((string) $cards['gift_balance']),
            'remaining_times' => (int) $cards['remaining_times'],
            'points' => $points,
            'redeemable' => $this->redeemable((int) $member['store_id'], $points),
            'coupon_count' => $coupons->countUsable($id),
            'birthday_coupon' => $coupons->birthdayState($id, (string) ($row['birthday'] ?? '')),
            'scan_count' => Db::name('face_scan')->where(['member_id' => $id, 'status' => 1])->count(),
            'message_unread' => Db::name('member_message')->where(['member_id' => $id])->whereNull('read_at')->count(),
            'todos' => $this->customers->todoCounts($id),
        ];
    }

    /** 与积分商城同口径：办理门店开放商城时，启用、有库存且积分足够兑换的商品数。 */
    private function redeemable(int $homeStore, int $points): int
    {
        $active = Db::name('sys_store')->where('status', 1)->column('id');
        $storeId = in_array($homeStore, array_map('intval', $active), true) ? $homeStore : 0;
        if (!$storeId || !($this->catalog->homeSettings($storeId)['point_mall_enabled'] ?? false)) return 0;
        return Db::name('point_goods')->where(['store_id' => $storeId, 'status' => 1])
            ->where('stock', '>', 0)->where('points_need', '<=', $points)->count();
    }

    private function defaultId(string $id): string
    {
        $row = Db::name('member')->where('id', $id)->field('member_no,source,phone,phone_hash')->find();
        if (!$row) throw new ApiError(401, 1002, '登录已过期，请重新登录');
        if ((int) $row['source'] === 2 && $row['phone_hash'] !== null) {
            return $this->phones->forOwner($row['phone']) ?? $row['member_no'];
        }
        return $row['member_no'];
    }

    public function save(string $id, array $data): array
    {
        if (array_diff(array_keys($data), ['request_id', 'display_id', 'avatar', 'birthday'])
            || !is_string($data['display_id'] ?? null)
            || !preg_match('/\A[\x{4e00}-\x{9fff}A-Za-z0-9_-]{1,20}\z/u', $data['display_id'])) {
            throw new ApiError(400, 1001, 'ID 限 1 至 20 个汉字、字母、数字、下划线或短横线');
        }
        $birthday = null;
        if (array_key_exists('birthday', $data)) {
            $raw = $data['birthday'];
            if ($raw !== null && $raw !== '') {
                if (!is_string($raw) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $raw, $m)
                    || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    || $raw < '1900-01-01' || $raw > date('Y-m-d')) {
                    throw new ApiError(400, 1001, '生日须为不晚于今天的有效日期');
                }
                $birthday = $raw;
            }
        }
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        return $this->replay->once("profile:$id", $data['request_id'], $fingerprint, function () use ($id, $data, $birthday) {
            $fields = [];
            if (array_key_exists('avatar', $data)) {
                $fields['avatar'] = $this->thumbnail($data['avatar']);
            }
            try {
                Db::transaction(function () use ($id, $fields, $data, $birthday) {
                    $member = Db::name('member')->where('id', $id)->field('status')->lock(true)->find();
                    if (!$member || (int) $member['status'] !== 1) {
                        throw new ApiError(403, 1003, '会员账号不可用，请联系门店');
                    }
                    if (array_key_exists('birthday', $data)) {
                        Db::name('member')->where('id', $id)->update(['birthday' => $birthday]);
                    }
                    $custom = $data['display_id'] === $this->defaultId($id) ? null : $data['display_id'];
                    if ($custom !== null && preg_match('/\A1[3-9][0-9]{9}\z/', $custom)) {
                        throw new ApiError(400, 1001, '手机号形式的 ID 只能使用本人绑定的手机号');
                    }
                    if ($custom !== null && preg_match('/\A(?:WX|PH|MB)[a-f0-9]{18}\z/i', $custom)) {
                        throw new ApiError(400, 1001, '该格式为系统会员号，请换一个 ID');
                    }
                    $fields['display_id'] = $custom;
                    $profile = Db::name('member_profile')->where('member_id', $id);
                    if ((clone $profile)->lock(true)->value('member_id')) {
                        $profile->update($fields);
                    } else {
                        Db::name('member_profile')->insert(['member_id' => $id] + $fields);
                    }
                });
            } catch (\think\db\exception\PDOException|\PDOException $e) {
                if (str_contains($e->getMessage(), 'uk_profile_display_id')) {
                    throw new ApiError(409, 1001, '该 ID 已被使用，请换一个');
                }
                throw $e;
            }
            return ['saved' => true];
        });
    }

    /** 只保留压缩后的小图和像素，不保留上传文件或拍摄信息。 */
    private function thumbnail(mixed $encoded): string
    {
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (!$bytes || strlen($bytes) > 1048576) {
            throw new ApiError(400, 1001, '请选择 1 MB 以内的头像');
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 4096 || $info[0] * $info[1] > 8000000) {
            throw new ApiError(400, 1001, '请选择尺寸合适的 JPG、PNG 或 WebP 头像');
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) throw new ApiError(400, 1001, '无法读取头像，请重新选择');
        $side = min($info[0], $info[1]);
        $size = min($side, 256);
        $image = imagecreatetruecolor($size, $size);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, intdiv($info[0] - $side, 2), intdiv($info[1] - $side, 2),
            $size, $size, $side, $side);
        ob_start();
        try {
            imagejpeg($image, null, 85);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$jpeg) throw new ApiError(503, 9001, '头像处理失败，请稍后重试');
        return $jpeg;
    }

    private function amount(string $decimal): string
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        return $whole . '.' . str_pad($fraction, 2, '0');
    }
}
