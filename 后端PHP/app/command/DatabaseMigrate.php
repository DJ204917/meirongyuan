<?php
declare(strict_types=1);

namespace app\command;

use PDO;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use Throwable;

final class DatabaseMigrate extends Command
{
    /** 注册数据库迁移指令。示例数据仅在显式传入 --seed 时导入。 */
    protected function configure(): void
    {
        $this->setName('db:migrate')
            ->setDescription('应用 MySQL 结构迁移')
            ->addOption('seed', null, Option::VALUE_NONE, '同时导入开发示例数据');
    }

    /** 按文件顺序执行迁移，记录版本及 SQL 校验和。 */
    protected function execute(Input $input, Output $output): int
    {
        $pdo = Db::connect()->connect();
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($database === '') {
            throw new RuntimeException('请先配置并创建目标数据库');
        }
        // 同一数据库仅允许一条迁移进程运行，锁随连接断开自动释放。
        $lock = 'tangkuai:' . sha1($database);
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $acquire->execute([$lock]);
        $locked = (int) $acquire->fetchColumn() === 1;
        $acquire->closeCursor();
        if (!$locked) {
            throw new RuntimeException('另一迁移正在运行，请稍后重试');
        }

        $root = $this->app->getRootPath() . 'database' . DIRECTORY_SEPARATOR;
        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migration (
                    version VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                    checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $files = $this->sqlFiles($root . 'migrations');
            foreach ($files as $file) {
                $this->migrateFile($pdo, $file, $output);
            }
            if ($input->getOption('seed')) {
                $this->seed($pdo, $this->sqlFiles($root . 'seeds'), $output);
            }
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lock]);
        }

        $output->writeln('数据库结构已就绪。');
        return 0;
    }

    private function sqlFiles(string $directory): array
    {
        $files = glob($directory . DIRECTORY_SEPARATOR . '*.sql');
        if (!$files) {
            throw new RuntimeException('找不到 SQL 文件：' . $directory);
        }
        sort($files, SORT_STRING);
        return $files;
    }

    private function migrateFile(PDO $pdo, string $file, Output $output): void
    {
        $version = pathinfo($file, PATHINFO_FILENAME);
        $sql = $this->readSql($file);
        $checksum = hash('sha256', str_replace("\r\n", "\n", $sql));
        $query = $pdo->prepare('SELECT checksum FROM schema_migration WHERE version = ?');
        $query->execute([$version]);
        $installed = $query->fetchColumn();
        $query->closeCursor();

        if ($installed !== false) {
            if (!hash_equals($installed, $checksum)) {
                throw new RuntimeException('已执行的迁移发生变化，请新增迁移文件：' . $version);
            }
            $output->writeln('已应用，跳过 ' . $version);
            return;
        }

        // MySQL 5.7 的 DDL 会隐式提交。文件可重复执行，全部成功后才登记。
        $this->executeSql($pdo, $sql);
        $pdo->prepare('INSERT INTO schema_migration (version, checksum) VALUES (?, ?)')->execute([$version, $checksum]);
        $output->writeln('已应用 ' . $version);
    }

    private function seed(PDO $pdo, array $files, Output $output): void
    {
        $pdo->beginTransaction();
        try {
            foreach ($files as $file) {
                $this->executeSql($pdo, $this->readSql($file));
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        $output->writeln('开发示例数据已导入。');
    }

    private function readSql(string $file): string
    {
        $sql = file_get_contents($file);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException('SQL 文件为空或不可读取：' . $file);
        }
        return $sql;
    }

    private function executeSql(PDO $pdo, string $sql): void
    {
        // 本项目 SQL 每条语句以行末分号结束，不包含 DELIMITER 或多行 SQL 字符串。
        $sql = preg_replace('/^\h*--[^\r\n]*$/m', '', $sql);
        $statements = preg_split('/;\h*(?:\r?\n|$)/', $sql, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($statements as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    }
}
