<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;
use think\facade\Db;

final class AdminCreate extends Command
{
    protected function configure(): void
    {
        $this->setName('admin:create')->setDescription('初始化首个后台老板账号，从标准输入读取密码')
            ->addArgument('username', Argument::REQUIRED, '登录账号');
    }

    protected function execute(Input $input, Output $output): int
    {
        $username = (string) $input->getArgument('username');
        if (Db::name('sys_user')->where('role', 'boss')->find()) {
            $output->writeln('老板账号已存在，请由现有管理员分配权限。');
            return 1;
        }
        if (!preg_match('/\A[a-zA-Z0-9_.-]{3,64}\z/', $username)) {
            $output->writeln('账号须为 3 至 64 位字母、数字、点、横线或下划线。');
            return 1;
        }
        $output->writeln('输入后台密码（12 至 72 字节）后按回车。');
        $password = rtrim((string) fgets(STDIN), "\r\n");
        if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            $output->writeln('密码须为 12 至 72 字节。');
            return 1;
        }
        Db::name('sys_user')->insert(['username' => $username, 'name' => '总部管理员',
            'role' => 'boss', 'password_hash' => password_hash($password, PASSWORD_BCRYPT)]);
        $output->writeln('后台账号已创建。');
        return 0;
    }
}

