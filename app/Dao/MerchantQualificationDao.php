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

use App\Model\MerchantQualification;
use Hyperf\Database\Model\Collection;

class MerchantQualificationDao extends AbstractDao
{
    protected string $model = MerchantQualification::class;

    /**
     * 商户当前的资质资料：驳回后重新提交会留下多条历史记录，取最新提交的一条
     * （按 id 倒序，同一秒内提交两次也不会取错）。
     */
    public function findLatestByMerchantId(int $merchantId): ?MerchantQualification
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->orderByDesc('id')->first();
    }

    /**
     * 系统管理后台（web/admin）「商户入驻审核」审核动作用（requirements.md 4.1、8.3）：
     * 只取真正等待审核的那条。
     */
    public function findLatestPendingByMerchantId(int $merchantId): ?MerchantQualification
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * 全部提交记录，最新在前（商户和审核人员看历次驳回原因用）。
     *
     * @return Collection<int, MerchantQualification>
     */
    public function listByMerchantId(int $merchantId): Collection
    {
        return $this->newQuery()->where('merchant_id', $merchantId)->orderByDesc('id')->get();
    }

    /**
     * 每个商户最新一次提交的资质里的名称（企业是公司名称，个人是姓名），按商户 id 作键。商户列表显示用。
     *
     * @param list<int> $merchantIds
     * @return array<int, string>
     */
    public function latestNames(array $merchantIds): array
    {
        if ($merchantIds === []) {
            return [];
        }
        $latestIds = $this->newQuery()
            ->whereIn('merchant_id', $merchantIds)
            ->groupBy('merchant_id')
            ->selectRaw('max(id) as id')
            ->pluck('id')
            ->all();

        $names = [];
        foreach ($this->newQuery()->whereIn('id', $latestIds)->get(['merchant_id', 'company_name', 'id_card_name']) as $q) {
            $name = $q->company_name ?: $q->id_card_name;
            if (is_string($name) && $name !== '') {
                $names[(int) $q->merchant_id] = $name;
            }
        }

        return $names;
    }

    /**
     * 资质名称（公司名称或姓名）里含关键字的商户 id，商户列表按名称搜用。
     *
     * @return list<int>
     */
    public function merchantIdsByName(string $keyword): array
    {
        $like = '%' . addcslashes($keyword, '%_\\') . '%';

        return $this->newQuery()
            ->where(static fn ($q) => $q->where('company_name', 'like', $like)->orWhere('id_card_name', 'like', $like))
            ->distinct()
            ->limit(500)
            ->pluck('merchant_id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }
}
