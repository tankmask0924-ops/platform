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

use App\Model\Product;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;

class ProductDao extends AbstractDao
{
    protected string $model = Product::class;

    /**
     * 跟 App\Dao\SupplierDao::find() 同样的目的：只是把 AbstractDao::find() 的
     * 返回类型从基类 Model 收窄成 Product，方便调用方（如
     * App\Service\Admin\ProductMappingAdminService）拿到具体类型，不涉及
     * model-cache（Product 未实现 CacheableInterface）。
     */
    public function find(int $id): ?Product
    {
        return Product::find($id);
    }

    /**
     * 按 id 批量取，按 id 作键。
     *
     * @param array<int, int> $ids
     */
    public function findMany(array $ids): Collection
    {
        return $this->newQuery()->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * 开放 API「话费/卡券商品列表」用（requirements.md 8.1）：某条业务线全部在架商品，
     * 按创建时间正序（先上架的排前面）。这些列表预期很小、变化也不频繁，但读取时机不可预测
     * （商户随时可能来查），所以不加 model-cache，普通查询即可。
     */
    public function listOnShelfByBusinessLine(string $businessLine): Collection
    {
        return $this->newQuery()
            ->where('business_line', $businessLine)
            ->where('status', 'on_shelf')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * 系统管理后台（web/admin）「本地商品库 - 列表」用，不限 status（跟上面
     * listOnShelfByBusinessLine() 只给开放 API 用、只看在架商品不同——运营在后台
     * 需要看到全部商品，包括已下架的，才能重新上架），可选按 business_line/status
     * 过滤。跟 App\Dao\SupplierDao::paginate() 同样的手写分页原因（`hyperf/paginator`
     * 未安装），按创建时间倒序。
     */
    /**
     * @param null|array<int, int> $brandIds 只看这些品牌的商品（按卡券分类筛选时传分类下的品牌；空数组 = 没有结果）
     */
    public function paginate(int $page, int $perPage, ?string $businessLine, ?string $status, ?int $brandId = null, ?array $brandIds = null, ?int $rechargeCategoryId = null): Collection
    {
        return $this->filteredQuery($businessLine, $status, $brandId, $brandIds, $rechargeCategoryId)
            ->orderByDesc('created_at')
            ->forPage($page, $perPage)
            ->get();
    }

    /**
     * @param null|array<int, int> $brandIds
     */
    public function count(?string $businessLine, ?string $status, ?int $brandId = null, ?array $brandIds = null, ?int $rechargeCategoryId = null): int
    {
        return $this->filteredQuery($businessLine, $status, $brandId, $brandIds, $rechargeCategoryId)->count();
    }

    /**
     * 每个话费分类下有几个商品，按分类 id 作键（没有商品的分类不在结果里）。
     *
     * @param array<int, int> $categoryIds
     * @return array<int, int>
     */
    public function countByRechargeCategory(array $categoryIds): array
    {
        return $this->newQuery()
            ->whereIn('category_id', $categoryIds)
            ->groupBy('category_id')
            ->selectRaw('category_id, count(*) as total')
            ->pluck('total', 'category_id')
            ->map(static fn ($total) => (int) $total)
            ->all();
    }

    /**
     * 每个卡券品牌下有多少个商品，按品牌 id 作键（没有商品的品牌不在结果里）。
     *
     * @param array<int, int> $brandIds
     * @return array<int, int>
     */
    public function countByBrand(array $brandIds): array
    {
        return $this->newQuery()
            ->whereIn('brand_id', $brandIds)
            ->groupBy('brand_id')
            ->selectRaw('brand_id, count(*) as total')
            ->pluck('total', 'brand_id')
            ->map(static fn ($total) => (int) $total)
            ->all();
    }

    /**
     * @param null|array<int, int> $brandIds
     */
    private function filteredQuery(?string $businessLine, ?string $status, ?int $brandId = null, ?array $brandIds = null, ?int $rechargeCategoryId = null): Builder
    {
        $query = $this->newQuery();

        if ($rechargeCategoryId !== null) {
            $query->where('category_id', $rechargeCategoryId);
        }

        if ($brandId !== null) {
            $query->where('brand_id', $brandId);
        }
        if ($brandIds !== null) {
            $query->whereIn('brand_id', $brandIds);
        }

        if ($businessLine !== null) {
            $query->where('business_line', $businessLine);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query;
    }
}
