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

namespace App\Service\Merchant;

use App\Dao\MerchantPayerAccountDao;
use App\Dao\MerchantReceivingAccountDao;
use App\Dao\ReceivingAccountDao;
use App\Model\Merchant;
use App\Model\MerchantPayerAccount;
use App\Model\ReceivingAccount;
use App\Service\AbstractService;
use App\Service\Funding\PaymentAccountRules;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Hyperf\Logger\LoggerFactory;

/**
 * 商户后台：付款账号（商户自己添加、修改、删除，改完回到待审核，平台审核通过才能用）和
 * 平台分配给自己的收款账户（提交充值申请时选）。商户的操作记 merchant 日志渠道。
 */
class PayerAccountService extends AbstractService
{
    public const MAX_PAYER_ACCOUNTS = 20;

    #[Inject]
    protected MerchantPayerAccountDao $payerDao;

    #[Inject]
    protected ReceivingAccountDao $receivingDao;

    #[Inject]
    protected MerchantReceivingAccountDao $assignmentDao;

    #[Inject]
    protected PaymentAccountRules $rules;

    #[Inject]
    protected LoggerFactory $loggerFactory;

    /**
     * @return list<array<string, mixed>>
     */
    public function list(Merchant $merchant): array
    {
        return $this->payerDao->listForMerchant($merchant->id)
            ->map(fn (MerchantPayerAccount $a) => $this->format($a))->values()->all();
    }

    /**
     * @param array<string, mixed> $data type / account_name / account_no / bank_name
     * @return array<string, mixed>
     */
    public function create(Merchant $merchant, array $data): array
    {
        $attrs = $this->rules->validate($data);
        if ($this->payerDao->countForMerchant($merchant->id) >= self::MAX_PAYER_ACCOUNTS) {
            throw new HttpException(422, '付款账号最多 ' . self::MAX_PAYER_ACCOUNTS . ' 个，请修改或删除不用的');
        }
        $account = $this->payerDao->create($attrs + ['merchant_id' => $merchant->id, 'status' => MerchantPayerAccount::STATUS_PENDING]);
        $this->log('商户新增付款账号', $merchant, ['payer_account_id' => $account->id]);

        return $this->format($account);
    }

    /**
     * 改完回到待审核，审核通过前不能用来提交申请。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(Merchant $merchant, int $id, array $data): array
    {
        $account = $this->findOrFail($merchant, $id);
        $this->payerDao->update($account->id, $this->rules->validate($data) + [
            'status' => MerchantPayerAccount::STATUS_PENDING,
            'reject_reason' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
        ]);
        $this->log('商户修改付款账号', $merchant, ['payer_account_id' => $account->id]);

        return $this->format($this->findOrFail($merchant, $account->id));
    }

    /**
     * 软删除，已提交的申请存了快照，不受影响。
     */
    public function delete(Merchant $merchant, int $id): void
    {
        $account = $this->findOrFail($merchant, $id);
        $account->delete();
        $this->log('商户删除付款账号', $merchant, ['payer_account_id' => $account->id]);
    }

    /**
     * 分配给这个商户、且启用的收款账户。
     *
     * @return list<array<string, mixed>>
     */
    public function receivingAccounts(Merchant $merchant): array
    {
        $ids = $this->assignmentDao->accountIdsForMerchant($merchant->id);
        if ($ids === []) {
            return [];
        }

        return $this->receivingDao->activeByIds($ids)
            ->map(static fn (ReceivingAccount $a) => ['id' => $a->id] + PaymentAccountRules::present($a->type, $a->account_name, $a->account_no, $a->bank_name) + ['remark' => $a->remark])
            ->values()->all();
    }

    /**
     * 提交充值申请用：这个商户审核通过的付款账号。
     */
    public function approvedForMerchant(Merchant $merchant, mixed $id): MerchantPayerAccount
    {
        $account = is_numeric($id) ? $this->payerDao->findForMerchant($merchant->id, (int) $id) : null;
        if ($account === null || $account->status !== MerchantPayerAccount::STATUS_APPROVED) {
            throw new HttpException(422, '请选择审核通过的付款账号');
        }

        return $account;
    }

    /**
     * 提交充值申请用：分配给这个商户并且启用的收款账户。
     */
    public function receivingForMerchant(Merchant $merchant, mixed $id): ReceivingAccount
    {
        $id = is_numeric($id) ? (int) $id : 0;
        $account = $id > 0 && $this->assignmentDao->isAssigned($merchant->id, $id) ? $this->receivingDao->find($id) : null;
        if (! $account instanceof ReceivingAccount || $account->status !== ReceivingAccount::STATUS_ACTIVE) {
            throw new HttpException(422, '请选择平台分配给你的收款账户');
        }

        return $account;
    }

    private function findOrFail(Merchant $merchant, int $id): MerchantPayerAccount
    {
        return $this->payerDao->findForMerchant($merchant->id, $id) ?? throw new HttpException(404, '付款账号不存在');
    }

    /**
     * @return array<string, mixed>
     */
    private function format(MerchantPayerAccount $a): array
    {
        return ['id' => $a->id]
            + PaymentAccountRules::present($a->type, $a->account_name, $a->account_no, $a->bank_name)
            + [
                'status' => $a->status,
                'reject_reason' => $a->reject_reason,
                'reviewed_at' => $a->reviewed_at?->toDateTimeString(),
                'created_at' => $a->created_at?->toDateTimeString(),
                'updated_at' => $a->updated_at?->toDateTimeString(),
            ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $message, Merchant $merchant, array $context): void
    {
        $this->loggerFactory->get('merchant')->info($message, ['merchant_id' => $merchant->id] + $context);
    }
}
