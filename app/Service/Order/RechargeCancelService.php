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
use App\Dao\SupplierDao;
use App\Dao\SupplierGoodsDao;
use App\Dao\SupplierProductDao;
use App\Exception\OpenApiException;
use App\Model\Merchant;
use App\Model\Order;
use App\OpenApi\ErrorCode;
use App\Service\AbstractService;
use App\Service\Supplier\SupplierNotifyAddressService;
use App\Supplier\SupplierDriverFactory;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * 商户申请撤单（话费，开放接口和商户后台共用）：订单当前所在的供应商支持撤单就去申请，不支持直接拒绝。
 *
 * - 只有话费订单、处理中的能撤；异常单在人工处理，不能撤；已出结果的不能撤；
 * - 订单还在提交（还没有尝试记录、最新一次尝试还没拿到返回、上一家刚失败正在换下一家）时不能撤，稍后再试；
 * - 供应商商品明确标了不支持撤单（卡速售商品详情的 can_back = false）的直接拒绝；
 * - 先把订单标成撤单中，再向供应商申请：撤单中时供应商明确失败就直接失败退款（失败原因「订单已撤单」），
 *   不再换下一家（SupplierRouter / OrderResultApplier）；供应商成功照常成功；
 * - 供应商明确拒绝撤单的，撤单状态改成被拒绝，订单照常处理，商户可以再撤；调用供应商出错、没拿到明确答复的按已申请处理；
 * - 撤单只是申请，订单仍是处理中，最终结果以结果通知为准。同一笔撤单中再撤直接返回撤单中。
 */
class RechargeCancelService extends AbstractService
{
    #[Inject]
    protected OrderDao $orderDao;

    #[Inject]
    protected OrderAttemptDao $attemptDao;

    #[Inject]
    protected OrderRechargeDao $orderRechargeDao;

    #[Inject]
    protected SupplierDao $supplierDao;

    #[Inject]
    protected SupplierProductDao $supplierProductDao;

    #[Inject]
    protected SupplierGoodsDao $supplierGoodsDao;

    #[Inject]
    protected SupplierDriverFactory $driverFactory;

    #[Inject]
    protected SupplierNotifyAddressService $notifyAddressService;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    /**
     * 按平台订单号或商户订单号找到商户自己的订单并申请撤单。
     *
     * @return array{order_no: string, merchant_order_no: string, status: string, cancel_status: string}
     * @throws OpenApiException 订单不存在（42005）、不能撤（42010）、撤单被拒绝（42015）
     */
    public function cancelForMerchant(Merchant $merchant, ?string $orderNo, ?string $merchantOrderNo): array
    {
        $order = null;
        if ($orderNo !== null && $orderNo !== '') {
            $order = $this->orderDao->findByOrderNoForMerchant((int) $merchant->id, $orderNo);
        } elseif ($merchantOrderNo !== null && $merchantOrderNo !== '') {
            $order = $this->orderDao->findByMerchantOrderNoForMerchant((int) $merchant->id, $merchantOrderNo);
        }
        if ($order === null) {
            throw new OpenApiException(ErrorCode::OrderNotFound);
        }

        return $this->cancel($order);
    }

    /**
     * @return array{order_no: string, merchant_order_no: string, status: string, cancel_status: string}
     */
    public function cancel(Order $order): array
    {
        if ($order->business_line !== 'recharge') {
            throw new OpenApiException(ErrorCode::OrderNotCancellable, '只有话费订单可以申请撤单');
        }
        if ($order->status === Order::STATUS_ABNORMAL) {
            throw new OpenApiException(ErrorCode::OrderNotCancellable, '订单正在人工处理，不能撤单');
        }
        if ($order->status !== Order::STATUS_PROCESSING) {
            throw new OpenApiException(ErrorCode::OrderNotCancellable, '订单已出结果，不能撤单');
        }
        if ($order->cancel_status === Order::CANCEL_CANCELLING) {
            return $this->present($order);
        }

        $attempt = $this->attemptDao->findLatestForOrder((int) $order->id);
        if ($attempt === null || $attempt->request_snapshot === null || ! in_array($attempt->result, ['processing', 'unknown'], true)) {
            throw new OpenApiException(ErrorCode::OrderNotCancellable, '订单正在提交，请稍后再撤单');
        }
        $supplier = $this->supplierDao->find((int) $attempt->supplier_id);
        if ($supplier === null) {
            throw new OpenApiException(ErrorCode::CancelRejected, '当前充值通道不支持撤单，订单照常处理');
        }
        if ($this->goodsRefusesCancel($order, (int) $supplier->id)) {
            throw new OpenApiException(ErrorCode::CancelRejected, '当前充值通道不支持撤单，订单照常处理');
        }

        if (! $this->orderDao->markCancelling((int) $order->id)) {
            $fresh = $this->orderDao->find((int) $order->id);
            if ($fresh instanceof Order && $fresh->status === Order::STATUS_PROCESSING && $fresh->cancel_status === Order::CANCEL_CANCELLING) {
                return $this->present($fresh);
            }
            throw new OpenApiException(ErrorCode::OrderNotCancellable, '订单已出结果，不能撤单');
        }

        try {
            $driver = $this->driverFactory->build($supplier);
            $result = $driver->cancelOrder($order->order_no . '-' . $attempt->attempt_no, $this->notifyAddressService->orderNotifyUrl($supplier));
        } catch (Throwable $e) {
            // 没拿到明确答复：按已申请处理，供应商要是撤住了会回调失败
            $this->logger()->warning('recharge cancel request failed, treated as requested', [
                'order_id' => $order->id,
                'supplier_id' => $supplier->id,
                'error' => $e->getMessage(),
            ]);

            return $this->present($this->orderDao->find((int) $order->id));
        }

        if (! $result['accepted']) {
            $this->orderDao->markCancelRejected((int) $order->id, $result['message']);
            $this->logger()->info('recharge cancel rejected by supplier', [
                'order_id' => $order->id,
                'supplier_id' => $supplier->id,
                'message' => $result['message'],
            ]);
            throw new OpenApiException(ErrorCode::CancelRejected, '撤单被拒绝，订单照常处理' . ($result['message'] !== '' ? '：' . $result['message'] : ''));
        }

        $this->logger()->info('recharge cancel requested', ['order_id' => $order->id, 'supplier_id' => $supplier->id]);

        return $this->present($this->orderDao->find((int) $order->id));
    }

    /**
     * 供应商商品明确标了不支持撤单（卡速售商品详情的 can_back = false）。没有这个信息的（phoneBill 等）去问供应商。
     */
    private function goodsRefusesCancel(Order $order, int $supplierId): bool
    {
        $recharge = $this->orderRechargeDao->find((int) $order->id);
        $mapping = $recharge === null ? null : $this->supplierProductDao->findMapping($supplierId, (int) $recharge->product_id);
        $goods = $mapping === null ? null : $this->supplierGoodsDao->findBySupplierAndCode($supplierId, (string) $mapping->supplier_product_code);

        return $goods?->can_back === false;
    }

    /**
     * @return array{order_no: string, merchant_order_no: string, status: string, cancel_status: string}
     */
    private function present(?Order $order): array
    {
        return [
            'order_no' => (string) $order?->order_no,
            'merchant_order_no' => (string) $order?->merchant_order_no,
            'status' => (string) $order?->merchantFacingStatus(),
            'cancel_status' => (string) ($order?->cancel_status ?? Order::CANCEL_CANCELLING),
        ];
    }

    private function logger(): LoggerInterface
    {
        return $this->loggerFactory->get('order');
    }
}
