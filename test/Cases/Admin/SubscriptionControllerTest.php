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
use App\Model\MerchantBusinessSubscription;
use HyperfTest\HttpTestCase;

/**
 * 系统后台「服务开通审核」（requirements.md 4.2、8.3）：权限、筛选、通过/驳回、只能审待审核的、操作日志。
 *
 * @internal
 * @coversNothing
 */
class SubscriptionControllerTest extends HttpTestCase
{
    use CreatesAdmins;

    private const PASSWORD = 'correct-password';

    private array $merchantIds = [];

    protected function tearDown(): void
    {
        MerchantBusinessSubscription::whereIn('merchant_id', $this->merchantIds)->delete();
        Merchant::withTrashed()->whereKey($this->merchantIds)->forceDelete();
        $this->cleanUpAdmins();

        parent::tearDown();
    }

    public function testPermissions()
    {
        $subscription = $this->createSubscription('pending');
        $viewer = $this->loginAs($this->createAdminWithPermissions(['subscription.view']));

        $this->assertSame(401, $this->jsonRequest('GET', '/admin/subscriptions', null)->getStatusCode());
        $this->assertSame(200, $this->jsonRequest('GET', '/admin/subscriptions', $viewer)->getStatusCode());
        $this->assertSame(403, $this->jsonRequest('POST', "/admin/subscriptions/{$subscription->id}/approve", $viewer)->getStatusCode());
        $this->assertSame('pending', $subscription->refresh()->status);
    }

    public function testListFiltersAndApproveRejectFlow()
    {
        $pending = $this->createSubscription('pending');
        $other = $this->createSubscription('pending', 'card');
        $admin = $this->createAdminWithPermissions(['subscription.view', 'subscription.review']);
        $token = $this->loginAs($admin);

        $body = $this->body($this->jsonRequest('GET', '/admin/subscriptions?status=pending&merchant_id=' . $pending->merchant_id, $token));
        $this->assertSame(1, $body['total']);
        $this->assertSame($pending->id, $body['data'][0]['id']);
        $this->assertSame('recharge', $body['data'][0]['business_line']);
        $this->assertNotNull($body['data'][0]['merchant_phone']);
        $this->assertSame(422, $this->jsonRequest('GET', '/admin/subscriptions?status=bogus', $token)->getStatusCode());

        $this->assertSame(200, $this->jsonRequest('POST', "/admin/subscriptions/{$pending->id}/approve", $token)->getStatusCode());
        $pending->refresh();
        $this->assertSame('approved', $pending->status);
        $this->assertSame($admin->id, $pending->reviewed_by);
        $this->assertSame(409, $this->jsonRequest('POST', "/admin/subscriptions/{$pending->id}/reject", $token, ['reason' => 'x'])->getStatusCode());

        $this->assertSame(422, $this->jsonRequest('POST', "/admin/subscriptions/{$other->id}/reject", $token, ['reason' => ' '])->getStatusCode());
        $this->assertSame(200, $this->jsonRequest('POST', "/admin/subscriptions/{$other->id}/reject", $token, ['reason' => '暂不支持'])->getStatusCode());
        $other->refresh();
        $this->assertSame('rejected', $other->status);
        $this->assertSame('暂不支持', $other->reject_reason);

        $this->assertSame(404, $this->jsonRequest('POST', '/admin/subscriptions/999999999/approve', $token)->getStatusCode());
        $this->assertSame(2, AdminOperationLog::where('admin_user_id', $admin->id)->count());
    }

    public function testSuspendAndResumeBusinessLine()
    {
        $approved = $this->createSubscription('approved');
        $pending = $this->createSubscription('pending');
        $viewer = $this->loginAs($this->createAdminWithPermissions(['subscription.view', 'merchant.view']));
        $admin = $this->createAdminWithPermissions(['subscription.view', 'subscription.review', 'merchant.view']);
        $token = $this->loginAs($admin);

        $this->assertSame(403, $this->jsonRequest('POST', "/admin/subscriptions/{$approved->id}/suspend", $viewer)->getStatusCode());
        $this->assertSame(409, $this->jsonRequest('POST', "/admin/subscriptions/{$pending->id}/suspend", $token)->getStatusCode(), '没开通的不能停用');
        $this->assertSame(409, $this->jsonRequest('POST', "/admin/subscriptions/{$approved->id}/resume", $token)->getStatusCode(), '没停用的不能恢复');
        $this->assertSame(422, $this->jsonRequest('POST', "/admin/subscriptions/{$approved->id}/suspend", $token, ['reason' => str_repeat('长', 256)])->getStatusCode());
        $this->assertSame(404, $this->jsonRequest('POST', '/admin/subscriptions/999999999/suspend', $token)->getStatusCode());

        $this->assertSame(200, $this->jsonRequest('POST', "/admin/subscriptions/{$approved->id}/suspend", $token, ['reason' => ' 投诉较多，先暂停 '])->getStatusCode());
        $approved->refresh();
        $this->assertSame('suspended', $approved->status);
        $this->assertSame('投诉较多，先暂停', $approved->suspend_reason);
        $this->assertSame($admin->id, $approved->suspended_by);
        $this->assertNotNull($approved->suspended_at);

        // 商户详情、审核列表都能看到停用状态和原因
        $detail = $this->body($this->jsonRequest('GET', '/admin/merchants/' . $approved->merchant_id, $token));
        $row = array_column($detail['subscriptions'], null, 'business_line')['recharge'];
        $this->assertSame(['id' => $approved->id, 'status' => 'suspended', 'suspend_reason' => '投诉较多，先暂停'], ['id' => $row['id'], 'status' => $row['status'], 'suspend_reason' => $row['suspend_reason']]);
        $list = $this->body($this->jsonRequest('GET', '/admin/subscriptions?status=suspended&merchant_id=' . $approved->merchant_id, $token));
        $this->assertSame([$approved->id], array_column($list['data'], 'id'));

        $this->assertSame(200, $this->jsonRequest('POST', "/admin/subscriptions/{$approved->id}/resume", $token)->getStatusCode());
        $approved->refresh();
        $this->assertSame('approved', $approved->status);
        $this->assertNull($approved->suspend_reason);
        $this->assertNull($approved->suspended_at);
        $this->assertSame(2, AdminOperationLog::where('admin_user_id', $admin->id)->count());

        // 不填原因也能停用
        $this->assertSame(200, $this->jsonRequest('POST', "/admin/subscriptions/{$approved->id}/suspend", $token)->getStatusCode());
        $this->assertNull($approved->refresh()->suspend_reason);
    }

    public function testMerchantDetailShowsSubscriptions()
    {
        $subscription = $this->createSubscription('approved');
        $token = $this->loginAs($this->createAdminWithPermissions(['merchant.view']));

        $body = $this->body($this->jsonRequest('GET', '/admin/merchants/' . $subscription->merchant_id, $token));

        $this->assertSame('approved', array_column($body['subscriptions'], 'status', 'business_line')['recharge']);
        $this->assertNull(array_column($body['subscriptions'], 'status', 'business_line')['card']);
    }

    private function createSubscription(string $status, string $line = 'recharge'): MerchantBusinessSubscription
    {
        $merchant = Merchant::create([
            'type' => 'company',
            'phone' => '188' . random_int(10000000, 99999999),
            'password' => 'hashed-password',
            'status' => 'active',
        ]);
        $this->merchantIds[] = $merchant->id;

        return MerchantBusinessSubscription::create([
            'merchant_id' => $merchant->id,
            'business_line' => $line,
            'status' => $status,
            'applied_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
