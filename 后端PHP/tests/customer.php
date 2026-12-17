<?php
declare(strict_types=1);

// 仅 CLI 联调。替换微信远端返回，实际运行控制器、MySQL 事务、Redis、鉴权中间件。
use app\common\http\ApiError;
use app\common\library\CustomerSessions;
use app\common\library\MemberPhone;
use app\common\library\WechatLoginClient;
use app\common\middleware\CustomerAuth;
use app\common\service\CatalogService;
use app\common\service\CouponService;
use app\common\service\CustomerLoginService;
use app\common\service\CustomerProfileService;
use app\common\service\PhoneLoginService;
use app\common\validate\WechatLogin;
use app\customer\controller\Login;
use app\customer\controller\Member;
use think\facade\Config;
use think\facade\Db;
use think\Request;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';
$app = new think\App();
$app->initialize();
if (config('database.connections.mysql.hostname') !== '127.0.0.1'
    || !preg_match('/_(dev|test)$/', config('database.connections.mysql.database'))
    || config('customer.redis_host') !== '127.0.0.1') {
    exit("仅允许本地开发或测试库。\n");
}

function checkResult(bool $passed, string $name): void
{
    if (!$passed) {
        throw new RuntimeException($name . ' 未通过');
    }
    echo "通过  $name\n";
}

$wechat = new class extends WechatLoginClient {
    public int $calls = 0;
    public function exchange(string $code): array
    {
        ++$this->calls;
        return ['appid' => 'client_test', 'openid' => $code];
    }
};
$sessions = new CustomerSessions();
$service = new CustomerLoginService($wechat, $sessions);
$redis = new Predis\Client(array_filter([
    'host' => config('customer.redis_host'), 'port' => config('customer.redis_port'),
    'password' => config('customer.redis_pass'),
]));
$keys = [];
$login = static function (string $code, string $requestId) use ($service, &$keys): array {
    $keys[] = 'idem:c:login:' . hash('sha256', config('customer.wx_appid') . ':' . $requestId . ':' . $code);
    $req = (new Request())->withHeader(['Content-Type' => 'application/json'])
        ->withInput(json_encode(['code' => $code, 'request_id' => $requestId], JSON_THROW_ON_ERROR));
    $reply = (new Login())->wechat($req, new WechatLogin(), $service)->getData();
    $keys[] = 'c:token:' . hash('sha256', $reply['data']->token);
    return $reply;
};
$profile = static function (string $token) use ($app): array {
    $request = (new Request())->withHeader(['Authorization' => 'Bearer ' . $token]);
    $response = $app->make(CustomerAuth::class)->handle($request,
        static fn (Request $req) => (new Member())->profile($req, $app->make(CustomerProfileService::class)));
    return (array) $response->getData()['data'];
};
$expectError = static function (Closure $action, int $expected): void {
    try {
        $action();
    } catch (ApiError $e) {
        checkResult($e->getCode() === $expected, '业务码 ' . $expected);
        return;
    }
    throw new RuntimeException('缺少业务错误 ' . $expected);
};
$failed = false;
Db::startTrans();
try {
    $a = bin2hex(random_bytes(12));
    $b = bin2hex(random_bytes(12));
    $requestId = bin2hex(random_bytes(16));
    $first = $login($a, $requestId);
    $token = $first['data']->token;
    checkResult($first['code'] === 0 && $first['request_id'] === $requestId && strlen($token) === 64
        && $redis->ttl($keys[0]) >= 295 && $redis->ttl($keys[1]) >= 604795, '首次登录与会话、去重有效期');
    checkResult($login($a, $requestId) == $first && $wechat->calls === 1, '相同请求仅换取一次身份');
    $empty = $profile($token);
    $id = $empty['member']['id'];
    checkResult($empty['stored_balance'] === '0.00' && $empty['remaining_times'] === 0
        && $empty['points'] === 0 && $empty['store'] === null, '新会员初始资产');
    $storeId = Db::name('sys_store')->where('status', 1)->value('id');
    $projectId = Db::name('project')->value('id');
    Db::name('member')->where('id', $id)->update(['name' => '联调顾客', 'store_id' => $storeId]);
    Db::name('point_account')->where('member_id', $id)->update(['balance' => 135]);
    foreach ([[1,'12.30','0.01',0,null,1], [1,'0.79','0.25',0,null,1], [2,'0','0',7,date('Y-m-d'),1],
        [1,'98.00','0',0,'2000-01-01',1], [2,'0','0',10,null,0]] as [$type,$amount,$gift,$times,$expire,$status]) {
        Db::name('member_card')->insert([
            'member_id' => $id, 'card_no' => bin2hex(random_bytes(10)), 'card_type' => $type,
            'balance' => $amount, 'gift_balance' => $gift, 'remain_times' => $times,
            'total_times' => $times, 'expire_at' => $expire, 'status' => $status,
        ]);
    }
    foreach ([0,1,1,2,3] as $status) {
        Db::name('order')->insert([
            'order_no' => bin2hex(random_bytes(12)), 'request_id' => bin2hex(random_bytes(16)),
            'member_id' => $id, 'store_id' => $storeId, 'project_id' => $projectId,
            'project_name' => '联调', 'status' => $status,
        ]);
    }
    $current = $profile($login($a, bin2hex(random_bytes(16)))['data']->token);
    checkResult($current['member']['id'] === $id && $current['member']['name'] === '联调顾客'
        && $current['points'] === 135 && $current['store']['id'] === (int) $storeId, '再次登录复用档案和积分账户');
    checkResult($current['stored_balance'] === '13.09' && $current['gift_balance'] === '0.26'
        && $current['remaining_times'] === 7 && $current['todos'] === ['pending_payment' => 1, 'pending_verification' => 2],
        '有效卡汇总、金额精度与订单待办');
    $orderList = $app->make(\app\common\service\CheckoutService::class);
    $unpaid = $orderList->list($id, 1, 20, 0);
    $toVerify = $orderList->list($id, 1, 20, 1);
    checkResult(count($unpaid['orders']) === 1 && (int) $unpaid['orders'][0]['status'] === 0
        && count($toVerify['orders']) === 2 && array_values(array_unique(array_map('intval', array_column($toVerify['orders'], 'status')))) === [1]
        && count($orderList->list($id, 1, 20)['orders']) === 5, '订单列表按待支付与待核销筛选');
    $other = $profile($login($b, $requestId)['data']->token);
    checkResult($other['member']['id'] !== $id && $other['stored_balance'] === '0.00'
        && $other['points'] === 0 && array_sum($other['todos']) === 0, '两位顾客资料互相隔离');

    $phones = new MemberPhone();
    Config::set(['sms_driver' => 'aliyun', 'sms_access_id' => 'test', 'sms_access_secret' => 'test',
        'sms_sign_name' => 'test', 'sms_template' => 'test'], 'customer');
    $app->instance(WechatLoginClient::class, $wechat);
    $phoneLogin = $app->make(PhoneLoginService::class);
    $mergePhone = '1990000' . random_int(1000, 9999);
    $mergeKey = 'c:sms:' . $phones->digest('sms-phone-aliyun', $mergePhone);
    $mergeChallenge = bin2hex(random_bytes(16));
    $mergeCode = sprintf('%06d', random_int(0, 999999));
    $mergeDigest = $phones->digest('sms-code', "$mergeKey:$mergeChallenge:$mergeCode");
    $redis->eval("redis.call('DEL', KEYS[1]) redis.call('HSET', KEYS[1], 'challenge', ARGV[1], 'digest', ARGV[2], 'attempts', 0) redis.call('EXPIRE', KEYS[1], ARGV[3])",
        1, $mergeKey, $mergeChallenge, $mergeDigest, 300);
    $keys[] = $mergeKey;
    $mergeRequest = bin2hex(random_bytes(16));
    $merged = $phoneLogin->login(['phone' => $mergePhone, 'code' => $mergeCode, 'challenge' => $mergeChallenge,
        'request_id' => $mergeRequest, 'wx_code' => $a], '127.0.0.1');
    $keys[] = 'c:token:' . hash('sha256', $merged['token']);
    $keys[] = 'idem:c:login:sms:' . hash('sha256', config('customer.wx_appid') . ':' . $mergeRequest . ':' . $mergeDigest);
    checkResult(Db::name('member')->where('id', $id)->value('phone_hash') === hex2bin($phones->digest('phone-lookup', $mergePhone)),
        '短信登录携带微信凭证合并同人档案');
    $smsLogin = static function (string $phone, string $wx) use ($phoneLogin, $phones, $redis, &$keys): array {
        $key = 'c:sms:' . $phones->digest('sms-phone-aliyun', $phone);
        $challenge = bin2hex(random_bytes(16));
        $code = sprintf('%06d', random_int(0, 999999));
        $digest = $phones->digest('sms-code', "$key:$challenge:$code");
        $redis->eval("redis.call('DEL', KEYS[1]) redis.call('HSET', KEYS[1], 'challenge', ARGV[1], 'digest', ARGV[2], 'attempts', 0) redis.call('EXPIRE', KEYS[1], ARGV[3])",
            1, $key, $challenge, $digest, 300);
        $keys[] = $key;
        $request = bin2hex(random_bytes(16));
        $result = $phoneLogin->login(['phone' => $phone, 'code' => $code, 'challenge' => $challenge,
            'request_id' => $request, 'wx_code' => $wx], '127.0.0.1');
        $keys[] = 'c:token:' . hash('sha256', $result['token']);
        $keys[] = 'idem:c:login:sms:' . hash('sha256', config('customer.wx_appid') . ':' . $request . ':' . $digest);
        return $result;
    };
    $staffPhone = '1990001' . random_int(1000, 9999);
    $staffId = (int) Db::name('member')->insertGetId(['member_no' => 'ST' . bin2hex(random_bytes(6)), 'name' => '门店登记顾客',
        'phone' => $phones->encrypt($staffPhone), 'phone_hash' => hex2bin($phones->digest('phone-lookup', $staffPhone)), 'source' => 1]);
    $c = bin2hex(random_bytes(12));
    $staffToken = $smsLogin($staffPhone, $c)['token'];
    checkResult((int) $sessions->memberId($staffToken) === $staffId
        && Db::name('member')->where('id', $staffId)->value('wx_openid') === $c, '门店登记老会员免核实直接登录并合并微信');
    $conflictToken = $smsLogin($mergePhone, $b)['token'];
    checkResult((int) $sessions->memberId($conflictToken) === (int) $id
        && Db::name('member')->where('id', $id)->value('wx_openid') === $a, '手机号与微信档案冲突时按手机号登录且不抢微信');
    $freshPhone = '1990002' . random_int(1000, 9999);
    $freshToken = $smsLogin($freshPhone, $a)['token'];
    $freshId = (int) $sessions->memberId($freshToken);
    checkResult($freshId !== (int) $id && Db::name('member')->where('id', $freshId)->value('wx_openid') === null
        && Db::name('member')->where('id', $freshId)->value('phone_hash') === hex2bin($phones->digest('phone-lookup', $freshPhone)),
        '微信已绑其他号码时新手机号直接注册独立档案');
    Db::name('member')->where('id', $staffId)->update(['status' => 0]);
    try {
        $smsLogin($staffPhone, '');
        checkResult(false, '停用会员登录应拒绝');
    } catch (ApiError $e) {
        checkResult($e->getCode() === 1003, '停用会员登录仍拒绝');
    }
    echo "通过  登录免门店核实：老会员直登、冲突降级、新号直注册、停用仍拒\n";
    Config::set(['sms_driver' => 'local'], 'customer');
    $phone = '1990000' . random_int(1000, 9999);
    $encrypted = $phones->encrypt($phone);
    Db::name('member')->where('id', $id)->update(['phone' => $encrypted, 'phone_hash' => random_bytes(32)]);
    $personal = $profile($token)['member'];
    checkResult($personal['display_id'] === $phone && $personal['phone_bound']
        && $phones->masked($encrypted) === '199****' . substr($phone, -4), '已绑定顾客默认 ID 与门店手机号脱敏');
    $profiles = $app->make(CustomerProfileService::class);
    $save = static function (string $owner, string $display, array $fields = []) use ($profiles, &$keys) {
        $requestId = bin2hex(random_bytes(16));
        $keys[] = 'idem:checkout:' . hash('sha256', "profile:$owner:$requestId");
        $data = ['request_id' => $requestId, 'display_id' => $display] + $fields;
        $profiles->save($owner, $data);
        return $profiles->save($owner, $data);
    };
    $alias = '美学_' . bin2hex(random_bytes(6));
    $save($id, $alias);
    $expectError(fn () => $save($other['member']['id'], $alias), 1001);
    $expectError(fn () => $save($id, '13800000000'), 1001);
    $expectError(fn () => $save($id, '无效 ID'), 1001);
    $expectError(fn () => $save($id, '未生效', ['avatar' => 'invalid']), 1001);
    $expectError(fn () => $save($id, '未生效', ['member_id' => $other['member']['id']]), 1001);
    $again = $profile($login($a, bin2hex(random_bytes(16)))['data']->token);
    checkResult($again['member']['display_id'] === $alias && $again['member']['member_no'] === $personal['member_no']
        && $again['points'] === 135 && $again['todos'] === $current['todos'] && $again['stored_balance'] === '13.09'
        && Db::name('member')->where('id', $id)->value('phone') === $encrypted, '改 ID 后重新登录保留 ID、会员号、手机号和资产');
    $save($id, $phone);
    checkResult($profile($token)['member']['display_id'] === $phone
        && Db::name('member_profile')->where('member_id', $id)->value('display_id') === null, '恢复默认 ID 不保存明文手机号');

    $catalog = $app->make(CatalogService::class);
    $face = (int) Db::name('project')->where('project_code', 'face-basic')->value('id');
    $firstStep = $catalog->step($face, 1, [], null, '', $id);
    $stepId = $firstStep['step']['id'];
    $option = $firstStep['products'][1]['id'];
    $scanId = (string) Db::name('face_scan')->insertGetId([
        'member_id' => $id, 'store_id' => $storeId, 'project_id' => $face,
        'skin_type' => 'oily', 'issue_json' => '[{"key":"pore","confidence":0.71}]',
    ]);
    Db::execute(
        'INSERT INTO recommend_rule (step_id,product_id,rule_type,match_key,weight,status) VALUES (?,?,2,?,1000,1)
         ON DUPLICATE KEY UPDATE weight = 1000, status = 1',
        [$stepId, $option, 'pore']
    );
    Db::name('step_product')->where(['step_id' => $stepId, 'product_id' => $option])
        ->update(['price_override' => '12.31', 'duration_override' => 21]);
    Db::name('project_step')->where('id', $stepId)->update(['show_duration' => 0]);
    $mineStep = $catalog->step($face, 1, [], $option, $scanId, $id);
    $otherStep = $catalog->step($face, 1, [], $option, $scanId, $other['member']['id']);
    checkResult($mineStep['products'][1]['recommended'] === 1
        && array_sum(array_column($otherStep['products'], 'recommended')) === 0,
        '面诊推荐仅适用本人的有效记录');
    checkResult($mineStep['step']['show_duration'] === 0
        && $mineStep['amount'] === ['total' => '12.31', 'duration_total' => 21, 'item_count' => 1],
        '步骤价和时长覆盖、时长隐藏但接口照返');
    $following = $catalog->step($face, 2, [$option], null, '', $id);
    checkResult($following['cart'][0]['price'] === '12.31' && $following['amount']['total'] === '18.31',
        '按当前数据库价格重算此前工序');
    $scanAuto = (string) Db::name('face_scan')->insertGetId([
        'member_id' => $id, 'store_id' => $storeId, 'project_id' => $face,
        'skin_type' => 'oily', 'issue_json' => '[{"key":"pore","confidence":0.5}]',
        'metrics_json' => '{"water_pct":38,"collagen_level":2,"texture_level":3}',
    ]);
    $massage = $catalog->step($face, 2, [$option], null, $scanAuto, $id);
    $keys[] = 'face:rec:' . $scanAuto . ':' . $massage['step']['id'];
    $massageIds = array_column($massage['products'], 'id');
    $pickedIds = array_column(array_filter($massage['products'], fn($p) => $p['recommended'] === 1), 'id');
    checkResult(count($pickedIds) === 1 && in_array($pickedIds[0], [$massageIds[1], $massageIds[2]], true),
        '自动推荐：水分胶原偏低命中补水特性，并列候选取较高半价池');
    $massageAgain = $catalog->step($face, 2, [$option], null, $scanAuto, $id);
    checkResult(array_column(array_filter($massageAgain['products'], fn($p) => $p['recommended'] === 1), 'id') === $pickedIds,
        '自动推荐同一面诊同一工序结果稳定');
    $deep = $catalog->step($face, 3, [$option, $massageIds[0]], null, '', $id);
    $serum = $catalog->step($face, 4, [$option, $massageIds[0], $deep['products'][0]['id']], null, $scanAuto, $id);
    $keys[] = 'face:rec:' . $scanAuto . ':' . $serum['step']['id'];
    $serumPicked = array_values(array_filter($serum['products'], fn($p) => $p['recommended'] === 1));
    checkResult(count($serumPicked) === 1 && $serumPicked[0]['name'] === '神经酰胺精华',
        '自动推荐：特性计分最高者获推荐（紧致修护+补水保湿）');
    $scanPlain = (string) Db::name('face_scan')->insertGetId([
        'member_id' => $id, 'store_id' => $storeId, 'project_id' => $face,
        'skin_type' => 'normal', 'issue_json' => '[]',
        'metrics_json' => '{"water_pct":55,"collagen_level":3,"texture_level":3}',
    ]);
    $plainStep = $catalog->step($face, 2, [$option], null, $scanPlain, $id);
    $keys[] = 'face:rec:' . $scanPlain . ':' . $plainStep['step']['id'];
    checkResult(array_sum(array_column($plainStep['products'], 'recommended')) === 1,
        '自动推荐：评分无命中回落默认首选（恰一款标签）');

    $save($id, $alias, ['birthday' => '1995-06-01']);
    checkResult($profile($token)['member']['birthday'] === '1995-06-01', '生日保存并随资料返回');
    $expectError(fn () => $save($id, $alias, ['birthday' => '2099-01-01']), 1001);
    $expectError(fn () => $save($id, $alias, ['birthday' => '1995-02-30']), 1001);
    $save($id, $alias, ['birthday' => '']);
    checkResult($profile($token)['member']['birthday'] === '', '生日可清空');
    checkResult(!str_contains(Db::name('sys_store')->where('id', $storeId)->value('name'), '（演示）'), '门店名去除演示后缀');
    Db::name('point_goods')->insert(['store_id' => $storeId, 'name' => '联调兑换品', 'image' => '', 'points_need' => 100, 'stock' => 2, 'sort' => 99, 'status' => 1]);
    checkResult($profile($token)['redeemable'] === 1, '可兑件数按积分余额与库存实时计算');
    $coupons = new CouponService();
    $today = date('Y-m-d');
    Db::name('member')->where('id', $id)->update(['birthday' => $today]);
    $mine = $profile($token);
    checkResult($mine['birthday_coupon']['in_window'] === true && $mine['coupon_count'] === 1, '窗口内读取资料即自动发券');
    $noticeId = $mine['birthday_coupon']['notice_id'] ?? null;
    checkResult(is_string($noticeId) && $noticeId !== '', '生日提示关联未读发放消息');
    (new \app\common\service\MemberMessages())->read($id, (int) $noticeId);
    checkResult($profile($token)['birthday_coupon']['notice_id'] === null, '发放消息已读后生日提示不再返回');
    $auto = $coupons->autoGrant($id);
    checkResult($auto['granted'] === false && $auto['coupon']['amount'] === '80.00', '同年自动发放幂等不重发');
    checkResult($auto['coupon']['expire_at'] === $today . ' 23:59:59', '生日券有效期至生日当天 24 点');
    checkResult((int) Db::name('member_message')->where(['member_id' => $id, 'title' => '生日优惠券已发放'])->count() === 1, '发放成功写应用内消息');
    Db::name('member')->where('id', $other['member']['id'])->update(['birthday' => $today]);
    $grantOther = $coupons->autoGrant((string) $other['member']['id']);
    checkResult($grantOther['granted'] === true && $grantOther['coupon']['amount'] === '80.00', '自动发放按会员隔离且按全局面额');
    $grantAgain = $coupons->autoGrant((string) $other['member']['id']);
    checkResult($grantAgain['granted'] === false && $grantAgain['coupon']['id'] === $grantOther['coupon']['id'], '重复自动发放不重发');
    checkResult((int) Db::name('member_coupon')->where(['member_id' => $id, 'coupon_type' => 'birthday'])->count() === 1, '年度配额仅一张');
    Db::name('member_coupon')->where(['member_id' => $id, 'coupon_type' => 'birthday'])->update(['expire_at' => date('Y-m-d H:i:s', time() - 60)]);
    $mine = $profile($token);
    checkResult($mine['coupon_count'] === 0 && (int) Db::name('member_message')->where(['member_id' => $id, 'title' => '生日优惠券已过期'])->count() === 1, '懒过期翻状态并补写过期消息');
    $memberRow = Db::name('member')->where('id', $id)->find();
    $purchases = $app->make(\app\common\service\CardPurchaseService::class);
    $visits = $app->make(\app\common\service\VisitAppointments::class);
    $assets = $app->make(\app\common\service\CustomerAssets::class);
    $benefit = static function (string $token) use ($app, $storeId): array {
        $request = (new Request())->withHeader(['Authorization' => 'Bearer ' . $token])->withGet(['store_id' => (string) $storeId]);
        $response = $app->make(CustomerAuth::class)->handle($request,
            static fn (Request $req) => (new Member())->benefit($req, $app->make(\app\common\service\CardPurchaseService::class)));
        return (array) $response->getData()['data'];
    };
    $page = $benefit($token);
    checkResult(count($page['offers']) === 4 && $page['offers'][0]['price'] === '1050.00' && str_contains($page['benefit_text'], '会员权益说明'), '权益页正文与四档套餐价');
    Config::set(['simulation_enabled' => true], 'payment');
    $buyReq = bin2hex(random_bytes(16));
    $bought = $purchases->purchase($memberRow, (int) $storeId, 1, 5, $buyReq);
    checkResult($bought['remain_times'] === 5 && $bought['top_name'] === '面部护理' && $bought['amount'] === '1050.00', '次卡购买落卡与面额');
    checkResult($purchases->purchase($memberRow, (int) $storeId, 1, 5, $buyReq)['card_id'] === $bought['card_id'], '购买请求幂等');
    $expectError(fn () => $purchases->purchase($memberRow, (int) $storeId, 1, 5, bin2hex(random_bytes(16))), 4005);
    checkResult((int) Db::name('card_log')->where(['card_id' => $bought['card_id'], 'change_type' => 7, 'ref_type' => 'purchase'])->count() === 1, '购买写次卡购买台账');
    $cardRow = array_values(array_filter($assets->cards($id)['cards'], fn($c) => (string) $c['id'] === $bought['card_id']))[0];
    checkResult($cardRow['top_name'] === '面部护理' && $cardRow['low'] === false, '卡包回类别且余量充足不标不足');
    Db::name('member_card')->where('id', $bought['card_id'])->update(['remain_times' => 2]);
    checkResult(array_values(array_filter($assets->cards($id)['cards'], fn($c) => (string) $c['id'] === $bought['card_id']))[0]['low'] === true, '余量≤阈值卡包标不足');
    // U 轮：限购改类别级、用完续购、扣次凭证与消耗记录同源（业务规则 §33）。
    $expectError(fn () => $purchases->purchase($memberRow, (int) $storeId, 1, 10, bin2hex(random_bytes(16))), 4005);
    Db::name('member_card')->where('id', $bought['card_id'])->update(['remain_times' => 0]);
    $rebuy = $purchases->purchase($memberRow, (int) $storeId, 1, 5, bin2hex(random_bytes(16)));
    checkResult($rebuy['card_id'] !== $bought['card_id'] && $rebuy['remain_times'] === 5, '同类别跨档位仍限购，用完后可续购');
    $uses = $app->make(\app\common\service\CardUseService::class);
    $credential = $uses->issue($memberRow, $rebuy['card_id']);
    checkResult(str_starts_with($credential['code'], 'KU-') && $credential['expires_in'] === 300 && $credential['times'] === 1, '扣次凭证 KU- 前缀、5 分钟、默认扣 1 次');
    $refreshed = $uses->issue($memberRow, $rebuy['card_id']);
    checkResult($refreshed['code'] !== $credential['code'], '刷新即替换凭证码');
    $expectError(fn () => $uses->parse((int) $storeId, $credential['code']), 404);
    $preview = $uses->parse((int) $storeId, $refreshed['code']);
    checkResult($preview['remain_times'] === 5 && $preview['top_name'] === '面部护理' && $preview['member_name'] !== '', '扫码预览回会员、类别与余量');
    $scope = new \app\admin\AdminScope(['id' => (int) Db::name('sys_user')->order('id')->value('id'), 'role' => 'boss',
        'store_ids' => [(int) $storeId], 'ip' => '127.0.0.1']);
    $redeemed = $uses->redeem($scope, (int) $storeId, $refreshed['code'], bin2hex(random_bytes(16)));
    checkResult($redeemed['times'] === 1 && $redeemed['remain_times'] === 4, '确认扣次默认扣 1 次');
    checkResult((int) Db::name('member_card')->where('id', $rebuy['card_id'])->value('remain_times') === 4
        && Db::name('member_card')->where('id', $rebuy['card_id'])->value('use_code') === null, '扣次后凭证一次性失效');
    checkResult((int) Db::name('card_log')->where(['card_id' => $rebuy['card_id'], 'change_type' => 3, 'ref_type' => 'card_use', 'times_delta' => -1])->count() === 1, '扣次写卡台账');
    $consume = Db::name('consume_log')->where(['card_id' => $rebuy['card_id'], 'member_id' => $id])->find();
    checkResult($consume && $consume['order_id'] === null && (int) $consume['consume_type'] === 1
        && (int) $consume['times'] === 1 && $consume['amount'] === '0.00', '扣次写消耗流水：不关联订单、不计金额');
    $expectError(fn () => $uses->redeem($scope, (int) $storeId, $refreshed['code'], bin2hex(random_bytes(16))), 404);
    checkResult((int) Db::name('member_card')->where('id', $rebuy['card_id'])->value('remain_times') === 4, '同码重复确认不得二次扣次');
    checkResult($assets->consumption($id, 1)['items'][0]['project_name'] === '面部护理', '消耗记录无订单行回次卡类别');
    Db::name('member_card')->where('id', $rebuy['card_id'])->update(['use_code' => 'KU-EXPIRED', 'use_expires_at' => date('Y-m-d H:i:s', time() - 60)]);
    $expectError(fn () => $uses->parse((int) $storeId, 'KU-EXPIRED'), 5002);
    $expectError(fn () => $uses->issue($memberRow, $bought['card_id']), 3001);
    $visitDate = date('Y-m-d', strtotime('+2 days'));
    $visitReq = bin2hex(random_bytes(16));
    $booked = $visits->book($memberRow, (int) $storeId, $visitDate, 2, '联调备注', $visitReq);
    checkResult($booked['appointment']['slot_name'] === '下午 12:00-18:00' && $booked['appointment']['note'] === '联调备注', '到店预约提交回显');
    checkResult($visits->book($memberRow, (int) $storeId, $visitDate, 2, '', $visitReq)['appointment']['id'] === $booked['appointment']['id'], '预约请求幂等');
    $expectError(fn () => $visits->book($memberRow, (int) $storeId, date('Y-m-d', strtotime('+3 days')), 1, '', bin2hex(random_bytes(16))), 1001);
    checkResult((int) Db::name('reminder')->where(['member_id' => $id, 'type' => 4, 'ref_date' => $visitDate, 'status' => 0])->count() === 1, '预约即落待跟进');
    $visits->cancel($id, $booked['appointment']['id']);
    checkResult((int) Db::name('reminder')->where(['member_id' => $id, 'type' => 4, 'ref_date' => $visitDate, 'status' => 2, 'result_note' => '顾客取消预约'])->count() === 1, '取消关闭跟进');
    $visits->book($memberRow, (int) $storeId, $visitDate, 3, '', bin2hex(random_bytes(16)));
    checkResult((int) Db::name('reminder')->where(['member_id' => $id, 'type' => 4, 'ref_date' => $visitDate, 'status' => 0])->count() === 1, '重约同日期复活跟进');
    $expectError(fn () => $visits->book($memberRow, (int) $storeId, date('Y-m-d', strtotime('+40 days')), 1, '', bin2hex(random_bytes(16))), 1001);
    Config::set(['simulation_enabled' => false], 'payment');
    $expectError(fn () => $purchases->purchase($memberRow, (int) $storeId, 2, 5, bin2hex(random_bytes(16))), 5001);
    Db::name('member')->where('id', $id)->update(['status' => 0]);
    $expectError(fn () => $profile($token), 1003);
    $expectError(fn () => $login($a, bin2hex(random_bytes(16))), 1003);
    $redis->expire($keys[1], 0);
    $expectError(fn () => $profile($token), 1002);
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ' ' . $e->getMessage() . PHP_EOL);
} finally {
    Db::rollback();
    foreach (array_unique($keys) as $key) {
        $redis->del($key);
    }
}
exit($failed ? 1 : 0);
