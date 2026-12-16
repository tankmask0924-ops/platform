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
use App\Dao\MerchantDao;
use App\Dao\MerchantReceivingAccountDao;
use App\Dao\ReceivingAccountDao;
use App\Model\AdminUser;
use App\Model\ReceivingAccount;
use App\Service\AbstractService;
use App\Service\Funding\PaymentAccountRules;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户管理 - 收款配置：平台的收款账户（支付宝 / 对公），分配给商户后，商户提交充值申请时才能选。
 * 可以按收款账户分配商户（收款配置页），也可以按商户勾选收款账户（商户列表的「收款配置」），改的是同一份分配关系。
 *
 * - 账户不多，列表不分页；停用后商户不能再选，已提交的申请不受影响（存了快照）；
 * - 不提供删除，不用了就停用。
 */
class ReceivingAccountAdminService extends AbstractService
{
    private const MODULE = 'funding';

    #[Inject]
    protected ReceivingAccountDao $accountDao;

    #[Inject]
    protected MerchantReceivingAccountDao $assignmentDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected PaymentAccountRules $rules;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return $this->formatMany($this->accountDao->allForAdmin());
    }

    /**
     * @param array<string, mixed> $data type / account_name / account_no / bank_name / remark
     * @return array<string, mixed>
     */
    public function create(AdminUser $operator, array $data, ?string $ip): array
    {
        $account = $this->accountDao->create($this->rules->validate($data) + [
            'status' => ReceivingAccount::STATUS_ACTIVE,
            'remark' => $this->remark($data['remark'] ?? null),
        ]);
        $after = $this->formatMany([$account])[0];
        $this->operationLogDao->record($operator->id, self::MODULE, 'create_receiving_account', 'receiving_account', $account->id, null, $after, $ip);

        return $after;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $account = $this->findOrFail($id);
        $before = $this->formatMany([$account])[0];
        $this->accountDao->update($account->id, $this->rules->validate($data) + ['remark' => $this->remark($data['remark'] ?? null)]);
        $after = $this->formatMany([$this->findOrFail($account->id)])[0];
        $this->operationLogDao->record($operator->id, self::MODULE, 'update_receiving_account', 'receiving_account', $account->id, $before, $after, $ip);

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    public function changeStatus(AdminUser $operator, int $id, mixed $status, ?string $ip): array
    {
        if (! in_array($status, [ReceivingAccount::STATUS_ACTIVE, ReceivingAccount::STATUS_DISABLED], true)) {
            throw new HttpException(422, 'status 只能是 active 或 disabled');
        }
        $account = $this->findOrFail($id);
        if ($status !== $account->status) {
            $this->accountDao->update($account->id, ['status' => $status]);
            $this->operationLogDao->record(
                $operator->id,
                self::MODULE,
                $status === ReceivingAccount::STATUS_ACTIVE ? 'enable_receiving_account' : 'disable_receiving_account',
                'receiving_account',
                $account->id,
                ['status' => $account->status],
                ['status' => $status],
                $ip
            );
        }

        return $this->formatMany([$this->findOrFail($account->id)])[0];
    }

    /**
     * 把这个收款账户分配给哪些商户（整体替换）。
     *
     * @return array<string, mixed>
     */
    public function assignMerchants(AdminUser $operator, int $id, mixed $merchantIds, ?string $ip): array
    {
        $account = $this->findOrFail($id);
        $ids = $this->ids($merchantIds, 'merchant_ids');
        if ($this->merchantDao->countExisting($ids) !== count($ids)) {
            throw new HttpException(422, '有商户不存在');
        }
        $before = $this->assignmentDao->merchantIdsByAccount([$account->id])[$account->id] ?? [];
        Db::transaction(fn () => $this->assignmentDao->replaceMerchants($account->id, $ids));
        sort($before);
        $this->operationLogDao->record($operator->id, self::MODULE, 'assign_receiving_account', 'receiving_account', $account->id, ['merchant_ids' => $before], ['merchant_ids' => $ids], $ip);

        return $this->formatMany([$account])[0];
    }

    /**
     * 某个商户的收款配置：全部收款账户，assigned 标出分配给这个商户的。
     *
     * @return list<array<string, mixed>>
     */
    public function forMerchant(int $merchantId): array
    {
        $merchant = $this->merchantDao->find($merchantId) ?? throw new HttpException(404, '商户不存在');
        $assigned = $this->assignmentDao->accountIdsForMerchant($merchant->id);

        return array_map(
            static fn (array $a) => $a + ['assigned' => in_array($a['id'], $assigned, true)],
            $this->list()
        );
    }

    /**
     * 按商户配置：这个商户只能看到、选用这几个收款账户（整体替换）。
     *
     * @return list<array<string, mixed>>
     */
    public function assignToMerchant(AdminUser $operator, int $merchantId, mixed $accountIds, ?string $ip): array
    {
        $merchant = $this->merchantDao->find($merchantId) ?? throw new HttpException(404, '商户不存在');
        $ids = $this->ids($accountIds, 'receiving_account_ids');
        if ($this->accountDao->countExisting($ids) !== count($ids)) {
            throw new HttpException(422, '有收款账户不存在');
        }
        $before = $this->assignmentDao->accountIdsForMerchant($merchant->id);
        Db::transaction(fn () => $this->assignmentDao->replaceAccountsForMerchant($merchant->id, $ids));
        sort($before);
        $this->operationLogDao->record($operator->id, self::MODULE, 'assign_merchant_receiving_accounts', 'merchant', $merchant->id, ['receiving_account_ids' => $before], ['receiving_account_ids' => $ids], $ip);

        return $this->forMerchant($merchant->id);
    }

    /**
     * @return list<int> 去重、升序
     */
    private function ids(mixed $value, string $field): array
    {
        if (! is_array($value)) {
            throw new HttpException(422, "{$field} 必须是数组");
        }
        $ids = array_values(array_unique(array_map('intval', array_filter($value, 'is_numeric'))));
        sort($ids);

        return $ids;
    }

    private function remark(mixed $value): ?string
    {
        $remark = is_string($value) ? trim($value) : '';
        if (mb_strlen($remark) > 255) {
            throw new HttpException(422, '备注最多 255 个字');
        }

        return $remark === '' ? null : $remark;
    }

    private function findOrFail(int $id): ReceivingAccount
    {
        $account = $this->accountDao->find($id);
        if (! $account instanceof ReceivingAccount) {
            throw new HttpException(404, '收款账户不存在');
        }

        return $account;
    }

    /**
     * @param list<ReceivingAccount> $accounts
     * @return list<array<string, mixed>>
     */
    private function formatMany(array $accounts): array
    {
        $assigned = $this->assignmentDao->merchantIdsByAccount(array_map(static fn (ReceivingAccount $a) => $a->id, $accounts));
        $merchantIds = array_values(array_unique(array_merge([], ...array_values($assigned))));
        $merchants = $this->merchantDao->findMany($merchantIds);

        return array_map(static function (ReceivingAccount $a) use ($assigned, $merchants) {
            // 已删除的商户不算（分配关系留着，但用不到了）
            $ids = array_values(array_filter($assigned[$a->id] ?? [], static fn ($id) => $merchants->get($id)?->deleted_at === null && $merchants->has($id)));
            sort($ids);

            return ['id' => $a->id]
                + PaymentAccountRules::present($a->type, $a->account_name, $a->account_no, $a->bank_name)
                + [
                    'status' => $a->status,
                    'remark' => $a->remark,
                    'merchant_ids' => $ids,
                    'merchant_labels' => array_map(static fn ($id) => '#' . $id . ' ' . ($merchants->get($id)->phone ?? $merchants->get($id)->email ?? ''), $ids),
                    'created_at' => $a->created_at?->toDateTimeString(),
                    'updated_at' => $a->updated_at?->toDateTimeString(),
                ];
        }, $accounts);
    }
}
