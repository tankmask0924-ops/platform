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

use App\Model\MerchantPayerAccount;
use Hyperf\Database\Model\Collection;

class MerchantPayerAccountDao extends AbstractDao
{
    protected string $model = MerchantPayerAccount::class;

    /**
     * @return Collection<int, MerchantPayerAccount>
     */
    public function listForMerchant(int $merchantId): Collection
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->orderByDesc('id')->get();
    }

    public function countForMerchant(int $merchantId): int
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->count();
    }

    public function findForMerchant(int $merchantId, int $id): ?MerchantPayerAccount
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('id', $id)->first();
    }

    /**
     * 后台审核列表：按状态筛，不传状态时待审核的在前。
     *
     * @return array{0: Collection<int, MerchantPayerAccount>, 1: int}
     */
    public function paginateForAdmin(?string $status, ?int $merchantId, int $page, int $perPage): array
    {
        $query = $this->newQuery();
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($merchantId !== null) {
            $query->where('merchant_id', $merchantId);
        }
        $total = (clone $query)->count();
        $rows = $query->orderByRaw("status = 'pending' desc")->orderByDesc('id')->forPage($page, $perPage)->get();

        return [$rows, $total];
    }

    public function countPending(): int
    {
        return $this->newQuery()->where('status', MerchantPayerAccount::STATUS_PENDING)->count();
    }

    /**
     * 带条件审核：只有待审核、并且还是审核人看到的那一版（updated_at 没变）才改，返回是否改到了。
     *
     * @param array<string, mixed> $attributes
     */
    public function reviewIfPending(int $id, string $seenUpdatedAt, array $attributes): bool
    {
        return $this->newQuery()
            ->where('id', $id)
            ->where('status', MerchantPayerAccount::STATUS_PENDING)
            ->where('updated_at', $seenUpdatedAt)
            ->update($attributes + ['updated_at' => date('Y-m-d H:i:s')]) === 1;
    }
}
