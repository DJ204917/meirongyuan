<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\CheckoutReplay;
use app\common\library\CustomerSessions;
use app\common\library\CustomerSms;
use app\common\library\MemberPhone;
use app\common\library\WechatLoginClient;
use think\facade\Db;

/** 验证手机号后复用顾客会员档案和现有令牌。 */
final class PhoneLoginService
{
    private const CODE_TTL = 300;
    private const RESEND_AFTER = 60;

    public function __construct(
        private MemberPhone $phones,
        private CustomerSessions $sessions,
        private CheckoutReplay $replay,
        private CustomerSms $sms,
        private WechatLoginClient $wechat,
    ) {
    }

    public function send(array $input, string $remoteIp): array
    {
        $phone = $input['phone'];
        $mode = $this->sms->mode($phone, $remoteIp);
        $phoneKey = 'c:sms:' . $this->phones->digest('sms-phone-' . $mode, $phone);
        return $this->replay->once($phoneKey, $input['request_id'], $phoneKey, function () use ($mode, $phone, $phoneKey, $remoteIp) {
            $redis = $this->sessions->redis();
            $ipKey = 'c:sms:ip:' . $this->phones->digest('sms-ip-' . $mode, $remoteIp);
            $reserve = <<<'LUA'
                if redis.call('EXISTS', KEYS[1]) == 1 then return 1 end
                if tonumber(redis.call('GET', KEYS[2]) or '0') >= 5 then return 2 end
                if tonumber(redis.call('GET', KEYS[3]) or '0') >= 30 then return 3 end
                redis.call('SET', KEYS[1], '1', 'EX', ARGV[1])
                if redis.call('INCR', KEYS[2]) == 1 then redis.call('EXPIRE', KEYS[2], 86400) end
                if redis.call('INCR', KEYS[3]) == 1 then redis.call('EXPIRE', KEYS[3], 3600) end
                return 0
                LUA;
            $limited = $redis->eval($reserve, 3, $phoneKey . ':cooldown', $phoneKey . ':day', $ipKey, self::RESEND_AFTER);
            if ($limited !== 0) {
                throw new ApiError(429, 1101, match ($limited) {
                    1 => '验证码发送过于频繁，请等待 60 秒',
                    2 => '该手机号已达验证码发送上限，请稍后再试',
                    default => '验证码请求过多，请稍后再试',
                });
            }
            $challenge = bin2hex(random_bytes(16));
            $code = sprintf('%06d', random_int(0, 999999));
            $digest = $this->phones->digest('sms-code', "$phoneKey:$challenge:$code");
            $this->sms->send($mode, $phone, $code, $challenge);
            $save = <<<'LUA'
                redis.call('DEL', KEYS[1])
                redis.call('HSET', KEYS[1], 'challenge', ARGV[1], 'digest', ARGV[2], 'attempts', 0)
                redis.call('EXPIRE', KEYS[1], ARGV[3])
                LUA;
            $redis->eval($save, 1, $phoneKey, $challenge, $digest, self::CODE_TTL);
            return ['challenge' => $challenge, 'resend_after' => self::RESEND_AFTER, 'expires_in' => self::CODE_TTL,
                'local_preview' => $mode === 'local'];
        });
    }

    public function login(array $input, string $remoteIp): array
    {
        $phone = $input['phone'];
        $mode = $this->sms->mode($phone, $remoteIp);
        $phoneKey = 'c:sms:' . $this->phones->digest('sms-phone-' . $mode, $phone);
        $challenge = $input['challenge'];
        $digest = $this->phones->digest('sms-code', "$phoneKey:$challenge:{$input['code']}");
        $requestId = $input['request_id'];
        return $this->sessions->loginOnce($digest, $requestId, function () use ($input, $phone, $mode, $phoneKey, $challenge, $digest, $requestId) {
            $this->claim($phoneKey, $challenge, $digest, $requestId);
            $identity = null;
            if ($input['wx_code'] !== '') {
                try {
                    $identity = $this->wechat->exchange($input['wx_code']);
                } catch (ApiError $e) {
                    // 演练通道微信不可用时回落独立手机号档案；正式通道照旧报错。
                    if ($mode !== 'local') throw $e;
                }
            }
            return $this->resolveMember($phone, $mode, $identity);
        }, 'sms');
    }

    /** 已登录顾客绑定手机号：复用登录验证码通道，已绑定或号码被占用时拒绝。 */
    public function bind(string $member, array $input, string $remoteIp): array
    {
        $phone = $input['phone'];
        $mode = $this->sms->mode($phone, $remoteIp);
        $phoneKey = 'c:sms:' . $this->phones->digest('sms-phone-' . $mode, $phone);
        $challenge = $input['challenge'];
        $digest = $this->phones->digest('sms-code', "$phoneKey:$challenge:{$input['code']}");
        $requestId = $input['request_id'];
        return $this->replay->once("bind:$member", $requestId, $digest, function () use ($member, $phone, $mode, $phoneKey, $challenge, $digest, $requestId) {
            $this->claim($phoneKey, $challenge, $digest, $requestId);
            $phoneHash = hex2bin($this->phones->digest($mode === 'local' ? 'preview-phone-lookup' : 'phone-lookup', $phone));
            return Db::transaction(function () use ($member, $phone, $phoneHash) {
                $row = Db::name('member')->where('id', $member)->lock(true)->find();
                if (!$row || (int) $row['status'] !== 1) {
                    throw new ApiError(403, 1003, '会员账号已停用，请联系门店');
                }
                if ($row['phone_hash'] !== null) {
                    throw new ApiError(409, 1104, '已绑定手机号，无需重复绑定');
                }
                if (Db::name('member')->where('phone_hash', $phoneHash)->where('id', '<>', $member)->find()) {
                    throw new ApiError(409, 1104, '该手机号已绑定其他会员，请联系门店');
                }
                $encrypted = $this->phones->encrypt($phone);
                Db::name('member')->where('id', $member)->update(['phone' => $encrypted, 'phone_hash' => $phoneHash]);
                return ['bound' => true, 'phone_masked' => $this->phones->masked($encrypted)];
            });
        });
    }

    /** 校验与占用在同一次 Redis 操作中完成。只允许同一请求恢复提交。 */
    private function claim(string $phoneKey, string $challenge, string $digest, string $requestId): void
    {
        $verify = <<<'LUA'
            if redis.call('HGET', KEYS[1], 'challenge') ~= ARGV[1] then return 1 end
            local used = redis.call('HGET', KEYS[1], 'used')
            if used then
                if used == ARGV[3] and redis.call('HGET', KEYS[1], 'digest') == ARGV[2] then return 0 end
                return 1
            end
            if tonumber(redis.call('HGET', KEYS[1], 'attempts')) >= 5 then return 2 end
            if redis.call('HGET', KEYS[1], 'digest') ~= ARGV[2] then
                if redis.call('HINCRBY', KEYS[1], 'attempts', 1) >= 5 then return 2 end
                return 3
            end
            redis.call('HSET', KEYS[1], 'used', ARGV[3])
            return 0
            LUA;
        $state = $this->sessions->redis()->eval($verify, 1, $phoneKey, $challenge, $digest, $requestId);
        if ($state !== 0) {
            throw new ApiError(400, $state === 3 ? 1102 : 1103, match ($state) {
                2 => '验证码错误次数过多，请重新获取',
                3 => '验证码不正确，请重新输入',
                default => '验证码已失效，请重新获取',
            });
        }
    }

    private function resolveMember(string $phone, string $mode, ?array $identity): string
    {
        $phoneHash = hex2bin($this->phones->digest($mode === 'local' ? 'preview-phone-lookup' : 'phone-lookup', $phone));
        return Db::transaction(function () use ($phone, $phoneHash, $identity) {
            $byPhone = Db::name('member')->where('phone_hash', $phoneHash)->lock(true)->find();
            $byWechat = $identity ? Db::name('member')->where([
                'wx_appid' => $identity['appid'], 'wx_openid' => $identity['openid'],
            ])->lock(true)->find() : null;

            // 手机号为主凭证：档案冲突时降级为只登录不合并，不再要求门店核实关联。
            $member = $byPhone ?: ($byWechat && $byWechat['phone_hash'] === null ? $byWechat : null);
            if ($member && (int) $member['status'] !== 1) {
                throw new ApiError(403, 1003, '会员账号已停用，请联系门店');
            }
            if (!$member) {
                $attachWx = $identity && !$byWechat;
                $memberId = Db::name('member')->insertGetId([
                    'member_no' => 'PH' . strtoupper(bin2hex(random_bytes(9))), 'name' => '手机顾客',
                    'phone' => $this->phones->encrypt($phone), 'phone_hash' => $phoneHash, 'source' => 2,
                    'wx_appid' => $attachWx ? $identity['appid'] : null, 'wx_openid' => $attachWx ? $identity['openid'] : null,
                ]);
            } else {
                $memberId = $member['id'];
                $update = [];
                if (!$byPhone) {
                    $update += ['phone' => $this->phones->encrypt($phone), 'phone_hash' => $phoneHash];
                }
                if ($identity && !$member['wx_openid'] && (!$byWechat || $byWechat['id'] === $member['id'])) {
                    $update += ['wx_appid' => $identity['appid'], 'wx_openid' => $identity['openid']];
                }
                if ($update) {
                    Db::name('member')->where('id', $memberId)->update($update);
                }
            }
            Db::execute('INSERT INTO point_account (member_id) VALUES (?) ON DUPLICATE KEY UPDATE member_id = member_id',
                [$memberId]);
            return (string) $memberId;
        });
    }
}
