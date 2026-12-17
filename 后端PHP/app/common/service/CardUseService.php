<?php
declare(strict_types=1);

namespace app\common\service;

use app\admin\AdminScope;
use app\common\http\ApiError;
use app\common\library\MemberPhone;
use think\facade\Db;

/** 次卡扣次：顾客生成限时一次性凭证，门店确认后扣 1 次并写消耗记录（业务规则 §33）。 */
final class CardUseService
{
    public const TTL = 300;
    private const TOPS = [1 => '面部护理', 2 => '身体护理'];

    public function __construct(private MemberLedger $ledger, private MemberPhone $phones) {}

    /** 顾客在卡包点「去使用」：生成或刷新凭证，旧码立即失效。 */
    public function issue(array $member, string $cardId): array
    {
        return Db::transaction(function () use ($member, $cardId) {
            $card = Db::name('member_card')->where(['id' => $cardId, 'member_id' => $member['id']])->lock(true)->find();
            $this->usable($card);
            $code = 'KU-' . strtoupper(bin2hex(random_bytes(8)));
            $expires = time() + self::TTL;
            Db::name('member_card')->where('id', $card['id'])->update([
                'use_code' => $code, 'use_expires_at' => date('Y-m-d H:i:s', $expires),
            ]);
            return $this->credential($card, $code, $expires);
        });
    }

    /** 门店扫码或手输 KU- 码：返回扣次预览，默认扣 1 次。 */
    public function parse(int $store, string $code): array
    {
        $card = $this->byCode($code);
        $this->usable($card);
        $this->inStore($card, $store);
        $member = $this->member($card['member_id']);
        return $this->credential($card, $code, strtotime($card['use_expires_at'])) + [
            'member_id' => (string) $card['member_id'],
            'member_name' => (string) ($member['name'] ?? ''),
            'display_id' => $this->displayId($member),
        ];
    }

    private function member(int|string $id): array
    {
        return Db::name('member')->alias('m')->leftJoin('member_profile mp','mp.member_id=m.id')
            ->where('m.id',$id)->field('m.id,m.member_no,m.name,m.source,m.phone,mp.display_id')->find() ?: [];
    }

    private function displayId(array $member): string
    {
        if (!$member) return '';
        return $this->phones->displayId((string)$member['member_no'], (int)$member['source'], $member['phone'], $member['display_id'] ?? null);
    }

    public function redeem(AdminScope $scope, int $store, string $code, string $requestId): array
    {
        return Db::transaction(function () use ($scope, $store, $code, $requestId) {
            $card = $this->byCode($code, true);
            $this->usable($card);
            $this->inStore($card, $store);
            $time = date('Y-m-d H:i:s');
            $remain = (int) $card['remain_times'] - 1;
            $this->ledger->changeCard($scope->owner(), $card, $store, 0, 0, -1, 3, '次卡扣次', null, 'card_use', (int) $card['id']);
            Db::name('consume_log')->insert(['store_id' => $store, 'member_id' => $card['member_id'], 'order_id' => null,
                'card_id' => $card['id'], 'consume_type' => 1, 'times' => 1, 'amount' => '0.00', 'points' => 0,
                'beautician_id' => null, 'operator_id' => $scope->owner(), 'verified_at' => $time]);
            Db::name('member_card')->where('id', $card['id'])->update(['use_code' => null, 'use_expires_at' => null]);
            $scope->audit('card.use', 'card', (string) $card['id'], $store,
                ['remain_times' => (int) $card['remain_times']], ['remain_times' => $remain], $requestId);
            $member = $this->member($card['member_id']);
            return ['card_id' => (string) $card['id'], 'card_no' => $card['card_no'],
                'member_id' => (string) $card['member_id'],
                'member_name' => (string) ($member['name'] ?? ''),
                'display_id' => $this->displayId($member),
                'top' => (int) $card['top'], 'top_name' => self::TOPS[(int) $card['top']] ?? '次卡',
                'times' => 1, 'remain_times' => $remain, 'verified_at' => $time];
        });
    }

    private function byCode(string $code, bool $lock = false): array
    {
        $card = Db::name('member_card')->where('use_code', $code)->lock($lock)->find();
        if (!$card) throw new ApiError(404, 404, '凭证已失效，请顾客刷新二维码');
        if (strtotime((string) $card['use_expires_at']) <= time()) {
            throw new ApiError(409, 5002, '凭证已过期，请顾客刷新二维码');
        }
        return $card;
    }

    private function usable(?array $card): void
    {
        if (!$card) throw new ApiError(404, 404, '未找到这张次卡');
        if ((int) $card['card_type'] !== 2) throw new ApiError(409, 3002, '仅次卡可生成扣次凭证');
        if ((int) $card['status'] !== 1) throw new ApiError(409, 3001, '此卡已停用，请联系门店');
        if ((int) $card['remain_times'] < 1) throw new ApiError(409, 3001, '次卡已用完，可续购新卡');
        if ($card['expire_at'] && $card['expire_at'] < date('Y-m-d')) throw new ApiError(409, 3001, '次卡已过期，可续购新卡');
    }

    private function inStore(array $card, int $store): void
    {
        $scope = $card['store_scope'];
        if ($scope && !in_array($store, array_map('intval', explode(',', $scope)), true)) {
            throw new ApiError(409, 3002, '此卡不适用于本门店');
        }
    }

    private function credential(array $card, string $code, int $expires): array
    {
        return ['card_id' => (string) $card['id'], 'card_no' => $card['card_no'],
            'top' => (int) $card['top'], 'top_name' => self::TOPS[(int) $card['top']] ?? '次卡',
            'remain_times' => (int) $card['remain_times'], 'times' => 1,
            'code' => $code, 'expires_at' => $expires, 'expires_in' => max(0, $expires - time())];
    }
}