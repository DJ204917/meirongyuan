<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\CheckoutService;
use app\common\service\PaymentService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;
use Throwable;

/** 处理超时未付款的微信订单。 */
final class CloseOnlineOrders extends Command
{
    protected function configure(): void
    {
        $this->setName('order:close-timeout')->setDescription('处理超时的微信订单');
    }

    protected function execute(Input $input, Output $output): int
    {
        $payment = $this->app->make(PaymentService::class);
        $orders = Db::name('order')->where('status', 0)->whereIn('requested_pay_type', [CheckoutService::WECHAT, CheckoutService::CARD_WECHAT])
            ->where('created_at', '<=', date('Y-m-d H:i:s', time() - CheckoutService::ONLINE_MINUTES * 60))
            ->order('id asc')->limit(100)->column('order_no');
        $closed = $failed = 0;
        foreach ($orders as $no) {
            try {
                $closed += (int) $payment->expire($no);
            } catch (Throwable $error) {
                $failed++;
                $output->writeln('稍后重试 ' . $no . '，错误类型 ' . get_class($error));
            }
        }
        $output->writeln("本批关闭 {$closed} 笔，待重试 {$failed} 笔。");
        return $failed ? 1 : 0;
    }
}
