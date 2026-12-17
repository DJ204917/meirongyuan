<?php
declare(strict_types=1);

// 本机 HTTP 联调：短信验证码绑定手机号。CLI 回归无法覆盖 cli-server 短信通道，故单独运行。
use app\common\library\CustomerSessions;
use app\common\library\MemberPhone;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = new think\App();
$app->initialize();
if (PHP_SAPI !== 'cli' || config('database.connections.mysql.hostname') !== '127.0.0.1'
    || !preg_match('/_(dev|test)$/', config('database.connections.mysql.database'))
    || config('customer.redis_host') !== '127.0.0.1') {
    throw new RuntimeException('此测试只能使用本机开发环境');
}
if (config('customer.sms_driver') !== 'local') {
    echo "跳过：sms_driver 非 local，无法本机演练验证码\n";
    exit(0);
}

function call(string $path, array $body, ?string $token, string $method = 'POST'): array
{
    $headers = ['Content-Type: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    $curl = curl_init('http://127.0.0.1:8000' . $path);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
    if ($method === 'POST') $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
    curl_setopt_array($curl, $options);
    $raw = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $length = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    if ($raw === false) throw new RuntimeException("$path 无法连接本机 HTTP 服务（php -S 127.0.0.1:8000）");
    return [$status, json_decode(substr($raw, $length), true)];
}

function ok(string $path, array $body, ?string $token, string $method = 'POST'): array
{
    [$status, $reply] = call($path, $body, $token, $method);
    if ($status !== 200 || ($reply['code'] ?? null) !== 0) {
        throw new RuntimeException("$path HTTP $status 业务码 " . ($reply['code'] ?? '无') . '：' . ($reply['msg'] ?? ''));
    }
    return $reply['data'];
}

function expect(int $expectedStatus, int $expectedCode, string $path, array $body, ?string $token): void
{
    [$status, $reply] = call($path, $body, $token);
    if ($status !== $expectedStatus || ($reply['code'] ?? null) !== $expectedCode) {
        throw new RuntimeException("$path 期望 HTTP $expectedStatus 业务码 $expectedCode，实际 HTTP $status 业务码 " . ($reply['code'] ?? '无'));
    }
}

function previewCode(): string
{
    $file = dirname(__DIR__) . '/runtime/sms-preview.txt';
    $line = trim((string) file_get_contents($file));
    if (!preg_match('/(\d{6})\s+\(5 min\)\z/', $line, $m)) throw new RuntimeException('本机验证码文件不可读');
    return $m[1];
}

$phones = new MemberPhone();
$redis = $app->make(CustomerSessions::class)->redis();
$id = static fn () => bin2hex(random_bytes(16));
$phone = '1990000' . random_int(1000, 9999);
$phoneKey = 'c:sms:' . $phones->digest('sms-phone-local', $phone);
$ipKey = 'c:sms:ip:' . $phones->digest('sms-ip-local', '127.0.0.1');
$member = (string) Db::name('member')->insertGetId(['member_no' => 'live' . bin2hex(random_bytes(8)), 'name' => '绑定联调']);
$other = (string) Db::name('member')->insertGetId(['member_no' => 'live' . bin2hex(random_bytes(8)), 'name' => '另一顾客']);
$token = bin2hex(random_bytes(32));
$otherToken = bin2hex(random_bytes(32));
$keys = ['c:token:' . hash('sha256', $token), 'c:token:' . hash('sha256', $otherToken),
    $phoneKey, $phoneKey . ':cooldown', $phoneKey . ':day', $ipKey];
$redis->setex($keys[0], 300, $member);
$redis->setex($keys[1], 300, $other);
$replayKey = static function (string $scope, string $request) use (&$keys): string {
    $key = 'idem:checkout:' . hash('sha256', $scope . ':' . $request);
    $keys[] = $key;
    return $request;
};
$send = static function () use ($phone, $phoneKey, $replayKey, $id): array {
    $request = $replayKey($phoneKey, $id());
    $sent = ok('/api/c/login/sms', ['phone' => $phone, 'request_id' => $request], null);
    if ($sent['local_preview'] !== true || !preg_match('/\A[a-f0-9]{32}\z/', $sent['challenge'])) {
        throw new RuntimeException('短信发送未走本机演练通道');
    }
    return [$sent['challenge'], previewCode()];
};
try {
    [$challenge, $code] = $send();
    $wrong = $code === '000000' ? '111111' : '000000';
    expect(400, 1102, '/api/c/member/phone',
        ['phone' => $phone, 'code' => $wrong, 'challenge' => $challenge, 'request_id' => $replayKey("bind:$member", $id())], $token);
    $bindRequest = $replayKey("bind:$member", $id());
    $payload = ['phone' => $phone, 'code' => $code, 'challenge' => $challenge, 'request_id' => $bindRequest];
    $bound = ok('/api/c/member/phone', $payload, $token);
    $masked = '199****' . substr($phone, -4);
    if ($bound !== ['bound' => true, 'phone_masked' => $masked]) throw new RuntimeException('绑定返回不符');
    if (ok('/api/c/member/phone', $payload, $token) !== $bound) throw new RuntimeException('绑定幂等失败');
    $profile = ok('/api/c/member/profile', [], $token, 'GET');
    if ($profile['member']['phone_bound'] !== true || $profile['member']['phone_masked'] !== $masked) {
        throw new RuntimeException('资料未回显已绑定手机号');
    }
    echo "通过  验证码错误拦截、绑定成功、幂等重放与资料脱敏回显\n";

    $redis->del($phoneKey . ':cooldown');
    [$challenge2, $code2] = $send();
    expect(409, 1104, '/api/c/member/phone',
        ['phone' => $phone, 'code' => $code2, 'challenge' => $challenge2, 'request_id' => $replayKey("bind:$member", $id())], $token);
    $redis->del($phoneKey . ':cooldown');
    [$challenge3, $code3] = $send();
    expect(409, 1104, '/api/c/member/phone',
        ['phone' => $phone, 'code' => $code3, 'challenge' => $challenge3, 'request_id' => $replayKey("bind:$other", $id())], $otherToken);
    if (Db::name('member')->where('id', $other)->value('phone_hash') !== null) throw new RuntimeException('占用校验失败');
    echo "通过  重复绑定与号码被其他会员占用均拒绝\n";

    $phone2 = '1990000' . random_int(1000, 9999);
    $key2 = 'c:sms:' . $phones->digest('sms-phone-local', $phone2);
    $keys[] = $key2;
    $keys[] = $key2 . ':cooldown';
    $keys[] = $key2 . ':day';
    $sent2 = ok('/api/c/login/sms', ['phone' => $phone2, 'request_id' => $replayKey($key2, $id())], null);
    $code2 = previewCode();
    $loginRequest = $id();
    $loggedIn = ok('/api/c/login/phone', ['phone' => $phone2, 'code' => $code2, 'challenge' => $sent2['challenge'],
        'request_id' => $loginRequest, 'wx_code' => 'invalid_wx_code'], null);
    $keys[] = 'c:token:' . hash('sha256', $loggedIn['token']);
    $keys[] = 'idem:c:login:sms:' . hash('sha256', config('customer.wx_appid') . ':' . $loginRequest . ':'
        . $phones->digest('sms-code', "$key2:{$sent2['challenge']}:$code2"));
    $profile2 = ok('/api/c/member/profile', [], $loggedIn['token'], 'GET');
    if ($profile2['member']['phone_bound'] !== true || !str_starts_with($profile2['member']['member_no'], 'PH')) {
        throw new RuntimeException('演练通道微信凭证失败未回落独立手机号档案');
    }
    $fallbackMember = $profile2['member']['id'];
    echo "通过  演练通道微信凭证换取失败回落独立手机号档案\n";
} finally {
    $ids = array_filter([$member, $other, $fallbackMember ?? '']);
    Db::name('point_account')->whereIn('member_id', $ids)->delete();
    Db::name('member')->whereIn('id', $ids)->delete();
    $redis->del(array_unique($keys));
}