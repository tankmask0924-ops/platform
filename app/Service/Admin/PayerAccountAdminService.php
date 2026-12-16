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

namespace App\Service\Admin;

use App\Dao\AdminOperationLogDao;
use App\Dao\AdminUserDao;
use App\Dao\MerchantDao;
use App\Dao\MerchantPayerAccountDao;
use App\Model\AdminUser;
use App\Model\MerchantPayerAccount;
use App\Service\AbstractService;
use App\Service\Funding\PaymentAccountRules;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户管理 - 充值审核 - 付款账号审核：商户添加、修改的付款账号审核通过后才能用来提交充值申请。
 * 审核带上列表里看到的 updated_at，按「待审核并且还是这一版」做条件更新：审的一定是商户最后提交的内容。
 */
class PayerAccountAdminService extends AbstractService
{
    private const MODULE = 'funding';

    private const MAX_PER_PAGE = 100;

    private const STATUSES = [MerchantPayerAccount::STATUS_PENDING, MerchantPayerAccount::STATUS_APPROVED, MerchantPayerAccount::STATUS_REJECTED];

    #[Inject]
    protected MerchantPayerAccountDao $payerDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @param array<string, mixed> $query status / merchant_id / page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, pending_count: int}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $status = in_array($query['status'] ?? null, self::STATUSES, true) ? $query['status'] : null;
        $merchantId = isset($query['merchant_id']) && is_numeric($query['merchant_id']) ? (int) $query['merchant_id'] : null;

        [$rows, $total] = $this->payerDao->paginateForAdmin($status, $merchantId, $page, $perPage);
        $merchants = $this->merchantDao->findMany($rows->pluck('merchant_id')->all());
        $reviewers = $this->adminUserDao->newQuery()->whereIn('id', $rows->pluck('reviewed_by')->filter()->unique()->all())->pluck('real_name', 'id');

        return [
            'data' => $rows->map(static fn (MerchantPayerAccount $a) => ['id' => $a->id, 'merchant_id' => $a->merchant_id]
                + [
                    'merchant_phone' => $merchants->get($a->merchant_id)?->phone,
                    'merchant_email' => $merchants->get($a->merchant_id)?->email,
                ]
                + PaymentAccountRules::present($a->type, $a->account_name, $a->account_no, $a->bank_name)
                + [
                    'status' => $a->status,
                    'reject_reason' => $a->reject_reason,
                    'reviewed_by_name' => $a->reviewed_by === null ? null : ($reviewers[$a->reviewed_by] ?? null),
                    'reviewed_at' => $a->reviewed_at?->toDateTimeString(),
                    'created_at' => $a->created_at?->toDateTimeString(),
                    'updated_at' => $a->updated_at?->toDateTimeString(),
                ])->values()->all(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pending_count' => $this->payerDao->countPending(),
        ];
    }

    public function approve(AdminUser $operator, int $id, mixed $seenUpdatedAt, ?string $ip): void
    {
        $this->review($operator, $id, $seenUpdatedAt, MerchantPayerAccount::STATUS_APPROVED, null, $ip);
    }

    public function reject(AdminUser $operator, int $id, mixed $seenUpdatedAt, mixed $reason, ?string $ip): void
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new HttpException(422, '请填写驳回原因（最多 255 个字）');
        }
        $this->review($operator, $id, $seenUpdatedAt, MerchantPayerAccount::STATUS_REJECTED, $reason, $ip);
    }

    private function review(AdminUser $operator, int $id, mixed $seenUpdatedAt, string $status, ?string $reason, ?string $ip): void
    {
        $account = $this->payerDao->find($id);
        if (! $account instanceof MerchantPayerAccount) {
            throw new HttpException(404, '付款账号不存在');
        }
        $seen = is_string($seenUpdatedAt) && $seenUpdatedAt !== '' ? $seenUpdatedAt : (string) $account->updated_at?->toDateTimeString();
        $ok = $this->payerDao->reviewIfPending($account->id, $seen, [
            'status' => $status,
            'reject_reason' => $reason,
            'reviewed_by' => $operator->id,
            'reviewed_at' => date('Y-m-d H:i:s'),
        ]);
        if (! $ok) {
            throw new HttpException(409, '这个付款账号已经审核过，或者商户刚修改过，请刷新后再审');
        }
        $this->operationLogDao->record(
            $operator->id,
            self::MODULE,
            $status === MerchantPayerAccount::STATUS_APPROVED ? 'approve_payer_account' : 'reject_payer_account',
            'merchant_payer_account',
            $account->id,
            null,
            ['merchant_id' => $account->merchant_id, 'account_name' => $account->account_name, 'account_no' => $account->account_no, 'reject_reason' => $reason],
            $ip
        );
    }
}
