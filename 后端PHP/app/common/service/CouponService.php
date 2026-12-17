<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use think\facade\Db;

/** 生日优惠券：生日前 30 天窗口内每年自动发放一张，有效期至生日当天 24 点，与积分抵扣互斥（业务规则 §30）。 */
final class CouponService
{
    public const AMOUNT_CENTS = 8000;
    public const WINDOW_DAYS = 30;

    /** 窗口 = 生日往前倒 30 天 ～ 生日当天；跨年时归属生日所在年。 */
    public function window(string $birthday): ?array
    {
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $birthday, $m)) return null;
        $today = strtotime('today');
        foreach ([(int) date('Y'), (int) date('Y') + 1] as $year) {
            $day = checkdate((int) $m[2], (int) $m[3], $year) ? (int) $m[3] : 28;
            $start = strtotime('-' . self::WINDOW_DAYS . ' days', mktime(0, 0, 0, (int) $m[2], $day, $year));
            $end = mktime(23, 59, 59, (int) $m[2], $day, $year);
            if ($today >= $start && $today <= $end) return ['year' => $year, 'start' => $start, 'end' => $end];
        }
        return null;
    }

    /** 卡包/我的生日横幅：窗口内信息态，无自助领取；仅对应发放消息未读时提示。 */
    public function birthdayState(string $member, string $birthday): array
    {
        $window = $this->window($birthday);
        $row = $window === null ? null : Db::name('member_coupon')
            ->where(['member_id' => $member, 'coupon_type' => 'birthday', 'coupon_year' => $window['year']])->find();
        return ['in_window' => $window !== null, 'coupon' => $row ? $this->view($row) : null,
            'notice_id' => $row ? $this->grantNoticeId($member, $row) : null];
    }

    /** 当前这张券对应的未读发放消息编号；已读或无消息时为 null。 */
    private function grantNoticeId(string $member, array $coupon): ?string
    {
        $expire = date('Y-m-d', strtotime($coupon['expire_at']));
        $rows = Db::name('member_message')->where(['member_id' => $member, 'type' => 'birthday', 'title' => '生日优惠券已发放'])
            ->whereNull('read_at')->order('id desc')->field('id,body')->select()->toArray();
        foreach ($rows as $row) {
            if (str_contains((string) $row['body'], $expire)) return (string) $row['id'];
        }
        return null;
    }

    public function configuredCents(): int
    {
        $raw = Db::name('sys_config')->where(['store_id' => 0, 'config_key' => 'birthday_coupon_amount'])->value('config_value');
        $yuan = $raw === null ? intdiv(self::AMOUNT_CENTS, 100) : (int) json_decode((string) $raw, true);
        return max(1, min(500, $yuan)) * 100;
    }

    public function configuredAmount(): string
    {
        return $this->money($this->configuredCents());
    }

    /** 自动发放懒触发：门店或顾客任一端先读取即发放，按年幂等。 */
    public function autoGrant(string $member): ?array
    {
        $birthday = (string) Db::name('member')->where('id', $member)->value('birthday');
        $window = $this->window($birthday);
        if ($window === null) return null;
        return $this->grant($member, $birthday, $this->configuredCents(), 'bday-auto-' . $member . '-' . $window['year']);
    }

    /** 自动发放落券：年度唯一配额，已持券不重发不改面额；发放成功写应用内消息。 */
    public function grant(string $member, string $birthday, int $cents, string $requestId): array
    {
        return Db::transaction(function () use ($member, $birthday, $cents, $requestId) {
            $previous = Db::name('member_coupon')->where(['member_id' => $member, 'request_id' => $requestId])->find();
            if ($previous) return ['granted' => false, 'coupon' => $this->view($previous)];
            $window = $this->window($birthday);
            if ($window === null) throw new ApiError(409, 4003, '不在生日发放窗口内');
            $existing = Db::name('member_coupon')
                ->where(['member_id' => $member, 'coupon_type' => 'birthday', 'coupon_year' => $window['year']])->lock(true)->find();
            if ($existing) return ['granted' => false, 'coupon' => $this->view($existing)];
            try {
                $id = Db::name('member_coupon')->insertGetId([
                    'member_id' => $member, 'coupon_type' => 'birthday', 'coupon_year' => $window['year'],
                    'amount' => $this->money($cents), 'status' => 1,
                    'expire_at' => date('Y-m-d H:i:s', $window['end']),
                    'request_id' => $requestId,
                ]);
            } catch (\think\db\exception\PDOException|\PDOException $e) {
                if (str_contains($e->getMessage(), 'uk_coupon_member_year')) {
                    $row = Db::name('member_coupon')
                        ->where(['member_id' => $member, 'coupon_type' => 'birthday', 'coupon_year' => $window['year']])->find();
                    if ($row) return ['granted' => false, 'coupon' => $this->view($row)];
                }
                throw $e;
            }
            $coupon = $this->view(Db::name('member_coupon')->where('id', $id)->find());
            $this->message($member, '生日优惠券已发放', '您的生日优惠券已发放：' . self::faceValue($coupon['amount']) . ' 元，有效期至 '
                . date('Y-m-d', strtotime($coupon['expire_at'])) . '（生日当天）24:00，无门槛抵减订单应付金额、不找零，与积分抵扣互斥、每单限用一张，可在「我的-卡包-优惠券」查看使用。');
            return ['granted' => true, 'coupon' => $coupon];
        });
    }

    /** 本年度已持生日券（无论渠道与状态），用于门店提醒消息。 */
    public function held(string $member, string $birthday): ?array
    {
        $year = $this->window($birthday)['year'] ?? (int) date('Y');
        $row = Db::name('member_coupon')
            ->where(['member_id' => $member, 'coupon_type' => 'birthday', 'coupon_year' => $year])->find();
        return $row ? $this->view($row) : null;
    }

    public static function faceValue(string $amount): string
    {
        return rtrim(rtrim($amount, '0'), '.');
    }

    public function list(string $member): array
    {
        $this->touch($member);
        $rows = Db::name('member_coupon')->where('member_id', $member)->order('id desc')->limit(50)->select()->toArray();
        return ['coupons' => array_map($this->view(...), $rows)];
    }

    public function usable(string $member): ?array
    {
        $this->touch($member);
        $row = Db::name('member_coupon')->where(['member_id' => $member, 'status' => 1])
            ->where('expire_at', '>=', date('Y-m-d H:i:s'))->order('id desc')->find();
        return $row ? $this->view($row) : null;
    }

    public function usableList(string $member): array
    {
        $this->touch($member);
        $rows = Db::name('member_coupon')->where(['member_id' => $member, 'status' => 1])
            ->where('expire_at', '>=', date('Y-m-d H:i:s'))->order('id desc')->select()->toArray();
        return array_map($this->view(...), $rows);
    }

    public function countUsable(string $member): int
    {
        $this->touch($member);
        return Db::name('member_coupon')->where(['member_id' => $member, 'status' => 1])
            ->where('expire_at', '>=', date('Y-m-d H:i:s'))->count();
    }

    /** 试算校验：本人未使用且未过期，抵扣 min(面额, 应付)。 */
    public function applied(string $member, int $couponId, int $totalCents): array
    {
        $row = Db::name('member_coupon')->where(['id' => $couponId, 'member_id' => $member, 'status' => 1])
            ->where('expire_at', '>=', date('Y-m-d H:i:s'))->find();
        if (!$row) throw new ApiError(409, 4003, '优惠券不可用，请重新试算');
        $cents = min((int) round((float) $row['amount'] * 100), $totalCents);
        return ['id' => (string) $row['id'], 'cents' => $cents];
    }

    /** 随订单事务占用；关单或全额退款时 release 恢复。 */
    public function reserve(string $member, int $couponId, int $orderId): void
    {
        $row = Db::name('member_coupon')->where(['id' => $couponId, 'member_id' => $member])->lock(true)->find();
        if (!$row || (int) $row['status'] !== 1 || strtotime($row['expire_at']) < time()) {
            throw new ApiError(409, 4003, '优惠券已不可用，请重新试算');
        }
        Db::name('member_coupon')->where('id', $couponId)->update([
            'status' => 2, 'used_at' => date('Y-m-d H:i:s'), 'order_id' => $orderId,
        ]);
    }

    public function release(array $order): void
    {
        if (empty($order['coupon_id'])) return;
        $row = Db::name('member_coupon')->where(['id' => $order['coupon_id'], 'order_id' => $order['id']])->lock(true)->find();
        if (!$row || (int) $row['status'] !== 2) return;
        Db::name('member_coupon')->where('id', $row['id'])->update([
            'status' => strtotime($row['expire_at']) >= time() ? 1 : 3, 'used_at' => null, 'order_id' => null,
        ]);
    }

    private function touch(string $member): void
    {
        $this->autoGrant($member);
        $this->expire($member);
    }

    /** 懒过期：到点翻状态，未使用券补写过期消息。 */
    private function expire(string $member): void
    {
        $rows = Db::name('member_coupon')->where(['member_id' => $member, 'status' => 1])
            ->where('expire_at', '<', date('Y-m-d H:i:s'))->select()->toArray();
        if (!$rows) return;
        Db::name('member_coupon')->whereIn('id', array_column($rows, 'id'))->update(['status' => 3]);
        foreach ($rows as $row) {
            if ($row['coupon_type'] !== 'birthday') continue;
            $this->message($member, '生日优惠券已过期', '您的 ' . self::faceValue($row['amount']) . ' 元生日优惠券已于 '
                . date('Y-m-d', strtotime($row['expire_at'])) . '（生日当天）24:00 过期未使用。生日快乐，欢迎到店护理。');
        }
    }

    private function message(string $member, string $title, string $body): void
    {
        // 消息必须挂一家真实门店：未归属会员沿用跟进口径，落第一家营业门店。
        $store = (int) Db::name('member')->where('id', $member)->value('store_id');
        if (!$store) $store = (int) Db::name('sys_store')->where('status', 1)->order('sort,id')->value('id');
        Db::name('member_message')->insert(['member_id' => $member, 'store_id' => $store,
            'type' => 'birthday', 'title' => $title, 'body' => $body]);
    }

    private function view(array $row): array
    {
        return ['id' => (string) $row['id'], 'type' => $row['coupon_type'], 'name' => '生日优惠券',
            'amount' => $row['amount'], 'status' => (int) $row['status'],
            'claimed_at' => $row['claimed_at'], 'expire_at' => $row['expire_at'], 'used_at' => $row['used_at']];
    }

    private function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}