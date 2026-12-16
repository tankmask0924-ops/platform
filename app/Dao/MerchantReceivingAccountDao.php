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

use App\Model\MerchantReceivingAccount;

class MerchantReceivingAccountDao extends AbstractDao
{
    protected string $model = MerchantReceivingAccount::class;

    /**
     * @param list<int> $accountIds
     * @return array<int, list<int>> 收款账户 id => 商户 id 列表
     */
    public function merchantIdsByAccount(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }
        $result = [];
        foreach ($this->newQuery()->whereIn('receiving_account_id', $accountIds)->get(['merchant_id', 'receiving_account_id']) as $row) {
            $result[$row->receiving_account_id][] = $row->merchant_id;
        }

        return $result;
    }

    /**
     * @return list<int>
     */
    public function accountIdsForMerchant(int $merchantId): array
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->pluck('receiving_account_id')->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * 整体替换这个收款账户分配给的商户。调用方在事务里调。
     *
     * @param list<int> $merchantIds
     */
    public function replaceMerchants(int $accountId, array $merchantIds): void
    {
        $this->newQuery()->where('receiving_account_id', $accountId)->delete();
        $now = date('Y-m-d H:i:s');
        foreach ($merchantIds as $merchantId) {
            $this->newQuery()->insert(['merchant_id' => $merchantId, 'receiving_account_id' => $accountId, 'created_at' => $now]);
        }
    }

    /**
     * 整体替换这个商户能用的收款账户。调用方在事务里调。
     *
     * @param list<int> $accountIds
     */
    public function replaceAccountsForMerchant(int $merchantId, array $accountIds): void
    {
        $this->newQuery()->where('merchant_id', $merchantId)->delete();
        $now = date('Y-m-d H:i:s');
        foreach ($accountIds as $accountId) {
            $this->newQuery()->insert(['merchant_id' => $merchantId, 'receiving_account_id' => $accountId, 'created_at' => $now]);
        }
    }

    public function isAssigned(int $merchantId, int $accountId): bool
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->where('receiving_account_id', $accountId)->exists();
    }
}
