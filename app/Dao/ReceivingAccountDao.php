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

use App\Model\ReceivingAccount;
use Hyperf\Database\Model\Collection;

class ReceivingAccountDao extends AbstractDao
{
    protected string $model = ReceivingAccount::class;

    /**
     * 后台列表：账户不多，不分页，启用的在前。
     *
     * @return list<ReceivingAccount>
     */
    public function allForAdmin(): array
    {
        return $this->newQuery()->orderBy('status')->orderByDesc('id')->get()->all();
    }

    /**
     * @param list<int> $ids
     */
    public function countExisting(array $ids): int
    {
        return $ids === [] ? 0 : $this->newQuery()->whereIn('id', $ids)->count();
    }

    /**
     * 这几个账户里启用的。
     *
     * @param list<int> $ids
     * @return Collection<int, ReceivingAccount>
     */
    public function activeByIds(array $ids): Collection
    {
        return $this->newQuery()
            ->whereIn('id', $ids)
            ->where('status', ReceivingAccount::STATUS_ACTIVE)
            ->orderByDesc('id')
            ->get();
    }
}
