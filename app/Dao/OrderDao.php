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

use App\Model\Order;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use InvalidArgumentException;

class OrderDao extends AbstractDao
{
    protected string $model = Order::class;

    /**
     * 按平台订单号查订单，且必须限定 merchant_id（requirements.md 8.1 订单查询）。
     *
     * 安全关键：开放 API 允许商户传任意 order_no，如果先按 order_no 全局查出订单
     * 再事后比对 merchant_id，等于把「查到了但不是你的」这个中间状态暴露给了调用方
     * （容易在重构时被误删掉后面的比对，变成越权读取其他商户的订单和卡密）。
     * 必须把 merchant_id 一起写进 where 条件里，查不到就是查不到，不做「先查后核对」。
     */
    public function findByOrderNoForMerchant(int $merchantId, string $orderNo): ?Order
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('order_no', $orderNo)
            ->first();
    }

    /**
     * 按商户自己的订单号查订单，同样必须限定 merchant_id，理由同上。
     * merchant_order_no 只在同一个 merchant_id 下唯一，不加这个条件会查到别的商户的订单。
     */
    public function findByMerchantOrderNoForMerchant(int $merchantId, string $merchantOrderNo): ?Order
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('merchant_order_no', $merchantOrderNo)
            ->first();
    }

    /**
     * 按平台订单号全局查询，不限定 merchant_id——跟上面两个方法刻意不同：
     * `order_no` 本身在 `orders` 表上是唯一列（`orders_order_no_unique`，见
     * migrations/2026_09_14_091800_create_orders_table.php），不像
     * `merchant_order_no` 那样只在单个商户下唯一，所以全局查询不存在"越权读到
     * 别的商户订单"的问题。这个方法只给平台内部、不透传给商户的调用方使用——
     * 目前唯一调用方是 `App\Service\Order\SupplierCallbackService`：供应商回调
     * 携带的是平台自己生成的 `external_orderno`（截出 `order_no` 部分），
     * 回调到达时平台还不知道这笔订单属于哪个商户，没有 merchant_id 可供限定。
     * 绝不能把这个方法暴露给开放 API 那一侧（商户查询订单必须用上面两个
     * 限定 merchant_id 的方法）。
     */
    public function findByOrderNo(string $orderNo): ?Order
    {
        return $this->newQuery()
            ->where('order_no', $orderNo)
            ->first();
    }

    /**
     * 按供应商 + 供应商单号找订单（快递回调用：云洋回调带的是它自己的商家单号 `shopbill`）。
     * 同 findByOrderNo()，不限定商户，不能暴露给开放 API。
     */
    public function findBySupplierOrderNo(int $supplierId, string $supplierOrderNo): ?Order
    {
        return $this->newQuery()
            ->where('supplier_id', $supplierId)
            ->where('supplier_order_no', $supplierOrderNo)
            ->first();
    }

    /**
     * 把一笔 `processing` 订单推进到终态，见 finishIfStatus()。
     *
     * @param array<string, mixed> $attributes
     */
    public function finishIfProcessing(Order $order, array $attributes): bool
    {
        return $this->finishIfStatus($order, $attributes, Order::STATUS_PROCESSING);
    }

    /**
     * 带 `status = $expectedStatus` 条件更新订单：同一笔订单被回调、定时查询、人工处理
     * 同时推进时只有一方返回 true。返回 false 说明订单已经不是调用方读到的状态，调用方
     * 不能再做扣款/解冻/通知。成功时 `$order` 的内存属性同步成更新后的值。
     *
     * @param array<string, mixed> $attributes
     */
    public function finishIfStatus(Order $order, array $attributes, string $expectedStatus): bool
    {
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        $affected = $this->newQuery()
            ->where('id', $order->id)
            ->where('status', $expectedStatus)
            ->update($attributes);

        if ($affected !== 1) {
            return false;
        }

        $order->forceFill($attributes)->syncOriginal();

        return true;
    }

    /**
     * 把下单时间早于 `$createdBefore` 仍在处理中的订单标成异常单，每次最多 `$limit` 笔。
     * 带 `status = processing` 条件更新，跟同时到达的回调/定时查询竞争时只有一方生效。
     *
     * @return list<int> 实际被标记的订单 id
     */
    public function markAbnormalCreatedBefore(string $createdBefore, int $limit): array
    {
        $ids = $this->newQuery()
            ->where('status', Order::STATUS_PROCESSING)
            ->where('created_at', '<=', $createdBefore)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        $marked = [];
        foreach ($ids as $id) {
            $affected = $this->newQuery()
                ->where('id', $id)
                ->where('status', Order::STATUS_PROCESSING)
                ->update(['status' => Order::STATUS_ABNORMAL, 'updated_at' => date('Y-m-d H:i:s')]);
            if ($affected === 1) {
                $marked[] = $id;
            }
        }

        return $marked;
    }

    /**
     * 订单列表（系统管理后台、商户后台共用），按 id 倒序（最新的在前）。商户后台调用时
     * 必须带上 merchant_id。
     *
     * @param array{status?: list<string>|string, business_line?: string, merchant_id?: int, order_no?: string,
     *     merchant_order_no?: string, created_from?: string, created_to?: string} $filters 已校验过的筛选条件
     * @return Collection<int, Order>
     */
    public function paginateFiltered(array $filters, int $page, int $perPage): Collection
    {
        return $this->filterQuery($filters)
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();
    }

    /**
     * @param array<string, mixed> $filters 同 paginateFiltered()
     */
    public function countFiltered(array $filters): int
    {
        return $this->filterQuery($filters)->count();
    }

    /**
     * 某商户从 $from 起下的订单，按下单日期和状态汇总（商户后台首页统计）。
     * 金额是 DECIMAL 求和后的字符串；没有扣款的订单 deducted_amount 为 NULL，按 0 算。
     *
     * @return list<array{day: string, status: string, count: int, deducted: string, refunded: string}>
     */
    public function dailySummaryForMerchant(int $merchantId, string $from): array
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, status, count(*) as n, COALESCE(SUM(deducted_amount), 0) as deducted, SUM(refunded_amount) as refunded')
            ->groupBy('day', 'status')
            ->get()
            ->map(fn ($row) => [
                'day' => (string) $row->day,
                'status' => (string) $row->status,
                'count' => (int) $row->n,
                'deducted' => (string) $row->deducted,
                'refunded' => (string) $row->refunded,
            ])
            ->values()
            ->all();
    }

    /**
     * 对账用：某个自然日内进入终态、且真的下给过供应商的订单，按 id 升序分页取
     * （App\Service\Reconciliation\ReconciliationService）。
     *
     * 按 `finished_at` 而不是 `created_at` 取：对账比的是"这笔订单最后算成什么样"，
     * 跨日完成的订单应该落在完成那天的批次里，否则昨天创建、今天才出结果的订单会在
     * 昨天的批次里被对成"平台处理中 vs 供应商成功"的假差异。
     *
     * 处理中、异常单不参与对账：前者还没有结论可对，后者本来就在等人工处理
     * （requirements.md 7.4），对账再报一遍只是把同一件事说两次。
     *
     * @param list<string> $statuses 参与对账的终态
     * @param null|list<string> $businessLines 参与对账的业务线，null 不限
     * @return Collection<int, Order>
     */
    public function listFinishedBetween(array $statuses, string $from, string $to, int $afterId, int $limit, ?array $businessLines = null): Collection
    {
        return $this->newQuery()
            ->whereIn('status', $statuses)
            ->when($businessLines !== null, static fn ($query) => $query->whereIn('business_line', $businessLines))
            ->whereNotNull('supplier_id')
            ->whereBetween('finished_at', [$from, $to])
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * 财务报表（requirements.md 8.3「财务报表」）的订单侧：某段时间内**完成**的订单，
     * 按维度聚合售价、成本，以及后来被退掉的部分。返佣侧在
     * App\Dao\MerchantRebateDao::rebateStatsByOrderCompletion()，两边用的是同一套
     * 分组表达式和同一条时间轴（`orders.completed_at`），否则合并出来的行对不上。
     *
     * **时间轴用 `completed_at` 而不是 `created_at`**：毛利在订单完成那一刻才确定，
     * 返佣也从这个时间起算（requirements.md 5.4），两笔收支挂在同一个时间点上，
     * 报表里的"这一天赚了多少"才是一句能对账的话。
     *
     * **只有成功的订单算毛利，已退款的单独成列**：退款之后这笔毛利已经不成立，
     * 混进毛利里会虚高；但它确实发生过，藏起来会让人以为这天风平浪静，
     * 所以给 `refunded_count` / `refunded_amount` 两列单独摆出来。
     * 失败、已取消的订单没有收支，不在取数范围内。
     *
     * @param string $groupBy day / merchant / level / business_line / supplier
     * @return list<array{key: null|string, orders: int, sale_total: string, cost_total: string,
     *     refunded_count: int, refunded_amount: string}>
     */
    public function profitStats(string $from, string $to, string $groupBy, ?int $merchantId = null): array
    {
        $query = $this->newQuery()
            ->whereIn('orders.status', ['success', 'refunded'])
            ->whereBetween('orders.completed_at', [$from, $to])
            ->selectRaw("SUM(CASE WHEN orders.status = 'success' THEN 1 ELSE 0 END) as n")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.status = 'success' THEN orders.sale_price ELSE 0 END), 0) as sale_total")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.status = 'success' THEN orders.cost_price ELSE 0 END), 0) as cost_total")
            ->selectRaw("SUM(CASE WHEN orders.status = 'refunded' THEN 1 ELSE 0 END) as refunded_n")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.status = 'refunded' THEN orders.refunded_amount ELSE 0 END), 0) as refunded_total")
            // 供应商返佣只有电影票、快递有（明细表各一行，left join 不会放大行数），只算成功的订单：
            // 已退款的订单供应商那边也会收回返佣，跟毛利同一个口径
            ->leftJoin('order_movies', 'order_movies.order_id', '=', 'orders.id')
            ->leftJoin('order_expresses', 'order_expresses.order_id', '=', 'orders.id')
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.status = 'success' THEN COALESCE(order_movies.supplier_rebate, order_expresses.supplier_rebate, 0) ELSE 0 END), 0) as supplier_rebate_total");

        if ($merchantId !== null) {
            $query->where('orders.merchant_id', $merchantId);
        }
        $this->applyReportGrouping($query, $groupBy);

        return $query->get()
            ->map(static fn ($row) => [
                'key' => $row->g === null ? null : (string) $row->g,
                'orders' => (int) $row->n,
                'sale_total' => (string) $row->sale_total,
                'cost_total' => (string) $row->cost_total,
                'refunded_count' => (int) $row->refunded_n,
                'refunded_amount' => (string) $row->refunded_total,
                'supplier_rebate' => (string) $row->supplier_rebate_total,
            ])
            ->values()
            ->all();
    }

    /**
     * 还没分派给任何供应商的订单（处理中、没有任何尝试记录、建单早于 `$createdBefore`），
     * 给 App\Service\Order\SupplierOrderDispatcher::redispatchStale() 兜底用，最早的在前。
     *
     * @param list<string> $businessLines
     * @return list<int>
     */
    public function listUndispatchedIds(array $businessLines, string $createdBefore, int $limit): array
    {
        return $this->newQuery()
            ->where('status', Order::STATUS_PROCESSING)
            ->whereIn('business_line', $businessLines)
            ->where('created_at', '<=', $createdBefore)
            ->whereNotExists(static function ($query) {
                $query->selectRaw('1')->from('order_attempts')->whereColumn('order_attempts.order_id', 'orders.id');
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    /**
     * 供应商返佣明细（requirements.md 8.3「返佣管理：供应商返佣明细」）：电影票、快递的**成功**订单，
     * 每笔带上供应商返佣（明细表上的 `supplier_rebate`，null = 供应商还没给）和这笔订单的商户返佣。
     * 已退款的订单不列：供应商那边会收回返佣，跟财务报表的口径一致。
     *
     * @param array{business_line?: string, supplier_id?: int, merchant_id?: int, order_no?: string,
     *     completed_from?: string, completed_to?: string, rebate?: string} $filters
     * @return Collection<int, Order>
     */
    public function paginateSupplierRebates(array $filters, int $page, int $perPage): Collection
    {
        return $this->supplierRebateQuery($filters)
            ->select([
                'orders.id', 'orders.order_no', 'orders.business_line', 'orders.merchant_id', 'orders.supplier_id',
                'orders.sale_price', 'orders.cost_price', 'orders.completed_at',
                'merchant_rebates.amount as merchant_rebate_amount',
                'merchant_rebates.status as merchant_rebate_status',
                'merchant_rebates.rebate_rate as merchant_rebate_rate',
            ])
            ->selectRaw('COALESCE(order_movies.supplier_rebate, order_expresses.supplier_rebate) as supplier_rebate')
            ->orderByDesc('orders.completed_at')
            ->orderByDesc('orders.id')
            ->forPage($page, $perPage)
            ->get();
    }

    /**
     * 同一套筛选下的笔数和金额汇总。商户返佣只算 pending + settled（作废、已扣回等于没付出去，
     * 同财务报表），返佣收支 = 供应商返佣 − 商户返佣由调用方算。
     *
     * @param array<string, mixed> $filters
     * @return array{count: int, returned_count: int, supplier_rebate: string, merchant_rebate: string}
     */
    public function summarizeSupplierRebates(array $filters): array
    {
        $row = $this->supplierRebateQuery($filters)
            ->selectRaw('count(*) as n')
            ->selectRaw('SUM(CASE WHEN COALESCE(order_movies.supplier_rebate, order_expresses.supplier_rebate) IS NULL THEN 0 ELSE 1 END) as returned_n')
            ->selectRaw('COALESCE(SUM(COALESCE(order_movies.supplier_rebate, order_expresses.supplier_rebate, 0)), 0) as supplier_total')
            ->selectRaw("COALESCE(SUM(CASE WHEN merchant_rebates.status IN ('pending', 'settled') THEN merchant_rebates.amount ELSE 0 END), 0) as merchant_total")
            ->toBase()
            ->first();

        return [
            'count' => (int) ($row->n ?? 0),
            'returned_count' => (int) ($row->returned_n ?? 0),
            'supplier_rebate' => (string) ($row->supplier_total ?? '0'),
            'merchant_rebate' => (string) ($row->merchant_total ?? '0'),
        ];
    }

    /**
     * 冻结余额定时核对用：处理中、异常订单的冻结金额合计，按商户 id 作键。这两种状态的订单钱还冻着，
     * 其余状态在进入终态时已经扣款或解冻（快递结算、冻结调整都会同步 `frozen_amount`）。
     *
     * @param null|list<int> $merchantIds 只算这些商户（复查、指定范围核对时用）
     * @return array<int, string>
     */
    public function sumOpenFrozenByMerchant(?array $merchantIds = null): array
    {
        $query = $this->newQuery()
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL])
            ->groupBy('merchant_id')
            ->selectRaw('merchant_id, SUM(frozen_amount) as frozen_total');
        if ($merchantIds !== null) {
            $query->whereIn('merchant_id', $merchantIds);
        }

        return $query->get()
            ->mapWithKeys(static fn ($row) => [(int) $row->merchant_id => (string) $row->frozen_total])
            ->all();
    }

    /**
     * 冻结余额核对定位订单用：某商户处理中、异常订单的冻结金额，按订单 id 作键。
     *
     * @return array<int, string>
     */
    public function openFrozenAmountsForMerchant(int $merchantId): array
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL])
            ->pluck('frozen_amount', 'id')
            ->mapWithKeys(static fn ($amount, $id) => [(int) $id => (string) $amount])
            ->all();
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> 订单 id => 平台订单号
     */
    public function orderNosByIds(array $ids): array
    {
        return $this->newQuery()
            ->whereIn('id', $ids)
            ->pluck('order_no', 'id')
            ->mapWithKeys(static fn ($orderNo, $id) => [(int) $id => (string) $orderNo])
            ->all();
    }

    /**
     * 异常单积压告警用：当前异常单笔数和最早一笔的下单时间。
     *
     * @return array{count: int, oldest_created_at: null|string}
     */
    public function abnormalBacklog(): array
    {
        $row = $this->newQuery()
            ->where('status', Order::STATUS_ABNORMAL)
            ->selectRaw('COUNT(*) as n, MIN(created_at) as oldest')
            ->first();

        return ['count' => (int) ($row->n ?? 0), 'oldest_created_at' => $row?->oldest === null ? null : (string) $row->oldest];
    }

    /**
     * 话费订单时效统计（App\Service\Order\RechargeStatsService）的笔数部分：按下单时间取一段时间内的话费订单，
     * 按天 / 商品 / 运营商分组，给每组的总笔数、成功、失败、已退款、还没结果的笔数，以及成功订单从下单到成功的总秒数。
     * 中位数、90 分位要用耗时分布算，见 rechargeDurationHistogram()。
     *
     * @return list<array{key: null|string, total: int, success: int, failed: int, refunded: int, pending: int, success_seconds: int}>
     */
    public function rechargeStatsCounts(string $from, string $to, string $groupBy, ?int $merchantId = null): array
    {
        $query = $this->rechargeStatsQuery($from, $to, $groupBy, $merchantId)
            ->selectRaw('count(*) as n')
            ->selectRaw("SUM(CASE WHEN orders.status = 'success' THEN 1 ELSE 0 END) as success_n")
            ->selectRaw("SUM(CASE WHEN orders.status = 'failed' THEN 1 ELSE 0 END) as failed_n")
            ->selectRaw("SUM(CASE WHEN orders.status = 'refunded' THEN 1 ELSE 0 END) as refunded_n")
            ->selectRaw("SUM(CASE WHEN orders.status IN ('processing', 'abnormal') THEN 1 ELSE 0 END) as pending_n")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.status = 'success' AND orders.completed_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, orders.created_at, orders.completed_at) ELSE 0 END), 0) as success_seconds");

        return $query->get()
            ->map(static fn ($row) => [
                'key' => $row->g === null ? null : (string) $row->g,
                'total' => (int) $row->n,
                'success' => (int) $row->success_n,
                'failed' => (int) $row->failed_n,
                'refunded' => (int) $row->refunded_n,
                'pending' => (int) $row->pending_n,
                'success_seconds' => (int) $row->success_seconds,
            ])
            ->values()
            ->all();
    }

    /**
     * 成功订单的耗时分布：每组里「耗时 N 秒的有几笔」。MySQL 5.7 没有窗口函数，分位数不能在 SQL 里直接算；
     * 按秒汇总后行数只跟不同的耗时值有关，不随订单量增长，再由调用方按分布算中位数、90 分位。
     *
     * @return list<array{key: null|string, seconds: int, count: int}>
     */
    public function rechargeDurationHistogram(string $from, string $to, string $groupBy, ?int $merchantId = null): array
    {
        return $this->rechargeStatsQuery($from, $to, $groupBy, $merchantId)
            ->where('orders.status', Order::STATUS_SUCCESS)
            ->whereNotNull('orders.completed_at')
            ->selectRaw('TIMESTAMPDIFF(SECOND, orders.created_at, orders.completed_at) as d')
            ->selectRaw('count(*) as c')
            ->groupBy('d')
            ->get()
            ->map(static fn ($row) => [
                'key' => $row->g === null ? null : (string) $row->g,
                'seconds' => max(0, (int) $row->d),
                'count' => (int) $row->c,
            ])
            ->values()
            ->all();
    }

    /**
     * 商户还有没出结果的订单（处理中、异常），删除商户前检查。
     */
    public function existsUnfinishedForMerchant(int $merchantId): bool
    {
        return $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL])
            ->exists();
    }

    /**
     * 一批商户从 $from 起每天的消费（实扣减去已退款，按下单日期），给商户列表的今日 / 累计消费用。
     *
     * @param list<int> $merchantIds
     * @return list<array{merchant_id: int, day: string, amount: string}>
     */
    public function merchantDailyConsumption(array $merchantIds, string $from): array
    {
        if ($merchantIds === []) {
            return [];
        }

        return $this->newQuery()
            ->whereIn('merchant_id', $merchantIds)
            ->where('created_at', '>=', $from)
            ->selectRaw('merchant_id, DATE(created_at) as day, COALESCE(SUM(COALESCE(deducted_amount, 0) - refunded_amount), 0) as amount')
            ->groupBy('merchant_id', 'day')
            ->get()
            ->map(static fn ($row) => ['merchant_id' => (int) $row->merchant_id, 'day' => (string) $row->day, 'amount' => (string) $row->amount])
            ->values()
            ->all();
    }

    /**
     * 某商户 [$from, $until) 期间的消费合计（实扣减去已退款），$from 为 null 表示从头算。
     */
    public function merchantConsumption(int $merchantId, ?string $from, string $until): string
    {
        $query = $this->newQuery()->where('merchant_id', $merchantId)->where('created_at', '<', $until);
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        return bcadd((string) $query->selectRaw('COALESCE(SUM(COALESCE(deducted_amount, 0) - refunded_amount), 0) as amount')->value('amount'), '0', 2);
    }

    /**
     * 某商户 [$from, $until) 期间最早一笔还没出结果（处理中、异常）的订单是哪天下的，没有返回 null。
     */
    public function earliestUnfinishedDate(int $merchantId, string $from, string $until): ?string
    {
        $value = $this->newQuery()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_ABNORMAL])
            ->where('created_at', '>=', $from . ' 00:00:00')
            ->where('created_at', '<', $until . ' 00:00:00')
            ->min('created_at');

        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /**
     * 标成撤单中：只有处理中、还没在撤单中的才改（撤单被拒绝过的可以再撤），返回是否改到了。
     */
    public function markCancelling(int $orderId): bool
    {
        $now = date('Y-m-d H:i:s');

        return $this->newQuery()
            ->where('id', $orderId)
            ->where('status', Order::STATUS_PROCESSING)
            ->where(static fn ($q) => $q->whereNull('cancel_status')->orWhere('cancel_status', Order::CANCEL_REJECTED))
            ->update(['cancel_status' => Order::CANCEL_CANCELLING, 'cancel_requested_at' => $now, 'cancel_message' => null, 'updated_at' => $now]) === 1;
    }

    /**
     * 撤单被供应商拒绝：撤单中改成被拒绝，记下原因。
     */
    public function markCancelRejected(int $orderId, string $message): void
    {
        $this->newQuery()
            ->where('id', $orderId)
            ->where('cancel_status', Order::CANCEL_CANCELLING)
            ->update(['cancel_status' => Order::CANCEL_REJECTED, 'cancel_message' => mb_substr($message, 0, 255), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 直接读库拿订单当前的撤单状态（路由、结果处理时用，内存里的订单可能是撤单前读的）。
     */
    public function cancelStatus(int $orderId): ?string
    {
        $value = $this->newQuery()->where('id', $orderId)->value('cancel_status');

        return $value === null ? null : (string) $value;
    }

    /**
     * 话费时效统计的公共部分：话费订单、下单时间在区间内、可选限定商户，按维度分组（分组表达式选成 `g`）。
     * 商品和运营商从下单时的商品明细取（`order_recharges.product_id` → `products`）。
     */
    private function rechargeStatsQuery(string $from, string $to, string $groupBy, ?int $merchantId): Builder
    {
        $query = $this->newQuery()
            ->where('orders.business_line', 'recharge')
            ->whereBetween('orders.created_at', [$from, $to]);
        if ($merchantId !== null) {
            $query->where('orders.merchant_id', $merchantId);
        }

        match ($groupBy) {
            'day' => $query->selectRaw('DATE(orders.created_at) as g')->groupBy('g'),
            'product' => $query->leftJoin('order_recharges', 'order_recharges.order_id', '=', 'orders.id')
                ->selectRaw('order_recharges.product_id as g')->groupBy('g'),
            'operator' => $query->leftJoin('order_recharges', 'order_recharges.order_id', '=', 'orders.id')
                ->leftJoin('products', 'products.id', '=', 'order_recharges.product_id')
                ->selectRaw('products.operator as g')->groupBy('g'),
            default => throw new InvalidArgumentException('unsupported recharge stats group_by: ' . $groupBy),
        };

        return $query;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function supplierRebateQuery(array $filters): Builder
    {
        $query = $this->newQuery()
            ->leftJoin('order_movies', 'order_movies.order_id', '=', 'orders.id')
            ->leftJoin('order_expresses', 'order_expresses.order_id', '=', 'orders.id')
            ->leftJoin('merchant_rebates', 'merchant_rebates.order_id', '=', 'orders.id')
            ->where('orders.status', Order::STATUS_SUCCESS)
            ->whereIn('orders.business_line', ['movie', 'express']);

        foreach (['business_line', 'supplier_id', 'merchant_id', 'order_no'] as $column) {
            if (isset($filters[$column])) {
                $query->where('orders.' . $column, $filters[$column]);
            }
        }
        if (isset($filters['completed_from'])) {
            $query->where('orders.completed_at', '>=', $filters['completed_from']);
        }
        if (isset($filters['completed_to'])) {
            $query->where('orders.completed_at', '<=', $filters['completed_to']);
        }
        match ($filters['rebate'] ?? null) {
            'returned' => $query->whereRaw('COALESCE(order_movies.supplier_rebate, order_expresses.supplier_rebate) IS NOT NULL'),
            'missing' => $query->whereRaw('COALESCE(order_movies.supplier_rebate, order_expresses.supplier_rebate) IS NULL'),
            default => null,
        };

        return $query;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function filterQuery(array $filters): Builder
    {
        $query = $this->newQuery();

        foreach (['status', 'business_line', 'merchant_id', 'order_no', 'merchant_order_no'] as $column) {
            if (! isset($filters[$column])) {
                continue;
            }
            is_array($filters[$column])
                ? $query->whereIn($column, $filters[$column])
                : $query->where($column, $filters[$column]);
        }
        if (isset($filters['mobile'])) {
            // 话费 / 卡券的充值账号、电影票的取票手机号（两张明细表的这两列都有索引）
            $mobile = $filters['mobile'];
            $query->where(static fn ($q) => $q
                ->whereIn('id', static fn ($s) => $s->select('order_id')->from('order_recharges')->where('recharge_account', $mobile))
                ->orWhereIn('id', static fn ($s) => $s->select('order_id')->from('order_movies')->where('mobile', $mobile)));
        }
        if (isset($filters['created_from'])) {
            $query->where('created_at', '>=', $filters['created_from']);
        }
        if (isset($filters['created_to'])) {
            $query->where('created_at', '<=', $filters['created_to']);
        }

        return $query;
    }

    /**
     * 财务报表的分组表达式，订单侧和返佣侧共用一套定义（返佣侧 join 上 orders 之后
     * 调的是 MerchantRebateDao 里同名的私有方法，两边必须保持一致，改了要一起改）。
     *
     * `level` 用的是商户**当前**等级（`merchants.level_id`）而不是下单时的等级快照：
     * `orders` 表没有等级快照，只有 `merchant_rebates` 有。要么两边都用当前等级、
     * 行能对上但历史订单会跟着调级走，要么订单按当前等级、返佣按快照等级、同一行的
     * 两半根本不是同一批订单。选了前者——报表是给"现在这批商户各等级贡献多少"用的，
     * 单笔订单当时按哪个等级返的佣在返佣明细页查得到。
     */
    private function applyReportGrouping(Builder $query, string $groupBy): void
    {
        match ($groupBy) {
            'day' => $query->selectRaw('DATE(orders.completed_at) as g')->groupBy('g')->orderBy('g'),
            'merchant' => $query->selectRaw('orders.merchant_id as g')->groupBy('g'),
            'business_line' => $query->selectRaw('orders.business_line as g')->groupBy('g'),
            'supplier' => $query->selectRaw('orders.supplier_id as g')->groupBy('g'),
            'level' => $query->leftJoin('merchants', 'merchants.id', '=', 'orders.merchant_id')
                ->selectRaw('merchants.level_id as g')->groupBy('g'),
            default => throw new InvalidArgumentException('unsupported report group_by: ' . $groupBy),
        };
    }
}
