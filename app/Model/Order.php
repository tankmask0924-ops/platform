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
 * @property int $id
 * @property string $order_no
 * @property int $merchant_id
 * @property string $merchant_order_no
 * @property string $business_line
 * @property string $status
 * @property string $sale_price
 * @property string $cost_price
 * @property null|int $supplier_id
 * @property null|string $supplier_order_no
 * @property string $frozen_amount
 * @property null|string $deducted_amount
 * @property string $refunded_amount
 * @property string $callback_url
 * @property null|string $fail_reason
 * @property null|string $cancel_status
 * @property null|Carbon $cancel_requested_at
 * @property null|string $cancel_message
 * @property null|Carbon $completed_at
 * @property null|Carbon $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Order extends Model
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /** 快递揽收前取消（requirements.md 7.4），已全额解冻 */
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * 超过异常单时长仍没有结果、转人工的订单（requirements.md 7.4），只能人工改成
     * 成功或失败。
     */
    public const STATUS_ABNORMAL = 'abnormal';

    /** 商户申请撤单：已向供应商申请，等结果（订单仍是 processing） */
    public const CANCEL_CANCELLING = 'cancelling';

    /** 供应商拒绝撤单，订单照常处理；可以再申请 */
    public const CANCEL_REJECTED = 'rejected';

    /** 撤单成功，订单失败退款 */
    public const CANCEL_CANCELLED = 'cancelled';

    protected ?string $table = 'orders';

    protected array $fillable = [
        'order_no',
        'merchant_id',
        'merchant_order_no',
        'business_line',
        'status',
        'sale_price',
        'cost_price',
        'supplier_id',
        'supplier_order_no',
        'frozen_amount',
        'deducted_amount',
        'refunded_amount',
        'callback_url',
        'fail_reason',
        'cancel_status',
        'cancel_requested_at',
        'cancel_message',
        'completed_at',
        'finished_at',
    ];

    /**
     * completed_at/finished_at 不会像 created_at/updated_at 那样被 Eloquent 自动转成
     * Carbon 实例，必须显式加进 $dates，否则是原始字符串，Service 层调用
     * ->toDateTimeString() 会直接报错。
     */
    protected array $dates = [
        'completed_at',
        'finished_at',
        'cancel_requested_at',
    ];

    /**
     * 开放 API 和商户回调里展示的状态。异常单是平台内部转人工的状态，对商户来说
     * 订单仍然没有结果、余额仍然冻结，所以显示为处理中。
     */
    public function merchantFacingStatus(): string
    {
        return $this->status === self::STATUS_ABNORMAL ? self::STATUS_PROCESSING : $this->status;
    }

    /**
     * 耗时（秒）：从下单到完成（`completed_at - created_at`）。只有成功的订单才有；失败、处理中、已退款为 null，
     * 跟话费时效统计（App\Service\Order\RechargeStatsService）同一口径。快递成功但还没签收时完成时间为空，也是 null。
     */
    public function durationSeconds(): ?int
    {
        if ($this->status !== self::STATUS_SUCCESS || $this->completed_at === null || $this->created_at === null) {
            return null;
        }

        return max(0, $this->completed_at->getTimestamp() - $this->created_at->getTimestamp());
    }
}
