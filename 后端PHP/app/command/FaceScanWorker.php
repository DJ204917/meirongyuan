<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\FaceScanService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/** 持续处理已获顾客单独授权的豆包面诊任务。 */
final class FaceScanWorker extends Command
{
    protected function configure(): void
    {
        $this->setName('face:worker')->setDescription('处理顾客已授权的豆包面诊队列');
    }

    protected function execute(Input $input, Output $output): int
    {
        $scans = $this->app->make(FaceScanService::class);
        $scans->touchHeartbeat();
        $output->writeln('面诊队列运行中。停止服务请按 Ctrl+C。');
        while (true) {
            $scans->touchHeartbeat();
            $scans->processNext();
        }
    }
}
