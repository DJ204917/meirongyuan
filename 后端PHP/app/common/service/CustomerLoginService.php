<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\CustomerSessions;
use app\common\library\WechatLoginClient;
use RuntimeException;
use think\facade\Db;

/** 将微信身份关联到唯一会员，同时建立积分账户和七天会话。 */
final class CustomerLoginService
{
    public function __construct(
        private WechatLoginClient $wechat,
        private CustomerSessions $sessions
    ) {
    }

    /** 同一登录凭证和请求编号只执行一次换取身份与建档。 */
    public function login(string $code, string $requestId): array
    {
        return $this->sessions->loginOnce($code, $requestId, function () use ($code): string {
            $identity = $this->wechat->exchange($code);
            return Db::transaction(function () use ($identity): string {
                $query = Db::name('member')->where('wx_appid', $identity['appid'])
                    ->where('wx_openid', $identity['openid'])->field('id,status');
                $member = (clone $query)->find();
                if ($member === null) {
                    // 联合唯一键处理同时首次登录。已有会员资料不作覆盖。
                    Db::execute(
                        'INSERT INTO `member` (`member_no`,`name`,`wx_appid`,`wx_openid`,`source`) ' .
                        'VALUES (?,?,?,?,2) ON DUPLICATE KEY UPDATE `id` = `id`',
                        ['WX' . strtoupper(bin2hex(random_bytes(9))), '微信顾客', $identity['appid'], $identity['openid']]
                    );
                    $member = $query->lock(true)->find();
                }
                if ($member === null) {
                    throw new RuntimeException('微信顾客档案创建失败');
                }
                if ((int) $member['status'] !== 1) {
                    throw new ApiError(403, 1003, '会员账号已停用，请联系门店');
                }
                // 老会员缺少积分账户时一并补齐，已有积分保持不变。
                Db::execute(
                    'INSERT INTO point_account (member_id) VALUES (?) ON DUPLICATE KEY UPDATE member_id = member_id',
                    [$member['id']]
                );
                return (string) $member['id'];
            });
        });
    }
}
