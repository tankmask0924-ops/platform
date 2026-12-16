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
use App\Model\Merchant;
use App\Model\MerchantQualification;
use App\Model\MerchantRechargeRequest;
use App\Model\Order;
use HyperfTest\HttpTestCase;

/**
 * 商户列表新增的操作：筛选、授信、重置密码、删除（软删除）。
 *
 * @internal
 * @coversNothing
 */
class MerchantListActionsTest extends HttpTestCase
{
    use CreatesAdmins;

    private const PASSWORD = 'correct-password';

    private array $merchantIds = [];

    protected function tearDown(): void
    {
        MerchantRechargeRequest::whereIn('merchant_id', $this->merchantIds)->delete();
        Order::whereIn('merchant_id', $this->merchantIds)->delete();
        MerchantQualification::whereIn('merchant_id', $this->merchantIds)->delete();
        AdminOperationLog::where('target_type', 'merchant')->whereIn('target_id', $this->merchantIds)->delete();
        Merchant::withTrashed()->whereKey($this->merchantIds)->forceDelete();
        $this->merchantIds = [];
        $this->cleanUpAdmins();

        parent::tearDown();
    }

    public function testListFiltersByKeywordStatusAndCompanyName()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view']));
        $merchant = $this->createMerchant();
        $company = '测试公司' . uniqid();
        MerchantQualification::create(['merchant_id' => $merchant->id, 'type' => 'company', 'company_name' => $company, 'contact_name' => '联系人', 'contact_phone' => $merchant->phone, 'status' => 'approved']);

        $byPhone = $this->body($this->jsonRequest('GET', '/admin/merchants?keyword=' . $merchant->phone, $token));
        $this->assertSame(1, $byPhone['total']);
        $this->assertSame($company, $byPhone['data'][0]['name']);
        $this->assertSame('0.00', $byPhone['data'][0]['credit_limit']);

        $byName = $this->body($this->jsonRequest('GET', '/admin/merchants?keyword=' . urlencode($company), $token));
        $this->assertSame([$merchant->id], array_column($byName['data'], 'id'));

        $wrongStatus = $this->body($this->jsonRequest('GET', '/admin/merchants?status=pending&keyword=' . $merchant->phone, $token));
        $this->assertSame(0, $wrongStatus['total']);
        $this->assertSame([], $wrongStatus['data']);
    }

    public function testSetCredit()
    {
        $merchant = $this->createMerchant(['available_balance' => '10.00']);
        $viewer = $this->loginAs($this->createAdminWithPermissions(['merchant.view']));
        $this->assertSame(403, $this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/credit", $viewer, ['credit_limit' => '100'])->getStatusCode());

        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.credit']));
        $this->assertSame(422, $this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/credit", $token, ['credit_limit' => '-1'])->getStatusCode());
        $this->assertSame(422, $this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/credit", $token, ['credit_limit' => '10000000.01'])->getStatusCode());

        $result = $this->body($this->jsonRequest('PUT', "/admin/merchants/{$merchant->id}/credit", $token, ['credit_limit' => '500.5']));
        $this->assertSame(['credit_limit' => '500.50', 'spendable_balance' => '510.50'], $result);
        $this->assertSame('500.50', Merchant::find($merchant->id)->credit_limit);

        $log = AdminOperationLog::where('action', 'set_credit_limit')->where('target_id', $merchant->id)->first();
        $this->assertSame(['credit_limit' => '0.00'], $log->before_data);
        $this->assertSame(['credit_limit' => '500.50'], $log->after_data);
    }

    public function testResetPasswordInvalidatesOldLogin()
    {
        $merchant = $this->createMerchant();
        $merchantToken = $this->merchantLogin($merchant->phone, self::PASSWORD);
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.manage']));

        $this->assertSame(422, $this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/password", $token, ['password' => 'short'])->getStatusCode());
        $this->assertSame(200, $this->jsonRequest('POST', "/admin/merchants/{$merchant->id}/password", $token, ['password' => 'new-password-1'])->getStatusCode());

        $this->assertSame(401, $this->jsonRequest('GET', '/merchant/auth/me', $merchantToken)->getStatusCode());
        $this->assertNull($this->merchantLogin($merchant->phone, self::PASSWORD));
        $this->assertNotNull($this->merchantLogin($merchant->phone, 'new-password-1'));
        // 操作日志不记密码
        $log = AdminOperationLog::where('action', 'reset_merchant_password')->where('target_id', $merchant->id)->first();
        $this->assertStringNotContainsString('new-password-1', json_encode($log->after_data));
    }

    public function testDeleteIsRefusedWhileMoneyOrOrdersAreOutstanding()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.manage']));

        $withBalance = $this->createMerchant(['available_balance' => '0.01']);
        $response = $this->jsonRequest('DELETE', "/admin/merchants/{$withBalance->id}", $token);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('余额不为 0', (string) $response->getBody());

        $withRequest = $this->createMerchant();
        MerchantRechargeRequest::create(['merchant_id' => $withRequest->id, 'amount' => '10.00', 'proof_image' => 'https://example.com/p.png', 'status' => 'pending']);
        $response = $this->jsonRequest('DELETE', "/admin/merchants/{$withRequest->id}", $token);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('待审核的充值申请', (string) $response->getBody());

        $this->assertNull(Merchant::withTrashed()->find($withBalance->id)->deleted_at);
        $this->assertNull(Merchant::withTrashed()->find($withRequest->id)->deleted_at);
    }

    public function testDeleteSoftDeletesAndFreesPhoneForRegistration()
    {
        $merchant = $this->createMerchant();
        $merchantToken = $this->merchantLogin($merchant->phone, self::PASSWORD);
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view', 'merchant.manage']));

        $this->assertSame(200, $this->jsonRequest('DELETE', "/admin/merchants/{$merchant->id}", $token)->getStatusCode());

        $this->assertNotNull(Merchant::withTrashed()->find($merchant->id)->deleted_at);
        $this->assertNull(Merchant::find($merchant->id));
        $this->assertSame(401, $this->jsonRequest('GET', '/merchant/auth/me', $merchantToken)->getStatusCode());
        $this->assertNull($this->merchantLogin($merchant->phone, self::PASSWORD));
        $this->assertSame(0, $this->body($this->jsonRequest('GET', '/admin/merchants?keyword=' . $merchant->phone, $token))['total']);
        $this->assertSame(404, $this->jsonRequest('DELETE', "/admin/merchants/{$merchant->id}", $token)->getStatusCode());

        // 同一个手机号可以再建一个商户
        $again = $this->createMerchant(['phone' => $merchant->phone]);
        $this->assertNotSame($merchant->id, $again->id);
    }

    private function createMerchant(array $overrides = []): Merchant
    {
        $merchant = Merchant::create(array_merge([
            'type' => 'company',
            'phone' => '137' . random_int(10000000, 99999999),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'active',
        ], $overrides));
        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    private function merchantLogin(string $username, string $password): ?string
    {
        return $this->body($this->jsonRequest('POST', '/merchant/auth/login', null, ['username' => $username, 'password' => $password]))['token'] ?? null;
    }
}
