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

namespace App\Supplier\Phonebill;

use App\Supplier\DriverResult;
use App\Supplier\RechargeSupplierDriver;
use App\Supplier\UnifiedResult;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Hyperf\Context\ApplicationContext;
use Hyperf\Guzzle\ClientFactory;
use RuntimeException;

/**
 * phoneBill 话费供应商（docs/suppliers/phonebill.md）：平台在 phoneBill 那边是商户，走它的商户开放接口。
 * 下单、查单、结果通知、查余额、撤单、商品列表都接；没有商品变更通知和售后接口。
 *
 * - 下单 `merchant_order_no` = 平台的 `订单号-尝试序号`，`product_code` = 供应商商品编码去掉运营商后缀，
 *   `mobile` = 充值账号，每单带 `notify_url`；上游 `order_no` 存为供应商订单号。上游没有安全价，不传。
 * - 供应商商品编码是 `上游商品编码:运营商`（如 `HF100:cmcc`）：上游一个商品可以给几个运营商各定一个价，平台的
 *   本地商品按运营商分开建，所以商品库按"商品 × 运营商"各存一条，成本价就是那个运营商的价格。
 * - 结果判定（上游文档 2.3）：下单 `code=OK` 按 `data.status`；其它 code 都是"没建单、没扣款"，明确失败换下一家
 *   （`INSUFFICIENT_BALANCE` 另外标出预存款不足）；HTTP 不是 200、响应看不懂、没有 code、超时都是结果未知。
 * - 查单 / 通知 status：`success` 成功，`failed` 失败（上游已退款），`processing` 处理中。查单 `ORDER_NOT_FOUND`
 *   上游写明是没建成：提交满 2 分钟才判失败，不满按拿不准处理（防下单请求还在路上），跟 phoneBill 自己的做法一致。
 * - 结果通知所有字段都在签名里，验签、核对 app_key、时间戳跟服务器相差不超过 5 分钟后直接采信，不再回查；
 *   成功应答是 `success`。
 *
 * 【测试方式】跟 KasushouDriver 一样，httpClient() 是 protected 方法，测试用匿名子类换成 Mockery 双重。
 */
class PhonebillDriver implements RechargeSupplierDriver
{
    private const PATH_RECHARGE = '/open/v1/recharge';

    private const PATH_ORDER = '/open/v1/order';

    private const PATH_CANCEL = '/open/v1/cancel';

    private const PATH_BALANCE = '/open/v1/balance';

    private const PATH_PRODUCTS = '/open/v1/products';

    /** 调用日志里的动作名（supplier_call_logs.action） */
    private const ACTIONS = [
        self::PATH_RECHARGE => 'place_order',
        self::PATH_ORDER => 'query',
        self::PATH_CANCEL => 'cancel',
        self::PATH_BALANCE => 'query_balance',
        self::PATH_PRODUCTS => 'goods_list',
    ];

    private const CODE_OK = 'OK';

    private const CODE_ORDER_NOT_FOUND = 'ORDER_NOT_FOUND';

    private const CODE_INSUFFICIENT_BALANCE = 'INSUFFICIENT_BALANCE';

    /** 查不到订单时，提交满这么多秒才判失败 */
    private const NOT_FOUND_FAIL_AFTER = 120;

    /** 结果通知时间戳允许的误差（秒），跟上游接口签名的有效期一样 */
    private const TIMESTAMP_TOLERANCE = 300;

    /** 上游运营商编码 => 商品名后缀 */
    private const OPERATORS = [
        'cmcc' => '移动',
        'cucc' => '联通',
        'ctcc' => '电信',
        'cbn' => '广电',
    ];

    private readonly PhonebillSigner $signer;

    /**
     * `$callRecorder`：每次 HTTP 调用结束后调一次 `fn(string $action, array $request, array $response, int $durationMs)`，记调用日志。
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $appKey,
        private readonly string $appSecret,
        private readonly ?Closure $callRecorder = null,
    ) {
        $this->signer = new PhonebillSigner();
    }

    public function placeOrder(
        string $externalOrderNo,
        string $supplierGoodsId,
        string $safePrice,
        string $notifyUrl,
        array $attach = [],
        int $quantity = 1,
        bool $isCardProduct = false
    ): DriverResult {
        $mobile = $attach === [] ? '' : (string) reset($attach);
        $body = [
            'product_code' => self::upstreamProductCode($supplierGoodsId),
            'mobile' => $mobile,
            'merchant_order_no' => $externalOrderNo,
            'notify_url' => $notifyUrl,
        ];

        $response = $this->call('POST', self::PATH_RECHARGE, $body);
        $request = ['external_orderno' => $externalOrderNo] + $body;
        $reply = $response['reply'];

        if ($reply === null) {
            // 上游文档：HTTP 不是 200、无法解析、超时都是结果未知，用同一个单号查单或重试，不能当失败
            return new DriverResult(UnifiedResult::Unknown, failReason: 'phonebill: ' . $response['error'], rawRequest: $request, rawResponse: $response['raw']);
        }
        if ($reply['code'] !== self::CODE_OK) {
            // 上游文档：除 OK 以外的 code 都表示订单没创建、没扣款
            return new DriverResult(
                UnifiedResult::DefiniteFailure,
                failReason: 'phonebill: ' . $this->describe($reply),
                rawRequest: $request,
                rawResponse: $response['raw'],
                supplierBalanceInsufficient: $reply['code'] === self::CODE_INSUFFICIENT_BALANCE,
            );
        }

        return $this->mapOrder(is_array($reply['data'] ?? null) ? $reply['data'] : [], $request, $response['raw']);
    }

    public function queryOrder(string $externalOrderNo, bool $isCardProduct = false, ?int $submittedAt = null): DriverResult
    {
        $response = $this->call('GET', self::PATH_ORDER, ['merchant_order_no' => $externalOrderNo]);
        $request = ['external_orderno' => $externalOrderNo];
        $reply = $response['reply'];

        if ($reply !== null && $reply['code'] === self::CODE_ORDER_NOT_FOUND) {
            // 上游文档：查单返回 ORDER_NOT_FOUND 说明订单没建成。刚提交不久的可能是下单请求还在路上，先不判失败。
            if ($submittedAt !== null && time() - $submittedAt < self::NOT_FOUND_FAIL_AFTER) {
                return new DriverResult(UnifiedResult::Unknown, failReason: 'phonebill: order not found yet (submitted less than 2 minutes ago)', rawRequest: $request, rawResponse: $response['raw']);
            }

            return new DriverResult(UnifiedResult::DefiniteFailure, failReason: 'phonebill: order not found for merchant_order_no=' . $externalOrderNo, rawRequest: $request, rawResponse: $response['raw']);
        }

        $order = $reply !== null && $reply['code'] === self::CODE_OK && is_array($reply['data'] ?? null) ? $reply['data'] : null;
        if ($order === null || (string) ($order['merchant_order_no'] ?? '') !== $externalOrderNo) {
            return new DriverResult(
                UnifiedResult::Unknown,
                failReason: 'phonebill: ' . ($reply === null ? $response['error'] : $this->describe($reply)),
                rawRequest: $request,
                rawResponse: $response['raw'],
            );
        }

        return $this->mapOrder($order, $request, $response['raw']);
    }

    public function callbackExternalOrderNo(array $payload): ?string
    {
        $value = $payload['merchant_order_no'] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * 结果通知：验签、核对 app_key、时间戳跟服务器相差不超过 5 分钟，都通过才采信。所有字段都在签名里，
     * 所以直接按通知里的状态处理，不再回查。上游人工补发的 `processing` 照常应答，不改订单。
     */
    public function parseCallback(array $payload, array $headers, bool $isCardProduct = false): ?DriverResult
    {
        if (! $this->signer->verify($payload, $this->appSecret)) {
            return null;
        }
        $timestamp = $payload['timestamp'] ?? null;
        if (($payload['app_key'] ?? null) !== $this->appKey || ! is_numeric($timestamp) || abs(time() - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return null;
        }
        $externalOrderNo = $this->callbackExternalOrderNo($payload);
        if ($externalOrderNo === null) {
            return null;
        }

        return $this->mapOrder($payload, ['external_orderno' => $externalOrderNo], ['callback' => $payload]);
    }

    public function callbackReply(): string
    {
        return 'success';
    }

    /**
     * 可用额度 available_balance（= 余额 + 授信），下单时上游按它判断够不够；老版本没有这个字段时用 balance。
     */
    public function queryBalance(): string
    {
        $response = $this->call('GET', self::PATH_BALANCE, []);
        $data = $response['reply'] !== null && $response['reply']['code'] === self::CODE_OK ? ($response['reply']['data'] ?? null) : null;
        $balance = is_array($data) ? ($data['available_balance'] ?? $data['balance'] ?? null) : null;
        if (! is_numeric($balance)) {
            throw new RuntimeException('PhonebillDriver::queryBalance: ' . ($response['reply'] === null ? $response['error'] : $this->describe($response['reply'])));
        }

        return (string) $balance;
    }

    /**
     * 撤单：`code=OK` 是受理（撤单中或已撤单，结果以通知 / 查单为准），其它 code 是拒绝
     * （CANCEL_NOT_ALLOWED 商品没开通撤单等、CANCEL_REJECTED 通道或上游拒绝），文案原样带回给客服看。
     * 撤单结果走下单时给的通知地址，这里不用再传。
     */
    public function cancelOrder(string $externalOrderNo, ?string $notifyUrl = null): array
    {
        $response = $this->call('POST', self::PATH_CANCEL, ['merchant_order_no' => $externalOrderNo]);
        $reply = $response['reply'];
        if ($reply === null) {
            return ['accepted' => false, 'message' => '撤单没拿到 phoneBill 的明确答复：' . $response['error']];
        }

        return ['accepted' => $reply['code'] === self::CODE_OK, 'message' => $this->describe($reply)];
    }

    /**
     * 商品列表不分页：第 1 页返回全部，之后返回空数组。每个商品按 prices 里的运营商各拆一条
     * （编码 `商品编码:运营商`，成本价是那个运营商的价格）。上游只返回为平台开通的在售商品。
     */
    public function syncAllProducts(int $page = 1, int $pageSize = 100): array
    {
        if ($page > 1) {
            return [];
        }

        $response = $this->call('GET', self::PATH_PRODUCTS, []);
        $reply = $response['reply'];
        if ($reply === null || $reply['code'] !== self::CODE_OK || ! is_array($reply['data'] ?? null)) {
            throw new RuntimeException('PhonebillDriver::syncAllProducts: ' . ($reply === null ? $response['error'] : $this->describe($reply)));
        }

        $entries = [];
        foreach ($reply['data'] as $item) {
            if (is_array($item)) {
                array_push($entries, ...$this->goodsEntries($item));
            }
        }

        return $entries;
    }

    /**
     * 上游没有商品详情接口：从商品列表里找这一条。下单参数固定只有手机号（模板 `recharge_account`），一单一个。
     */
    public function queryProductDetail(string $supplierProductCode): array
    {
        foreach ($this->syncAllProducts() as $entry) {
            if ($entry['supplier_product_code'] === $supplierProductCode) {
                return $entry + [
                    'attach_template' => [['key' => 'recharge_account', 'name' => '手机号', 'type' => 'text']],
                    'min_quantity' => 1,
                    'max_quantity' => 1,
                    'can_back' => null,
                ];
            }
        }

        throw new RuntimeException('PhonebillDriver::queryProductDetail: phoneBill 的商品列表里没有 ' . $supplierProductCode . '（可能已下架或没为平台开通）');
    }

    /**
     * 供应商商品编码 `HF100:cmcc` => 上游商品编码 `HF100`（没有运营商后缀的原样返回）。
     */
    public static function upstreamProductCode(string $supplierGoodsId): string
    {
        $position = strrpos($supplierGoodsId, ':');

        return $position === false ? $supplierGoodsId : substr($supplierGoodsId, 0, $position);
    }

    protected function httpClient(): ClientInterface
    {
        return ApplicationContext::getContainer()->get(ClientFactory::class)->create();
    }

    /**
     * 带上公共参数和签名发请求：POST 用 JSON 请求体，GET 参数和签名都放 query string。空值不发。
     *
     * @param array<string, string> $business
     * @return array{reply: null|array<string, mixed>, error: string, raw: array<string, mixed>}
     */
    private function call(string $method, string $path, array $business): array
    {
        $params = array_filter($business, static fn (string $value) => $value !== '') + [
            'app_key' => $this->appKey,
            'timestamp' => (string) time(),
            'nonce' => bin2hex(random_bytes(16)),
        ];
        $params['sign'] = $this->signer->sign($params, $this->appSecret);
        $logged = ['path' => $path, 'body' => array_diff_key($params, ['sign' => true])];
        $startedAt = microtime(true);

        try {
            $httpResponse = $this->httpClient()->request($method, rtrim($this->baseUrl, '/') . $path, [
                $method === 'POST' ? 'json' : 'query' => $params,
                'timeout' => 10,
                'connect_timeout' => 5,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            $this->record($path, $logged, ['exception' => $e->getMessage()], $startedAt);

            return ['reply' => null, 'error' => 'network error or timeout: ' . $e->getMessage(), 'raw' => ['exception' => $e->getMessage()]];
        }

        $status = $httpResponse->getStatusCode();
        $rawBody = (string) $httpResponse->getBody();
        $decoded = json_decode($rawBody, true);
        $this->record($path, $logged, ['http_status' => $status, 'body' => is_array($decoded) ? $decoded : $rawBody], $startedAt);

        // 上游文档 2.3：正常处理时 HTTP 200、JSON 里有 code；其它都算结果未知
        $reply = $status === 200 && is_array($decoded) && is_string($decoded['code'] ?? null) && $decoded['code'] !== '' ? $decoded : null;

        return [
            'reply' => $reply,
            'error' => $reply === null ? sprintf('unexpected http status %d or unparseable response', $status) : '',
            'raw' => ['http_status' => $status, 'body' => $rawBody],
        ];
    }

    /**
     * 订单信息（下单、查单返回的 data，或结果通知本身）按 status 转成 DriverResult：
     * success 成功、failed 失败（上游已退款，退款金额 = 扣款金额）、其它处理中。
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $request
     * @param array<string, mixed> $raw
     */
    private function mapOrder(array $order, array $request, array $raw): DriverResult
    {
        $status = is_scalar($order['status'] ?? null) ? (string) $order['status'] : '';
        $orderNo = is_scalar($order['order_no'] ?? null) && (string) $order['order_no'] !== '' ? (string) $order['order_no'] : null;
        $amount = is_numeric($order['amount'] ?? null) ? bcadd((string) $order['amount'], '0', 2) : null;

        if ($status === 'success') {
            return new DriverResult(UnifiedResult::Success, $orderNo, actualCost: $amount, rawRequest: $request, rawResponse: $raw);
        }
        if ($status === 'failed') {
            $reason = is_scalar($order['fail_reason'] ?? null) ? trim((string) $order['fail_reason']) : '';

            return new DriverResult(
                UnifiedResult::DefiniteFailure,
                $orderNo,
                failReason: 'phonebill: 充值失败' . ($reason === '' ? '' : '：' . $reason),
                actualCost: $amount,
                refundAmount: $amount,
                rawRequest: $request,
                rawResponse: $raw,
            );
        }

        return new DriverResult(UnifiedResult::Processing, $orderNo, rawRequest: $request, rawResponse: $raw);
    }

    /**
     * 一个上游商品按 prices 里的运营商拆成几条供应商商品；没有可识别运营商价格的商品跳过。
     *
     * @param array<string, mixed> $item
     * @return list<array<string, mixed>>
     */
    private function goodsEntries(array $item): array
    {
        $code = is_scalar($item['product_code'] ?? null) ? trim((string) $item['product_code']) : '';
        if ($code === '') {
            return [];
        }
        $name = is_string($item['name'] ?? null) && trim($item['name']) !== '' ? trim($item['name']) : $code;
        $faceValue = is_numeric($item['face_value'] ?? null) ? bcadd((string) $item['face_value'], '0', 2) : null;

        $entries = [];
        foreach (is_array($item['prices'] ?? null) ? $item['prices'] : [] as $operator => $price) {
            if (! isset(self::OPERATORS[$operator]) || ! is_numeric($price)) {
                continue;
            }
            $entries[] = [
                'supplier_product_code' => $code . ':' . $operator,
                'cost_price' => bcadd((string) $price, '0', 2),
                'status' => 'active',
                'stock' => null,
                'name' => mb_substr($name . '（' . self::OPERATORS[$operator] . '）', 0, 128),
                'face_value' => $faceValue,
                'goods_type' => 'virtual',
                'sale_restrictions' => null,
            ];
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $reply
     */
    private function describe(array $reply): string
    {
        $message = is_scalar($reply['message'] ?? null) ? trim((string) $reply['message']) : '';

        return $reply['code'] . ($message === '' ? '' : '：' . $message);
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $response
     */
    private function record(string $path, array $request, array $response, float $startedAt): void
    {
        if ($this->callRecorder !== null) {
            ($this->callRecorder)(self::ACTIONS[$path] ?? $path, $request, $response, (int) round((microtime(true) - $startedAt) * 1000));
        }
    }
}
