<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;
use Closure;
use Predis\Client;
use Predis\PredisException;

/** 顾客会话与成功登录结果分别保存七天、五分钟。 */
final class CustomerSessions
{
    public const LIFETIME = 7 * 86400;
    private const REPLAY_TTL = 300;

    public function redis(): Client
    {
        $params = [
            'scheme' => 'tcp',
            'host' => config('customer.redis_host'),
            'port' => config('customer.redis_port'),
            'timeout' => 1.5,
            'read_write_timeout' => 2,
        ];
        $password = config('customer.redis_pass');
        if ($password !== '') {
            $params['password'] = $password;
        }
        return new Client($params);
    }

    private function tokenKey(string $token): string
    {
        return 'c:token:' . hash('sha256', $token);
    }

    /** 启动检查使用已配置的 Redis 身份验证连接。 */
    public function checkConnection(): void
    {
        try {
            if ((string) $this->redis()->ping() === 'PONG') {
                return;
            }
        } catch (PredisException) {
            // 仅返回依赖状态，避免泄露连接信息。
        }
        throw new ApiError(503, 9001, '登录服务暂未就绪，请稍后重试');
    }

    /** 只信任 Redis 中的会员编号，令牌到期后返回空。 */
    public function memberId(string $token): ?string
    {
        $id = $this->redis()->get($this->tokenKey($token));
        return is_string($id) && ctype_digit($id) && $id !== '0' ? $id : null;
    }

    /** 仅凭完整登录凭据和原请求编号重放成功响应。 */
    public function loginOnce(string $code, string $requestId, Closure $resolveMember, string $flow = 'wechat'): array
    {
        $redis = $this->redis();
        $prefix = $flow === 'wechat' ? 'idem:c:login:' : 'idem:c:login:' . $flow . ':';
        $key = $prefix . hash('sha256', config('customer.wx_appid') . ':' . $requestId . ':' . $code);
        $lock = $key . ':lock';
        $owner = bin2hex(random_bytes(16));
        $cached = $redis->get($key);
        if ($cached !== null) {
            return json_decode($cached, true, 8, JSON_THROW_ON_ERROR);
        }
        if ($redis->set($lock, $owner, 'EX', 30, 'NX') === null) {
            // 并发首包可能仍在向微信换取身份。等待首包发布结果，避免再次消费 code。
            $deadline = microtime(true) + 6;
            do {
                usleep(80000);
                $cached = $redis->get($key);
                if ($cached !== null) {
                    return json_decode($cached, true, 8, JSON_THROW_ON_ERROR);
                }
            } while (microtime(true) < $deadline && $redis->exists($lock));
            throw new ApiError(503, 9001, '本次登录未完成，请重试');
        }

        try {
            $cached = $redis->get($key);
            if ($cached !== null) {
                return json_decode($cached, true, 8, JSON_THROW_ON_ERROR);
            }
            $memberId = $resolveMember();
            $token = bin2hex(random_bytes(32));
            $result = ['token' => $token, 'token_type' => 'Bearer', 'expires_in' => self::LIFETIME];
            $write = <<<'LUA'
                if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
                redis.call('SET', KEYS[2], ARGV[2], 'EX', ARGV[3])
                redis.call('SET', KEYS[3], ARGV[4], 'EX', ARGV[5])
                return 1
                LUA;
            if ($redis->eval($write, 3, $lock, $this->tokenKey($token), $key, $owner, $memberId,
                self::LIFETIME, json_encode($result, JSON_THROW_ON_ERROR), self::REPLAY_TTL) !== 1) {
                throw new ApiError(503, 9001, '登录超时，请重试');
            }
            return $result;
        } finally {
            $redis->eval(
                "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0",
                1, $lock, $owner
            );
        }
    }
}
