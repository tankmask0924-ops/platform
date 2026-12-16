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

namespace HyperfTest\Cases\Merchant;

use App\Model\Merchant;
use App\Model\MerchantPayerAccount;
use App\Model\MerchantReceivingAccount;
use App\Model\MerchantRechargeRequest;
use App\Model\ReceivingAccount;
use HyperfTest\HttpTestCase;

/**
 * 真实 HTTP 派发的端到端测试，结构跟 test/Cases/Merchant/DevSettingsControllerTest.php
 * 一致：登录态通过真实调用 /merchant/auth/login 拿 token。
 *
 * @internal
 * @coversNothing
 */
class RechargeRequestControllerTest extends HttpTestCase
{
    private const PASSWORD = 'correct-password';

    private array $merchantIds = [];

    private array $requestIds = [];

    private array $receivingIds = [];

    protected function tearDown(): void
    {
        MerchantPayerAccount::withTrashed()->whereIn('merchant_id', $this->merchantIds)->forceDelete();
        MerchantReceivingAccount::whereIn('merchant_id', $this->merchantIds)->delete();
        ReceivingAccount::whereIn('id', $this->receivingIds)->delete();
        $this->receivingIds = [];
        foreach ($this->requestIds as $id) {
            MerchantRechargeRequest::destroy($id);
        }
        foreach ($this->merchantIds as $id) {
            Merchant::withTrashed()->whereKey($id)->forceDelete();
        }
        $this->requestIds = [];
        $this->merchantIds = [];

        parent::tearDown();
    }

    public function testSubmitValidRequestCreatesPendingRowScopedToAuthenticatedMerchant()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);

        [$payerId, $receivingId] = $this->setUpAccounts($merchant);

        $response = $this->client->request('POST', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'form_params' => [
                'amount' => '500.00',
                'proof_image' => 'https://example.com/proof.png',
                'transfer_no' => 'TRX123456',
                'payer_account_id' => $payerId,
                'receiving_account_id' => $receivingId,
                'paid_at' => date('Y-m-d H:i:s', time() - 60),
                'remark' => '十二月充值',
            ],
        ]);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('对公账户', $body['receiving']['type_label']);
        $this->assertSame('6222000011112222', $body['receiving']['account_no']);
        $this->assertSame('张三', $body['payer']['account_name']);
        $this->assertSame('十二月充值', $body['remark']);
        $this->assertSame($merchant->id, $body['merchant_id']);
        $this->assertSame('500.00', $body['amount']);
        $this->assertSame('pending', $body['status']);
        $this->assertSame('TRX123456', $body['transfer_no']);
        $this->requestIds[] = $body['id'];

        $stored = MerchantRechargeRequest::find($body['id']);
        $this->assertSame($merchant->id, $stored->merchant_id);
        $this->assertSame('pending', $stored->status);
        $this->assertSame('https://example.com/proof.png', $stored->proof_image);
    }

    public function testSubmitWithoutTransferNoStillSucceeds()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);

        [$payerId, $receivingId] = $this->setUpAccounts($merchant);

        $response = $this->client->request('POST', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'form_params' => [
                'amount' => '100',
                'proof_image' => 'https://example.com/proof2.png',
                'payer_account_id' => $payerId,
                'receiving_account_id' => $receivingId,
                'paid_at' => date('Y-m-d H:i'),
            ],
        ]);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($body['transfer_no']);
        $this->requestIds[] = $body['id'];
    }

    public function testSubmitMissingAmountReturnsCleanError()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);

        $response = $this->client->request('POST', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'form_params' => [
                'proof_image' => 'https://example.com/proof.png',
            ],
        ]);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertLessThan(500, $response->getStatusCode());
    }

    public function testSubmitInvalidAmountReturnsCleanError()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);

        $response = $this->client->request('POST', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'form_params' => [
                'amount' => '-5.00',
                'proof_image' => 'https://example.com/proof.png',
            ],
        ]);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertLessThan(500, $response->getStatusCode());
    }

    public function testSubmitMissingProofImageReturnsCleanError()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);

        $response = $this->client->request('POST', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'form_params' => [
                'amount' => '100.00',
            ],
        ]);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertLessThan(500, $response->getStatusCode());
    }

    public function testSubmitNonHttpProofImageIsRejected()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);

        foreach (['not-a-url', 'javascript:alert(1)', 'ftp://example.com/proof.png'] as $proofImage) {
            $response = $this->client->request('POST', '/merchant/recharge-requests', [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'form_params' => ['amount' => '100.00', 'proof_image' => $proofImage],
            ]);

            $this->assertSame(422, $response->getStatusCode(), $proofImage);
        }
    }

    public function testListOnlyReturnsAuthenticatedMerchantsOwnRequests()
    {
        $merchantA = $this->createMerchant();
        $merchantB = $this->createMerchant();
        $tokenA = $this->loginAndGetToken($merchantA);
        $tokenB = $this->loginAndGetToken($merchantB);

        $requestA = $this->createRechargeRequest($merchantA->id);
        $requestB = $this->createRechargeRequest($merchantB->id);

        $responseA = $this->client->request('GET', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $tokenA],
        ]);
        $bodyA = json_decode((string) $responseA->getBody(), true);

        $this->assertSame(200, $responseA->getStatusCode());
        $idsA = array_column($bodyA['data'], 'id');
        $this->assertContains($requestA->id, $idsA);
        $this->assertNotContains($requestB->id, $idsA);

        $responseB = $this->client->request('GET', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $tokenB],
        ]);
        $bodyB = json_decode((string) $responseB->getBody(), true);

        $idsB = array_column($bodyB['data'], 'id');
        $this->assertContains($requestB->id, $idsB);
        $this->assertNotContains($requestA->id, $idsB);
    }

    public function testNoTokenOnEitherRouteReturns401()
    {
        $submitResponse = $this->client->request('POST', '/merchant/recharge-requests', [
            'form_params' => ['amount' => '100.00', 'proof_image' => 'x'],
        ]);
        $this->assertSame(401, $submitResponse->getStatusCode());

        $listResponse = $this->client->request('GET', '/merchant/recharge-requests');
        $this->assertSame(401, $listResponse->getStatusCode());
    }

    public function testSubmitRequiresApprovedPayerAndAssignedActiveReceivingAccount()
    {
        $merchant = $this->createMerchant();
        $token = $this->loginAndGetToken($merchant);
        [$payerId, $receivingId] = $this->setUpAccounts($merchant);
        $base = [
            'amount' => '100',
            'proof_image' => 'https://example.com/proof.png',
            'payer_account_id' => $payerId,
            'receiving_account_id' => $receivingId,
            'paid_at' => date('Y-m-d H:i:s'),
        ];

        MerchantPayerAccount::where('id', $payerId)->update(['status' => MerchantPayerAccount::STATUS_PENDING]);
        $this->assertSubmitFails($token, $base, '请选择审核通过的付款账号');
        MerchantPayerAccount::where('id', $payerId)->update(['status' => MerchantPayerAccount::STATUS_APPROVED]);

        // 别人的收款账户（没分配给这个商户）
        $other = ReceivingAccount::create(['type' => 'alipay', 'account_name' => '平台', 'account_no' => 'pay@example.com', 'status' => 'active']);
        $this->receivingIds[] = $other->id;
        $this->assertSubmitFails($token, ['receiving_account_id' => $other->id] + $base, '请选择平台分配给你的收款账户');

        ReceivingAccount::where('id', $receivingId)->update(['status' => ReceivingAccount::STATUS_DISABLED]);
        $this->assertSubmitFails($token, $base, '请选择平台分配给你的收款账户');
        ReceivingAccount::where('id', $receivingId)->update(['status' => ReceivingAccount::STATUS_ACTIVE]);

        $this->assertSubmitFails($token, ['paid_at' => date('Y-m-d H:i:s', time() + 3600)] + $base, '打款时间不能晚于现在');
    }

    private function createMerchant(array $overrides = []): Merchant
    {
        $merchant = Merchant::create(array_merge([
            'type' => 'company',
            'phone' => '188' . random_int(10000000, 99999999),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ], $overrides));

        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    private function createRechargeRequest(int $merchantId): MerchantRechargeRequest
    {
        $request = MerchantRechargeRequest::create([
            'merchant_id' => $merchantId,
            'amount' => '200.00',
            'proof_image' => 'https://example.com/proof.png',
            'status' => 'pending',
        ]);
        $this->requestIds[] = $request->id;

        return $request;
    }

    private function loginAndGetToken(Merchant $merchant): string
    {
        $response = $this->client->request('POST', '/merchant/auth/login', [
            'form_params' => [
                'username' => $merchant->phone,
                'password' => self::PASSWORD,
            ],
        ]);

        $body = json_decode((string) $response->getBody(), true);

        return (string) $body['token'];
    }

    /**
     * @return array{0: int, 1: int} 审核通过的付款账号 id、分配给这个商户的收款账户 id
     */
    private function setUpAccounts(Merchant $merchant): array
    {
        $payer = MerchantPayerAccount::create([
            'merchant_id' => $merchant->id,
            'type' => 'alipay',
            'account_name' => '张三',
            'account_no' => '13800000000',
            'status' => MerchantPayerAccount::STATUS_APPROVED,
        ]);
        $receiving = ReceivingAccount::create([
            'type' => 'bank',
            'account_name' => '某某科技有限公司',
            'account_no' => '6222000011112222',
            'bank_name' => '招商银行杭州分行',
            'status' => ReceivingAccount::STATUS_ACTIVE,
        ]);
        $this->receivingIds[] = $receiving->id;
        MerchantReceivingAccount::create(['merchant_id' => $merchant->id, 'receiving_account_id' => $receiving->id, 'created_at' => date('Y-m-d H:i:s')]);

        return [$payer->id, $receiving->id];
    }

    private function assertSubmitFails(string $token, array $params, string $message): void
    {
        $response = $this->client->request('POST', '/merchant/recharge-requests', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'form_params' => $params,
        ]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString($message, (string) $response->getBody());
    }
}
