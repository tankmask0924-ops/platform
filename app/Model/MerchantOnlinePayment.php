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
 * 支付宝转账加款单：商户扫平台收款码转账后，提交支付宝订单号和金额，按订单号查账务明细对上就入账。
 * 状态流转都走 MerchantOnlinePaymentDao 的带条件更新，不接 model-cache。
 *
 * @property int $id
 * @property string $order_no
 * @property int $merchant_id
 * @property int $alipay_account_id
 * @property string $alipay_order_no
 * @property string $amount
 * @property string $pay_amount
 * @property string $receive_account
 * @property string $receive_name
 * @property string $status
 * @property null|Carbon $checked_at
 * @property null|string $check_message
 * @property null|Carbon $paid_at
 * @property null|string $confirm_type
 * @property null|string $account_log_id
 * @property null|string $payer_account
 * @property null|string $trans_memo
 * @property null|Carbon $trans_at
 * @property null|string $remark
 * @property null|int $confirmed_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MerchantOnlinePayment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const CONFIRM_AUTO = 'auto';

    public const CONFIRM_MANUAL = 'manual';

    protected ?string $table = 'merchant_online_payments';

    protected array $fillable = [
        'order_no',
        'merchant_id',
        'alipay_account_id',
        'alipay_order_no',
        'amount',
        'pay_amount',
        'receive_account',
        'receive_name',
        'status',
        'checked_at',
        'check_message',
        'paid_at',
        'confirm_type',
        'account_log_id',
        'payer_account',
        'trans_memo',
        'trans_at',
        'remark',
        'confirmed_by',
    ];

    protected array $casts = [
        'merchant_id' => 'integer',
        'alipay_account_id' => 'integer',
        'confirmed_by' => 'integer',
        'checked_at' => 'datetime',
        'paid_at' => 'datetime',
        'trans_at' => 'datetime',
    ];
}
