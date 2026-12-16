<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\Dao;

use App\Model\MerchantOnlinePayment;
use Hyperf\Database\Model\Collection;

/**
 * 支付宝转账加款单。状态流转都是带条件的直接更新（同一笔单可能被商户重新查询和后台确认同时推进）。
 */
class MerchantOnlinePaymentDao extends AbstractDao
{
    protected string $model = MerchantOnlinePayment::class;

    public function findByAlipayOrderNo(string $alipayOrderNo): ?MerchantOnlinePayment
    {
        return $this->newQuery()->where('alipay_order_no', $alipayOrderNo)->first();
    }

    public function findForMerchant(int $merchantId, int $id): ?MerchantOnlinePayment
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)->first();
    }

    public function pendingCountForMerchant(int $merchantId): int
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('status', MerchantOnlinePayment::STATUS_PENDING)->count();
    }

    public function countPending(): int
    {
        return $this->newQuery()->where('status', MerchantOnlinePayment::STATUS_PENDING)->count();
    }

    /**
     * @param array{merchant_id?: int, status?: string, keyword?: string} $filters keyword 按支付单号或支付宝订单号精确查
     * @return array{0: Collection<int, MerchantOnlinePayment>, 1: int}
     */
    public function paginate(array $filters, int $page, int $perPage): array
    {
        $query = $this->newQuery();
        if (isset($filters['merchant_id'])) {
            $query->where('merchant_id', $filters['merchant_id']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(static fn ($q) => $q->where('order_no', $keyword)->orWhere('alipay_order_no', $keyword));
        }
        $total = (clone $query)->count();

        return [$query->orderByDesc('id')->forPage($page, $perPage)->get(), $total];
    }

    /**
     * 从 $from 状态改到 $to 并写入 $attributes，返回是否改到了。
     *
     * @param array<string, mixed> $attributes
     */
    public function transition(int $id, string $from, string $to, array $attributes = []): bool
    {
        return $this->newQuery()
            ->where('id', $id)
            ->where('status', $from)
            ->update(['status' => $to, 'updated_at' => date('Y-m-d H:i:s')] + $attributes) === 1;
    }

    /**
     * 还没到账时记下这次查询的结果。
     */
    public function recordCheckWhilePending(int $id, string $message): void
    {
        $this->newQuery()
            ->where('id', $id)
            ->where('status', MerchantOnlinePayment::STATUS_PENDING)
            ->update(['checked_at' => date('Y-m-d H:i:s'), 'check_message' => mb_substr($message, 0, 255), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 这批流水号里已经入过账的。
     *
     * @param list<string> $logIds
     * @return array<string, true>
     */
    public function usedAccountLogIds(array $logIds): array
    {
        if ($logIds === []) {
            return [];
        }

        return array_fill_keys($this->newQuery()->whereIn('account_log_id', $logIds)->pluck('account_log_id')->map(static fn ($id) => (string) $id)->all(), true);
    }
}
