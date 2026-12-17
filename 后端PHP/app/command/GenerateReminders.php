<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\StoreReminders;
use DateTimeImmutable;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

final class GenerateReminders extends Command
{
    protected function configure(): void
    {
        $this->setName('reminder:generate')->setDescription('按营业门店的规则生成当日护理、生日和次卡待办');
    }

    protected function execute(Input $input, Output $output): int
    {
        $generator = $this->app->make(StoreReminders::class);
        $today = new DateTimeImmutable('today');
        $count = 0;
        foreach (Db::name('sys_store')->where('status',1)->order('id')->column('id') as $store) {
            $count += $generator->generate((int)$store,$today);
        }
        $output->writeln("新增 {$count} 条门店待办。");
        return 0;
    }
}
