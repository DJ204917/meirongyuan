<?php
declare(strict_types=1);

use app\common\http\ApiError;
use app\common\library\WechatPay;
use app\common\service\CatalogService;
use app\common\service\CheckoutService;
use app\common\service\CouponService;
use app\common\service\PaymentService;
use app\api\controller\PaymentNotify;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = new think\App();
$app->initialize();
if (PHP_SAPI !== 'cli' || config('database.connections.mysql.hostname') !== '127.0.0.1'
    || !preg_match('/_(dev|test)$/', config('database.connections.mysql.database'))
    || config('customer.redis_host') !== '127.0.0.1') {
    exit(1);
}

function requireResult(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }
}

function expectApi(int $code, Closure $run): void
{
    try {
        $run();
    } catch (ApiError $e) {
        requireResult($e->getCode() === $code, 'Unexpected API code ' . $e->getCode());
        return;
    }
    throw new RuntimeException('API error expected ' . $code);
}

Config::set(['simulation_enabled' => false], 'payment');
$fake = new class extends WechatPay {
    public int $prepayCount = 0;
    public int $closeCount = 0;
    public ?array $trade = null;
    public bool $available = true;
    public function configured(): bool { return true; }
    public function merchant(): string { return '1234567890'; }
    public function appId(): string { return 'wxfeed1234feed1234'; }
    public function prepay(array $order, string $openId, int $expires): string
    {
        $this->prepayCount++;
        requireResult($order['pay_amount'] === '104.00', 'Provider amount');
        return 'test-prepay';
    }
    public function paymentParameters(string $prepay): array { return ['package' => 'prepay_id=' . $prepay]; }
    public function query(string $orderNo): ?array
    {
        if (!$this->available) throw new ApiError(502, 5001, '本地测试网络错误');
        return $this->trade;
    }
    public function close(string $orderNo): void { $this->closeCount++; }
};
$app->instance(WechatPay::class, $fake);
$orders = $app->make(CheckoutService::class);
$payments = $app->make(PaymentService::class);
$catalog = $app->make(CatalogService::class);
$keyFile = null;
$id = static fn () => bin2hex(random_bytes(16));

Db::startTrans();
try {
    $member = (string) Db::name('member')->insertGetId([
        'member_no' => substr($id(), 0, 18), 'name' => '订单联调',
        'wx_appid' => $fake->appId(), 'wx_openid' => $id(),
    ]);
    $other = (string) Db::name('member')->insertGetId(['member_no' => substr($id(), 0, 18), 'name' => '另一顾客']);
    $project = (int) Db::name('project')->where('project_code', 'body-basic')->value('id');
    $store = (int) Db::name('sys_store')->where('status', 1)->value('id');
    $choices = $items = [];
    for ($step = 1; $step <= 3; $step++) {
        $view = $catalog->step($project, $step, $choices, null, '', $member);
        $choice = array_values(array_filter($view['products'], static fn ($p) => $p['selected']))[0]['id'];
        $items[] = ['step_id' => $view['step']['id'], 'product_id' => $choice];
        $choices[] = $choice;
    }
    $selection = ['project_id' => $project, 'store_id' => $store, 'items' => $items, 'scan_id' => '', 'scan_skipped' => false];
    $quoteId = $id();
    $quote = $orders->quote($member, $selection, $quoteId);
    requireResult($quote['pay_amount'] === '104.00' && $quote === $orders->quote($member, $selection, $quoteId), 'Quote replay');
    $condition = ['step_id' => $items[0]['step_id'], 'product_id' => $items[0]['product_id']];
    Db::name('step_product')->where($condition)->update(['price_override' => '18.01']);
    expectApi(2003, fn () => $orders->create($member, $selection, $quote['quote_id'], 1, $id()));
    Db::name('step_product')->where($condition)->update(['price_override' => null]);
    $request = $id();
    $online = $orders->create($member, $selection, $quote['quote_id'], 1, $request);
    requireResult($online === $orders->create($member, $selection, $quote['quote_id'], 1, $request), 'Create replay');
    $no = $online['order_no'];
    expectApi(404, fn () => $orders->detail($other, $no));
    requireResult($orders->detail($member, $no)['credential'] === null, 'Unpaid online orders have no credential');
    requireResult($payments->start($member, $no, $id())['pay_params']['package'] === 'prepay_id=test-prepay', 'P11 prepay');
    $payments->start($member, $no, $id());
    requireResult($fake->prepayCount === 1, 'Reuse merchant prepay session');
    $trade = ['trade_state' => 'SUCCESS', 'mchid' => $fake->merchant(), 'appid' => $fake->appId(),
        'out_trade_no' => $no, 'transaction_id' => 'WX' . $id(), 'success_time' => date(DATE_RFC3339),
        'amount' => ['total' => 10400, 'currency' => 'CNY']];
    expectApi(5001, fn () => $payments->confirm(array_replace($trade, ['amount' => ['total' => 1, 'currency' => 'CNY']])));
    requireResult($orders->detail($member, $no)['status'] === 0, 'Wrong amount kept pending');
    $fake->trade = $trade;
    requireResult($payments->refresh($member, $no, $id())['status'] === 1, 'Verified query updates order');
    $payments->confirm($trade);
    $paid = $orders->detail($member, $no);
    requireResult($paid['credential'] !== null, 'Paid order receipt');
    requireResult(Db::name('pay_log')->where('merchant_trade_no', $no)->where('status', 1)->count() === 1, 'One payment log');
    $stale = date('Y-m-d H:i:s', time() - 1900);
    $offline = $orders->create($member, $selection, $quote['quote_id'], 4, $id())['order_no'];
    Db::name('order')->where('order_no', $offline)->update(['created_at' => $stale, 'verify_expires_at' => $stale]);
    requireResult(!$payments->expire($offline), 'Store settlement has no online expiry');
    requireResult($orders->renew($member, $offline, $id())['credential']['expires_at'] > time(), 'Renew store credential');
    $unpaid = $orders->create($member, $selection, $quote['quote_id'], 1, $id())['order_no'];
    $payments->start($member, $unpaid, $id());
    Db::name('order')->where('order_no', $unpaid)->update(['created_at' => $stale]);
    $fake->available = false;
    expectApi(5001, fn () => $payments->expire($unpaid));
    requireResult($orders->detail($member, $unpaid)['status'] === 0, 'Uncertain payment retained');
    $fake->available = true;
    $fake->trade = array_replace($trade, ['out_trade_no' => $unpaid, 'trade_state' => 'NOTPAY']);
    requireResult($payments->expire($unpaid) && $fake->closeCount === 1, 'Provider closes online payment');
    echo "通过  试算、改价拒绝、越权、预支付复用、金额核验、确认幂等及线上关单\n";

    $coupons = new CouponService();
    $birthday = date('Y-m-d');
    Db::name('member')->where('id', $member)->update(['birthday' => $birthday]);
    $claim = $coupons->grant($member, $birthday, 8000, $id());
    $couponId = (int) $claim['coupon']['id'];
    requireResult($claim['coupon']['amount'] === '80.00' && $claim['coupon']['status'] === 1, 'Birthday coupon grant');
    requireResult($coupons->grant($member, $birthday, 8000, $id())['coupon']['id'] === $claim['coupon']['id'], 'Grant once per year');
    $couponSelection = $selection + ['coupon_id' => $couponId];
    $couponQuote = $orders->quote($member, $couponSelection, $id());
    requireResult($couponQuote['coupon_deduct'] === '80.00' && $couponQuote['pay_amount'] === '24.00'
        && $couponQuote['usable_coupon']['id'] === (string) $couponId, 'Coupon deducts min(face, payable)');
    expectApi(4001, fn () => $orders->quote($member, $couponSelection + ['use_points' => 100], $id()));
    expectApi(4001, fn () => $orders->create($member, $couponSelection, $couponQuote['quote_id'], 2, $id()));
    $couponOrder = $orders->create($member, $couponSelection, $couponQuote['quote_id'], 1, $id());
    requireResult($couponOrder['coupon_amount'] === '80.00' && $couponOrder['pay_amount'] === '24.00', 'Coupon order amounts');
    requireResult((int) Db::name('member_coupon')->where('id', $couponId)->value('status') === 2, 'Coupon reserved on create');
    expectApi(4003, fn () => $orders->quote($member, $couponSelection, $id()));
    $couponNo = $couponOrder['order_no'];
    Db::name('order')->where('order_no', $couponNo)->update(['created_at' => $stale]);
    $fake->trade = array_replace($trade, ['out_trade_no' => $couponNo, 'trade_state' => 'NOTPAY']);
    requireResult($payments->expire($couponNo), 'Close coupon order');
    requireResult((int) Db::name('member_coupon')->where('id', $couponId)->value('status') === 1, 'Close returns coupon in validity');
    $repaid = $orders->quote($member, $couponSelection, $id());
    $refundOrder = $orders->create($member, $couponSelection, $repaid['quote_id'], 4, $id());
    requireResult((int) Db::name('member_coupon')->where('id', $couponId)->value('status') === 2, 'In-store order also reserves coupon');
    $coupons->release(Db::name('order')->where('order_no', $refundOrder['order_no'])->find());
    requireResult((int) Db::name('member_coupon')->where('id', $couponId)->value('status') === 1, 'Full refund returns coupon');
    Db::name('member_coupon')->where('id', $couponId)->update(['status' => 2, 'expire_at' => date('Y-m-d H:i:s', time() - 60), 'order_id' => 0]);
    $coupons->release(['id' => 0, 'coupon_id' => $couponId]);
    requireResult((int) Db::name('member_coupon')->where('id', $couponId)->value('status') === 3, 'Expired coupon stays expired on return');
    echo "通过  生日券发放幂等、抵扣互斥、次卡拒券、下单占用、关单与退款退券\n";

    $prepayCountBeforeSimulation = $fake->prepayCount;
    Config::set(['simulation_enabled' => true], 'payment');
    $simulationQuote = $orders->quote($member, $selection, $id());
    $simulationOrder = $orders->create($member, $selection, $simulationQuote['quote_id'], 1, $id());
    $simulationNo = $simulationOrder['order_no'];
    expectApi(5002, fn () => $payments->start($member, $simulationNo, $id(), false));
    $simulationRequest = $id();
    $simulationResult = $payments->start($member, $simulationNo, $simulationRequest, true);
    requireResult($simulationResult['simulated'] === true && $simulationResult['pay_params'] === null, 'Simulation is explicitly local');
    requireResult($simulationResult === $payments->start($member, $simulationNo, $simulationRequest, true), 'Simulation replay');
    $simulationPaid = $orders->detail($member, $simulationNo);
    requireResult($simulationPaid['status'] === 1 && $simulationPaid['payment_simulated'] && $simulationPaid['credential'] !== null,
        'Simulated payment receipt');
    requireResult(Db::name('pay_log')->where('merchant_trade_no', $simulationNo)
        ->where(['is_simulated' => 1, 'status' => 1])->count() === 1, 'Simulated payment ledger');
    requireResult($payments->refresh($member, $simulationNo, $id())['status'] === 1, 'Simulation status refresh stays local');
    expectApi(5001, fn () => $payments->confirm(array_replace($trade, ['out_trade_no' => $simulationNo])));
    Config::set(['simulation_enabled' => false], 'payment');
    expectApi(5002, fn () => $payments->start($member, $simulationNo, $id(), false));
    requireResult($fake->prepayCount === $prepayCountBeforeSimulation, 'Simulation does not call WeChat');
    echo "通过  本地模拟付款、已支付凭证、幂等和真实支付隔离\n";

    $purchases = $app->make(\app\common\service\CardPurchaseService::class);
    Config::set(['simulation_enabled' => true], 'payment');
    $offerPage = $purchases->page($store);
    requireResult(count($offerPage['offers']) === 4 && $offerPage['offers'][0]['price'] === '1050.00'
        && $offerPage['stored_card'] === null, 'Four offers with configured prices');
    Config::set(['simulation_enabled' => false], 'payment');
    expectApi(5001, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $id()));
    expectApi(5001, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $id(), 5));
    Config::set(['simulation_enabled' => true], 'payment');
    expectApi(1001, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $id(), 2));
    $buyRequest = $id();
    $faceBuy = $purchases->purchase(['id' => $member], $store, 1, 5, $buyRequest);
    requireResult($faceBuy['remain_times'] === 5 && $faceBuy['amount'] === '1050.00' && $faceBuy['simulated']
        && $faceBuy['pay_type'] === 1, 'Times-card purchase simulated');
    $facePurchase = Db::name('card_purchase')->where('card_id', $faceBuy['card_id'])->find();
    requireResult((int) $facePurchase['pay_type'] === 1 && (int) $facePurchase['is_simulated'] === 1, 'Wechat purchase ledger flags');
    requireResult($purchases->purchase(['id' => $member], $store, 1, 5, $buyRequest)['card_id'] === $faceBuy['card_id'], 'Purchase replay');
    expectApi(1001, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $buyRequest, 3));
    requireResult((int) Db::name('card_log')->where(['card_id' => $faceBuy['card_id'], 'change_type' => 7, 'ref_type' => 'purchase'])->count() === 1, 'Purchase ledger');
    expectApi(4005, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $id()));
    expectApi(4005, fn () => $purchases->purchase(['id' => $member], $store, 1, 10, $id()));
    requireResult(!in_array($faceBuy['card_id'], array_column($orders->quote($member, $selection, $id())['usable_cards'], 'id')), 'Face card excluded from body project');
    $bodyBuy = $purchases->purchase(['id' => $member], $store, 2, 5, $id());
    requireResult(in_array($bodyBuy['card_id'], array_column($orders->quote($member, $selection, $id())['usable_cards'], 'id')), 'Body card enters body project candidates');
    Db::name('member_card')->whereIn('id', [$faceBuy['card_id'], $bodyBuy['card_id']])->update(['remain_times' => 0]);
    expectApi(3001, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $id(), 3));
    $storedId = (int) Db::name('member_card')->insertGetId([
        'member_id' => $member, 'card_no' => bin2hex(random_bytes(10)), 'card_type' => 1,
        'balance' => '500.00', 'gift_balance' => '0.00', 'remain_times' => 0, 'total_times' => 0, 'status' => 1,
    ]);
    $withStored = $purchases->page($store, ['id' => $member]);
    requireResult($withStored['stored_card'] === ['id' => (string) $storedId, 'balance' => '500.00', 'gift_balance' => '0.00'], 'Benefit page stored card');
    expectApi(3001, fn () => $purchases->purchase(['id' => $member], $store, 1, 5, $id(), 3));
    requireResult((string) Db::name('member_card')->where('id', $storedId)->value('balance') === '500.00', 'Insufficient stored purchase leaves balance');
    $mixedBuy = $purchases->purchase(['id' => $member], $store, 1, 5, $id(), 5);
    $mixedRow = Db::name('card_purchase')->where('card_id', $mixedBuy['card_id'])->find();
    requireResult($mixedBuy['pay_type'] === 5 && $mixedBuy['simulated'] && (int) $mixedRow['is_simulated'] === 1, 'Mixed payment flags');
    requireResult((string) Db::name('member_card')->where('id', $storedId)->value('balance') === '0.00'
        && (int) Db::name('card_log')->where(['card_id' => $storedId, 'change_type' => 4, 'ref_type' => 'purchase',
            'ref_id' => (int) $mixedRow['id']])->count() === 1, 'Mixed payment deducts stored gift-first');
    Db::name('member_card')->where('id', $mixedBuy['card_id'])->update(['remain_times' => 0]);
    Config::set(['simulation_enabled' => false], 'payment');
    Db::name('member_card')->where('id', $storedId)->update(['balance' => '1200.00', 'gift_balance' => '50.00']);
    $storedBuy = $purchases->purchase(['id' => $member], $store, 1, 5, $id(), 3);
    $storedRow = Db::name('card_purchase')->where('card_id', $storedBuy['card_id'])->find();
    requireResult($storedBuy['pay_type'] === 3 && !$storedBuy['simulated'] && (int) $storedRow['is_simulated'] === 0, 'Stored payment works with simulation off');
    $storedAfter = Db::name('member_card')->where('id', $storedId)->find();
    requireResult($storedAfter['balance'] === '200.00' && $storedAfter['gift_balance'] === '0.00'
        && (int) Db::name('card_log')->where(['card_id' => $storedId, 'change_type' => 4, 'ref_type' => 'purchase',
            'ref_id' => (int) $storedRow['id']])->count() === 1, 'Stored payment splits gift before principal');
    Config::set(['simulation_enabled' => true], 'payment');
    echo "通过  次卡自助购买支付方式（微信模拟/储值卡/组合）、幂等、台账与类别限购及候选隔离\n";

    // 使用临时 RSA 密钥和随机 API v3 密钥验证真实回调解析，测试不连接微信。
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $windowsConfig = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (PHP_OS_FAMILY === 'Windows' && is_readable($windowsConfig)) {
        $options['config'] = $windowsConfig;
    }
    $key = openssl_pkey_new($options);
    requireResult($key !== false, 'OpenSSL test key generation');
    $keyFile = tempnam(sys_get_temp_dir(), 'tk-pay-');
    file_put_contents($keyFile, openssl_pkey_get_details($key)['key']);
    $apiKey = random_bytes(32);
    $serial = 'PUB_KEY_ID_TEST';
    Config::set(['public_key_id' => $serial, 'public_key_path' => $keyFile, 'api_v3_key' => $apiKey], 'wechatpay');
    $nonce = 'randomNonce1';
    $cipher = openssl_encrypt(json_encode($trade, JSON_THROW_ON_ERROR), 'aes-256-gcm', $apiKey, OPENSSL_RAW_DATA,
        $nonce, $tag, 'transaction');
    $body = json_encode(['event_type' => 'TRANSACTION.SUCCESS', 'resource' => [
        'algorithm' => 'AEAD_AES_256_GCM', 'nonce' => $nonce, 'associated_data' => 'transaction',
        'ciphertext' => base64_encode($cipher . $tag),
    ]], JSON_THROW_ON_ERROR);
    $now = (string) time();
    openssl_sign("$now\nsignNonce\n$body\n", $signature, $key, OPENSSL_ALGO_SHA256);
    $headers = ['wechatpay-timestamp' => $now, 'wechatpay-nonce' => 'signNonce',
        'wechatpay-serial' => $serial, 'wechatpay-signature' => base64_encode($signature)];
    $verifier = new WechatPay();
    requireResult($verifier->notification($body, $headers) === $trade, 'Known authentic notification');
    expectApi(5001, fn () => $verifier->notification($body . ' ', $headers));
    $notify = new PaymentNotify();
    $request = (new Request())->withHeader($headers)->withInput($body);
    requireResult($notify->wechat($request, $verifier, $payments)->getCode() === 204, 'Acknowledge valid duplicate');
    $request = (new Request())->withHeader($headers)->withInput($body . ' ');
    requireResult($notify->wechat($request, $verifier, $payments)->getCode() === 401, 'Reject tampered web request');
    echo "通过  微信回调签名、AES-GCM 解密与篡改拒绝\n";
} finally {
    Db::rollback();
    if (is_string($keyFile)) unlink($keyFile);
}
