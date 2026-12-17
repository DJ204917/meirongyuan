<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use think\facade\Db;

final class MemberMessages
{
    public function list(string $memberId): array
    {
        $rows = Db::name('member_message')->where('member_id', $memberId)->order('id desc')->limit(50)->select()->toArray();
        foreach ($rows as &$row) {
            $row['read'] = $row['read_at'] !== null;
            unset($row['read_at'], $row['reminder_id']);
        }
        unset($row);
        $latest = null;
        foreach ($rows as $row) {
            if (!$row['read']) { $latest = $row; break; }
        }
        return ['messages' => $rows, 'unread' => count(array_filter($rows, fn($row) => !$row['read'])), 'latest' => $latest];
    }

    public function read(string $memberId, int $id): void
    {
        $updated = Db::name('member_message')->where(['id' => $id, 'member_id' => $memberId])->whereNull('read_at')
            ->update(['read_at' => date('Y-m-d H:i:s')]);
        if (!$updated && !Db::name('member_message')->where(['id' => $id, 'member_id' => $memberId])->find()) {
            throw new ApiError(404, 1003, '消息不存在');
        }
    }
}