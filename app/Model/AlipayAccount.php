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
 * 支付宝转账加款的收款账户（开放平台应用 + 固定收款码），应用私钥加密存储。不提供删除，不用了就停用。
 *
 * @property int $id
 * @property string $name
 * @property string $app_id
 * @property string $private_key
 * @property string $alipay_public_key
 * @property string $account
 * @property string $account_name
 * @property null|string $qr_code
 * @property string $min_amount
 * @property string $max_amount
 * @property string $status
 * @property null|string $remark
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AlipayAccount extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected ?string $table = 'alipay_accounts';

    protected array $fillable = [
        'name',
        'app_id',
        'private_key',
        'alipay_public_key',
        'account',
        'account_name',
        'qr_code',
        'min_amount',
        'max_amount',
        'status',
        'remark',
    ];

    protected array $hidden = ['private_key'];
}
