<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\CheckoutReplay;
use app\common\library\WechatPay;
use think\facade\Db;

/** 管理微信支付发起、主动查询、回调与超时关单。 */
final class PaymentService
{
    public function __construct(
        private CheckoutService $orders, private CheckoutReplay $replay, private WechatPay $wechat
    ) {
    }

    public function start(string $member, string $no, string $request, bool $confirmSimulation = false): array
    {
        if ($this->simulationEnabled() !== $confirmSimulation) {
            throw new ApiError(409, 5002, '支付模式已变更，请刷新订单重新确认');
        }
        return $this->replay->once("$member:pay:$no", $request, $no . (int) $confirmSimulation, function () use ($member, $no, $request) {
            if ($this->simulationEnabled()) {
                return $this->simulate($member, $no, $request);
            }
            $cardOnly = $this->completeCardOnlyPayment($member, $no);
            if ($cardOnly) return ['order_no' => $no, 'pay_params' => null, 'paid_by_card' => true];
            if (!$this->wechat->configured()) {
                throw new ApiError(503, 5001, '微信支付暂未开通');
            }
            // 先提交本地流水，以便网络中断或回调早到时仍能对账。
            $openId = Db::transaction(function () use ($member, $no, $request) {
                $order = $this->orders->owned($member, $no, true);
                $this->payable($order);
                $openId = Db::name('member')->where(['id' => $member, 'wx_appid' => $this->wechat->appId(), 'status' => 1])
                    ->value('wx_openid');
                if (!$openId) {
                    throw new ApiError(409, 5001, '当前微信账号无法发起付款，请重新登录');
                }
                $payment = $this->transaction($no);
                if ($payment && (int) $payment['is_simulated']) {
                    throw new ApiError(409, 5002, '本地模拟订单不能发起微信支付');
                }
                if (!$payment) {
                    Db::name('pay_log')->insert([
                        'store_id' => $order['store_id'], 'order_id' => $order['id'], 'request_id' => $request,
                        'merchant_trade_no' => $no, 'pay_type' => CheckoutService::WECHAT,
                        'amount' => $order['wechat_amount'] ?? $order['pay_amount'],
                    ]);
                }
                return $openId;
            });

            $prepayId = Db::transaction(function () use ($member, $no, $openId) {
                $order = $this->orders->owned($member, $no, true);
                $deadline = $this->payable($order);
                $payment = $this->transaction($no);
                if ($payment['prepay_id']) {
                    return $payment['prepay_id'];
                }
                // 微信要求新建预支付单的有效期至少一分钟，预留请求往返时间。
                if ($deadline <= time() + 70) {
                    throw new ApiError(409, 5002, '这笔订单即将超时，请等关单后重新下单');
                }
                // 持有该订单的行锁，防止同一商户订单并发向微信发起。
                $payOrder = $order;
                $payOrder['pay_amount'] = $order['wechat_amount'] ?? $order['pay_amount'];
                $prepayId = $this->wechat->prepay($payOrder, $openId, $deadline);
                Db::name('pay_log')->where('id', $payment['id'])->update(['prepay_id' => $prepayId]);
                return $prepayId;
            });
            return ['order_no' => $no, 'pay_params' => $this->wechat->paymentParameters($prepayId)];
        });
    }

    public function refresh(string $member, string $no, string $request): array
    {
        return $this->replay->once("$member:sync:$no", $request, $no, function () use ($member, $no) {
            $order = $this->orders->owned($member, $no);
            if ((int) $order['status'] === 0 && CheckoutService::isOnline((int) $order['requested_pay_type'])) {
                if ($this->deadline($order) <= time()) {
                    $this->expire($no);
                } elseif ($this->hasRealPayment($no)) {
                    $result = $this->wechat->query($no);
                    if (($result['trade_state'] ?? '') === 'SUCCESS') {
                        $this->confirm($result, $no);
                    }
                }
            }
            return $this->orders->detail($member, $no);
        });
    }

    /** 回调和主动查单走同一个核验入口。先锁订单，再处理幂等和业务更新。 */
    public function confirm(array $trade, ?string $expectedNo = null): void
    {
        $no = $trade['out_trade_no'] ?? null;
        $transaction = $trade['transaction_id'] ?? null;
        $amount = $trade['amount']['total'] ?? null;
        $paidAt = $trade['success_time'] ?? null;
        if (($trade['trade_state'] ?? '') !== 'SUCCESS' || ($trade['mchid'] ?? '') !== $this->wechat->merchant()
            || ($trade['appid'] ?? '') !== $this->wechat->appId() || ($trade['amount']['currency'] ?? '') !== 'CNY'
            || !is_string($no) || !preg_match('/\A[A-Za-z0-9_-]{6,32}\z/', $no)
            || ($expectedNo !== null && $expectedNo !== $no)
            || !is_string($transaction) || !preg_match('/\A[A-Za-z0-9_-]{6,64}\z/', $transaction)
            || !is_int($amount) || !is_string($paidAt)
            || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/', $paidAt)
            || strtotime($paidAt) === false) {
            throw new ApiError(400, 5001, '微信交易信息不匹配');
        }
        Db::transaction(function () use ($no, $transaction, $amount, $paidAt) {
            $order = Db::name('order')->where('order_no', $no)->lock(true)->find();
            $payment = $order ? $this->transaction($no) : null;
            if (!$payment || (int) $payment['is_simulated'] || (string) $payment['order_id'] !== (string) $order['id']
                || !CheckoutService::isOnline((int) $order['requested_pay_type'])
                || $amount !== (int) str_replace('.', '', $order['wechat_amount'] ?? $order['pay_amount'])
                || $payment['amount'] !== ($order['wechat_amount'] ?? $order['pay_amount'])) {
                throw new ApiError(409, 5001, '微信交易金额或订单不匹配');
            }
            if ((int) $payment['status'] === 1 && $payment['transaction_id'] === $transaction) {
                return;
            }
            if ((int) $order['status'] !== 0 || (int) $payment['status'] !== 0) {
                throw new ApiError(409, 5002, '订单状态无法确认该付款');
            }
            $confirmedAt = date('Y-m-d H:i:s', strtotime($paidAt));
            Db::name('pay_log')->where('id', $payment['id'])->update([
                'transaction_id' => $transaction, 'status' => 1, 'confirmed_at' => $confirmedAt,
            ]);
            $this->orders->completeOnlinePayment($order, $confirmedAt);
            $this->orders->audit((string) $order['id'], (int) $order['store_id'], 'order.wechat_paid', 0, 1);
        });
    }

    /** 超时关单前先确认微信订单状态，查单无法确证时保留订单等待重试。 */
    public function expire(string $no): bool
    {
        $order = Db::name('order')->where('order_no', $no)->find();
        if (!$this->isExpired($order)) {
            return false;
        }
        if ($this->hasRealPayment($no)) {
            $trade = $this->wechat->query($no);
            if ($trade !== null) {
                if (($trade['out_trade_no'] ?? '') !== $no || ($trade['mchid'] ?? '') !== $this->wechat->merchant()
                    || ($trade['appid'] ?? '') !== $this->wechat->appId()) {
                    throw new ApiError(409, 5001, '微信关单信息与本地订单不匹配');
                }
                $state = $trade['trade_state'] ?? '';
                if ($state === 'SUCCESS') {
                    $this->confirm($trade, $no);
                    return false;
                }
                if (in_array($state, ['NOTPAY', 'USERPAYING'], true)) {
                    $this->wechat->close($no);
                } elseif ($state !== 'CLOSED') {
                    throw new ApiError(409, 5002, '微信订单状态暂不可关单');
                }
            }
        }
        return Db::transaction(function () use ($no) {
            $current = Db::name('order')->where('order_no', $no)->lock(true)->find();
            if (!$this->isExpired($current)) {
                return false;
            }
            $this->orders->releaseOnlineAssets($current);
            Db::name('order')->where('id', $current['id'])->update(['status' => 3]);
            Db::name('pay_log')->where(['merchant_trade_no' => $no, 'status' => 0])->update(['status' => 2]);
            $this->orders->audit((string) $current['id'], (int) $current['store_id'], 'order.timeout', 0, 3);
            return true;
        });
    }

    private function transaction(string $no): ?array
    {
        return Db::name('pay_log')->where(['merchant_trade_no' => $no, 'action_type' => 1])->find();
    }

    private function simulationEnabled(): bool
    {
        return (bool) config('payment.simulation_enabled');
    }

    private function hasRealPayment(string $no): bool
    {
        $payment = $this->transaction($no);
        return $payment && !(int) $payment['is_simulated'];
    }

    /** 本地开发模拟线上付款；不会调用微信，也不代表真实收款。 */
    private function simulate(string $member, string $no, string $request): array
    {
        Db::transaction(function () use ($member, $no, $request) {
            $order = $this->orders->owned($member, $no, true);
            $payment = $this->transaction($no);
            $expectedAmount = $order['wechat_amount'] ?? $order['pay_amount'];
            if (!$payment || !(int) $payment['is_simulated'] || (string) $payment['order_id'] !== (string) $order['id']
                || $payment['amount'] !== $expectedAmount) {
                throw new ApiError(409, 5002, '仅本地模拟订单可进行模拟付款');
            }
            if ($payment && (int) $payment['status'] === 1 && (int) $order['status'] === 1) return;
            $this->payable($order);
            if ((int) $order['status'] !== 0 || (int) $payment['status'] !== 0) {
                throw new ApiError(409, 5002, '订单状态无法模拟付款，请刷新订单');
            }
            $confirmedAt = date('Y-m-d H:i:s');
            Db::name('pay_log')->where('id', $payment['id'])->update([
                'request_id' => $request, 'transaction_id' => 'SIM' . strtoupper(bin2hex(random_bytes(12))),
                'status' => 1, 'is_simulated' => 1, 'confirmed_at' => $confirmedAt,
            ]);
            $this->orders->completeOnlinePayment($order, $confirmedAt);
            $this->orders->audit((string) $order['id'], (int) $order['store_id'], 'order.payment_simulated', 0, 1);
        });
        return ['order_no' => $no, 'simulated' => true, 'pay_params' => null];
    }

    private function payable(array $order): int
    {
        $expires = $this->deadline($order);
        if ((int) $order['status'] !== 0 || !CheckoutService::isOnline((int) $order['requested_pay_type'])
            || $expires <= time()) {
            throw new ApiError(409, 5002, '这笔订单当前无法继续付款，请刷新订单');
        }
        return $expires;
    }

    private function deadline(array $order): int
    {
        return strtotime($order['created_at']) + CheckoutService::ONLINE_MINUTES * 60;
    }

    private function isExpired(?array $order): bool
    {
        return $order && (int) $order['status'] === 0 && CheckoutService::isOnline((int) $order['requested_pay_type'])
            && $this->deadline($order) <= time();
    }

    /** 余额和积分已覆盖全部应付金额时，无需调用微信商户接口。 */
    private function completeCardOnlyPayment(string $member, string $no): bool
    {
        return Db::transaction(function () use ($member, $no): bool {
            $order = $this->orders->owned($member, $no, true);
            $this->payable($order);
            if ((int) round((float) ($order['wechat_amount'] ?? $order['pay_amount']) * 100) !== 0) return false;
            $payment = $this->transaction($no);
            if ($payment && (int) $payment['is_simulated']) {
                throw new ApiError(409, 5002, '模拟订单仅可在本地模拟支付环境处理');
            }
            $this->orders->completeOnlinePayment($order, date('Y-m-d H:i:s'));
            $this->orders->audit((string) $order['id'], (int) $order['store_id'], 'order.card_paid', 0, 1);
            return true;
        });
    }
}
