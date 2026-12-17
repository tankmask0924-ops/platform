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
use Hyperf\Database\Model\SoftDeletes;
use Hyperf\ModelCache\Cacheable;
use Hyperf\ModelCache\CacheableInterface;

/**
 * 商户。软删除（deleted_at）：默认查询排除已删除的；历史订单、流水要显示已删除商户时用 MerchantDao 的 withTrashed 方法。
 * merchants.alive 是生成列（未删除为 1、删除后为 NULL），只用于手机号、邮箱的唯一索引，不写。
 *
 * @property int $id
 * @property string $type
 * @property null|string $phone
 * @property null|string $email
 * @property string $password
 * @property bool $sms_login_enabled
 * @property string $status
 * @property null|int $level_id
 * @property null|string $app_key
 * @property null|string $app_secret
 * @property null|Carbon $app_secret_reset_at
 * @property null|array $ip_whitelist
 * @property null|int $alipay_account_id
 * @property string $available_balance
 * @property string $frozen_balance
 * @property string $credit_limit
 * @property string $consumed_total
 * @property null|Carbon $consumed_until
 * @property null|Carbon $debt_since
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property null|Carbon $deleted_at
 */
class Merchant extends Model implements CacheableInterface
{
    use Cacheable;
    use SoftDeletes;

    protected ?string $table = 'merchants';

    protected array $fillable = [
        'type',
        'phone',
        'email',
        'password',
        'sms_login_enabled',
        'status',
        'level_id',
        'app_key',
        'app_secret',
        'app_secret_reset_at',
        'ip_whitelist',
        'alipay_account_id',
        'available_balance',
        'frozen_balance',
        'credit_limit',
        'consumed_total',
        'consumed_until',
        'debt_since',
    ];

    protected array $casts = [
        'ip_whitelist' => 'array',
        'sms_login_enabled' => 'boolean',
        'alipay_account_id' => 'integer',
        'consumed_until' => 'date',
    ];
}
