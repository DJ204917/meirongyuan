<?php
declare(strict_types=1);

// 仅允许本机测试进程从管道传入模拟登录请求。生产入口没有测试身份或登录分支。
use app\common\library\WechatLoginClient;
use think\facade\Db;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';
$app = new think\App();
$app->initialize();
if (config('database.connections.mysql.hostname') !== '127.0.0.1'
    || !preg_match('/_(dev|test)$/', config('database.connections.mysql.database'))
    || config('customer.redis_host') !== '127.0.0.1') {
    exit(1);
}
$wechat = new class extends WechatLoginClient {
    public string $id;
    public function __construct()
    {
        $this->id = bin2hex(random_bytes(16));
    }
    public function exchange(string $code): array
    {
        return ['appid' => 'miniapp_test', 'openid' => $this->id];
    }
};
$app->instance(WechatLoginClient::class, $wechat);
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__) . '/public/index.php';
$body = trim((string) fgets(STDIN));
$input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
$req = (new think\Request())->withServer(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/c/login'])
    ->setPathinfo('api/c/login')->withHeader(['Content-Type' => 'application/json'])->withInput($body);
$redis = new Predis\Client(array_filter([
    'host' => config('customer.redis_host'), 'port' => config('customer.redis_port'),
    'password' => config('customer.redis_pass'),
]));
try {
    $reply = $app->http->run($req);
    $payload = $reply->getContent();
    $data = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
    if ($data['code'] !== 0) {
        throw new RuntimeException('测试登录失败，业务码 ' . $data['code']);
    }
    $id = Db::name('member')->where('wx_appid', 'miniapp_test')->where('wx_openid', $wechat->id)->value('id');
    Db::name('point_account')->where('member_id', $id)->update(['balance' => 246]);
    echo $payload . PHP_EOL;
    fflush(STDOUT);
    // 等待 Node 通过实际的 P13 接口读取此账号。父进程关闭管道后清理。
    fgets(STDIN);
} finally {
    if (isset($data['data']['token'])) {
        $redis->del('c:token:' . hash('sha256', $data['data']['token']));
    }
    $redis->del('idem:c:login:' . hash('sha256', config('customer.wx_appid') . ':' . $input['request_id'] . ':' . $input['code']));
    Db::transaction(function () use ($wechat): void {
        $row = Db::name('member')->where('wx_appid', 'miniapp_test')->where('wx_openid', $wechat->id)->lock(true)->find();
        if ($row) {
            $orderIds = Db::name('order')->where('member_id', $row['id'])->column('id');
            if ($orderIds) {
                Db::name('order_item')->whereIn('order_id', $orderIds)->delete();
                Db::name('sys_operation_log')->where('target_type', 'order')->whereIn('target_id', $orderIds)->delete();
                Db::name('order')->where('member_id', $row['id'])->delete();
            }
            Db::name('member_coupon')->where('member_id', $row['id'])->delete();
            Db::name('member_message')->where('member_id', $row['id'])->delete();
            $cardIds = Db::name('member_card')->where('member_id', $row['id'])->column('id');
            if ($cardIds) Db::name('card_log')->whereIn('card_id', $cardIds)->delete();
            Db::name('card_purchase')->where('member_id', $row['id'])->delete();
            Db::name('visit_appointment')->where('member_id', $row['id'])->delete();
            Db::name('reminder')->where('member_id', $row['id'])->delete();
            Db::name('consume_log')->where('member_id', $row['id'])->delete();
            Db::name('member_card')->where('member_id', $row['id'])->delete();
            Db::name('point_account')->where('member_id', $row['id'])->delete();
            Db::name('member')->where('id', $row['id'])->where('wx_openid', $wechat->id)->delete();
        }
    });
}
