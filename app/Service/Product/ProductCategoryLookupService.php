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

namespace App\Service\Product;

use App\Dao\CardBrandDao;
use App\Dao\CardCategoryDao;
use App\Dao\RechargeCategoryDao;
use App\Model\Product;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;

/**
 * 商品列表（后台、开放 API、商户后台）批量补品牌名称和分类，一次列表最多三条 SQL：
 * - 卡券：分类由品牌带出（card_brands.category_id → card_categories）；
 * - 话费：没有品牌，分类直接存在 products.category_id（recharge_categories）。
 * 两条业务线都输出 category_id / category_name，按 business_line 区分是哪张表的分类。
 */
class ProductCategoryLookupService extends AbstractService
{
    public const EMPTY_FIELDS = ['brand_name' => null, 'category_id' => null, 'category_name' => null];

    #[Inject]
    protected CardBrandDao $cardBrandDao;

    #[Inject]
    protected CardCategoryDao $cardCategoryDao;

    #[Inject]
    protected RechargeCategoryDao $rechargeCategoryDao;

    /**
     * @param iterable<Product> $products
     * @return array<int, array{brand_name: null|string, category_id: null|int, category_name: null|string}> 按商品 id 作键
     */
    public function fieldsByProduct(iterable $products): array
    {
        $brandIds = [];
        $rechargeCategoryIds = [];
        foreach ($products as $product) {
            if ($product->business_line === 'card' && $product->brand_id !== null) {
                $brandIds[] = (int) $product->brand_id;
            } elseif ($product->business_line === 'recharge' && $product->category_id !== null) {
                $rechargeCategoryIds[] = (int) $product->category_id;
            }
        }

        $brands = $brandIds === [] ? [] : $this->brandInfo(array_values(array_unique($brandIds)));
        $rechargeCategories = $this->rechargeCategoryDao->findMany(array_values(array_unique($rechargeCategoryIds)));

        $result = [];
        foreach ($products as $product) {
            $fields = self::EMPTY_FIELDS;
            if ($product->business_line === 'card' && $product->brand_id !== null) {
                $fields = $brands[(int) $product->brand_id] ?? self::EMPTY_FIELDS;
            } elseif ($product->business_line === 'recharge' && $product->category_id !== null) {
                $category = $rechargeCategories->get((int) $product->category_id);
                $fields['category_id'] = $category?->id;
                $fields['category_name'] = $category?->name;
            }
            $result[(int) $product->id] = $fields;
        }

        return $result;
    }

    /**
     * @param array<int, int> $brandIds
     * @return array<int, array{brand_name: string, category_id: null|int, category_name: null|string}> 按品牌 id 作键
     */
    private function brandInfo(array $brandIds): array
    {
        $brands = $this->cardBrandDao->findMany($brandIds);
        $categories = $this->cardCategoryDao->findMany($brands->pluck('category_id')->filter()->unique()->values()->all());

        $result = [];
        foreach ($brands as $brand) {
            $category = $brand->category_id === null ? null : $categories->get($brand->category_id);
            $result[(int) $brand->id] = [
                'brand_name' => $brand->name,
                'category_id' => $category?->id,
                'category_name' => $category?->name,
            ];
        }

        return $result;
    }
}
