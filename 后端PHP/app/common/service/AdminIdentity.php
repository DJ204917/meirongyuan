<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\CustomerSessions;
use think\facade\Db;
use think\Request;

final class AdminIdentity
{
    public const ROLES = ['boss' => '老板', 'manager' => '店长', 'front' => '前台', 'beautician' => '美容师'];
    public const COOKIE = 'tk_admin';
    private const TTL = 43200;

    public function __construct(private CustomerSessions $connection) {}

    public function login(string $username, string $password, string $ip, string $audience = 'a'): array
    {
        if (!preg_match('/\A[a-zA-Z0-9_.-]{3,64}\z/', $username) || strlen($password) > 72 || $password === '') {
            throw new ApiError(400, 1001, '账号或密码格式不正确');
        }
        $redis = $this->connection->redis();
        $attempts = 'a:failed:' . hash('sha256', strtolower($username));
        $ipAttempts = 'a:burst:' . hash('sha256', $ip);
        $reserve = <<<'LUA'
            if tonumber(redis.call('GET', KEYS[1]) or '0') >= 5 or tonumber(redis.call('GET', KEYS[2]) or '0') >= 50 then return 0 end
            if redis.call('INCR',KEYS[1]) == 1 then redis.call('EXPIRE',KEYS[1],900) end
            if redis.call('INCR',KEYS[2]) == 1 then redis.call('EXPIRE',KEYS[2],900) end
            return 1
            LUA;
        if ($redis->eval($reserve, 2, $attempts, $ipAttempts) !== 1) {
            throw new ApiError(429, 1002, '尝试次数过多，请在 15 分钟后重试');
        }
        $user = Db::name('sys_user')->where('username', $username)->find();
        $hash = $user['password_hash'] ?? '$2y$10$E55hAeYeHaaFdKn0S.eKcuH5/9LiBY0PT9Vc63bFoy4w.c4xHCH1m';
        if (!password_verify($password, $hash) || !$user || (int) $user['status'] !== 1 || !isset(self::ROLES[$user['role']])
            || !$this->allows($user['role'], $audience)) {
            throw new ApiError(401, 1002, '账号或密码错误，或账号已停用');
        }
        $redis->del($attempts);
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $redis->setex($this->key($token), self::TTL, json_encode([
            'id' => $user['id'], 'password' => hash('sha256', $hash), 'csrf' => $csrf, 'audience' => $audience,
        ], JSON_THROW_ON_ERROR));
        Db::name('sys_user')->where('id', $user['id'])->update(['last_login_at' => date('Y-m-d H:i:s')]);
        return ['token' => $token, 'token_type' => 'Bearer', 'expires_in' => self::TTL, 'csrf' => $csrf];
    }

    public function identify(Request $request): array
    {
        $audience = (string) $request->route('audience', 'a');
        $authorization = (string) $request->header('authorization', '');
        $bearer = preg_match('/\ABearer ([a-f0-9]{64})\z/', $authorization, $matches) === 1;
        $token = $bearer ? $matches[1] : ($audience === 'a' ? (string) $request->cookie(self::COOKIE, '') : '');
        if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            throw new ApiError(401, 1002, $audience === 's' ? '请先登录门店端' : '请先登录后台');
        }
        $redis = $this->connection->redis();
        $key = $this->key($token);
        $raw = $redis->get($key);
        $record = $raw ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        $user = $record ? Db::name('sys_user')->where('id', $record['id'])->find() : null;
        if (!$user || (int) $user['status'] !== 1 || !isset(self::ROLES[$user['role']])
            || !hash_equals($record['password'], hash('sha256', $user['password_hash']))) {
            $redis->del($key);
            throw new ApiError(401, 1002, '登录已失效，请重新登录');
        }
        if (($record['audience'] ?? '') !== $audience || !$this->allows($user['role'], $audience)) {
            throw new ApiError(403, 1003, '此账号会话不能访问当前业务端');
        }
        if (!$bearer && $request->isPost() && !hash_equals($record['csrf'], (string) $request->header('x-csrf-token', ''))) {
            throw new ApiError(403, 1003, '页面校验已失效，请刷新后重试');
        }
        $redis->expire($key, self::TTL);
        $user['store_ids'] = $this->storeIds((int) $user['id'], $user['role']);
        $user['token'] = $token;
        $user['csrf'] = $record['csrf'];
        $user['ip'] = (string) $request->server('REMOTE_ADDR', '');
        return $user;
    }

    public function storeIds(int $id, string $role): array
    {
        $stores = Db::name('sys_store')->where('status', 1);
        if ($role !== 'boss') {
            $grants = Db::name('sys_user_store')->where('user_id', $id)->column('store_id');
            if (!$grants) return [];
            $stores->whereIn('id', $grants);
        }
        return array_map('intval', $stores->column('id'));
    }

    public function logout(string $token): void
    {
        $this->connection->redis()->del($this->key($token));
    }

    private function allows(string $role,string $audience): bool
    {
        return $audience === 's' || ($audience === 'a' && in_array($role,['boss','manager'],true));
    }

    private function key(string $token): string
    {
        return 'a:token:' . hash('sha256', $token);
    }
}

