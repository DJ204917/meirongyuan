<?php
declare(strict_types=1);

namespace app\common\validate;

use app\common\http\ApiError;
use think\Request;

/** 校验顾客下单、支付和凭证刷新请求。 */
final class CheckoutInput
{
    public function body(Request $request, int $maxBytes = 32768): array
    {
        $raw = $request->getInput();
        $body = strtolower($request->contentType()) === 'application/json' && strlen($raw) <= $maxBytes
            ? json_decode($raw, true, 10) : null;
        if (!is_array($body) || array_is_list($body)) {
            throw new ApiError(400, 1001, '请提交有效的 JSON 请求');
        }
        $requestId = $body['request_id'] ?? null;
        if (!is_string($requestId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $requestId)) {
            throw new ApiError(400, 1001, '请求编号格式不正确');
        }
        $request->withMiddleware(['validated_request_id' => $requestId]);
        return $body;
    }

    public function selection(array $body): array
    {
        $rows = $body['items'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 100) {
            throw new ApiError(400, 1001, '请提交完整选配明细');
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['qty'] ?? 1) !== 1) {
                throw new ApiError(400, 1001, '每道工序只可选择一款产品');
            }
            $items[] = ['step_id' => $this->id($row['step_id'] ?? null, '工序编号'),
                'product_id' => $this->id($row['product_id'] ?? null, '产品编号')];
        }
        $points = $body['use_points'] ?? 0;
        if (!is_int($points) || $points < 0 || $points > 2147483647) {
            throw new ApiError(400, 1001, '抵扣积分格式不正确');
        }
        $coupon = $body['coupon_id'] ?? 0;
        if (!is_int($coupon) || $coupon < 0 || $coupon > 4294967295) {
            throw new ApiError(400, 1001, '优惠券编号格式不正确');
        }
        $scan = $body['scan_id'] ?? '';
        if ($scan !== '' && ((!is_string($scan) && !is_int($scan)) ||
            !preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $scan)
            || (strlen((string) $scan) === 20 && strcmp((string) $scan, '18446744073709551615') > 0))) {
            throw new ApiError(400, 1001, '面诊记录编号格式不正确');
        }
        $skip = $body['scan_skipped'] ?? false;
        if (!is_bool($skip) || ($skip && $scan !== '')) {
            throw new ApiError(400, 1001, '面诊选项格式不正确');
        }
        $payNow = $body['pay_now'] ?? false;
        if (!is_bool($payNow)) {
            throw new ApiError(400, 1001, '即时扣款选项格式不正确');
        }
        $selection = [
            'project_id' => $this->id($body['project_id'] ?? null, '项目编号'),
            'store_id' => $this->id($body['store_id'] ?? null, '服务门店'),
            'items' => $items, 'scan_id' => (string) $scan, 'scan_skipped' => $skip,
        ];
        if ($points) $selection['use_points'] = $points;
        if ($coupon) $selection['coupon_id'] = $coupon;
        if ($payNow) $selection['pay_now'] = true;
        return $selection;
    }

    public function orderNo(mixed $no): string
    {
        if (!is_string($no) || !preg_match('/\A[A-Za-z0-9_-]{6,32}\z/', $no)) {
            throw new ApiError(400, 1001, '订单号格式不正确');
        }
        return $no;
    }

    private function id(mixed $value, string $label): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)
            || (int) $value > 4294967295) {
            throw new ApiError(400, 1001, $label . '格式不正确');
        }
        return (int) $value;
    }
}
