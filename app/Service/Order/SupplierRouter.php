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

namespace App\Service\Order;

use App\Dao\OrderAttemptDao;
use App\Dao\OrderDao;
use App\Dao\OrderRechargeDao;
use App\Dao\ProductDao;
use App\Dao\SupplierDao;
use App\Dao\SupplierGoodsDao;
use App\Dao\SupplierProductDao;
use App\Dao\SystemSettingDao;
use App\Model\Order;
use App\Model\OrderAttempt;
use App\Model\Product;
use App\Model\Supplier;
use App\Model\SupplierGoods;
use App\Model\SupplierProduct;
use App\OpenApi\ErrorCode;
use App\Service\AbstractService;
use App\Service\Merchant\BalanceService;
use App\Service\MerchantNotifyService;
use App\Service\Supplier\CircuitBreakerService;
use App\Service\Supplier\SupplierBalanceService;
use App\Service\Supplier\SupplierNotifyAddressService;
use App\Supplier\CardSecretMasker;
use App\Supplier\DriverResult;
use App\Supplier\SupplierDriverFactory;
use App\Supplier\UnifiedResult;
use Carbon\Carbon;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * 固定优先级路由与失败切换（requirements.md 6.5），话费、卡券共用；同步下单
 * （App\Service\Order\AbstractOrderPlacementService）和供应商异步回调
 * （App\Service\Order\SupplierCallbackService）都走这里，不各写一份循环。
 *
 * 每笔订单：
 * 1. 筛选：去掉映射行非 active（暂停/禁售）、库存为 0、供应商停用、供应商余额已知且
 *    低于这次的成本价的、以及正在熔断中的（requirements.md 6.6，
 *    App\Service\Supplier\CircuitBreakerService）。
 * 2. 按 supplier_products.priority 升序。
 * 3. 依次尝试，每家最多一次（已经在 order_attempts 里出现过的供应商不再尝试）；
 *    只有明确失败才换下一家，处理中/结果未知停在当前供应商等结果。
 * 4. 切换时长：从下单（orders.created_at）起超过 system_settings.switch_duration_minutes
 *    （默认 30 分钟）后，明确失败不再换下一家，订单失败、解冻。
 * 5. 所有供应商都明确失败 → 订单失败、解冻。
 *
 * 【受理后拿到的结果】供应商回调（SupplierCallbackService）和定时查询
 * （SupplierResultPollingService）确认了某次尝试的结果后都交给 applyAttemptResult()：
 * 明确失败按切换规则决定换不换，其余直接落到订单上。
 *
 * 【受理后异步回调失败也要换下一家】平台订单号对商户不变，换的只是背后的供应商，
 * 每次尝试用 "{order_no}-{attempt_no}" 作为供应商侧单号区分。
 *
 * 【并发与过期回调】调用供应商之前先用 OrderAttemptDao::claim() 占住下一个
 * attempt_no（唯一索引），同一笔订单并发到达的重复失败回调只有一个能真正去下单，
 * 另一个拿不到序号直接放弃。旧尝试的迟到回调由 SupplierCallbackService 按
 * attempt_no 识别后忽略，不会到这里。
 */
class SupplierRouter extends AbstractService
{
    public const SWITCH_DURATION_SETTING_KEY = 'switch_duration_minutes';

    public const DEFAULT_SWITCH_DURATION_MINUTES = 30;

    /**
     * App\Supplier\UnifiedResult 到 order_attempts.result 的映射，跟
     * App\Model\OrderAttempt 类注释里记录的是同一份约定。
     */
    public const RESULT_MAP = [
        'Success' => 'success',
        'DefiniteFailure' => 'failed',
        'Processing' => 'processing',
        'Unknown' => 'unknown',
    ];

    private const ROUTABLE_BUSINESS_LINES = ['recharge', 'card'];

    #[Inject]
    protected SupplierProductDao $supplierProductDao;

    #[Inject]
    protected SupplierDao $supplierDao;

    #[Inject]
    protected OrderAttemptDao $orderAttemptDao;

    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected OrderRechargeDao $orderRechargeDao;

    #[Inject]
    protected ProductDao $productDao;

    #[Inject]
    protected SupplierGoodsDao $supplierGoodsDao;

    #[Inject]
    protected SystemSettingDao $systemSettingDao;

    #[Inject]
    protected SupplierDriverFactory $supplierDriverFactory;

    #[Inject]
    protected SupplierNotifyAddressService $notifyAddressService;

    #[Inject]
    protected OrderResultApplier $orderResultApplier;

    #[Inject]
    protected BalanceService $balanceService;

    #[Inject]
    protected MerchantNotifyService $merchantNotifyService;

    #[Inject]
    protected SupplierBalanceService $supplierBalanceService;

    #[Inject]
    protected CircuitBreakerService $circuitBreaker;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    /**
     * 按优先级排好序的可用供应商。
     *
     * @param int[] $excludeSupplierIds 这笔订单已经尝试过的供应商
     * @return list<array{0: SupplierProduct, 1: Supplier}>
     */
    public function eligibleCandidates(Product $product, array $excludeSupplierIds = []): array
    {
        $candidates = [];
        $mappings = $this->supplierProductDao->listForProduct($product->id);
        // 供应商商品后来改成最少买 2 个以上的，平台每单只买 1 个，下单一定失败，路由直接跳过
        $minQuantities = $this->supplierGoodsDao->listBySupplierCodes(
            $mappings->pluck('supplier_id')->unique()->values()->all(),
            $mappings->pluck('supplier_product_code')->unique()->values()->all()
        )->mapWithKeys(fn (SupplierGoods $goods) => [$goods->supplier_id . ':' . $goods->code => $goods->min_quantity]);

        foreach ($mappings as $mapping) {
            if (in_array((int) $mapping->supplier_id, $excludeSupplierIds, true)) {
                continue;
            }
            if ($mapping->status !== 'active') {
                continue;
            }
            if ($mapping->stock !== null && $mapping->stock <= 0) {
                continue;
            }
            if (($minQuantities[$mapping->supplier_id . ':' . $mapping->supplier_product_code] ?? null) > 1) {
                continue;
            }

            $supplier = $this->supplierDao->find($mapping->supplier_id);
            if ($supplier === null || $supplier->status !== 'active') {
                continue;
            }
            // 余额只是余额监控任务写入的缓存，没查过（null）时不据此排除
            if ($supplier->balance !== null && bccomp((string) $supplier->balance, (string) $mapping->cost_price, 2) < 0) {
                continue;
            }
            // 熔断中的不分配新订单（requirements.md 6.6）。按"供应商 + 这个商品"判，
            // 整个供应商被熔断时它的每个商品都算熔断，见 CircuitBreakerService::isPaused()
            if ($this->circuitBreaker->isPaused((int) $supplier->id, (int) $product->id)) {
                continue;
            }

            $candidates[] = [$mapping, $supplier];
        }

        return $candidates;
    }

    /**
     * 下单前的预检：没有任何可用供应商时下单接口直接拒绝，不建单、不冻结余额
     * （requirements.md 6.5）。
     */
    public function hasEligibleSupplier(Product $product): bool
    {
        return $this->eligibleCandidates($product) !== [];
    }

    /**
     * 同步下单：订单已建好、已冻结，按优先级尝试并把最终结果落到订单上。
     */
    public function routeNewOrder(Order $order, Product $product, ?string $rechargeAccount): void
    {
        $outcome = $this->attemptRemaining($order, $product, $rechargeAccount);

        if ($outcome === null) {
            // 预检和这里之间供应商状态变了，一家都没试成
            $this->failWithoutSupplier($order);
            return;
        }

        if ($outcome !== false) {
            $this->finalize($order, $product, ...$outcome);
        }
    }

    /**
     * 受理后某次尝试拿到了确认结果（回调或定时查询）：先记到这次尝试上，再决定
     * 订单怎么变；订单已经不是处理中（比如已转异常单）时只记录。调用方负责确认 `$attempt` 是这笔订单最新的一次尝试；老订单可能
     * 没有尝试记录，此时 `$attempt` 为 null。
     */
    public function applyAttemptResult(Order $order, ?OrderAttempt $attempt, DriverResult $result, int $supplierId): void
    {
        if ($attempt !== null) {
            $attempt->fill([
                'result' => self::RESULT_MAP[$result->result->name],
                'fail_reason' => $result->failReason ?? $attempt->fail_reason,
            ]);
            // 结果没变也要刷新 updated_at，定时查询靠它控制查询间隔
            $attempt->isDirty() ? $attempt->save() : $attempt->touch();
        }

        $this->reactToSupplierSideSignals($supplierId, $result, $order);

        if ($order->status !== Order::STATUS_PROCESSING) {
            // 异常单只能人工处理：结果留在尝试记录上供核实，不改订单、不切换供应商
            $this->logger()->info('supplier result for non-processing order recorded only', [
                'order_id' => $order->id,
                'order_status' => $order->status,
                'supplier_id' => $supplierId,
                'result' => $result->result->name,
            ]);
            return;
        }

        if ($result->result === UnifiedResult::DefiniteFailure) {
            $this->continueAfterDefiniteFailure($order, $result, $supplierId);
            return;
        }

        $this->orderResultApplier->apply($order, $result, $supplierId);
    }

    /**
     * 某次尝试已经被供应商明确判失败（异步回调或查询得到）：在切换时长内换下一家，
     * 否则订单失败、解冻。调用方负责先把那次尝试的 order_attempts 行标成 failed。
     */
    public function continueAfterDefiniteFailure(Order $order, DriverResult $failure, int $failedSupplierId): void
    {
        $context = $this->loadRoutingContext($order);

        // 商户申请了撤单：供应商明确失败就是撤住了，直接失败退款，不换下一家（OrderResultApplier 写「订单已撤单」）
        if ($context !== null && $this->withinSwitchWindow($order) && ! $this->isCancelling($order)) {
            [$product, $rechargeAccount] = $context;
            $outcome = $this->attemptRemaining($order, $product, $rechargeAccount);

            if ($outcome === false) {
                return;
            }

            if ($outcome !== null) {
                $this->finalize($order, $product, ...$outcome);
                return;
            }
        }

        $this->orderResultApplier->apply($order, $failure, $failedSupplierId);
    }

    /**
     * 这笔订单买的是不是卡密商品——卡速售驱动据此决定"交易成功但还没拿到 card_list"算不算成功
     * （KasushouStatusMapper）。只有卡券业务线里 `card_type = card_secret` 的商品是；卡券直充
     * （`direct`，如视频会员直充）跟话费一样没有卡密，按卡密处理的话状态 3 永远等不到卡密，订单会一直卡在处理中。
     *
     * 只有明确是 `direct` 才不按卡密（跟 CardOrderPlacementService 校验下单参数的口径一致）；
     * 找不到订单明细或商品时也按卡密处理：宁可多等卡密（订单停在处理中，最后转异常单人工看），
     * 也不能把一笔卡密订单在没拿到卡密时就判成功扣款。下单、定时查询、回调三处共用。
     */
    public function isCardSecretOrder(Order $order): bool
    {
        if ($order->business_line !== 'card') {
            return false;
        }

        $detail = $this->orderRechargeDao->find((int) $order->id);
        $product = $detail === null ? null : $this->productDao->find((int) $detail->product_id);

        return $product === null || $product->card_type !== 'direct';
    }

    /**
     * 商户是不是申请了撤单、还在撤单中（直接读库：内存里的订单可能是申请撤单之前读的）。
     */
    public function isCancelling(Order $order): bool
    {
        return $this->orderDao->cancelStatus((int) $order->id) === Order::CANCEL_CANCELLING;
    }

    public function switchDurationMinutes(): int
    {
        $value = $this->systemSettingDao->getValue(self::SWITCH_DURATION_SETTING_KEY, self::DEFAULT_SWITCH_DURATION_MINUTES);

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : self::DEFAULT_SWITCH_DURATION_MINUTES;
    }

    public function withinSwitchWindow(Order $order): bool
    {
        $createdAt = $order->created_at instanceof Carbon ? $order->created_at : Carbon::parse((string) $order->created_at);

        return Carbon::now()->lessThanOrEqualTo($createdAt->copy()->addMinutes($this->switchDurationMinutes()));
    }

    /**
     * 按优先级尝试还没试过的供应商，直到拿到非明确失败的结果、供应商用完或超出切换时长。
     * 返回 null 表示一家都没尝试；false 表示序号被别的请求占走，本次放弃；
     * 数组是最后一次尝试的映射行和结果。
     *
     * @return null|array{0: SupplierProduct, 1: DriverResult}|false
     */
    private function attemptRemaining(Order $order, Product $product, ?string $rechargeAccount): array|false|null
    {
        $previous = $this->orderAttemptDao->listForOrder($order->id);
        $triedSupplierIds = $previous->pluck('supplier_id')->map(static fn ($id) => (int) $id)->all();
        $attemptNo = (int) $previous->max('attempt_no');

        $last = null;
        foreach ($this->eligibleCandidates($product, $triedSupplierIds) as [$mapping, $supplier]) {
            if ($last !== null && (! $this->withinSwitchWindow($order) || $this->isCancelling($order))) {
                break;
            }

            ++$attemptNo;
            $attempt = $this->orderAttemptDao->claim($order->id, $supplier->id, $attemptNo);
            if ($attempt === null) {
                return false;
            }

            $result = $this->callSupplier($order, $product, $mapping, $supplier, $rechargeAccount, $attemptNo);
            $this->reactToSupplierSideSignals((int) $supplier->id, $result, $order);
            $attempt->fill([
                'result' => self::RESULT_MAP[$result->result->name],
                'fail_reason' => $result->failReason,
                // 快照落库前给卡号卡密打码，卡密只加密存在 order_recharges
                'request_snapshot' => CardSecretMasker::mask($result->rawRequest),
                'response_snapshot' => CardSecretMasker::mask($result->rawResponse),
            ])->save();

            $last = [$mapping, $result];
            if ($result->result !== UnifiedResult::DefiniteFailure) {
                break;
            }
        }

        return $last;
    }

    private function callSupplier(
        Order $order,
        Product $product,
        SupplierProduct $mapping,
        Supplier $supplier,
        ?string $rechargeAccount,
        int $attemptNo
    ): DriverResult {
        $externalOrderNo = $order->order_no . '-' . $attemptNo;

        try {
            $driver = $this->supplierDriverFactory->build($supplier);

            return $driver->placeOrder(
                externalOrderNo: $externalOrderNo,
                supplierGoodsId: $mapping->supplier_product_code,
                safePrice: $order->sale_price,
                notifyUrl: $this->notifyAddressService->orderNotifyUrl($supplier),
                attach: $rechargeAccount !== null ? [$this->resolveAttachField($mapping) => $rechargeAccount] : [],
                quantity: 1,
                isCardProduct: $this->isCardSecretProduct($order, $product),
            );
        } catch (Throwable $e) {
            // 驱动构造/解密失败（比如供应商配置损坏）：拿不准一律按结果未知，
            // 不能误判成明确失败去换下一家，也不能让整个请求 500。
            return new DriverResult(
                result: UnifiedResult::Unknown,
                failReason: static::class . ': failed to dispatch to supplier driver: ' . $e->getMessage(),
                rawRequest: ['external_orderno' => $externalOrderNo],
            );
        }
    }

    /**
     * 把最后一次尝试的结果落到订单上。先预置这家映射行的成本价（只改内存，
     * OrderResultApplier::apply() 统一 save()；成功且驱动给了实际成本时会被覆盖）。
     */
    /**
     * 下单时商品已经在手上，不用再查一次（规则同 isCardSecretOrder()）。
     */
    private function isCardSecretProduct(Order $order, Product $product): bool
    {
        return $order->business_line === 'card' && $product->card_type !== 'direct';
    }

    private function finalize(Order $order, Product $product, SupplierProduct $mapping, DriverResult $result): void
    {
        $order->fill(['cost_price' => $mapping->cost_price]);

        $this->orderResultApplier->apply($order, $result, $mapping->supplier_id, $product);
    }

    private function failWithoutSupplier(Order $order): void
    {
        $finished = $this->orderDao->finishIfProcessing($order, [
            'status' => 'failed',
            'cost_price' => '0.00',
            'fail_reason' => ErrorCode::NoSupplierAvailable->message(),
            'finished_at' => date('Y-m-d H:i:s'),
        ]);
        if (! $finished) {
            return;
        }

        $this->balanceService->unfreeze($order->merchant_id, $order->id, $order->frozen_amount);
        $this->merchantNotifyService->notify($order->id);
    }

    /**
     * 异步切换需要的下单参数：商品和充值账号都在 order_recharges 里。
     *
     * @return null|array{0: Product, 1: null|string}
     */
    private function loadRoutingContext(Order $order): ?array
    {
        if (! in_array($order->business_line, self::ROUTABLE_BUSINESS_LINES, true)) {
            return null;
        }

        $detail = $this->orderRechargeDao->find($order->id);
        if ($detail === null) {
            return null;
        }

        $product = $this->productDao->find($detail->product_id);
        if ($product === null) {
            return null;
        }

        return [$product, $detail->recharge_account];
    }

    /**
     * supplier_products.param_mapping 形如 `{"recharge_account": "<供应商侧字段名>"}`，
     * 两条业务线的动态参数在请求层都叫 recharge_account；缺失时直接用这个名字。
     */
    private function resolveAttachField(SupplierProduct $mapping): string
    {
        $mapped = $mapping->param_mapping['recharge_account'] ?? null;

        return is_string($mapped) && $mapped !== '' ? $mapped : 'recharge_account';
    }

    /**
     * requirements.md 6.7：预存款不足除了按明确失败换下一家，还要告警财务并立即刷新余额，
     * 刷新后路由的余额筛选就会跳过它。
     */
    /**
     * 一次尝试拿到结果后，对"供应商这一侧出了什么问题"的统一反应点。两条路径
     * （同步下单、受理后的回调/定时查询）都会走到这里，新增的供应商侧信号加在这里
     * 就不会漏掉其中一条。
     *
     * - 预存款不足：立刻刷一次余额，别让路由继续把新订单分给它（requirements.md 6.7）；
     * - 明确失败：重算近期失败率，超标就熔断（requirements.md 6.6）。只在明确失败后
     *   触发——处理中/结果未知不改变失败率，成功也不会让一个已经熔断的作用域提前恢复
     *   （恢复只看暂停时间或人工操作），这时候去查一遍纯属浪费。
     */
    private function reactToSupplierSideSignals(int $supplierId, DriverResult $result, Order $order): void
    {
        if ($result->supplierBalanceInsufficient) {
            $this->supplierBalanceService->reportInsufficient($supplierId, 'order ' . $order->order_no);
        }

        if ($result->result === UnifiedResult::DefiniteFailure) {
            $this->circuitBreaker->evaluate(
                $supplierId,
                $this->orderRechargeDao->find((int) $order->id)?->product_id
            );
        }
    }

    private function logger(): LoggerInterface
    {
        return $this->loggerFactory->get('order');
    }
}
