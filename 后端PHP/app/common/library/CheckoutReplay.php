<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;
use Closure;
use Predis\Client;

/** 保存五分钟内的同一请求响应及十分钟内可确认的试算。 */
final class CheckoutReplay
{
    private function redis(): Client
    {
        return new Client(array_filter([
            'host' => config('customer.redis_host'), 'port' => config('customer.redis_port'),
            'password' => config('customer.redis_pass'), 'timeout' => 1.5, 'read_write_timeout' => 2,
        ]));
    }

    public function once(string $scope, string $request, string $fingerprint, Closure $run): array
    {
        $redis = $this->redis();
        $key = 'idem:checkout:' . hash('sha256', $scope . ':' . $request);
        $previous = $redis->get($key);
        if ($previous === null) {
            $lock = $key . ':lock';
            $owner = bin2hex(random_bytes(12));
            if ($redis->set($lock, $owner, 'EX', 25, 'NX') === null) {
                throw new ApiError(409, 9001, '正在处理上一次请求，请稍后重试');
            }
            try {
                $previous = $redis->get($key);
                if ($previous === null) {
                    $result = $run();
                    $redis->setex($key, 300, json_encode([$fingerprint, $result], JSON_THROW_ON_ERROR));
                    return $result;
                }
            } finally {
                $redis->eval(
                    "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0",
                    1, $lock, $owner
                );
            }
        }
        [$saved, $result] = json_decode($previous, true, 12, JSON_THROW_ON_ERROR);
        if (!hash_equals($saved, $fingerprint)) {
            throw new ApiError(409, 1001, '请求编号已用于其他提交，请刷新后重试');
        }
        return $result;
    }

    public function saveQuote(string $fingerprint): string
    {
        $id = bin2hex(random_bytes(24));
        $this->redis()->setex('checkout:quote:' . $id, 600, $fingerprint);
        return $id;
    }

    public function matchesQuote(string $id, string $fingerprint): bool
    {
        $expected = $this->redis()->get('checkout:quote:' . $id);
        return is_string($expected) && hash_equals($expected, $fingerprint);
    }
}
