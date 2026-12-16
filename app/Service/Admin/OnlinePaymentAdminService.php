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
use App\Dao\AlipayAccountDao;
use App\Dao\MerchantDao;
use App\Dao\MerchantOnlinePaymentDao;
use App\Model\AdminUser;
use App\Model\MerchantOnlinePayment;
use App\Service\AbstractService;
use App\Service\Payment\AlipayTransferService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 商户管理 - 充值审核 - 支付宝转账：列表（按支付单号或支付宝订单号查），没自动入账的单查找到账记录后按某条流水确认入账
 * （按流水金额），或者核实后不带流水直接确认入账（必须写备注）。规则见 AlipayTransferService。
 */
class OnlinePaymentAdminService extends AbstractService
{
    private const MODULE = 'funding';

    private const MAX_PER_PAGE = 100;

    private const STATUSES = [MerchantOnlinePayment::STATUS_PENDING, MerchantOnlinePayment::STATUS_PAID, MerchantOnlinePayment::STATUS_CANCELLED];

    #[Inject]
    protected MerchantOnlinePaymentDao $paymentDao;

    #[Inject]
    protected AlipayTransferService $transferService;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AlipayAccountDao $accountDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @param array<string, mixed> $query status / merchant_id / keyword（支付单号或支付宝订单号）/ page / per_page
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, pending_count: int}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? 20)));
        $filters = [];
        if (in_array($query['status'] ?? null, self::STATUSES, true)) {
            $filters['status'] = $query['status'];
        }
        if (isset($query['merchant_id']) && is_numeric($query['merchant_id'])) {
            $filters['merchant_id'] = (int) $query['merchant_id'];
        }
        $keyword = is_string($query['keyword'] ?? null) ? trim($query['keyword']) : '';
        if ($keyword !== '') {
            $filters['keyword'] = $keyword;
        }
        [$rows, $total] = $this->paymentDao->paginate($filters, $page, $perPage);

        return [
            'data' => $this->formatMany($rows->all()),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pending_count' => $this->paymentDao->countPending(),
        ];
    }

    /**
     * 查找这单可能的到账记录（见 AlipayTransferService::candidates()）。
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $id): array
    {
        $p = $this->find($id);
        if ($p->status === MerchantOnlinePayment::STATUS_PAID) {
            throw new HttpException(422, '这笔单已经入账了');
        }

        return $this->transferService->candidates($p);
    }

    /**
     * 确认入账：带 account_log_id 时必须是查找到账记录里的一条；不带时是核实后直接确认，必须写备注。
     * 已取消的单也能确认（商户填错后取消、其实钱到了）。
     *
     * @return array<string, mixed>
     */
    public function confirm(AdminUser $operator, int $id, mixed $accountLogId, mixed $remark, ?string $ip): array
    {
        $p = $this->find($id);
        if ($p->status === MerchantOnlinePayment::STATUS_PAID) {
            throw new HttpException(422, '这笔单已经入账了');
        }
        $remark = is_string($remark) ? trim($remark) : '';
        $remark = $remark === '' ? null : mb_substr($remark, 0, 255);
        $entry = null;
        $accountLogId = is_scalar($accountLogId) ? trim((string) $accountLogId) : '';
        if ($accountLogId !== '') {
            foreach ($this->transferService->candidates($p) as $candidate) {
                if ($candidate['account_log_id'] === $accountLogId) {
                    $entry = $candidate;
                    break;
                }
            }
            if ($entry === null) {
                throw new HttpException(422, '这条流水不在可入账的到账记录里（可能已经入过账），请重新查找');
            }
        } elseif ($remark === null) {
            throw new HttpException(422, '没有选到账记录时必须写备注，说明在哪里核实了到账');
        }
        if ($p->status === MerchantOnlinePayment::STATUS_CANCELLED
            && ! $this->paymentDao->transition($p->id, MerchantOnlinePayment::STATUS_CANCELLED, MerchantOnlinePayment::STATUS_PENDING)) {
            throw new HttpException(422, '这笔单刚被处理过，请刷新后再试');
        }
        if (! $this->transferService->credit($p, $entry, MerchantOnlinePayment::CONFIRM_MANUAL, $operator->id, $remark)) {
            throw new HttpException(422, '这笔单已经处理过了，或者这条流水已经入过账');
        }
        $this->operationLogDao->record($operator->id, self::MODULE, 'confirm_online_payment', 'merchant_online_payment', $p->id, ['status' => $p->status], [
            'status' => MerchantOnlinePayment::STATUS_PAID,
            'merchant_id' => $p->merchant_id,
            'amount' => $entry['amount'] ?? $p->amount,
            'account_log_id' => $entry['account_log_id'] ?? null,
            'remark' => $remark,
        ], $ip);

        return $this->formatMany([$this->find($p->id)])[0];
    }

    private function find(int $id): MerchantOnlinePayment
    {
        $p = $this->paymentDao->find($id);
        if (! $p instanceof MerchantOnlinePayment) {
            throw new HttpException(404, '支付单不存在');
        }

        return $p;
    }

    /**
     * @param list<MerchantOnlinePayment> $rows
     * @return list<array<string, mixed>>
     */
    private function formatMany(array $rows): array
    {
        $merchants = $this->merchantDao->findMany(array_map(static fn (MerchantOnlinePayment $p) => $p->merchant_id, $rows));
        $adminIds = array_values(array_unique(array_filter(array_map(static fn (MerchantOnlinePayment $p) => $p->confirmed_by, $rows))));
        $admins = $adminIds === [] ? [] : $this->adminUserDao->newQuery()->whereIn('id', $adminIds)->pluck('real_name', 'id')->all();
        $accounts = [];
        foreach ($this->accountDao->allForAdmin() as $a) {
            $accounts[$a->id] = $a->name;
        }

        return array_map(static fn (MerchantOnlinePayment $p) => [
            'id' => $p->id,
            'order_no' => $p->order_no,
            'merchant_id' => $p->merchant_id,
            'merchant_phone' => $merchants->get($p->merchant_id)?->phone,
            'merchant_email' => $merchants->get($p->merchant_id)?->email,
            'alipay_order_no' => $p->alipay_order_no,
            'amount' => $p->amount,
            'pay_amount' => $p->pay_amount,
            'alipay_account_id' => $p->alipay_account_id,
            'alipay_account_name' => $accounts[$p->alipay_account_id] ?? null,
            'receive_account' => $p->receive_account,
            'receive_name' => $p->receive_name,
            'status' => $p->status,
            'checked_at' => $p->checked_at?->toDateTimeString(),
            'check_message' => $p->check_message,
            'paid_at' => $p->paid_at?->toDateTimeString(),
            'confirm_type' => $p->confirm_type,
            'account_log_id' => $p->account_log_id,
            'payer_account' => $p->payer_account,
            'trans_memo' => $p->trans_memo,
            'trans_at' => $p->trans_at?->toDateTimeString(),
            'remark' => $p->remark,
            'confirmer_name' => $p->confirmed_by === null ? null : ($admins[$p->confirmed_by] ?? null),
            'created_at' => $p->created_at?->toDateTimeString(),
        ], $rows);
    }
}
