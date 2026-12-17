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

namespace App\Service\Merchant;

use App\Dao\MerchantDao;
use App\Dao\OrderDao;
use App\Model\Merchant;
use App\Service\AbstractService;
use Hyperf\Di\Annotation\Inject;

/**
 * 商户消费（照搬 phoneBill）。消费 = 订单实扣减去已退款，按下单时间归属日期，跟商户后台首页「今日消费」同一口径。
 * - 今日消费：实时查今天下的订单；
 * - 累计消费：merchants.consumed_total 存 consumed_until 之前的合计，每天凌晨结转一次（settle()），
 *   显示时再加上 consumed_until 之后的实时数，哪天没结转也是准的；
 * - 结转范围里还有没出结果的单（处理中、异常）时，只结转到它下单那天之前，等出了结果再结转，免得后来扣款的单漏算；
 *   卡了 HOLD_DAYS 天还没出结果的不再等；
 * - 已结转的部分之后再有变动（成功后售后退款、快递补扣）不再跟着变。
 */
class ConsumptionService extends AbstractService
{
    /** 没出结果的单最多让结转等这么多天 */
    public const HOLD_DAYS = 31;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected OrderDao $orderDao;

    /**
     * 把今天之前的消费结转进 consumed_total。
     *
     * @return int 结转了几个商户
     */
    public function settle(?string $today = null): int
    {
        $today ??= date('Y-m-d');
        $holdFrom = date('Y-m-d', strtotime("{$today} -" . self::HOLD_DAYS . ' days'));
        $settled = 0;
        foreach ($this->merchantDao->consumptionCursors() as $cursor) {
            $from = $cursor['consumed_until'];
            if ($from !== null && $from >= $today) {
                continue;
            }
            $until = $this->orderDao->earliestUnfinishedDate($cursor['id'], max($from ?? $holdFrom, $holdFrom), $today) ?? $today;
            if ($from !== null && $until <= $from) {
                continue;
            }
            $amount = $this->orderDao->merchantConsumption($cursor['id'], $from === null ? null : $from . ' 00:00:00', $until . ' 00:00:00');
            if ($this->merchantDao->settleConsumption($cursor['id'], $from, $until, $amount)) {
                ++$settled;
            }
        }

        return $settled;
    }

    /**
     * 一页商户的今日消费和累计消费（一次查询）。
     *
     * @param iterable<Merchant> $merchants
     * @return array<int, array{today_consumed: string, total_consumed: string}> 商户 id =>
     */
    public function totals(iterable $merchants): array
    {
        $today = date('Y-m-d');
        $cursors = [];
        $result = [];
        $from = $today;
        foreach ($merchants as $merchant) {
            $cursor = $merchant->consumed_until?->toDateString() ?? '1970-01-01';
            $cursors[(int) $merchant->id] = $cursor;
            $from = min($from, $cursor);
            $result[(int) $merchant->id] = ['today' => '0.00', 'tail' => '0.00', 'base' => bcadd((string) ($merchant->consumed_total ?? '0'), '0', 2)];
        }
        foreach ($this->orderDao->merchantDailyConsumption(array_keys($cursors), $from . ' 00:00:00') as $row) {
            $r = &$result[$row['merchant_id']];
            if ($row['day'] >= $today) {
                $r['today'] = bcadd($r['today'], $row['amount'], 2);
            }
            if ($row['day'] >= $cursors[$row['merchant_id']]) {
                $r['tail'] = bcadd($r['tail'], $row['amount'], 2);
            }
            unset($r);
        }

        return array_map(static fn (array $r) => [
            'today_consumed' => $r['today'],
            'total_consumed' => bcadd($r['base'], $r['tail'], 2),
        ], $result);
    }
}
