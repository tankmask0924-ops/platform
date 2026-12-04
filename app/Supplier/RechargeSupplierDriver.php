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

namespace App\Supplier;

/**
 * 话费、卡券供应商驱动的共同能力：下单、查单、解析结果回调、查余额、撤单、商品同步。
 * 路由（SupplierRouter）、定时查单、回调入口、余额监控、对账、商品映射都只认这个接口，
 * 由 SupplierDriverFactory::build() 按 suppliers.driver 建出具体驱动。
 *
 * 之前只有卡速售一家时没建接口（见 KasushouDriver 类注释）；接入第二家话费供应商 phoneBill 后，
 * 两家在这条线上的调用方式完全一样，才把它抽出来。只有卡速售有的能力（商品变更通知、售后申请）
 * 不放进来，调用方用 instanceof KasushouDriver 判断。
 *
 * 结果语义（UnifiedResult）各驱动必须一致：
 * - Success / Processing：照字面；
 * - DefiniteFailure：供应商明确没受理或已失败退款，可以换下一家；
 * - Unknown：拿不准（超时、5xx、响应看不懂），绝不能当失败换下一家，等回调或定时查单。
 */
interface RechargeSupplierDriver
{
    /**
     * 下单。$externalOrderNo 是平台的 `订单号-尝试序号`，供应商侧按它防重和查单；
     * $attach 是按商品映射生成的下单参数（如 `['recharge_account' => '138...']`）。
     *
     * @param array<string, mixed> $attach
     */
    public function placeOrder(
        string $externalOrderNo,
        string $supplierGoodsId,
        string $safePrice,
        string $notifyUrl,
        array $attach = [],
        int $quantity = 1,
        bool $isCardProduct = false
    ): DriverResult;

    /**
     * 按 `订单号-尝试序号` 查单。$submittedAt 是这次尝试的提交时间（秒级时间戳），供应商说"查不到订单"时，
     * 刚提交不久的可能是下单请求还在路上，驱动据此决定判失败还是先当拿不准。
     */
    public function queryOrder(string $externalOrderNo, bool $isCardProduct = false, ?int $submittedAt = null): DriverResult;

    /**
     * 回调里声称的 `订单号-尝试序号`，**还没验签**，只用来先找到订单、决定按什么方式解析，不能据此改任何状态。
     *
     * @param array<string, mixed> $payload
     */
    public function callbackExternalOrderNo(array $payload): ?string;

    /**
     * 验签并解析结果回调；验签失败返回 null（调用方回 403，不能回成功应答）。
     * 返回的 DriverResult::$rawRequest 必须带 `external_orderno`（平台据此找订单）。
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function parseCallback(array $payload, array $headers, bool $isCardProduct = false): ?DriverResult;

    /**
     * 回调处理成功（含幂等重放）时回给供应商的响应体，各家规定不同（卡速售 `ok`，phoneBill `success`）。
     */
    public function callbackReply(): string;

    /**
     * 预存款可用余额（元），查不到抛 RuntimeException。
     */
    public function queryBalance(): string;

    /**
     * 申请撤单。只表示供应商受理了，撤没撤住以回调或查单为准。
     *
     * @return array{accepted: bool, message: string}
     */
    public function cancelOrder(string $externalOrderNo, ?string $notifyUrl = null): array;

    /**
     * 拉商品列表的一页，供应商不分页时第 1 页返回全部、之后返回空数组。失败抛 RuntimeException。
     *
     * @return array<int, array<string, mixed>> 每条至少有 supplier_product_code / cost_price / status / stock
     */
    public function syncAllProducts(int $page = 1, int $pageSize = 100): array;

    /**
     * 单个商品的权威详情，比列表多 attach_template / min_quantity / max_quantity / can_back。失败抛 RuntimeException。
     *
     * @return array<string, mixed>
     */
    public function queryProductDetail(string $supplierProductCode): array;
}
