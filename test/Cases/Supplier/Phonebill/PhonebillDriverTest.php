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

namespace HyperfTest\Cases\Supplier\Phonebill;

use App\Supplier\Phonebill\PhonebillDriver;
use App\Supplier\Phonebill\PhonebillSigner;
use App\Supplier\UnifiedResult;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * phoneBill 话费驱动：签名对照上游文档的示例；各接口的返回按上游文档 2.3 / 3.x 转成统一结果。
 * HTTP 客户端全部用 Mockery 双重，不发真实请求。
 *
 * @internal
 * @coversNothing
 */
class PhonebillDriverTest extends TestCase
{
    private const BASE_URL = 'https://phonebill.example.invalid';

    private const APP_KEY = 'ak_demo';

    /** 上游文档示例用的 AppSecret */
    private const APP_SECRET = 'test-secret';

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /**
     * 上游文档 2.2 的签名示例和第 4 节结果通知的签名示例。
     */
    public function testSignatureMatchesDocumentExamples()
    {
        $signer = new PhonebillSigner();
        $this->assertSame('b02b405772c8a08b2c6f05cd1f66bf7c20214f6e5f94ea8607b59038edd6d2f2', $signer->sign([
            'app_key' => 'ak_demo', 'product_code' => 'HF100', 'mobile' => '13800138000',
            'merchant_order_no' => 'M20261010001', 'timestamp' => '1791600000', 'nonce' => '8f3a1c2b9d4e5f60',
        ], self::APP_SECRET));

        $notification = $this->documentNotification();
        $this->assertSame('e185196b4b275e6e9bdc10cc9c82f2ef6b4ca725b05052293fd0d202bd7900b1', $signer->sign($notification, self::APP_SECRET));
        $this->assertTrue($signer->verify($notification + ['sign' => 'e185196b4b275e6e9bdc10cc9c82f2ef6b4ca725b05052293fd0d202bd7900b1'], self::APP_SECRET));
        $this->assertFalse($signer->verify(['status' => 'failed'] + $notification + ['sign' => 'e185196b4b275e6e9bdc10cc9c82f2ef6b4ca725b05052293fd0d202bd7900b1'], self::APP_SECRET), '改了状态验签不过');
        $this->assertFalse($signer->verify(['extra' => ['x' => 1]] + $notification + ['sign' => 'x'], self::APP_SECRET), '值是数组直接不过');
    }

    public function testPlaceOrderSendsSignedJsonAndMapsResults()
    {
        $sent = [];
        $responses = [
            $this->reply('OK', ['order_no' => 'PB1', 'merchant_order_no' => 'R1-1', 'status' => 'processing', 'amount' => '99.50']),
            $this->reply('NO_CHANNEL', null, '该号码所在地区暂时无法充值'),
            $this->reply('INSUFFICIENT_BALANCE', null, '余额不足'),
            new Response(502, [], 'bad gateway'),
            new Response(200, [], json_encode(['message' => 'no code'])),
        ];
        $driver = $this->driver(function (string $method, string $url, array $options) use (&$sent, &$responses) {
            $sent[] = [$method, $url, $options];

            return array_shift($responses);
        });

        $processing = $driver->placeOrder('R1-1', 'HF100:cmcc', '99.20', 'https://platform.example/notify/pb/t', ['recharge_account' => '13800138000']);
        $this->assertSame(UnifiedResult::Processing, $processing->result);
        $this->assertSame('PB1', $processing->supplierOrderNo);
        $this->assertSame('R1-1', $processing->rawRequest['external_orderno']);

        [$method, $url, $options] = $sent[0];
        $this->assertSame('POST', $method);
        $this->assertSame(self::BASE_URL . '/open/v1/recharge', $url);
        $body = $options['json'];
        $this->assertSame('HF100', $body['product_code'], '去掉运营商后缀');
        $this->assertSame('13800138000', $body['mobile']);
        $this->assertSame('R1-1', $body['merchant_order_no']);
        $this->assertSame('https://platform.example/notify/pb/t', $body['notify_url']);
        $this->assertSame(self::APP_KEY, $body['app_key']);
        $this->assertMatchesRegularExpression('/^\d{10}$/', $body['timestamp']);
        $this->assertSame((new PhonebillSigner())->sign($body, self::APP_SECRET), $body['sign']);

        $rejected = $driver->placeOrder('R1-2', 'HF100:cmcc', '99.20', 'https://n', ['recharge_account' => '13800138000']);
        $this->assertSame(UnifiedResult::DefiniteFailure, $rejected->result, '其它 code 都是没建单');
        $this->assertStringContainsString('NO_CHANNEL', (string) $rejected->failReason);
        $this->assertFalse($rejected->supplierBalanceInsufficient);

        $broke = $driver->placeOrder('R1-3', 'HF100:cmcc', '99.20', 'https://n', ['recharge_account' => '13800138000']);
        $this->assertSame(UnifiedResult::DefiniteFailure, $broke->result);
        $this->assertTrue($broke->supplierBalanceInsufficient);

        $this->assertSame(UnifiedResult::Unknown, $driver->placeOrder('R1-4', 'HF100:cmcc', '1', 'https://n', ['recharge_account' => '1'])->result, 'HTTP 非 200 是结果未知');
        $this->assertSame(UnifiedResult::Unknown, $driver->placeOrder('R1-5', 'HF100:cmcc', '1', 'https://n', ['recharge_account' => '1'])->result, '没有 code 是结果未知');

        $timeout = $this->driver(fn () => throw new ConnectException('timeout', new Request('POST', self::BASE_URL)));
        $this->assertSame(UnifiedResult::Unknown, $timeout->placeOrder('R1-6', 'HF100:cmcc', '1', 'https://n', ['recharge_account' => '1'])->result);
    }

    public function testQueryOrderStatusesAndNotFoundGuard()
    {
        $sent = [];
        $responses = [
            $this->reply('OK', ['order_no' => 'PB1', 'merchant_order_no' => 'R1-1', 'status' => 'success', 'amount' => '99.5']),
            $this->reply('OK', ['order_no' => 'PB1', 'merchant_order_no' => 'R1-1', 'status' => 'failed', 'amount' => '99.50', 'fail_reason' => '充值失败']),
            $this->reply('OK', ['order_no' => 'PB1', 'merchant_order_no' => 'R1-1', 'status' => 'processing']),
            $this->reply('OK', ['order_no' => 'PB9', 'merchant_order_no' => 'R9-9', 'status' => 'success']),
            $this->reply('ORDER_NOT_FOUND', null, '订单不存在'),
            $this->reply('ORDER_NOT_FOUND', null, '订单不存在'),
            $this->reply('ORDER_NOT_FOUND', null, '订单不存在'),
        ];
        $driver = $this->driver(function (string $method, string $url, array $options) use (&$sent, &$responses) {
            $sent[] = [$method, $url, $options];

            return array_shift($responses);
        });

        $success = $driver->queryOrder('R1-1');
        $this->assertSame(UnifiedResult::Success, $success->result);
        $this->assertSame('99.50', $success->actualCost);
        $this->assertSame('GET', $sent[0][0]);
        $this->assertSame(self::BASE_URL . '/open/v1/order', $sent[0][1]);
        $this->assertSame('R1-1', $sent[0][2]['query']['merchant_order_no']);

        $failed = $driver->queryOrder('R1-1');
        $this->assertSame(UnifiedResult::DefiniteFailure, $failed->result);
        $this->assertSame('99.50', $failed->refundAmount, '上游失败已退款，退款金额 = 扣款金额');
        $this->assertStringContainsString('充值失败', (string) $failed->failReason);

        $this->assertSame(UnifiedResult::Processing, $driver->queryOrder('R1-1')->result);
        $this->assertSame(UnifiedResult::Unknown, $driver->queryOrder('R1-1')->result, '返回的不是这笔订单');

        $this->assertSame(UnifiedResult::Unknown, $driver->queryOrder('R1-1', false, time() - 30)->result, '提交不满 2 分钟查不到：先不判失败');
        $this->assertSame(UnifiedResult::DefiniteFailure, $driver->queryOrder('R1-1', false, time() - 180)->result, '提交满 2 分钟查不到：判失败');
        $this->assertSame(UnifiedResult::DefiniteFailure, $driver->queryOrder('R1-1')->result, '不知道提交时间（人工查单）按上游说法判失败');
    }

    public function testParseCallbackVerifiesSignatureAppKeyAndTimestamp()
    {
        $driver = $this->driver(fn () => throw new RuntimeException('callback must not call upstream'));
        $notification = ['merchant_order_no' => 'R1-1', 'timestamp' => time()] + $this->documentNotification();
        $signed = $notification + ['sign' => (new PhonebillSigner())->sign($notification, self::APP_SECRET)];

        $this->assertSame('R1-1', $driver->callbackExternalOrderNo($signed));
        $this->assertSame('success', $driver->callbackReply());

        $result = $driver->parseCallback($signed, []);
        $this->assertNotNull($result);
        $this->assertSame(UnifiedResult::Success, $result->result);
        $this->assertSame('2026101012000038271946', $result->supplierOrderNo);
        $this->assertSame('R1-1', $result->rawRequest['external_orderno']);

        $this->assertNull($driver->parseCallback(['status' => 'failed'] + $signed, []), '改过的内容验签不过');

        $stale = ['timestamp' => time() - 3600] + $notification;
        $this->assertNull($driver->parseCallback($stale + ['sign' => (new PhonebillSigner())->sign($stale, self::APP_SECRET)], []), '时间戳超过 5 分钟');

        $otherKey = ['app_key' => 'someone-else'] + $notification;
        $this->assertNull($driver->parseCallback($otherKey + ['sign' => (new PhonebillSigner())->sign($otherKey, self::APP_SECRET)], []), 'app_key 不是我们的');

        $manual = ['status' => 'processing'] + $notification;
        $this->assertSame(UnifiedResult::Processing, $driver->parseCallback($manual + ['sign' => (new PhonebillSigner())->sign($manual, self::APP_SECRET)], [])->result, '人工补发的 processing 不当失败');
    }

    public function testBalanceCancelAndProducts()
    {
        $responses = [
            $this->reply('OK', ['balance' => '-89.50', 'credit_limit' => '100.00', 'available_balance' => '10.50']),
            $this->reply('INVALID_SIGN', null, '签名错误'),
            $this->reply('OK', ['order_no' => 'PB1', 'merchant_order_no' => 'R1-1', 'cancel_status' => 'cancelling'], '已提交撤单，请等待结果'),
            $this->reply('CANCEL_NOT_ALLOWED', null, '商品没有开通撤单'),
            new Response(500, [], ''),
            $this->reply('OK', [
                ['product_code' => 'HF100', 'name' => '话费100', 'face_value' => 100, 'prices' => ['cmcc' => '99.50', 'ctcc' => '99.80', 'xx' => '1']],
                ['product_code' => 'HF50', 'name' => '话费50', 'face_value' => 50, 'prices' => ['cucc' => 49.8]],
                ['name' => '没有编码的跳过'],
            ]),
            $this->reply('OK', [['product_code' => 'HF50', 'name' => '话费50', 'face_value' => 50, 'prices' => ['cucc' => '49.80']]]),
            $this->reply('OK', [['product_code' => 'HF50', 'name' => '话费50', 'face_value' => 50, 'prices' => ['cucc' => '49.80']]]),
        ];
        $driver = $this->driver(function () use (&$responses) {
            return array_shift($responses);
        });

        $this->assertSame('10.50', $driver->queryBalance(), '用可用额度');
        try {
            $driver->queryBalance();
            $this->fail('查余额失败要抛异常');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('INVALID_SIGN', $e->getMessage());
        }

        $this->assertSame(['accepted' => true, 'message' => 'OK：已提交撤单，请等待结果'], $driver->cancelOrder('R1-1'));
        $this->assertSame(['accepted' => false, 'message' => 'CANCEL_NOT_ALLOWED：商品没有开通撤单'], $driver->cancelOrder('R1-1'));
        $this->assertFalse($driver->cancelOrder('R1-1')['accepted']);

        $entries = $driver->syncAllProducts(1, 100);
        $this->assertSame(['HF100:cmcc', 'HF100:ctcc', 'HF50:cucc'], array_column($entries, 'supplier_product_code'));
        $this->assertSame(['99.50', '99.80', '49.80'], array_column($entries, 'cost_price'));
        $this->assertSame('话费100（移动）', $entries[0]['name']);
        $this->assertSame('100.00', $entries[0]['face_value']);
        $this->assertSame('virtual', $entries[0]['goods_type']);
        $this->assertSame([], $driver->syncAllProducts(2, 100), '不分页：第 2 页为空');

        $detail = $driver->queryProductDetail('HF50:cucc');
        $this->assertSame('49.80', $detail['cost_price']);
        $this->assertSame([['key' => 'recharge_account', 'name' => '手机号', 'type' => 'text']], $detail['attach_template']);
        $this->assertSame(1, $detail['min_quantity']);

        $this->expectException(RuntimeException::class);
        $driver->queryProductDetail('HF100:cmcc');
    }

    public function testEveryCallIsRecordedWithoutSign()
    {
        $calls = [];
        $driver = $this->driver(fn () => $this->reply('OK', ['balance' => '1.00']), static function (string $action, array $request) use (&$calls) {
            $calls[] = [$action, $request];
        });

        $driver->queryBalance();

        $this->assertSame('query_balance', $calls[0][0]);
        $this->assertSame('/open/v1/balance', $calls[0][1]['path']);
        $this->assertArrayNotHasKey('sign', $calls[0][1]['body']);
    }

    /**
     * @return array<string, mixed>
     */
    private function documentNotification(): array
    {
        return [
            'order_no' => '2026101012000038271946', 'merchant_order_no' => 'M20261010001', 'product_code' => 'HF100',
            'mobile' => '13800138000', 'operator' => 'cmcc', 'face_value' => 100, 'amount' => '99.50', 'status' => 'success',
            'fail_reason' => null, 'created_at' => '2026-10-10 12:00:00', 'finished_at' => '2026-10-10 12:01:30',
            'app_key' => 'ak_demo', 'timestamp' => 1791600090, 'nonce' => 'a1b2c3d4e5f60718',
        ];
    }

    private function reply(string $code, mixed $data, string $message = '成功'): Response
    {
        return new Response(200, [], json_encode(['code' => $code, 'message' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE));
    }

    private function driver(callable $handler, ?Closure $recorder = null): PhonebillDriver
    {
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->andReturnUsing($handler);

        return new class(self::BASE_URL, self::APP_KEY, self::APP_SECRET, $http, $recorder) extends PhonebillDriver {
            public function __construct(string $baseUrl, string $appKey, string $appSecret, private ClientInterface $http, ?Closure $recorder)
            {
                parent::__construct($baseUrl, $appKey, $appSecret, $recorder);
            }

            protected function httpClient(): ClientInterface
            {
                return $this->http;
            }
        };
    }
}
