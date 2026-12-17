<?php
declare(strict_types=1);

namespace app\api\controller;

use app\common\http\ApiResponse;
use app\common\library\CustomerSessions;
use think\exception\HttpException;
use think\facade\Db;
use think\Response;

final class Health
{
    /** 确认 PHP 和 ThinkPHP 可以处理 HTTP 请求。 */
    public function index(): Response
    {
        return ApiResponse::json(['status' => 'up']);
    }

    /** 检查基础迁移均已登记，不返回内部连接信息。 */
    public function ready(CustomerSessions $sessions): Response
    {
        $versions = [
            '001_organization_catalog', '002_member_and_scan', '003_orders', '004_points_reminders', '005_checkout', '006_web_admin', '007_store_config',
            '008_member_profile', '009_face_scan_and_simulated_payment', '010_member_wallet_and_split_payment',
        ];
        try {
            $count = Db::name('schema_migration')->whereIn('version', $versions)->count();
        } catch (\PDOException | \think\db\exception\DbException) {
            throw new HttpException(503);
        }
        if ((int) $count !== count($versions)) {
            throw new HttpException(503);
        }
        $sessions->checkConnection();
        return ApiResponse::json(['database' => 'ready', 'redis' => 'ready']);
    }
}
