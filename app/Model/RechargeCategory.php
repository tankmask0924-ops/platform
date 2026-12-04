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

namespace App\Model;

use Carbon\Carbon;

/**
 * 话费商品分类（话费快充、话费慢充、流量……），只有一级，商品直接选（products.category_id）。
 * 运营商、快慢充、省份是商品自己的字段，不用再建成分类。卡券的分类见 App\Model\CardCategory。
 *
 * @property int $id
 * @property string $name
 * @property int $sort
 * @property string $status active / disabled
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class RechargeCategory extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected ?string $table = 'recharge_categories';

    protected array $fillable = ['name', 'sort', 'status'];

    protected array $casts = ['sort' => 'integer'];
}
