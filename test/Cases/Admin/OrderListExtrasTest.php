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

namespace HyperfTest\Cases\Admin;

use App\Model\Merchant;
use App\Model\MerchantRebate;
use App\Model\Order;
use App\Model\OrderRecharge;
use App\Service\Merchant\ConsumptionService;
use HyperfTest\HttpTestCase;

use function Hyperf\Support\make;

/**
 * 订单列表的手机号、商户名称、利润、按手机号查；商户列表的今日 / 累计消费和结转。
 *
 * @internal
 * @coversNothing
 */
class OrderListExtrasTest extends HttpTestCase
{
    use CreatesAdmins;

    private const PASSWORD = 'correct-password';

    private array $merchantIds = [];

    private array $orderIds = [];

    protected function tearDown(): void
    {
        MerchantRebate::whereIn('order_id', $this->orderIds)->delete();
        OrderRecharge::whereIn('order_id', $this->orderIds)->delete();
        Order::whereIn('id', $this->orderIds)->delete();
        Merchant::withTrashed()->whereKey($this->merchantIds)->forceDelete();
        $this->orderIds = [];
        $this->merchantIds = [];
        $this->cleanUpAdmins();

        parent::tearDown();
    }

    public function testOrderListShowsMobileMerchantAndProfit()
    {
        $merchant = $this->createMerchant();
        $mobile = '135' . random_int(10000000, 99999999);
        $success = $this->createOrder($merchant, 'success', '10.00', '8.00', '10.00', '0.00', $mobile);
        MerchantRebate::create([
            'order_id' => $success->id, 'merchant_id' => $merchant->id, 'business_line' => 'recharge', 'level_id' => 1,
            'rebate_base' => '1.00', 'rebate_base_source' => 'product', 'rebate_rate' => '0.5000', 'rebate_rate_source' => 'level',
            'amount' => '0.50', 'status' => 'pending',
        ]);
        $failed = $this->createOrder($merchant, 'failed', '10.00', null, null, '0.00', $mobile);
        $token = $this->loginAs($this->createAdminWithPermissions(['order.view']));

        $rows = $this->body($this->jsonRequest('GET', '/admin/orders?mobile=' . $mobile, $token))['data'];

        $this->assertSame([$failed->id, $success->id], array_column($rows, 'id'));
        $this->assertSame($mobile, $rows[1]['mobile']);
        $this->assertSame($merchant->phone, $rows[1]['merchant_name'], '没有资质名称时用手机号');
        $this->assertSame('1.50', $rows[1]['profit'], '10 − 8 − 商户返佣 0.5');
        $this->assertNull($rows[0]['profit'], '失败订单没有利润');

        $empty = $this->body($this->jsonRequest('GET', '/admin/orders?mobile=13000000000&merchant_id=' . $merchant->id, $token));
        $this->assertSame(0, $empty['total']);
        $this->assertSame([], $empty['data']);
    }

    public function testMerchantListConsumptionAndSettlement()
    {
        $merchant = $this->createMerchant();
        $this->createOrder($merchant, 'success', '10.00', '8.00', '10.00', '0.00', null, date('Y-m-d 08:00:00'));
        $this->createOrder($merchant, 'success', '20.00', '16.00', '20.00', '5.00', null, date('Y-m-d 08:00:00', strtotime('-1 day')));
        $this->createOrder($merchant, 'failed', '30.00', null, null, '0.00', null, date('Y-m-d 08:00:00', strtotime('-2 day')));
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view']));

        $row = $this->body($this->jsonRequest('GET', '/admin/merchants?keyword=' . $merchant->phone, $token))['data'][0];
        $this->assertSame('10.00', $row['today_consumed']);
        $this->assertSame('25.00', $row['total_consumed']);

        // 结转到今天之前：consumed_total 是之前的 15，显示还是 25
        make(ConsumptionService::class)->settle();
        $fresh = Merchant::find($merchant->id);
        $this->assertSame('15.00', $fresh->consumed_total);
        $this->assertSame(date('Y-m-d'), $fresh->consumed_until->toDateString());
        $row = $this->body($this->jsonRequest('GET', '/admin/merchants?keyword=' . $merchant->phone, $token))['data'][0];
        $this->assertSame('25.00', $row['total_consumed']);
        // 再结转一次不重复加
        make(ConsumptionService::class)->settle();
        $this->assertSame('15.00', Merchant::find($merchant->id)->consumed_total);
    }

    private function createMerchant(): Merchant
    {
        $merchant = Merchant::create([
            'type' => 'company',
            'phone' => '134' . random_int(10000000, 99999999),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ]);
        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    private function createOrder(Merchant $merchant, string $status, string $sale, ?string $cost, ?string $deducted, string $refunded, ?string $mobile, ?string $createdAt = null): Order
    {
        $order = Order::create([
            'order_no' => 'T' . date('YmdHis') . random_int(100000, 999999),
            'merchant_id' => $merchant->id,
            'merchant_order_no' => 'MO-' . uniqid('', true),
            'business_line' => 'recharge',
            'status' => $status,
            'sale_price' => $sale,
            'cost_price' => $cost ?? '0.00',
            'frozen_amount' => $sale,
            'deducted_amount' => $deducted,
            'refunded_amount' => $refunded,
            'callback_url' => 'https://merchant.example.com/notify',
        ]);
        if ($createdAt !== null) {
            Order::where('id', $order->id)->update(['created_at' => $createdAt]);
        }
        $this->orderIds[] = $order->id;
        OrderRecharge::create(['order_id' => $order->id, 'product_id' => 1, 'recharge_account' => $mobile, 'rebate_amount' => '0.00']);

        return $order;
    }
}
