<?php
declare(strict_types=1);

namespace app\common\middleware;

use app\common\http\ApiError;
use app\common\library\CustomerSessions;
use app\common\model\CustomerRead;
use Closure;
use think\Request;
use think\Response;

/** 保护需要登录的顾客接口，每次查询都检查账号状态。 */
final class CustomerAuth
{
    public function __construct(
        private CustomerSessions $sessions,
        private CustomerRead $customers
    ) {
    }

    /** 将服务端核验过的会员资料交给控制器，不从查询参数取会员编号。 */
    public function handle(Request $request, Closure $next): Response
    {
        if (!preg_match('/\ABearer ([a-f0-9]{64})\z/i', $request->header('authorization', ''), $match)) {
            throw new ApiError(401, 1002, '请先登录顾客端');
        }
        $id = $this->sessions->memberId($match[1]);
        $member = $id === null ? null : $this->customers->member($id);
        if ($member === null) {
            throw new ApiError(401, 1002, '登录已过期，请重新登录');
        }
        if ((int) $member['status'] !== 1) {
            throw new ApiError(403, 1003, '会员账号已停用，请联系门店');
        }
        $request->withMiddleware(['member_id' => $id, 'customer_member' => $member]);
        return $next($request);
    }
}
