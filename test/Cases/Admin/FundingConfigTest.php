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

use App\Model\AdminOperationLog;
use App\Model\AlipayAccount;
use App\Model\Merchant;
use App\Model\MerchantBalanceLog;
use App\Model\MerchantOnlinePayment;
use App\Model\MerchantPayerAccount;
use App\Model\MerchantReceivingAccount;
use App\Model\ReceivingAccount;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Hyperf\Context\ApplicationContext;
use Hyperf\Guzzle\ClientFactory;
use Hyperf\Testing\Client;
use HyperfTest\HttpTestCase;
use HyperfTest\RebuildsContainer;
use Mockery;

use function Hyperf\Support\make;

/**
 * 收款配置：收款账户和分配、商户付款账号和审核、支付宝转账加款（支付宝接口用 MockHandler 返回自己签名的响应）。
 *
 * @internal
 * @coversNothing
 */
class FundingConfigTest extends HttpTestCase
{
    use CreatesAdmins;
    use RebuildsContainer;

    private const PASSWORD = 'correct-password';

    private array $merchantIds = [];

    private array $receivingIds = [];

    private array $alipayAccountIds = [];

    /** @var list<array<string, mixed>> 支付宝账务明细接口要返回的流水 */
    private array $alipayLogs = [];

    private string $alipayPrivateKey = '';

    private string $alipayPublicKey = '';

    private string $appPrivateKey = '';

    protected function setUp(): void
    {
        $this->rebuildContainer();
        $this->client = make(Client::class);

        $factory = Mockery::mock(ClientFactory::class);
        $factory->shouldReceive('create')->andReturnUsing(function () {
            $handler = new MockHandler([fn (Request $request) => $this->alipayResponse()]);

            return new GuzzleClient(['handler' => HandlerStack::create($handler)]);
        });
        ApplicationContext::getContainer()->set(ClientFactory::class, $factory);
    }

    protected function tearDown(): void
    {
        MerchantOnlinePayment::whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantBalanceLog::whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantPayerAccount::withTrashed()->whereIn('merchant_id', $this->merchantIds)->forceDelete();
        MerchantReceivingAccount::whereIn('receiving_account_id', $this->receivingIds)->delete();
        ReceivingAccount::whereIn('id', $this->receivingIds)->delete();
        AlipayAccount::whereIn('id', $this->alipayAccountIds)->delete();
        AdminOperationLog::whereIn('admin_user_id', $this->adminUserIds)->delete();
        Merchant::withTrashed()->whereKey($this->merchantIds)->forceDelete();
        $this->merchantIds = [];
        $this->receivingIds = [];
        $this->alipayAccountIds = [];
        $this->cleanUpAdmins();
        Mockery::close();

        parent::tearDown();
    }

    public function testReceivingAccountAssignedToMerchantShowsUpUntilDisabled()
    {
        $admin = $this->loginAs($this->createAdminWithPermissions(['recharge.view', 'funding.config']));
        $merchant = $this->createMerchant();
        $merchantToken = $this->merchantLogin($merchant);

        $invalid = $this->jsonRequest('POST', '/admin/receiving-accounts', $admin, ['type' => 'bank', 'account_name' => '平台', 'account_no' => '12ab', 'bank_name' => '招行']);
        $this->assertSame(422, $invalid->getStatusCode());

        $account = $this->body($this->jsonRequest('POST', '/admin/receiving-accounts', $admin, [
            'type' => 'bank', 'account_name' => '平台科技', 'account_no' => '6222 0000 1111', 'bank_name' => '招商银行杭州分行', 'remark' => '对公',
        ]));
        $this->receivingIds[] = $account['id'];
        $this->assertSame('622200001111', $account['account_no']);
        $this->assertSame([], $this->body($this->jsonRequest('GET', '/merchant/receiving-accounts', $merchantToken)));

        $forMerchant = $this->body($this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/receiving-accounts", $admin, ['receiving_account_ids' => [$account['id']]]));
        $this->assertTrue(array_column($forMerchant, 'assigned', 'id')[$account['id']]);
        $list = $this->body($this->jsonRequest('GET', '/admin/receiving-accounts', $admin));
        $this->assertSame([$merchant->id], array_column($list, 'merchant_ids', 'id')[$account['id']]);

        $visible = $this->body($this->jsonRequest('GET', '/merchant/receiving-accounts', $merchantToken));
        $this->assertSame([$account['id']], array_column($visible, 'id'));

        $this->jsonRequest('POST', "/admin/receiving-accounts/{$account['id']}/status", $admin, ['status' => 'disabled']);
        $this->assertSame([], $this->body($this->jsonRequest('GET', '/merchant/receiving-accounts', $merchantToken)));

        $viewer = $this->loginAs($this->createAdminWithPermissions(['recharge.view']));
        $this->assertSame(403, $this->jsonRequest('POST', '/admin/receiving-accounts', $viewer, [])->getStatusCode());
    }

    public function testPayerAccountReviewUsesTheLatestVersion()
    {
        $merchant = $this->createMerchant();
        $merchantToken = $this->merchantLogin($merchant);
        $admin = $this->loginAs($this->createAdminWithPermissions(['recharge.view', 'recharge.manage']));

        $payer = $this->body($this->jsonRequest('POST', '/merchant/payer-accounts', $merchantToken, ['type' => 'alipay', 'account_name' => '张三', 'account_no' => 'zs@example.com']));
        $this->assertSame('pending', $payer['status']);

        $list = $this->body($this->jsonRequest('GET', '/admin/payer-accounts?status=pending&merchant_id=' . $merchant->id, $admin));
        $this->assertSame(1, $list['total']);
        $seen = $list['data'][0]['updated_at'];

        // 商户在审核前改了，按旧版本审核要失败
        sleep(1);
        $this->jsonRequest('PUT', "/merchant/payer-accounts/{$payer['id']}", $merchantToken, ['type' => 'alipay', 'account_name' => '张三', 'account_no' => 'zs2@example.com']);
        $this->assertSame(409, $this->jsonRequest('POST', "/admin/payer-accounts/{$payer['id']}/approve", $admin, ['updated_at' => $seen])->getStatusCode());

        $this->assertSame(422, $this->jsonRequest('POST', "/admin/payer-accounts/{$payer['id']}/reject", $admin, ['reason' => ''])->getStatusCode());
        $latest = $this->body($this->jsonRequest('GET', '/admin/payer-accounts?merchant_id=' . $merchant->id, $admin))['data'][0];
        $this->assertSame(200, $this->jsonRequest('POST', "/admin/payer-accounts/{$payer['id']}/approve", $admin, ['updated_at' => $latest['updated_at']])->getStatusCode());

        $mine = $this->body($this->jsonRequest('GET', '/merchant/payer-accounts', $merchantToken));
        $this->assertSame('approved', $mine[0]['status']);
        $this->assertSame('zs2@example.com', $mine[0]['account_no']);

        $this->assertSame(200, $this->jsonRequest('DELETE', "/merchant/payer-accounts/{$payer['id']}", $merchantToken)->getStatusCode());
        $this->assertSame([], $this->body($this->jsonRequest('GET', '/merchant/payer-accounts', $merchantToken)));

        $empty = $this->body($this->jsonRequest('GET', '/admin/payer-accounts?merchant_id=' . $merchant->id, $admin));
        $this->assertSame(0, $empty['total']);
        $this->assertSame([], $empty['data']);
    }

    public function testAlipayTransferCreditsWhenTheOrderIsFound()
    {
        $this->generateKeys();
        $admin = $this->loginAs($this->createAdminWithPermissions(['recharge.view', 'recharge.manage', 'funding.config']));
        $merchant = $this->createMerchant();
        $merchantToken = $this->merchantLogin($merchant);

        $this->assertFalse($this->body($this->jsonRequest('GET', '/merchant/online-payments/options', $merchantToken))['enabled']);

        $badKey = $this->jsonRequest('POST', '/admin/alipay-accounts', $admin, $this->alipayAccountData(['alipay_public_key' => 'not-a-key']));
        $this->assertSame(422, $badKey->getStatusCode());
        $account = $this->body($this->jsonRequest('POST', '/admin/alipay-accounts', $admin, $this->alipayAccountData()));
        $this->alipayAccountIds[] = $account['id'];
        $this->assertArrayNotHasKey('private_key', $account);
        $this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/alipay-account", $admin, ['alipay_account_id' => $account['id']]);

        $options = $this->body($this->jsonRequest('GET', '/merchant/online-payments/options', $merchantToken));
        $this->assertTrue($options['enabled']);
        $this->assertSame('https://img.example.com/qr.png', $options['qr_code_url']);

        $orderNo = '2026121622001' . random_int(100000000, 999999999);
        $this->alipayLogs = [[
            'account_log_id' => 'L' . random_int(100000000, 999999999),
            'alipay_order_no' => $orderNo,
            'trans_amount' => '100.00',
            'direction' => '收入',
            'trans_dt' => date('Y-m-d H:i:s'),
            'other_account' => 'payer@example.com',
            'trans_memo' => '充值',
        ]];

        // 金额不对：记成未到账
        $wrong = $this->body($this->jsonRequest('POST', '/merchant/online-payments', $merchantToken, ['alipay_order_no' => $orderNo, 'amount' => '99']));
        $this->assertSame('pending', $wrong['status']);
        $this->assertStringContainsString('金额', $wrong['check_message']);

        // 改金额重新提交同一个订单号：入账
        sleep(3);
        $paid = $this->body($this->jsonRequest('POST', '/merchant/online-payments', $merchantToken, ['alipay_order_no' => $orderNo, 'amount' => '100']));
        $this->assertSame('paid', $paid['status']);
        $this->assertSame($wrong['id'], $paid['id']);
        $this->assertSame('100.00', Merchant::find($merchant->id)->available_balance);
        $this->assertSame(1, MerchantBalanceLog::where('merchant_id', $merchant->id)->where('type', 'recharge')->count());

        // 同一个订单号不能再入账
        sleep(3);
        $again = $this->jsonRequest('POST', '/merchant/online-payments', $merchantToken, ['alipay_order_no' => $orderNo, 'amount' => '100']);
        $this->assertSame(422, $again->getStatusCode());
        $this->assertSame('100.00', Merchant::find($merchant->id)->available_balance);

        $adminList = $this->body($this->jsonRequest('GET', '/admin/online-payments?keyword=' . $orderNo, $admin));
        $this->assertSame('auto', $adminList['data'][0]['confirm_type']);
    }

    public function testAdminConfirmsAPaymentThatWasNotFoundAutomatically()
    {
        $this->generateKeys();
        $admin = $this->loginAs($this->createAdminWithPermissions(['recharge.view', 'recharge.manage', 'funding.config']));
        $merchant = $this->createMerchant();
        $merchantToken = $this->merchantLogin($merchant);
        $account = $this->body($this->jsonRequest('POST', '/admin/alipay-accounts', $admin, $this->alipayAccountData()));
        $this->alipayAccountIds[] = $account['id'];
        $this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/alipay-account", $admin, ['alipay_account_id' => $account['id']]);

        $orderNo = '2026121622001' . random_int(100000000, 999999999);
        $this->alipayLogs = [];
        $pending = $this->body($this->jsonRequest('POST', '/merchant/online-payments', $merchantToken, ['alipay_order_no' => $orderNo, 'amount' => '50']));
        $this->assertSame('pending', $pending['status']);

        $noRemark = $this->jsonRequest('POST', "/admin/online-payments/{$pending['id']}/confirm", $admin, []);
        $this->assertSame(422, $noRemark->getStatusCode());

        // 支付宝那边查到了一条金额不一样的流水，后台按流水金额入账
        $logId = 'L' . random_int(100000000, 999999999);
        $this->alipayLogs = [['account_log_id' => $logId, 'alipay_order_no' => $orderNo, 'trans_amount' => '49.50', 'direction' => '收入', 'trans_dt' => date('Y-m-d H:i:s')]];
        $candidates = $this->body($this->jsonRequest('GET', "/admin/online-payments/{$pending['id']}/candidates", $admin));
        $this->assertSame([$logId], array_column($candidates, 'account_log_id'));

        $confirmed = $this->body($this->jsonRequest('POST', "/admin/online-payments/{$pending['id']}/confirm", $admin, ['account_log_id' => $logId]));
        $this->assertSame('paid', $confirmed['status']);
        $this->assertSame('manual', $confirmed['confirm_type']);
        $this->assertSame('49.50', Merchant::find($merchant->id)->available_balance);
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/online-payments/{$pending['id']}/confirm", $admin, ['remark' => '再来一次'])->getStatusCode());
    }

    private function alipayResponse(): Response
    {
        $node = json_encode([
            'code' => '10000',
            'msg' => 'Success',
            'page_no' => '1',
            'page_size' => '2000',
            'total_size' => (string) count($this->alipayLogs),
            'detail_list' => $this->alipayLogs,
        ], JSON_UNESCAPED_UNICODE);
        openssl_sign($node, $signature, $this->alipayPrivateKey, OPENSSL_ALGO_SHA256);

        return new Response(200, [], '{"alipay_data_bill_accountlog_query_response":' . $node . ',"sign":"' . base64_encode($signature) . '"}');
    }

    private function generateKeys(): void
    {
        $alipay = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($alipay, $this->alipayPrivateKey);
        $this->alipayPublicKey = openssl_pkey_get_details($alipay)['key'];
        $app = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($app, $this->appPrivateKey);
    }

    private function alipayAccountData(array $overrides = []): array
    {
        return $overrides + [
            'name' => '支付宝收款',
            'app_id' => '2021000000000001',
            'private_key' => $this->appPrivateKey,
            'alipay_public_key' => $this->alipayPublicKey,
            'account' => 'pay@example.com',
            'account_name' => '某某科技',
            'qr_code' => 'https://img.example.com/qr.png',
            'min_amount' => '1',
            'max_amount' => '50000',
        ];
    }

    private function createMerchant(): Merchant
    {
        $merchant = Merchant::create([
            'type' => 'company',
            'phone' => '136' . random_int(10000000, 99999999),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ]);
        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    private function merchantLogin(Merchant $merchant): string
    {
        return $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $merchant->phone, 'password' => self::PASSWORD]))['token'];
    }
}
