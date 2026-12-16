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
 * 平台的收款账户（支付宝 / 对公），分配给商户后，商户提交充值申请时才能选。不提供删除，不用了就停用。
 *
 * @property int $id
 * @property string $type
 * @property string $account_name
 * @property string $account_no
 * @property null|string $bank_name
 * @property string $status
 * @property null|string $remark
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ReceivingAccount extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected ?string $table = 'receiving_accounts';

    protected array $fillable = ['type', 'account_name', 'account_no', 'bank_name', 'status', 'remark'];
}
